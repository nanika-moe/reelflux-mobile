<?php

namespace App\Services\Ota;

use App\Services\Ota\Contracts\OtaStorageUploader;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use RuntimeException;

/**
 * Uploads objects to Cloudflare R2 with the `cf` CLI and its own login, so the
 * publisher needs no S3 access keys.
 *
 * `cf r2 objects put` has no option for Cache-Control, so objects get none.
 */
class CfCliR2Uploader implements OtaStorageUploader
{
    private const int MAX_ATTEMPTS = 3;

    private const int UPLOAD_TIMEOUT_SECONDS = 900;

    private const int LIST_TIMEOUT_SECONDS = 30;

    /**
     * Shell exit codes for a command that cannot be executed or was not found.
     *
     * @var list<int>
     */
    private const array COMMAND_UNAVAILABLE = [126, 127];

    /**
     * Failures that `cf` reports without an HTTP status, such as "fetch failed".
     */
    private const string TEMPORARY_FAILURE_PATTERN = '/fetch failed|socket hang up|network error|connection (?:reset|refused|closed)'
        .'|timed out|timeout|ECONN[A-Z]+|ETIMEDOUT|ENOTFOUND|ENETUNREACH|EHOSTUNREACH|EAI_AGAIN|EPIPE'
        .'|rate.?limit|too many requests|\b(?:HTTP|status:?)\s*(?:408|429|5\d\d)\b/i';

    public function __construct(
        private readonly string $bucket,
        private readonly ?string $accountId = null,
        private readonly string $binary = 'cf',
    ) {
        if (trim($bucket) === '') {
            throw new InvalidArgumentException('The R2 bucket must not be empty.');
        }

        if ($accountId !== null && preg_match('/^[a-f0-9]{32}$/iD', $accountId) !== 1) {
            throw new InvalidArgumentException('The Cloudflare account ID must be a 32-character hex string.');
        }
    }

    public function exists(string $key): bool
    {
        $key = ltrim($key, '/');
        $action = "Existence check of {$key}";

        // The list is in key order, so an exact match always comes before longer keys.
        $result = $this->run($action, self::LIST_TIMEOUT_SECONDS, [
            'list',
            '--bucket-name', $this->bucket,
            '--prefix', $key,
            '--per-page', '20',
        ]);

        return in_array($key, array_column($this->objects($action, $result->output()), 'key'), true);
    }

    public function putFile(string $key, string $filePath, string $contentType, string $cacheControl): void
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("Cannot read the upload file {$filePath}.");
        }

        $key = ltrim($key, '/');

        $this->run("Upload of {$key}", self::UPLOAD_TIMEOUT_SECONDS, [
            'put', $key,
            '--bucket-name', $this->bucket,
            '--file', $filePath,
            '--content-type', $contentType,
        ]);
    }

    public function putString(string $key, string $contents, string $contentType, string $cacheControl): void
    {
        // tempnam() creates the file with mode 0600.
        $path = tempnam(sys_get_temp_dir(), 'reelflux-ota-');

        if ($path === false) {
            throw new RuntimeException('Cannot create a temporary upload file.');
        }

        try {
            if (file_put_contents($path, $contents) !== strlen($contents)) {
                throw new RuntimeException("Cannot write the temporary upload file {$path}.");
            }

            $this->putFile($key, $path, $contentType, $cacheControl);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Run a `cf r2 objects` command, and repeat it after a temporary failure.
     *
     * @param  list<string>  $arguments
     */
    private function run(string $action, int $timeout, array $arguments): ProcessResult
    {
        $environment = $this->accountId === null ? [] : ['CLOUDFLARE_ACCOUNT_ID' => $this->accountId];

        for ($attempt = 1; ; $attempt++) {
            $previous = null;

            try {
                $result = Process::timeout($timeout)
                    ->env($environment)
                    ->run([$this->binary, 'r2', 'objects', ...$arguments]);

                if ($result->successful()) {
                    return $result;
                }

                [$message, $isTemporary] = $this->describeFailure($result);
            } catch (ProcessTimedOutException $previous) {
                [$message, $isTemporary] = ["{$this->binary} did not finish in {$timeout} seconds.", true];
            }

            if (! $isTemporary || $attempt >= self::MAX_ATTEMPTS) {
                throw new RuntimeException("{$action} failed: {$message}", previous: $previous);
            }

            Sleep::for($attempt)->seconds();
        }
    }

    /**
     * @return array{string, bool} The message, and whether another attempt can succeed.
     */
    private function describeFailure(ProcessResult $result): array
    {
        if (in_array($result->exitCode(), self::COMMAND_UNAVAILABLE, true)) {
            return ["the Cloudflare CLI [{$this->binary}] cannot be started. Install cf, or set OTA_CF_BINARY to its full path.", false];
        }

        $output = trim($result->errorOutput()."\n".$result->output());
        $error = $this->structuredError($output);
        $message = is_string($error['message'] ?? null) ? $error['message'] : $output;
        $status = $error['status'] ?? null;

        if (is_int($status)) {
            return ["HTTP {$status} {$message}", $status === 408 || $status === 429 || $status >= 500];
        }

        return [
            $message === '' ? "{$this->binary} stopped with exit code {$result->exitCode()} and no output." : $message,
            ($error['kind'] ?? null) !== 'usage' && preg_match(self::TEMPORARY_FAILURE_PATTERN, $message) === 1,
        ];
    }

    /**
     * Read the `{"error": {...}}` line that `cf` prints for a failed command.
     *
     * @return array<string, mixed>
     */
    private function structuredError(string $output): array
    {
        foreach (explode("\n", $output) as $line) {
            $error = json_decode($line, true)['error'] ?? null;

            if (is_array($error)) {
                return $error;
            }
        }

        return [];
    }

    /**
     * Read the JSON list of objects. `cf` can print a `result_info: {...}` line before it.
     *
     * @return list<array<string, mixed>>
     */
    private function objects(string $action, string $output): array
    {
        $json = preg_replace('/^\s*result_info:.*$/m', '', $output);
        $objects = json_decode(trim((string) $json), true);

        // An unknown answer must not look like a free key, because the upload would replace the object.
        if (! is_array($objects) || ! array_is_list($objects)) {
            throw new RuntimeException("{$action} failed: {$this->binary} did not return a JSON list of objects.");
        }

        return $objects;
    }
}
