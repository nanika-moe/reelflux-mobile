<?php

namespace App\Services\Ota;

use App\Services\Ota\Contracts\OtaStorageUploader;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Uploads objects to S3, Cloudflare R2 and other S3-compatible storage with
 * AWS Signature Version 4 and path-style URLs.
 */
class S3SigV4Uploader implements OtaStorageUploader
{
    private const string ALGORITHM = 'AWS4-HMAC-SHA256';

    private const string SERVICE = 's3';

    private const int MAX_ATTEMPTS = 3;

    private const int CONNECT_TIMEOUT_SECONDS = 15;

    private const int UPLOAD_TIMEOUT_SECONDS = 900;

    private const int HEAD_TIMEOUT_SECONDS = 30;

    private readonly string $origin;

    private readonly string $host;

    private readonly string $basePath;

    private readonly string $region;

    public function __construct(
        string $endpoint,
        private readonly string $bucket,
        private readonly string $accessKeyId,
        #[\SensitiveParameter] private readonly string $secretAccessKey,
        ?string $region = null,
    ) {
        $parts = parse_url(rtrim(trim($endpoint), '/'));

        if (! is_array($parts) || ! isset($parts['host']) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            throw new InvalidArgumentException("The S3 endpoint must be a full http(s) URL, [{$endpoint}] given.");
        }

        if ($bucket === '' || $accessKeyId === '' || $secretAccessKey === '') {
            throw new InvalidArgumentException('The S3 bucket, access key ID and secret access key must not be empty.');
        }

        $isDefaultPort = ($parts['port'] ?? null) === ($parts['scheme'] === 'https' ? 443 : 80);
        $this->host = strtolower($parts['host']).(isset($parts['port']) && ! $isDefaultPort ? ':'.$parts['port'] : '');
        $this->origin = $parts['scheme'].'://'.$this->host;

        // The Cloudflare dashboard shows the S3 API URL with the bucket already added.
        $path = trim($parts['path'] ?? '', '/');
        $this->basePath = $path === $bucket ? '' : $path;

        $this->region = $region !== null && $region !== ''
            ? $region
            : (str_ends_with($parts['host'], '.r2.cloudflarestorage.com') ? 'auto' : 'us-east-1');
    }

    /**
     * Stream a local file to an object key.
     */
    public function putFile(string $key, string $filePath, string $contentType, string $cacheControl): void
    {
        $sha256 = is_file($filePath) ? hash_file('sha256', $filePath) : false;

        if ($sha256 === false) {
            throw new RuntimeException("Cannot read the upload file {$filePath}.");
        }

        $this->put(
            $key,
            fn (): StreamInterface => Utils::streamFor(Utils::tryFopen($filePath, 'r')),
            $sha256,
            $contentType,
            $cacheControl,
        );
    }

    /**
     * Upload a string to an object key.
     */
    public function putString(string $key, string $contents, string $contentType, string $cacheControl): void
    {
        $this->put(
            $key,
            fn (): StreamInterface => Utils::streamFor($contents),
            hash('sha256', $contents),
            $contentType,
            $cacheControl,
        );
    }

    /**
     * Determine whether an object key is already in the bucket.
     */
    public function exists(string $key): bool
    {
        $action = "Existence check of {$key}";
        $response = $this->sendWithRetries($action, fn (): Response => $this->sendHead($key));

        if ($response->successful()) {
            return true;
        }

        if ($response->notFound()) {
            return false;
        }

        // S3 hides a missing key behind HTTP 403 when the access key cannot list the bucket.
        throw new RuntimeException("{$action} failed: ".$this->describeError($response).(
            $response->forbidden() ? '. The access key needs permission to read objects and list the bucket.' : ''
        ));
    }

    /**
     * Get the path-style URL of an object key.
     */
    public function objectUrl(string $key): string
    {
        return $this->origin.$this->encodePath($this->objectPath($key));
    }

