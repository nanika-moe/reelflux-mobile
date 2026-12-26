<?php

namespace App\Services;

use Reelflux\StreamServer\StreamServer;
use Throwable;

class StreamOrchestratorService
{
    public function __construct(
        private DramaTipClient $dramaTipClient,
        private MirrorResolverService $mirrorResolver,
        private StreamCryptoService $streamCrypto,
        private StreamServer $streamServer,
    ) {}

    /**
     * Resolve an episode stream from primary DramaTip sources and on-device mirrors.
     *
     * @param  array{
     *     slug: string,
     *     bookId?: string,
     *     title: string,
     *     poster?: string,
     *     synopsis?: string,
     *     episodesCount?: int,
     *     rating?: ?float,
     *     language?: ?string,
     *     source?: ?string,
     *     genres?: list<string>,
     *     episodes?: list<array{number: int, serial: int, title: string, locked: bool}>
     * }  $series
     * @return array{
     *     url: string,
     *     rawUrl: string,
     *     format: 'hls'|'mp4',
     *     via: string,
     *     host: string,
     *     source: string,
     *     headers: array<string, string>,
     *     expiresAt: ?int,
     *     loopbackConfig: ?array<string, mixed>,
     *     chain: list<array<string, mixed>>,
     *     candidatesCount: int,
     *     candidateIndex: int
     * }|null
     */
    public function resolveEpisodeStream(
        array $series,
        int $episodeNumber,
        bool $refresh = false,
        int $candidateIndex = 0,
    ): ?array {
        $serial = $this->resolveEpisodeSerial($series, $episodeNumber);
        $bookId = trim((string) ($series['bookId'] ?? ''));
        $title = trim((string) ($series['title'] ?? ''));
        $slug = trim((string) ($series['slug'] ?? ''));
        $expectedEpisodesCount = (int) ($series['episodesCount'] ?? 0);
        $seriesSource = isset($series['source']) && is_string($series['source']) && $series['source'] !== ''
            ? $series['source']
            : null;

        $playData = null;
        if ($bookId !== '') {
            try {
                $playData = $this->dramaTipClient->getEpisodePlayData($bookId, $serial, $refresh);
            } catch (Throwable) {
                $playData = null;
            }
        }

        $primarySource = is_array($playData) && isset($playData['source']) && is_string($playData['source']) && $playData['source'] !== ''
            ? $playData['source']
            : ($seriesSource ?? 'DramaTip');
        $primaryExpiresAt = is_array($playData) && isset($playData['expiresAt']) && is_int($playData['expiresAt'])
            ? $playData['expiresAt']
            : null;
        $primaryGoodShortKey = is_array($playData) && isset($playData['goodShortKey']) && is_string($playData['goodShortKey'])
            ? $this->streamCrypto->normalizeHlsKeyBase64($playData['goodShortKey'])
            : null;

        /** @var list<array{url: string, via: string, format: 'hls'|'mp4', source: string, headers: array<string, string>}> $candidates */
        $candidates = [];
        $seenUrls = [];

        $appendCandidate = function (
            string $url,
            string $via,
            ?string $formatHint,
            string $source,
            array $headers = [],
        ) use (&$candidates, &$seenUrls): void {
            $cleanUrl = trim($url);
            if ($cleanUrl === '' || isset($seenUrls[$cleanUrl])) {
                return;
            }

            $seenUrls[$cleanUrl] = true;
            $candidates[] = [
                'url' => $cleanUrl,
                'via' => $via !== '' ? $via : 'DramaTip',
                'format' => $this->detectFormat($cleanUrl, $formatHint),
                'source' => $source !== '' ? $source : 'Unknown',
                'headers' => $headers,
            ];
        };

        if (is_array($playData)) {
            $rawChain = isset($playData['chain']) && is_array($playData['chain']) ? $playData['chain'] : [];
            $primaryUrl = isset($playData['url']) && is_string($playData['url']) ? trim($playData['url']) : '';

            if ($primaryUrl !== '') {
                $matchedPrimaryEntry = null;
                foreach ($rawChain as $entry) {
                    if (is_array($entry) && isset($entry['url']) && is_string($entry['url']) && trim($entry['url']) === $primaryUrl) {
                        $matchedPrimaryEntry = $entry;
                        break;
                    }
                }

                $appendCandidate(
                    $primaryUrl,
                    is_array($matchedPrimaryEntry) && isset($matchedPrimaryEntry['via']) && is_string($matchedPrimaryEntry['via'])
                        ? $matchedPrimaryEntry['via']
                        : $primarySource,
                    is_array($matchedPrimaryEntry) && isset($matchedPrimaryEntry['format']) && is_string($matchedPrimaryEntry['format'])
                        ? $matchedPrimaryEntry['format']
                        : null,
                    $primarySource,
                );
            }

            foreach ($rawChain as $entry) {
                if (! is_array($entry) || ! isset($entry['url']) || ! is_string($entry['url'])) {
                    continue;
                }

                $appendCandidate(
                    $entry['url'],
                    isset($entry['via']) && is_string($entry['via']) ? $entry['via'] : $primarySource,
                    isset($entry['format']) && is_string($entry['format']) ? $entry['format'] : null,
                    $primarySource,
                );
            }
        }

        $primaryCount = count($candidates);
        $mirrorsLoaded = false;

        $loadMirrors = function () use (
            &$mirrorsLoaded,
            $title,
            $episodeNumber,
            $slug,
            $expectedEpisodesCount,
            $appendCandidate,
        ): void {
            if ($mirrorsLoaded) {
                return;
            }

            $mirrorsLoaded = true;

            try {
                $mirrors = $this->mirrorResolver->resolveMirrors($title, $episodeNumber, $slug, $expectedEpisodesCount);
            } catch (Throwable) {
                $mirrors = [];
            }

            foreach ($mirrors as $mirror) {
                if (! is_array($mirror) || ! isset($mirror['url']) || ! is_string($mirror['url'])) {
                    continue;
                }

                $mirrorVia = isset($mirror['via']) && is_string($mirror['via']) && $mirror['via'] !== ''
                    ? $mirror['via']
                    : 'Mirror';
                $mirrorFormat = isset($mirror['format']) && is_string($mirror['format']) ? $mirror['format'] : null;
                $mirrorHeaders = isset($mirror['headers']) && is_array($mirror['headers'])
                    ? $this->normalizeHeaders($mirror['headers'])
                    : [];

                $appendCandidate(
                    $mirror['url'],
                    $mirrorVia,
                    $mirrorFormat,
                    $mirrorVia,
                    $mirrorHeaders,
                );
            }
        };

        if ($primaryCount === 0 || $candidateIndex >= $primaryCount) {
            $loadMirrors();
        }

        if ($candidates === []) {
            return null;
        }

        $resolvedGoodShortKey = $primaryGoodShortKey;
        $fetchedGoodShortKey = $primaryGoodShortKey !== null;
        $index = max(0, min($candidateIndex, count($candidates) - 1));

        while ($index < count($candidates)) {
            $chosen = $candidates[$index];
            $rawUrl = $chosen['url'];
            $via = $chosen['via'];
            $source = $chosen['source'];
            $host = strtolower((string) (parse_url($rawUrl, PHP_URL_HOST) ?: ''));
            $isPrimaryCandidate = $index < $primaryCount;

            $headers = array_merge(
                $this->streamCrypto->upstreamHeadersForUrl($rawUrl),
                $chosen['headers'],
            );

            $expiresAt = $this->streamCrypto->extractStreamExpiry($rawUrl);
            if ($expiresAt === null && $isPrimaryCandidate) {
                $expiresAt = $primaryExpiresAt;
            }

            $loopbackConfig = null;
            $playableUrl = $rawUrl;
            $format = $chosen['format'];
            $candidateUsable = true;

            if ($this->streamCrypto->isDramaBoxEncrypted($rawUrl)) {
                $format = 'mp4';
                $dramaBoxConfig = $this->streamCrypto->buildDramaBoxLoopbackConfig($rawUrl, $headers);
                if ($dramaBoxConfig === null) {
                    $candidateUsable = false;
                } else {
                    $preparedUrl = $this->streamServer->prepareStream($rawUrl, $dramaBoxConfig, failClosed: true);
                    if ($preparedUrl === null || trim($preparedUrl) === '') {
                        $candidateUsable = false;
                    } else {
                        $loopbackConfig = $dramaBoxConfig;
                        $playableUrl = $preparedUrl;
                    }
                }
            } elseif (
                $format === 'hls'
                && (
                    $this->streamCrypto->isGoodShortStream($rawUrl, $source)
                    || ($isPrimaryCandidate && $primaryGoodShortKey !== null)
                )
            ) {
                if (! $fetchedGoodShortKey) {
                    $fetchedGoodShortKey = true;
                    $resolvedGoodShortKey = $this->resolveGoodShortKey($refresh);
                }

                $goodShortConfig = $resolvedGoodShortKey !== null
                    ? $this->streamCrypto->buildGoodShortLoopbackConfig($rawUrl, $resolvedGoodShortKey, $headers)
                    : null;

                if ($goodShortConfig === null) {
                    $candidateUsable = false;
                } else {
                    $preparedUrl = $this->streamServer->prepareStream($rawUrl, $goodShortConfig, failClosed: true);
                    if ($preparedUrl === null || trim($preparedUrl) === '') {
                        $candidateUsable = false;
                    } else {
                        $loopbackConfig = $goodShortConfig;
                        $playableUrl = $preparedUrl;
                    }
                }
            } elseif ($format === 'hls' && $this->streamCrypto->isShortMaxStream($rawUrl, $source)) {
                $shortMaxConfig = $this->streamCrypto->buildShortMaxLoopbackConfig($rawUrl, $headers);
                $preparedUrl = $this->streamServer->prepareStream($rawUrl, $shortMaxConfig, failClosed: true);
                if ($preparedUrl === null || trim($preparedUrl) === '') {
                    $candidateUsable = false;
                } else {
                    $loopbackConfig = $shortMaxConfig;
                    $playableUrl = $preparedUrl;
                }
            } elseif ($format === 'hls' && $this->streamCrypto->requiresQueryPropagation($rawUrl, $source)) {
                $queryPropConfig = $this->streamCrypto->buildQueryPropagationLoopbackConfig($rawUrl, $headers);
                $loopbackConfig = $queryPropConfig;
                $preparedUrl = $this->streamServer->prepareStream($rawUrl, $queryPropConfig);
                $playableUrl = is_string($preparedUrl) && trim($preparedUrl) !== '' ? $preparedUrl : $rawUrl;
            }

            if (! $candidateUsable) {
                $index++;
                if ($index >= count($candidates) && ! $mirrorsLoaded) {
                    $loadMirrors();
                }

                continue;
            }

            $chain = array_map(static function (array $candidate): array {
                return [
                    'url' => $candidate['url'],
                    'via' => $candidate['via'],
                    'format' => $candidate['format'],
                    'source' => $candidate['source'],
                    'host' => strtolower((string) (parse_url($candidate['url'], PHP_URL_HOST) ?: '')),
                    'headers' => $candidate['headers'],
                ];
            }, $candidates);

            return [
                'url' => $playableUrl,
                'rawUrl' => $rawUrl,
                'format' => $format,
                'via' => $via,
                'host' => $host,
                'source' => $source,
                'headers' => $headers,
                'expiresAt' => $expiresAt,
                'loopbackConfig' => $loopbackConfig,
                'chain' => $chain,
                'candidatesCount' => count($candidates),
                'candidateIndex' => $index,
            ];
        }

        return null;
    }

