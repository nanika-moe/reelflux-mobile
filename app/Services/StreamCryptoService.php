<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class StreamCryptoService
{
    public const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    private const string DRAMATIP_ORIGIN = 'https://dramatip.net';

    private const int UPSTREAM_TIMEOUT_SECONDS = 10;

    private const int HEAD_BYTES = 65536;

    private const int MAX_MOOV_BYTES = 16777216;

    private const int MAX_TOP_LEVEL_BOXES = 16;

    /**
     * @var list<array{pattern: string, master: string}>
     */
    private const array DRAMABOX_MASTER_KEYS = [
        ['pattern' => '/(^|\.)dramaboxdb\.com$/i', 'master' => '6eba09062155dcd2'],
        ['pattern' => '/(^|\.)storeel\.app$/i', 'master' => 'd240c6a9a2d68888'],
    ];

    /**
     * @var list<array{host: string, headers: array<string, string>}>
     */
    private const array CDN_STREAM_HEADERS = [
        ['host' => 'flareshort.com', 'headers' => ['Referer' => 'https://reelsolis.com/']],
        ['host' => 'shortdizilab.com', 'headers' => ['Referer' => self::DRAMATIP_ORIGIN.'/']],
        ['host' => 'hls-store.b-cdn.net', 'headers' => ['Referer' => self::DRAMATIP_ORIGIN.'/']],
        ['host' => 'vigloo.com', 'headers' => ['Origin' => 'https://www.vigloo.com']],
        [
            'host' => 'cdn.dramadizilerim.xyz',
            'headers' => [
                'Origin' => self::DRAMATIP_ORIGIN,
                'Referer' => self::DRAMATIP_ORIGIN.'/',
            ],
        ],
    ];

    /**
     * Determine whether the stream uses ShortMax/ShortTV encrypted HLS segments.
     */
    public function isShortMaxStream(string $url, ?string $source = null): bool
    {
        if ($this->isMp4Url($url)) {
            return false;
        }

        if ($source !== null) {
            $normalizedSource = strtolower($source);
            if (str_contains($normalizedSource, 'shortmax') || str_contains($normalizedSource, 'shorttv')) {
                return true;
            }
        }

        $lowerUrl = strtolower($url);
        if (
            str_contains($lowerUrl, 'hls-enc')
            || str_contains($lowerUrl, 'shortmax')
            || str_contains($lowerUrl, 'shorttv.live')
        ) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return preg_match('/(^|\.)(shorttv\.live|shortmax\.[a-z]+)$/i', strtolower($host)) === 1;
    }

    /**
     * Determine whether the stream is a GoodShort HLS playlist requiring local AES-128 key delivery.
     */
    public function isGoodShortStream(string $url, ?string $source = null): bool
    {
        if ($this->isMp4Url($url)) {
            return false;
        }

        if ($source !== null && str_contains(strtolower($source), 'goodshort')) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return preg_match('/(^|\.)goodreels\.com$/i', strtolower($host)) === 1;
    }

    /**
     * Determine whether an HLS stream requires propagating master query params onto variant/segment URLs.
     */
    public function requiresQueryPropagation(string $url, ?string $source = null): bool
    {
        if ($this->isMp4Url($url)) {
            return false;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        if (! is_string($query) || trim($query) === '') {
            return false;
        }

        if (stripos($query, 'Key-Pair-Id=') !== false) {
            return true;
        }

        if ($source !== null && str_contains(strtolower($source), 'vigloo')) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        return preg_match('/(^|\.)vigloo\.com$/i', strtolower($host)) === 1;
    }

    /**
     * Normalize a 16-byte AES-128 key (provided as base64 or 32-char hex) into standard base64.
     */
    public function normalizeHlsKeyBase64(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }

        $trimmed = trim($key);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^[0-9a-f]{32}$/i', $trimmed) === 1) {
            $binary = hex2bin($trimmed);

            return is_string($binary) && strlen($binary) === 16 ? base64_encode($binary) : null;
        }

        $decoded = $this->decodeBase64($trimmed);
        if ($decoded === null || strlen($decoded) !== 16) {
            return null;
        }

        return base64_encode($decoded);
    }

    /**
     * Determine whether the URL points to a DramaBox AES-128-ECB encrypted MP4.
     */
    public function isDramaBoxEncrypted(string $url): bool
    {
        return $this->masterKeyForUrl($url) !== null;
    }

    /**
     * Fetch the MP4 moov box via Range requests, unwrap the per-file AES-128 key,
     * and build the loopback config expected by ReelfluxStreamServer.PrepareStream.
     *
     * @param  array<string, string>  $headers
     * @return array{
     *     mode: 'dramabox',
     *     headers: array<string, string>,
     *     dramaBox: array{
     *         totalSize: int,
     *         moovStart: int,
     *         moovEnd: int,
     *         keyBase64: string,
     *         samplesBase64: string
     *     }
     * }|null
     */
    public function buildDramaBoxLoopbackConfig(string $url, array $headers = []): ?array
    {
        $masterKey = $this->masterKeyForUrl($url);
        if ($masterKey === null) {
            return null;
        }

        $requestHeaders = array_merge($this->upstreamHeadersForUrl($url), $headers);
        $headResponse = $this->fetchRange($url, 0, self::HEAD_BYTES - 1, $requestHeaders);
        if ($headResponse === null) {
            return null;
        }

        $totalSize = $this->extractTotalSize($headResponse);
        if ($totalSize === null) {
            return null;
        }

        $head = $headResponse->body();
        $headLength = strlen($head);

        $moovBounds = $this->locateMoovBox($url, $head, $headLength, $totalSize, $requestHeaders);
        if ($moovBounds === null) {
            return null;
        }

        $moovStart = $moovBounds['start'];
        $moovSize = $moovBounds['size'];
        $moovHeaderSize = $moovBounds['headerSize'];
        $moovEnd = $moovStart + $moovSize;

        if ($moovEnd <= $headLength) {
            $moov = substr($head, $moovStart, $moovSize);
        } else {
            $moovResponse = $this->fetchRange($url, $moovStart, $moovEnd - 1, $requestHeaders);
            if ($moovResponse === null) {
                return null;
            }

            $moov = $moovResponse->body();
            if (strlen($moov) < $moovSize) {
                return null;
            }

            if (strlen($moov) > $moovSize) {
                $moov = substr($moov, 0, $moovSize);
            }
        }

        $wrappedKey = $this->readPrivateKeyUri($moov);
        if ($wrappedKey === null) {
            return null;
        }

        $rawKey = $this->unwrapSampleKey($wrappedKey, $masterKey);
        if ($rawKey === null) {
            return null;
        }

        $samples = $this->extractSamplesFromMoov($moov, $moovHeaderSize);

        return [
            'mode' => 'dramabox',
            'headers' => $requestHeaders,
            'dramaBox' => [
                'totalSize' => $totalSize,
                'moovStart' => $moovStart,
                'moovEnd' => $moovEnd,
                'keyBase64' => base64_encode($rawKey),
                'samplesBase64' => $this->packDramaBoxSamplesBase64($samples),
            ],
        ];
    }

    /**
     * Pack encrypted DramaBox samples into big-endian 12-byte (uint64 offset, uint32 size) records encoded as base64.
     *
     * @param  list<array{offset: int, size: int, encrypted: bool}>  $samples
     */
    public function packDramaBoxSamplesBase64(array $samples): string
    {
        $binary = '';

        foreach ($samples as $sample) {
            if (! $sample['encrypted']) {
                continue;
            }

            $offset = $sample['offset'];
            $size = $sample['size'];

            if ($offset < 0 || $size < 16 || $size > 0xFFFFFFFF) {
                continue;
            }

            $binary .= pack('JN', $offset, $size);
        }

        return base64_encode($binary);
    }

    /**
     * Build the loopback server config for GoodShort HLS streams with an AES-128 key.
     *
     * @param  array<string, string>  $headers
     * @return array{mode: 'hls', headers: array<string, string>, hlsKeyBase64: string}|null
     */
    public function buildGoodShortLoopbackConfig(string $url, string $hlsKey, array $headers = []): ?array
    {
        $normalizedKey = $this->normalizeHlsKeyBase64($hlsKey);
        if ($normalizedKey === null) {
            return null;
        }

        return [
            'mode' => 'hls',
            'headers' => array_merge($this->upstreamHeadersForUrl($url), $headers),
            'hlsKeyBase64' => $normalizedKey,
        ];
    }

    /**
     * Build the loopback server config for HLS streams that require signed query propagation.
     *
     * @param  array<string, string>  $headers
     * @return array{mode: 'hls', headers: array<string, string>, propagateQuery: true}
     */
    public function buildQueryPropagationLoopbackConfig(string $url, array $headers = []): array
    {
        return [
            'mode' => 'hls',
            'headers' => array_merge($this->upstreamHeadersForUrl($url), $headers),
            'propagateQuery' => true,
        ];
    }

    /**
     * Build the loopback server config for ShortMax/ShortTV HLS streams.
     *
     * @param  array<string, string>  $headers
     * @return array{mode: 'shortmax', headers: array<string, string>}
     */
    public function buildShortMaxLoopbackConfig(string $url, array $headers = []): array
    {
        return [
            'mode' => 'shortmax',
            'headers' => array_merge($this->upstreamHeadersForUrl($url), $headers),
        ];
    }

    /**
     * Decrypt the whole 16-byte AES-128-ECB blocks of a DramaBox MP4 sample,
     * leaving any trailing partial block untouched.
     */
    public function decryptDramaBoxSample(string $sampleBytes, string $rawKey): ?string
    {
        if (strlen($rawKey) !== 16) {
            return null;
        }

        $sampleLength = strlen($sampleBytes);
        $encryptedLength = $sampleLength & ~15;
        if ($encryptedLength === 0) {
            return $sampleBytes;
        }

        $decryptedHead = openssl_decrypt(
            substr($sampleBytes, 0, $encryptedLength),
            'aes-128-ecb',
            $rawKey,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
        );

        if ($decryptedHead === false) {
            return null;
        }

        if ($encryptedLength === $sampleLength) {
            return $decryptedHead;
        }

        return $decryptedHead.substr($sampleBytes, $encryptedLength);
    }

    /**
     * Resolve upstream HTTP headers (User-Agent, Referer, Origin) required by a CDN host.
     *
     * @return array<string, string>
     */
    public function upstreamHeadersForUrl(string $url): array
    {
        $headers = [
            'User-Agent' => self::USER_AGENT,
        ];

        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return $headers;
        }

        $normalizedHost = strtolower($host);

        foreach (self::CDN_STREAM_HEADERS as $rule) {
            if ($normalizedHost === $rule['host'] || str_ends_with($normalizedHost, '.'.$rule['host'])) {
                return array_merge($headers, $rule['headers']);
            }
        }

        return $headers;
    }

    /**
     * Extract a signed stream URL's expiration timestamp in epoch seconds, or null if unsigned.
     */
    public function extractStreamExpiry(string $url): ?int
    {
        if (preg_match('/(?:exp|expires)=(\d{10})/i', $url, $matches) === 1) {
            $value = (int) $matches[1];
            if ($value > 0) {
                return $value;
            }
        }

        if (preg_match('/[?&]auth_key=(\d{10})-/i', $url, $matches) === 1) {
            $value = (int) $matches[1];
            if ($value > 0) {
                return $value;
            }
        }

        $cloudFrontExpiry = $this->extractCloudFrontPolicyExpiry($url);
        if ($cloudFrontExpiry !== null) {
            return $cloudFrontExpiry;
        }

        $sigV4Expiry = $this->extractSigV4Expiry($url);
        if ($sigV4Expiry !== null) {
            return $sigV4Expiry;
        }

        if (preg_match('/[?&](?:wsTime|txTime)=([0-9a-f]{8})(?:&|$)/i', $url, $matches) === 1) {
            $value = (int) hexdec($matches[1]);
            if ($value > 0) {
                return $value;
            }
        }

        return $this->extractJwtExpiry($url);
    }

    /**
     * Determine whether an expiration timestamp has passed or falls inside the skew window.
     */
    public function isStreamExpired(?int $expiresAt, int $skewSeconds = 30): bool
    {
        if ($expiresAt === null) {
            return false;
        }

        return $expiresAt <= (Carbon::now()->getTimestamp() + $skewSeconds);
    }

    private function isMp4Url(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path) && $path !== '') {
            return preg_match('/\.mp4$/i', $path) === 1;
        }

        return preg_match('/\.mp4(\?|$)/i', $url) === 1;
    }

    private function masterKeyForUrl(string $url): ?string
    {
        $parsed = parse_url($url);
        if (! is_array($parsed) || ! isset($parsed['host']) || ! is_string($parsed['host']) || $parsed['host'] === '') {
            return null;
        }

        $scheme = isset($parsed['scheme']) && is_string($parsed['scheme']) ? strtolower($parsed['scheme']) : '';
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = strtolower($parsed['host']);
        $matchedMaster = null;

        foreach (self::DRAMABOX_MASTER_KEYS as $entry) {
            if (preg_match($entry['pattern'], $host) === 1) {
                $matchedMaster = $entry['master'];
                break;
            }
        }

        if ($matchedMaster === null) {
            return null;
        }

        $path = isset($parsed['path']) && is_string($parsed['path']) ? $parsed['path'] : '';
        $query = isset($parsed['query']) && is_string($parsed['query']) ? $parsed['query'] : '';

        if (preg_match('/encrypt\.mp4$/i', $path) === 1 || $this->hasQueryParam($query, 'etavirp_nuyila')) {
            return $matchedMaster;
        }

        return null;
    }

    private function hasQueryParam(string $query, string $name): bool
    {
        if ($query === '') {
            return false;
        }

        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }

            $key = explode('=', $part, 2)[0];
            if (rawurldecode($key) === $name) {
                return true;
            }
        }

        return false;
    }

    private function getQueryParam(string $url, string $name): ?string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (! is_string($query) || $query === '') {
            return null;
        }

        foreach (explode('&', $query) as $part) {
            if ($part === '') {
                continue;
            }

            $segments = explode('=', $part, 2);
            if (rawurldecode($segments[0]) === $name) {
                return isset($segments[1]) ? rawurldecode($segments[1]) : '';
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function fetchRange(string $url, int $start, int $end, array $headers): ?Response
    {
        if ($start < 0 || $end < $start) {
            return null;
        }

        try {
            $response = Http::withHeaders(array_merge($headers, [
                'Range' => "bytes={$start}-{$end}",
            ]))
                ->timeout(self::UPSTREAM_TIMEOUT_SECONDS)
                ->get($url);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->status() !== 206) {
            return null;
        }

        return $response;
    }

    private function extractTotalSize(Response $response): ?int
    {
        $contentRange = $response->header('Content-Range');
        if ($contentRange === '') {
            return null;
        }

        if (preg_match('/\/(\d+)$/', trim($contentRange), $matches) !== 1) {
            return null;
        }

        $total = (int) $matches[1];

        return $total > 0 ? $total : null;
    }

    /**
     * Walk top-level ISO-BMFF boxes to locate the moov atom without downloading mdat.
     *
     * @param  array<string, string>  $headers
     * @return array{start: int, size: int, headerSize: int}|null
     */
    private function locateMoovBox(
        string $url,
        string $head,
        int $headLength,
        int $totalSize,
        array $headers,
    ): ?array {
        $at = 0;

        for ($boxes = 0; $boxes < self::MAX_TOP_LEVEL_BOXES && $at + 8 <= $totalSize; $boxes++) {
            $headerBytes = $this->readHeaderAt($url, $head, $headLength, $totalSize, $at, $headers);
            if ($headerBytes === null || strlen($headerBytes) < 8) {
                return null;
            }

            $smallSize = $this->readUint32($headerBytes, 0);
            $type = substr($headerBytes, 4, 4);

            if ($smallSize === 1) {
                if (strlen($headerBytes) < 16) {
                    return null;
                }

                $boxSize = $this->readUint64($headerBytes, 8);
                $headerSize = 16;
            } elseif ($smallSize === 0) {
                $boxSize = $totalSize - $at;
                $headerSize = 8;
            } else {
                $boxSize = $smallSize;
                $headerSize = 8;
            }

            if ($type === 'moov') {
                if ($boxSize < $headerSize || $boxSize > self::MAX_MOOV_BYTES || $at + $boxSize > $totalSize) {
                    return null;
                }

                return [
                    'start' => $at,
                    'size' => $boxSize,
                    'headerSize' => $headerSize,
                ];
            }

            if ($boxSize < $headerSize || $boxSize > $totalSize - $at) {
                return null;
            }

            $at += $boxSize;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function readHeaderAt(
        string $url,
        string $head,
        int $headLength,
        int $totalSize,
        int $position,
        array $headers,
    ): ?string {
        $neededEnd = min($position + 16, $totalSize);
        if ($neededEnd <= $headLength) {
            return substr($head, $position, $neededEnd - $position);
        }

        $response = $this->fetchRange($url, $position, $neededEnd - 1, $headers);
        if ($response === null) {
            return null;
        }

        return $response->body();
    }

    /**
     * Read the wrapped DramaBox key envelope from moov/udta/meta keys + ilst atoms.
     */
    private function readPrivateKeyUri(string $moov): ?string
    {
        $moovLength = strlen($moov);
        $keysPos = strpos($moov, 'keys');
        if ($keysPos === false || $keysPos < 4) {
            return null;
        }

        $keysAt = $keysPos - 4;
        if ($keysAt + 16 > $moovLength) {
            return null;
        }

        $keysSize = $this->readUint32($moov, $keysAt);
        if ($keysSize <= 20 || $keysSize >= 10000) {
            return null;
        }

        $keysEnd = min($keysAt + $keysSize, $moovLength);
        $entryCount = $this->readUint32($moov, $keysAt + 12);
        $names = [];
        $at = $keysAt + 16;

        for ($remaining = $entryCount; $remaining > 0 && $at + 8 <= $keysEnd; $remaining--) {
            $size = $this->readUint32($moov, $at);
            if ($size < 8 || $at + $size > $keysEnd) {
                break;
            }

            $names[] = substr($moov, $at + 8, $size - 8);
            $at += $size;
        }

        $ilstPos = strpos($moov, 'ilst', $keysAt);
        if ($ilstPos === false || $ilstPos < 4) {
            return null;
        }

        $ilstAt = $ilstPos - 4;
        if ($ilstAt + 8 > $moovLength) {
            return null;
        }

        $ilstSize = $this->readUint32($moov, $ilstAt);
        if ($ilstSize < 8) {
            return null;
        }

        $ilstEnd = min($ilstAt + $ilstSize, $moovLength);

        for ($at = $ilstAt + 8; $at + 16 <= $ilstEnd;) {
            $size = $this->readUint32($moov, $at);
            if ($size < 8) {
                break;
            }

            $keyIndex = $this->readUint32($moov, $at + 4);
            $dataSize = $this->readUint32($moov, $at + 8);
            $dataType = substr($moov, $at + 12, 4);
            $keyName = $keyIndex > 0 ? ($names[$keyIndex - 1] ?? '') : '';

            if (
                $dataType === 'data'
                && $dataSize > 16
                && $at + 8 + $dataSize <= $ilstEnd
                && str_contains($keyName, 'PrivateKeyUri')
            ) {
                $value = trim(substr($moov, $at + 24, $dataSize - 16));

                return $value !== '' ? $value : null;
            }

            $at += $size;
        }

        return null;
    }

    /**
     * Unwrap the 3-layer DramaBox AES-128-CBC key envelope into the raw 16-byte ECB sample key.
     */
    private function unwrapSampleKey(string $wrapped, string $masterKey): ?string
    {
        $envelopeJson = $this->aes128CbcDecrypt($wrapped, $masterKey, $masterKey);
        if ($envelopeJson === null) {
            return null;
        }

        $envelope = json_decode($envelopeJson, true);
        if (
            ! is_array($envelope)
            || ! isset($envelope['ClientRand'], $envelope['ServerRand'], $envelope['PlainText'])
            || ! is_string($envelope['ClientRand'])
            || ! is_string($envelope['ServerRand'])
            || ! is_string($envelope['PlainText'])
        ) {
            return null;
        }

        $clientKey = $this->md5Middle($envelope['ClientRand']);
        $serverRand = $this->aes128CbcDecrypt($envelope['ServerRand'], $clientKey, $clientKey);
        if ($serverRand === null) {
            return null;
        }

        $sessionKey = $this->md5Middle($envelope['ClientRand'].$serverRand);
        $plainKeyBase64 = $this->aes128CbcDecrypt($envelope['PlainText'], $sessionKey, $clientKey);
        if ($plainKeyBase64 === null) {
            return null;
        }

        $rawKey = $this->decodeBase64($plainKeyBase64);
        if ($rawKey === null || strlen($rawKey) !== 16) {
            return null;
        }

        return $rawKey;
    }

    private function md5Middle(string $text): string
    {
        return substr(md5($text), 8, 16);
    }

    private function aes128CbcDecrypt(string $base64Ciphertext, string $key, string $iv): ?string
    {
        $cipherBytes = $this->decodeBase64($base64Ciphertext);
        if ($cipherBytes === null || $cipherBytes === '') {
            return null;
        }

        $plain = openssl_decrypt($cipherBytes, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $plain === false ? null : $plain;
    }

    private function decodeBase64(string $value): ?string
    {
        $compact = preg_replace('/\s+/', '', $value);
        if (! is_string($compact) || $compact === '') {
            return null;
        }

        $decoded = base64_decode($compact, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Parse every trak -> mdia -> minf -> stbl sample table inside moov.
     *
     * @return list<array{offset: int, size: int, encrypted: bool}>
     */
    private function extractSamplesFromMoov(string $moov, int $moovHeaderSize = 8): array
    {
        $moovBox = [
            'start' => 0,
            'end' => strlen($moov),
            'body' => $moovHeaderSize,
        ];

        $samples = [];

        foreach ($this->findChildren($moov, $moovBox, 'trak') as $trak) {
            $mdia = $this->findChild($moov, $trak['body'], $trak['end'], 'mdia');
            if ($mdia === null) {
                continue;
            }

            $minf = $this->findChild($moov, $mdia['body'], $mdia['end'], 'minf');
            if ($minf === null) {
                continue;
            }

            $stbl = $this->findChild($moov, $minf['body'], $minf['end'], 'stbl');
            if ($stbl === null) {
                continue;
            }

            foreach ($this->parseTrackSamples($moov, $stbl) as $sample) {
                $samples[] = $sample;
            }
        }

        usort($samples, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);

        return $samples;
    }

    /**
     * Build per-sample offsets and sizes from stsz, stsc, and stco/co64.
     *
     * @param  array{start: int, end: int, body: int}  $stbl
     * @return list<array{offset: int, size: int, encrypted: bool}>
     */
    private function parseTrackSamples(string $bytes, array $stbl): array
    {
        $stsz = $this->findChild($bytes, $stbl['body'], $stbl['end'], 'stsz');
        $stsc = $this->findChild($bytes, $stbl['body'], $stbl['end'], 'stsc');
        $stco = $this->findChild($bytes, $stbl['body'], $stbl['end'], 'stco');
        $co64 = $this->findChild($bytes, $stbl['body'], $stbl['end'], 'co64');

        if ($stsz === null || $stsc === null || ($stco === null && $co64 === null)) {
            return [];
        }

        if ($stsz['end'] < $stsz['body'] + 12 || $stsc['end'] < $stsc['body'] + 8) {
            return [];
        }

        $fixedSize = $this->readUint32($bytes, $stsz['body'] + 4);
        $sampleCount = $this->readUint32($bytes, $stsz['body'] + 8);
        if ($sampleCount === 0) {
            return [];
        }

        $chunkOffsets = [];
        if ($stco !== null) {
            if ($stco['end'] < $stco['body'] + 8) {
                return [];
            }

            $chunkCount = $this->readUint32($bytes, $stco['body'] + 4);
            for ($i = 0; $i < $chunkCount; $i++) {
                $pos = $stco['body'] + 8 + (4 * $i);
                if ($pos + 4 > $stco['end']) {
                    break;
                }

                $chunkOffsets[] = $this->readUint32($bytes, $pos);
            }
        } elseif ($co64 !== null) {
            if ($co64['end'] < $co64['body'] + 8) {
                return [];
            }

            $chunkCount = $this->readUint32($bytes, $co64['body'] + 4);
            for ($i = 0; $i < $chunkCount; $i++) {
                $pos = $co64['body'] + 8 + (8 * $i);
                if ($pos + 8 > $co64['end']) {
                    break;
                }

                $chunkOffsets[] = $this->readUint64($bytes, $pos);
            }
        }

        $runs = [];
        $runCount = $this->readUint32($bytes, $stsc['body'] + 4);
        for ($i = 0; $i < $runCount; $i++) {
            $pos = $stsc['body'] + 8 + (12 * $i);
            if ($pos + 12 > $stsc['end']) {
                break;
            }

            $runs[] = [
                'firstChunk' => $this->readUint32($bytes, $pos),
                'perChunk' => $this->readUint32($bytes, $pos + 4),
            ];
        }

        $samples = [];
        $sampleIndex = 0;
        $runIndex = 0;
        $totalChunks = count($chunkOffsets);
        $totalRuns = count($runs);

        for ($chunk = 0; $chunk < $totalChunks && $sampleIndex < $sampleCount; $chunk++) {
            while ($runIndex + 1 < $totalRuns && ($chunk + 1) >= $runs[$runIndex + 1]['firstChunk']) {
                $runIndex++;
            }

            $perChunk = $runs[$runIndex]['perChunk'] ?? 1;
            $offset = $chunkOffsets[$chunk];

            for ($i = 0; $i < $perChunk && $sampleIndex < $sampleCount; $i++) {
                if ($fixedSize > 0) {
                    $size = $fixedSize;
                } else {
                    $sizePos = $stsz['body'] + 12 + (4 * $sampleIndex);
                    if ($sizePos + 4 > $stsz['end']) {
                        break 2;
                    }

                    $size = $this->readUint32($bytes, $sizePos);
                }

                $samples[] = [
                    'offset' => $offset,
                    'size' => $size,
                    'encrypted' => $size >= 16,
                ];

                $offset += $size;
                $sampleIndex++;
            }
        }

        return $samples;
    }

    /**
     * @return array{start: int, end: int, body: int}|null
     */
    private function findChild(string $bytes, int $from, int $to, string $type): ?array
    {
        $at = $from;
        while ($at + 8 <= $to) {
            $box = $this->readBoxHeader($bytes, $at, $to);
            if ($box === null) {
                return null;
            }

            if ($box['type'] === $type) {
                return [
                    'start' => $box['start'],
                    'end' => $box['end'],
                    'body' => $box['body'],
                ];
            }

            $at = $box['end'];
        }

        return null;
    }

    /**
     * @param  array{start: int, end: int, body: int}  $parent
     * @return list<array{start: int, end: int, body: int}>
     */
    private function findChildren(string $bytes, array $parent, string $type): array
    {
        $found = [];
        $at = $parent['body'];

        while ($at + 8 <= $parent['end']) {
            $box = $this->readBoxHeader($bytes, $at, $parent['end']);
            if ($box === null) {
                break;
            }

            if ($box['type'] === $type) {
                $found[] = [
                    'start' => $box['start'],
                    'end' => $box['end'],
                    'body' => $box['body'],
                ];
            }

            $at = $box['end'];
        }

        return $found;
    }

    /**
     * @return array{type: string, start: int, end: int, body: int}|null
     */
    private function readBoxHeader(string $bytes, int $at, int $limit): ?array
    {
        if ($at + 8 > $limit) {
            return null;
        }

        $smallSize = $this->readUint32($bytes, $at);
        $type = substr($bytes, $at + 4, 4);

        if ($smallSize === 1) {
            if ($at + 16 > $limit) {
                return null;
            }

            $size = $this->readUint64($bytes, $at + 8);
            $body = $at + 16;
            if ($size < 16) {
                return null;
            }
        } elseif ($smallSize === 0) {
            $size = $limit - $at;
            $body = $at + 8;
        } else {
            $size = $smallSize;
            $body = $at + 8;
            if ($size < 8) {
                return null;
            }
        }

        $end = min($at + $size, $limit);
        if ($end <= $at) {
            return null;
        }

        return [
            'type' => $type,
            'start' => $at,
            'end' => $end,
            'body' => $body,
        ];
    }

    private function readUint32(string $bytes, int $offset): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('N', substr($bytes, $offset, 4));

        return $unpacked[1];
    }

    private function readUint64(string $bytes, int $offset): int
    {
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('J', substr($bytes, $offset, 8));

        return $unpacked[1];
    }

    private function extractCloudFrontPolicyExpiry(string $url): ?int
    {
        $policy = $this->getQueryParam($url, 'Policy');
        if ($policy === null || $policy === '') {
            return null;
        }

        $normalized = strtr($policy, [
            '-' => '+',
            '_' => '=',
            '~' => '/',
        ]);
        $remainder = strlen($normalized) % 4;
        if ($remainder > 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        $json = base64_decode($normalized, true);
        if ($json === false) {
            return null;
        }

        if (preg_match('/"AWS:EpochTime"\s*:\s*(\d{10})/', $json, $matches) !== 1) {
            return null;
        }

        $value = (int) $matches[1];

        return $value > 0 ? $value : null;
    }

    private function extractSigV4Expiry(string $url): ?int
    {
        if (preg_match('/[?&]X-Amz-Date=(\d{4})(\d\d)(\d\d)T(\d\d)(\d\d)(\d\d)Z/i', $url, $dateMatches) !== 1) {
            return null;
        }

        if (preg_match('/[?&]X-Amz-Expires=(\d{1,7})(?:&|$)/i', $url, $lifeMatches) !== 1) {
            return null;
        }

        $signedAt = gmmktime(
            (int) $dateMatches[4],
            (int) $dateMatches[5],
            (int) $dateMatches[6],
            (int) $dateMatches[2],
            (int) $dateMatches[3],
            (int) $dateMatches[1],
        );

        if ($signedAt === false) {
            return null;
        }

        return $signedAt + (int) $lifeMatches[1];
    }

    private function extractJwtExpiry(string $url): ?int
    {
        if (preg_match('/eyJ[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]+/', $url, $matches) !== 1) {
            return null;
        }

        $payload = strtr($matches[1], '-_', '+/');
        $remainder = strlen($payload) % 4;
        if ($remainder > 0) {
            $payload .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($payload, true);
        if ($decoded === false) {
            return null;
        }

        $claims = json_decode($decoded, true);
        if (! is_array($claims) || ! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            return null;
        }

        $exp = (int) $claims['exp'];

        return ($exp >= 1000000000 && $exp <= 9999999999) ? $exp : null;
    }
}