    /**
     * Build the Authorization header value for a request.
     *
     * Every given header is signed, and the names must include `host`,
     * `x-amz-content-sha256` and `x-amz-date`.
     *
     * @param  array<string, string>  $headers
     */
    public function authorization(
        string $method,
        string $path,
        array $headers,
        string $payloadSha256,
        DateTimeInterface $signedAt,
    ): string {
        $headers = array_change_key_case($headers, CASE_LOWER);
        ksort($headers, SORT_STRING);

        $canonicalHeaders = '';

        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.preg_replace('/ +/', ' ', trim($value))."\n";
        }

        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [
            $method,
            $this->encodePath($path),
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadSha256,
        ]);

        $signedAt = DateTimeImmutable::createFromInterface($signedAt)->setTimezone(new DateTimeZone('UTC'));
        $date = $signedAt->format('Ymd');
        $scope = implode('/', [$date, $this->region, self::SERVICE, 'aws4_request']);
        $stringToSign = implode("\n", [
            self::ALGORITHM,
            $signedAt->format('Ymd\THis\Z'),
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signingKey = 'AWS4'.$this->secretAccessKey;

        foreach ([$date, $this->region, self::SERVICE, 'aws4_request'] as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }

        return sprintf(
            '%s Credential=%s/%s,SignedHeaders=%s,Signature=%s',
            self::ALGORITHM,
            $this->accessKeyId,
            $scope,
            $signedHeaders,
            hash_hmac('sha256', $stringToSign, $signingKey),
        );
    }

    /**
     * Send the object. A PUT of the same bytes to the same key is safe to repeat.
     *
     * @param  callable(): StreamInterface  $openBody  Opens a new stream for each attempt.
     */
    private function put(string $key, callable $openBody, string $sha256, string $contentType, string $cacheControl): void
    {
        $action = "Upload of {$key}";
        $response = $this->sendWithRetries(
            $action,
            fn (): Response => $this->sendPut($key, $openBody(), $sha256, $contentType, $cacheControl),
        );

        if (! $response->successful()) {
            throw new RuntimeException("{$action} failed: ".$this->describeError($response));
        }
    }

    /**
     * Repeat a request after a temporary failure, and return the last response.
     *
     * @param  callable(): Response  $send  Signs and sends the request again for each attempt.
     */
    private function sendWithRetries(string $action, callable $send): Response
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $send();
                $isTemporary = $response->serverError() || $response->tooManyRequests();

                if (! $isTemporary || $attempt >= self::MAX_ATTEMPTS) {
                    return $response;
                }
            } catch (ConnectionException $exception) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw new RuntimeException("{$action} failed: {$exception->getMessage()}", previous: $exception);
                }
            }

            Sleep::for($attempt)->seconds();
        }
    }

    private function sendPut(string $key, StreamInterface $body, string $sha256, string $contentType, string $cacheControl): Response
    {
        return $this->signedRequest('PUT', $key, $sha256, ['Cache-Control' => $cacheControl, 'Content-Type' => $contentType])
            ->withBody($body, $contentType)
            ->timeout(self::UPLOAD_TIMEOUT_SECONDS)
            ->put($this->objectUrl($key));
    }

    private function sendHead(string $key): Response
    {
        return $this->signedRequest('HEAD', $key, hash('sha256', ''))
            ->timeout(self::HEAD_TIMEOUT_SECONDS)
            ->head($this->objectUrl($key));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function signedRequest(string $method, string $key, string $payloadSha256, array $headers = []): PendingRequest
    {
        $signedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $headers = [
            ...$headers,
            'x-amz-content-sha256' => $payloadSha256,
            'x-amz-date' => $signedAt->format('Ymd\THis\Z'),
        ];

        $authorization = $this->authorization(
            $method,
            $this->objectPath($key),
            ['Host' => $this->host, ...$headers],
            $payloadSha256,
            $signedAt,
        );

        // A redirect would send a signature that is only valid for the first host.
        return Http::withHeaders([...$headers, 'Authorization' => $authorization])
            ->withOptions(['allow_redirects' => false, 'expect' => false])
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS);
    }

    private function objectPath(string $key): string
    {
        return '/'.implode('/', array_filter(
            [$this->basePath, $this->bucket, ltrim($key, '/')],
            fn (string $part): bool => $part !== '',
        ));
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    private function describeError(Response $response): string
    {
        $details = [];

        foreach (['Code', 'Message'] as $element) {
            if (preg_match("/<{$element}>([^<]+)<\/{$element}>/", $response->body(), $matches) === 1) {
                $details[] = $matches[1];
            }
        }

        return 'HTTP '.$response->status().($details === [] ? '' : ' '.implode(': ', $details));
    }
}