    private function resolveGoodShortKey(bool $refresh): ?string
    {
        try {
            $rawKey = $this->dramaTipClient->getGoodShortKey($refresh);
        } catch (Throwable) {
            return null;
        }

        return $this->streamCrypto->normalizeHlsKeyBase64($rawKey);
    }

    /**
     * @param  array<string, mixed>  $series
     */
    private function resolveEpisodeSerial(array $series, int $episodeNumber): int
    {
        $episodes = $series['episodes'] ?? null;
        if (! is_array($episodes)) {
            return $episodeNumber;
        }

        foreach ($episodes as $episode) {
            if (! is_array($episode)) {
                continue;
            }

            if (isset($episode['number']) && (int) $episode['number'] === $episodeNumber && isset($episode['serial'])) {
                return (int) $episode['serial'];
            }
        }

        return $episodeNumber;
    }

    /**
     * @return 'hls'|'mp4'
     */
    private function detectFormat(string $url, ?string $hint): string
    {
        if ($hint !== null) {
            $normalized = strtolower(trim($hint));
            if ($normalized === 'mp4' || str_ends_with($normalized, '-mp4')) {
                return 'mp4';
            }

            if ($normalized === 'hls' || $normalized === 'm3u8') {
                return 'hls';
            }
        }

        if (preg_match('/\.m3u8(\?|$)/i', $url) === 1) {
            return 'hls';
        }

        if (preg_match('/\.mp4(\?|$)/i', $url) === 1) {
            return 'mp4';
        }

        return 'hls';
    }

    /**
     * @param  array<mixed, mixed>  $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            if (is_string($key) && is_string($value) && $key !== '' && $value !== '') {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
