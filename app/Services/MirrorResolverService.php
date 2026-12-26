<?php

namespace App\Services;

use App\Models\CachedPayload;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Normalizer;
use Throwable;

class MirrorResolverService
{
    public const int MAX_COUNT_DIFFERENCE = 1;

    public const int MAX_EPISODE = 99999;

    public const string BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    private const string DRAMATAP_ORIGIN = 'https://dramatap.app';

    private const string HEPDRAMA_ORIGIN = 'https://hepdrama.com';

    private const string DRAMASECHO_ORIGIN = 'https://dramasecho.oled-saver.com';

    private const string DRAMATIP_IO_ORIGIN = 'https://dramatip.io';

    private const string BLOGGER_VIDEO_PREFIX = 'https://www.blogger.com/video.g?';

    private const float HTTP_TIMEOUT_SECONDS = 4.0;

    private const float CONNECT_TIMEOUT_SECONDS = 2.5;

    private const float STREAM_TIMEOUT_SECONDS = 3.0;

    private const float TOTAL_DEADLINE_SECONDS = 6.0;

    private const float MIN_REQUEST_BUDGET_SECONDS = 0.15;

    private const int MAX_MATCHES = 3;

    private const int SERIES_CACHE_TTL_SECONDS = 1800;

    private const int EXPIRY_MARGIN_SECONDS = 120;

    /**
     * @var list<string>
     */
    private const array BLOGGER_ITAGS = ['22', '18'];

    /**
     * Query standalone on-device mirrors directly without any external proxy.
     *
     * @return list<array{url: string, via: string, format: 'hls'|'mp4', headers: array<string, string>}>
     */
    public function resolveMirrors(
        string $title,
        int $episodeNumber,
        string $slug = '',
        ?int $expectedEpisodesCount = 0,
    ): array {
        if ($episodeNumber < 1 || $episodeNumber > self::MAX_EPISODE) {
            return [];
        }

        $expectedCount = ($expectedEpisodesCount !== null && $expectedEpisodesCount > 0)
            ? $expectedEpisodesCount
            : null;
        $cleanTitle = trim($title);
        $cleanSlug = trim($slug);
        $searchable = self::hasSearchableTitle($cleanTitle);
        $want = $searchable ? self::normalizeTitle($cleanTitle) : '';
        $hasValidSlug = $cleanSlug !== '' && preg_match('/^[a-z0-9-]{1,200}$/', $cleanSlug) === 1;
        $deadline = microtime(true) + self::TOTAL_DEADLINE_SECONDS;

        $dramaTapQueries = $want !== '' ? $this->dramaTapSearchQueries($cleanTitle, $want) : [];
        $dramaTapPrimaryQuery = $dramaTapQueries[0] ?? null;

        $dramaTapCached = $dramaTapPrimaryQuery !== null
            ? $this->hasFreshCache($this->dramaTapSearchCacheKey($dramaTapPrimaryQuery, $want))
            : false;
        $hepDramaCached = $want !== ''
            ? $this->hasFreshCache($this->hepDramaSearchCacheKey($cleanTitle, $want))
            : false;
        $dramasechoCached = $want !== ''
            ? $this->hasFreshCache($this->dramasechoSearchCacheKey($cleanTitle, $want))
            : false;

        $needDramaTapPool = $dramaTapPrimaryQuery !== null && ! $dramaTapCached;
        $needHepDramaPool = $want !== '' && ! $hepDramaCached;
        $needDramasechoPool = $want !== '' && ! $dramasechoCached;
        $needDramaTipIoPool = $hasValidSlug;

        /** @var array<string, Response|null> $pooledResponses */
        $pooledResponses = [];

        if ($needDramaTapPool || $needHepDramaPool || $needDramasechoPool || $needDramaTipIoPool) {
            $poolTimeout = $this->requestTimeout($deadline);
            if ($poolTimeout !== null) {
                $poolConnectTimeout = $this->connectTimeoutFor($poolTimeout);

                try {
                    $rawPool = Http::pool(function (Pool $pool) use (
                        $needDramaTapPool,
                        $needHepDramaPool,
                        $needDramasechoPool,
                        $needDramaTipIoPool,
                        $dramaTapPrimaryQuery,
                        $cleanTitle,
                        $cleanSlug,
                        $episodeNumber,
                        $poolTimeout,
                        $poolConnectTimeout,
                    ): void {
                        if ($needDramaTapPool && $dramaTapPrimaryQuery !== null) {
                            $pool->as('dramatap')
                                ->timeout($poolTimeout)
                                ->connectTimeout($poolConnectTimeout)
                                ->withHeaders([
                                    'User-Agent' => self::BROWSER_UA,
                                    'Accept' => 'application/json',
                                ])
                                ->get(self::DRAMATAP_ORIGIN.'/api/search?q='.rawurlencode($dramaTapPrimaryQuery));
                        }

                        if ($needHepDramaPool) {
                            $pool->as('hepdrama')
                                ->timeout($poolTimeout)
                                ->connectTimeout($poolConnectTimeout)
                                ->withoutRedirecting()
                                ->withHeaders(['User-Agent' => self::BROWSER_UA])
                                ->get(self::HEPDRAMA_ORIGIN.'/api/search?lang=en&q='.rawurlencode($cleanTitle));
                        }

                        if ($needDramasechoPool) {
                            $pool->as('dramasecho')
                                ->timeout($poolTimeout)
                                ->connectTimeout($poolConnectTimeout)
                                ->withoutRedirecting()
                                ->withHeaders(['User-Agent' => self::BROWSER_UA])
                                ->get(self::DRAMASECHO_ORIGIN.'/wp-json/wp/v2/search?per_page=20&search='.rawurlencode($cleanTitle));
                        }

                        if ($needDramaTipIoPool) {
                            $pool->as('dramatip_io')
                                ->timeout($poolTimeout)
                                ->connectTimeout($poolConnectTimeout)
                                ->withHeaders([
                                    'User-Agent' => self::BROWSER_UA,
                                    'Accept' => 'text/html',
                                ])
                                ->get(self::DRAMATIP_IO_ORIGIN.'/series/'.$cleanSlug.'/episode-'.$episodeNumber);
                        }
                    });

                    foreach ($rawPool as $key => $value) {
                        $pooledResponses[(string) $key] = $value instanceof Response ? $value : null;
                    }
                } catch (Throwable) {
                    $pooledResponses = [];
                }
            }
        }

        $results = [];
        $seenUrls = [];

        $append = static function (?array $candidate) use (&$results, &$seenUrls): void {
            if ($candidate === null) {
                return;
            }

            $url = $candidate['url'];
            if (isset($seenUrls[$url])) {
                return;
            }

            $seenUrls[$url] = true;
            $results[] = $candidate;
        };

        if ($searchable) {
            $append($this->fromDramaTap(
                $cleanTitle,
                $episodeNumber,
                $deadline,
                $pooledResponses['dramatap'] ?? null,
                $needDramaTapPool,
            ));
            $append($this->fromHepDrama(
                $cleanTitle,
                $episodeNumber,
                $expectedCount,
                $deadline,
                $pooledResponses['hepdrama'] ?? null,
                $needHepDramaPool,
            ));
            $append($this->fromDramasecho(
                $cleanTitle,
                $episodeNumber,
                $expectedCount,
                $deadline,
                $pooledResponses['dramasecho'] ?? null,
                $needDramasechoPool,
            ));
        }

        if ($hasValidSlug) {
            $append($this->fromDramaTipIo(
                $cleanSlug,
                $episodeNumber,
                $deadline,
                $pooledResponses['dramatip_io'] ?? null,
                $needDramaTipIoPool,
            ));
        }

        return $results;
    }

    /**
     * Title searches require at least one Unicode letter or digit.
     */
    public static function hasSearchableTitle(string $title): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $title) === 1;
    }

    /**
     * Normalize titles across accents, punctuation, ampersands, and apostrophes.
     */
    public static function normalizeTitle(string $title): string
    {
        $normalized = $title;

        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $stripped = preg_replace('/[\x{0300}-\x{036f}]/u', '', $decomposed);
                if (is_string($stripped)) {
                    $recomposed = Normalizer::normalize($stripped, Normalizer::FORM_C);
                    $normalized = is_string($recomposed) ? $recomposed : $stripped;
                }
            }
        }

        $normalized = mb_strtolower($normalized, 'UTF-8');
        $normalized = str_replace('&', ' and ', $normalized);
        $normalized = preg_replace("/['’‘ʼ`]/u", '', $normalized) ?? $normalized;
        $normalized = preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * Guard against false-positive title matches across mirrors.
     */
    public static function titlesMatch(string $candidateTitle, string $targetTitle): bool
    {
        $want = self::normalizeTitle($targetTitle);
        if ($want === '') {
            return false;
        }

        return self::normalizeTitle($candidateTitle) === $want;
    }

    /**
     * Guard against mismatched cuts of a drama using episode bounds.
     */
    public static function matchesEpisodeBounds(
        int $candidateCount,
        int $episodeNumber,
        ?int $expectedCount = null,
        bool $ongoing = false,
    ): bool {
        if ($episodeNumber < 1 || $episodeNumber > self::MAX_EPISODE) {
            return false;
        }

        if ($ongoing) {
            if ($expectedCount !== null && $expectedCount > 0) {
                return $candidateCount <= ($expectedCount + self::MAX_COUNT_DIFFERENCE);
            }

            return true;
        }

        if ($candidateCount < $episodeNumber) {
            return false;
        }

        if ($expectedCount !== null && $expectedCount > 0) {
            return abs($candidateCount - $expectedCount) <= self::MAX_COUNT_DIFFERENCE;
        }

        return true;
    }

    /**
     * Port of nanika-relay/dramatap/index.ts directly against dramatap.app.
     *
     * @return array{url: string, via: string, format: 'hls'|'mp4', headers: array<string, string>}|null
     */
    private function fromDramaTap(
        string $title,
        int $episodeNumber,
        float $deadline,
        ?Response $pooledPrimarySearch = null,
        bool $primarySearchAttempted = false,
    ): ?array {
        try {
            $want = self::normalizeTitle($title);
            if ($want === '') {
                return null;
            }

            $queries = $this->dramaTapSearchQueries($title, $want);
            $triedIds = [];

            foreach ($queries as $queryIndex => $query) {
                $cacheKey = $this->dramaTapSearchCacheKey($query, $want);

                /** @var list<int> $ids */
                $ids = $this->rememberInCache($cacheKey, self::SERIES_CACHE_TTL_SECONDS, function () use (
                    $queryIndex,
                    $query,
                    $want,
                    $deadline,
                    $pooledPrimarySearch,
                    $primarySearchAttempted,
                ): array {
                    if ($queryIndex === 0 && $primarySearchAttempted) {
                        $items = $pooledPrimarySearch !== null ? $this->parseDramaTapItemsResponse($pooledPrimarySearch) : null;
                    } else {
                        $items = $this->fetchDramaTapItems('/api/search?q='.rawurlencode($query), $deadline);
                    }

                    if ($items === null) {
                        return ['cacheable' => false, 'value' => []];
                    }

                    $matchedIds = [];
                    foreach ($items as $item) {
                        if (count($matchedIds) >= self::MAX_MATCHES) {
                            break;
                        }

                        $id = $item['id'] ?? null;
                        $name = $item['title'] ?? null;

                        if (! is_int($id) || ! is_string($name)) {
                            continue;
                        }

                        if (self::normalizeTitle($name) === $want && ! in_array($id, $matchedIds, true)) {
                            $matchedIds[] = $id;
                        }
                    }

                    return ['cacheable' => true, 'value' => $matchedIds];
                });

                foreach ($ids as $id) {
                    if (isset($triedIds[$id])) {
                        continue;
                    }

                    $triedIds[$id] = true;
                    $url = $this->findDramaTapEpisodeUrl($id, $episodeNumber, $deadline);
                    if ($url === null || $this->isExpiredUrl($url)) {
                        continue;
                    }

                    $format = preg_match('/\.mp4(\?|$)/i', $url) === 1 ? 'mp4' : 'hls';

                    return [
                        'url' => $url,
                        'via' => 'DramaTap mirror',
                        'format' => $format,
                        'headers' => [],
                    ];
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Build progressive fallback queries for DramaTap search.
     *
     * @return list<string>
     */
    private function dramaTapSearchQueries(string $title, string $want): array
    {
        $original = mb_strtolower(trim($title), 'UTF-8');
        $run = [];
        $best = [];

        foreach (preg_split('/\s+/u', $original) ?: [] as $word) {
            if ($word !== '' && self::normalizeTitle($word) === $word) {
                $run[] = $word;
            } else {
                $run = [];
            }

            if (count($run) > count($best)) {
                $best = $run;
            }
        }

        $words = $best !== []
            ? $best
            : array_values(array_filter(explode(' ', $want), static fn (string $word): bool => $word !== ''));
        $short = mb_substr(implode(' ', array_slice($words, 0, 3)), 0, 60, 'UTF-8');

        return array_values(array_unique(array_filter(
            [$original, $want, $short],
            static fn (string $query): bool => $query !== '',
        )));
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function fetchDramaTapItems(string $path, float $deadline): ?array
    {
        $timeout = $this->requestTimeout($deadline);
        if ($timeout === null) {
            return null;
        }

        $response = Http::timeout($timeout)
            ->connectTimeout($this->connectTimeoutFor($timeout))
            ->withHeaders([
                'User-Agent' => self::BROWSER_UA,
                'Accept' => 'application/json',
            ])
            ->get(self::DRAMATAP_ORIGIN.$path);

        return $this->parseDramaTapItemsResponse($response);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function parseDramaTapItemsResponse(Response $response): ?array
    {
        $body = $response->body();
        $isHtml = str_starts_with(ltrim($body), '<');
        $status = $response->status();
        $challenged = $response->header('cf-mitigated') !== '' || ($isHtml && ($response->successful() || $status === 503));

        if ($challenged || in_array($status, [401, 403, 429, 451], true) || ! $response->successful()) {
            return null;
        }

        $data = json_decode($body, true);
        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
            return null;
        }

        $items = [];
        foreach ($data['items'] as $entry) {
            if (is_array($entry)) {
                $items[] = $entry;
            }
        }

        return $items;
    }

    private function findDramaTapEpisodeUrl(int $seriesId, int $episodeNumber, float $deadline): ?string
    {
        $cacheKey = 'mirror:dramatap:episodes:'.$seriesId;

        /** @var array<int|string, string> $episodeMap */
        $episodeMap = $this->rememberInCache($cacheKey, self::SERIES_CACHE_TTL_SECONDS, function () use ($seriesId, $deadline): array {
            $items = $this->fetchDramaTapItems('/api/episodes?id='.$seriesId, $deadline);
            if ($items === null) {
                return ['cacheable' => false, 'value' => []];
            }

            $map = [];
            foreach ($items as $item) {
                $ep = $item['ep'] ?? null;
                $url = $item['url'] ?? null;
                if (is_int($ep) && is_string($url) && str_starts_with($url, 'https://')) {
                    $map[$ep] = $url;
                }
            }

            return ['cacheable' => true, 'value' => $map];
        });

        $url = $episodeMap[$episodeNumber] ?? $episodeMap[(string) $episodeNumber] ?? null;

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return null;
        }

        if ($this->isExpiredUrl($url)) {
            $freshItems = $this->fetchDramaTapItems('/api/episodes?id='.$seriesId, $deadline);
            if ($freshItems === null) {
                return null;
            }

            $freshMap = [];
            foreach ($freshItems as $item) {
                $ep = $item['ep'] ?? null;
                $itemUrl = $item['url'] ?? null;
                if (is_int($ep) && is_string($itemUrl) && str_starts_with($itemUrl, 'https://')) {
                    $freshMap[$ep] = $itemUrl;
                }
            }

            $this->writeCache($cacheKey, self::SERIES_CACHE_TTL_SECONDS, $freshMap);

            return $freshMap[$episodeNumber] ?? null;
        }

        return $url;
    }

    /**
     * Port of reelflux/lib/hepdrama.ts directly against hepdrama.com.
     *
     * @return array{url: string, via: string, format: 'hls'|'mp4', headers: array<string, string>}|null
     */
    private function fromHepDrama(
        string $title,
        int $episodeNumber,
        ?int $episodesCount,
        float $deadline,
        ?Response $pooledSearch = null,
        bool $searchAttempted = false,
    ): ?array {
        try {
            $want = self::normalizeTitle($title);
            if ($want === '') {
                return null;
            }

            $cacheKey = $this->hepDramaSearchCacheKey($title, $want);

            /** @var list<array{slug: string, episodeCount: int}> $matches */
            $matches = $this->rememberInCache($cacheKey, self::SERIES_CACHE_TTL_SECONDS, function () use (
                $title,
                $want,
                $deadline,
                $pooledSearch,
                $searchAttempted,
            ): array {
                $response = $searchAttempted
                    ? $this->filterUpstreamResponse($pooledSearch, 'site')
                    : $this->upstreamGet(
                        self::HEPDRAMA_ORIGIN.'/api/search?lang=en&q='.rawurlencode(trim($title)),
                        'site',
                        $deadline,
                    );
                if ($response === null || ! $response->successful()) {
                    return ['cacheable' => false, 'value' => []];
                }

                $decoded = json_decode($response->body(), true);
                if (! is_array($decoded) || ! isset($decoded['items']) || ! is_array($decoded['items'])) {
                    return ['cacheable' => false, 'value' => []];
                }

                $items = [];
                foreach ($decoded['items'] as $raw) {
                    if (! is_array($raw)) {
                        continue;
                    }

                    $slug = $raw['slug'] ?? null;
                    $itemTitle = $raw['title'] ?? null;
                    $count = $raw['episodeCount'] ?? null;

                    if (! is_string($slug) || preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
                        continue;
                    }

                    if (! is_string($itemTitle) || (! is_int($count) && ! is_float($count))) {
                        continue;
                    }

                    if (self::normalizeTitle($itemTitle) !== $want) {
                        continue;
                    }

                    $items[] = [
                        'slug' => $slug,
                        'episodeCount' => (int) $count,
                    ];
                }

                return ['cacheable' => true, 'value' => $items];
            });

            $slugs = [];
            foreach ($matches as $item) {
                if (! self::matchesEpisodeBounds($item['episodeCount'], $episodeNumber, $episodesCount, false)) {
                    continue;
                }

                $slugs[] = $item['slug'];
                if (count($slugs) >= self::MAX_MATCHES) {
                    break;
                }
            }

            foreach ($slugs as $slug) {
                $streamApiUrl = $this->findHepDramaStreamApiUrl($slug, $episodeNumber, $deadline);
                if ($streamApiUrl === null) {
                    continue;
                }

                $resolved = $this->resolveHepDramaStream($streamApiUrl, $deadline);
                if ($resolved === null || $this->isExpiredUrl($resolved['url'])) {
                    continue;
                }

                return [
                    'url' => $resolved['url'],
                    'via' => 'HepDrama mirror',
                    'format' => $resolved['format'],
                    'headers' => [],
                ];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function findHepDramaStreamApiUrl(string $slug, int $episodeNumber, float $deadline): ?string
    {
        $response = $this->upstreamGet(
            self::HEPDRAMA_ORIGIN.'/en/watch/'.$slug.'/'.$episodeNumber,
            'title',
            $deadline,
        );

        if ($response === null) {
            return null;
        }

        $status = $response->status();
        if ($status === 404 || ($status >= 300 && $status < 400) || ! $response->successful()) {
            return null;
        }

        if (preg_match('/"contentUrl":"https:\/\/hepdrama\.com(\/api\/stream\/[0-9a-f-]{36}\/[A-Za-z0-9_]+)"/', $response->body(), $matches) !== 1) {
            return null;
        }

        return self::HEPDRAMA_ORIGIN.$matches[1];
    }

    /**
     * @return array{url: string, format: 'hls'|'mp4'}|null
     */
    private function resolveHepDramaStream(string $streamApiUrl, float $deadline): ?array
    {
        $response = $this->upstreamGet($streamApiUrl, 'title', $deadline, self::STREAM_TIMEOUT_SECONDS);
        if ($response === null) {
            return null;
        }

        $status = $response->status();
        $location = trim($response->header('Location'));
        $contentType = $response->header('Content-Type');

        if ($status < 300 || $status >= 400 || $location === '') {
            return null;
        }

        $targetUrl = $this->resolveHttpsRedirect($location, self::HEPDRAMA_ORIGIN);
        if ($targetUrl === null) {
            return null;
        }

        $path = (string) (parse_url($targetUrl, PHP_URL_PATH) ?: '');

        if (preg_match('/mpegurl/i', $contentType) === 1 || preg_match('/\.m3u8$/i', $path) === 1) {
            return ['url' => $targetUrl, 'format' => 'hls'];
        }

        if (preg_match('/^video\/mp4/i', $contentType) === 1 || preg_match('/\.mp4$/i', $path) === 1) {
            return ['url' => $targetUrl, 'format' => 'mp4'];
        }

        $probedFormat = $this->probeFormatByMagicBytes($targetUrl, $deadline);
        if ($probedFormat === null) {
            return null;
        }

        return ['url' => $targetUrl, 'format' => $probedFormat];
    }

    /**
     * Probe extensionless CDN streams (such as GoodShort) by reading the first 16 bytes.
     *
     * @return 'hls'|'mp4'|null
     */
    private function probeFormatByMagicBytes(string $url, float $deadline): ?string
    {
        $timeout = $this->requestTimeout($deadline, self::STREAM_TIMEOUT_SECONDS);
        if ($timeout === null) {
            return null;
        }

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($this->connectTimeoutFor($timeout))
                ->withHeaders([
                    'User-Agent' => self::BROWSER_UA,
                    'Range' => 'bytes=0-63',
                ])
                ->get($url);

            $status = $response->status();
            if ($status !== 200 && $status !== 206) {
                return null;
            }

            $head = substr($response->body(), 0, 16);
            if (str_starts_with($head, '#EXTM3U')) {
                return 'hls';
            }

            if (substr($head, 4, 4) === 'ftyp') {
                return 'mp4';
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Port of reelflux/lib/dramasecho.ts directly against dramasecho.oled-saver.com.
     *
     * @return array{url: string, via: string, format: 'hls'|'mp4', headers: array<string, string>}|null
     */
    private function fromDramasecho(
        string $title,
        int $episodeNumber,
        ?int $episodesCount,
        float $deadline,
        ?Response $pooledSearch = null,
        bool $searchAttempted = false,
    ): ?array {
        try {
            $want = self::normalizeTitle($title);
            if ($want === '') {
                return null;
            }

            $searchCacheKey = $this->dramasechoSearchCacheKey($title, $want);

            /** @var list<string> $slugs */
            $slugs = $this->rememberInCache($searchCacheKey, self::SERIES_CACHE_TTL_SECONDS, function () use (
                $title,
                $want,
                $deadline,
                $pooledSearch,
                $searchAttempted,
            ): array {
                $response = $searchAttempted
                    ? $this->filterUpstreamResponse($pooledSearch, 'site')
                    : $this->upstreamGet(
                        self::DRAMASECHO_ORIGIN.'/wp-json/wp/v2/search?per_page=20&search='.rawurlencode(trim($title)),
                        'site',
                        $deadline,
                    );
                if ($response === null || ! $response->successful()) {
                    return ['cacheable' => false, 'value' => []];
                }

                $decoded = json_decode($response->body(), true);
                if (! is_array($decoded)) {
                    return ['cacheable' => false, 'value' => []];
                }

                $matchedSlugs = [];
                foreach ($decoded as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $subtype = $item['subtype'] ?? null;
                    $itemUrl = $item['url'] ?? null;
                    $itemTitle = $item['title'] ?? null;

                    if ($subtype !== 'series' || ! is_string($itemUrl) || ! is_string($itemTitle)) {
                        continue;
                    }

                    if (preg_match('/^https:\/\/dramasecho\.oled-saver\.com\/series\/([a-z0-9-]+)\/?$/', $itemUrl, $slugMatches) !== 1) {
                        continue;
                    }

                    $decodedTitle = html_entity_decode($itemTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (self::normalizeTitle($decodedTitle) !== $want) {
                        continue;
                    }

                    $matchedSlugs[] = $slugMatches[1];
                    if (count($matchedSlugs) >= self::MAX_MATCHES) {
                        break;
                    }
                }

                return ['cacheable' => true, 'value' => $matchedSlugs];
            });

            foreach ($slugs as $seriesSlug) {
                $seriesCacheKey = 'mirror:dramasecho:series:'.$seriesSlug;

                /** @var array{ongoing: bool, episodes: array<int|string, string>}|null $page */
                $page = $this->rememberInCache($seriesCacheKey, self::SERIES_CACHE_TTL_SECONDS, function () use ($seriesSlug, $deadline): array {
                    $response = $this->upstreamGet(self::DRAMASECHO_ORIGIN.'/series/'.$seriesSlug.'/', 'title', $deadline);
                    if ($response === null || ! $response->successful()) {
                        return ['cacheable' => false, 'value' => null];
                    }

                    $html = $response->body();
                    $episodes = [];

                    if (preg_match_all(
                        '/<a href="https:\/\/dramasecho\.oled-saver\.com\/([a-z0-9-]+)\/">\s*<div class="epl-num">Ch\. (\d+)<\/div>/',
                        $html,
                        $matches,
                        PREG_SET_ORDER,
                    ) > 0) {
                        foreach ($matches as $match) {
                            $episodes[(int) $match[2]] = $match[1];
                        }
                    }

                    return [
                        'cacheable' => true,
                        'value' => [
                            'ongoing' => preg_match('/<b>Status:<\/b>\s*Ongoing/i', $html) === 1,
                            'episodes' => $episodes,
                        ],
                    ];
                });

                if (! is_array($page)) {
                    continue;
                }

                $episodes = $page['episodes'] ?? [];
                if (! is_array($episodes) || $episodes === []) {
                    continue;
                }

                $episodeNumbers = array_map(static fn (int|string $key): int => (int) $key, array_keys($episodes));
                $siteCount = max($episodeNumbers);
                $ongoing = (bool) ($page['ongoing'] ?? false);

                if (! self::matchesEpisodeBounds($siteCount, $episodeNumber, $episodesCount, $ongoing)) {
                    continue;
                }

                $episodeSlug = $episodes[$episodeNumber] ?? $episodes[(string) $episodeNumber] ?? null;
                if (! is_string($episodeSlug) || $episodeSlug === '') {
                    continue;
                }

                $videoUrl = $this->findDramasechoVideoUrl($episodeSlug, $deadline);
                if ($videoUrl === null) {
                    continue;
                }

                return [
                    'url' => $videoUrl,
                    'via' => 'Dramasecho mirror',
                    'format' => 'mp4',
                    'headers' => [],
                ];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    private function findDramasechoVideoUrl(string $episodeSlug, float $deadline): ?string
    {
        $response = $this->upstreamGet(
            self::DRAMASECHO_ORIGIN.'/wp-json/wp/v2/posts?_fields=content&slug='.rawurlencode($episodeSlug),
            'title',
            $deadline,
        );

        if ($response === null || ! $response->successful()) {
            return null;
        }

        $posts = json_decode($response->body(), true);
        if (! is_array($posts) || ! isset($posts[0]['content']['rendered']) || ! is_string($posts[0]['content']['rendered'])) {
            return null;
        }

        $rendered = $posts[0]['content']['rendered'];
        if (preg_match('/<source type="video\/mp4" src="(https:\/\/dramasecho\.oled-saver\.com\/wp-content\/uploads\/[\w\/.-]+\.mp4)(?:\?[^"]*)?"/', $rendered, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Port of reelflux/lib/mirrors.ts (fromDramaTipIo) directly against dramatip.io and Blogger.
     *
     * @return array{url: string, via: string, format: 'hls'|'mp4', headers: array<string, string>}|null
     */
    private function fromDramaTipIo(
        string $slug,
        int $episodeNumber,
        float $deadline,
        ?Response $pooledPageResponse = null,
        bool $pageAttempted = false,
    ): ?array {
        if (preg_match('/^[a-z0-9-]{1,200}$/', $slug) !== 1) {
            return null;
        }

        try {
            if ($pageAttempted) {
                $pageResponse = $pooledPageResponse;
            } else {
                $pageTimeout = $this->requestTimeout($deadline);
                if ($pageTimeout === null) {
                    return null;
                }

                $pageResponse = Http::timeout($pageTimeout)
                    ->connectTimeout($this->connectTimeoutFor($pageTimeout))
                    ->withHeaders([
                        'User-Agent' => self::BROWSER_UA,
                        'Accept' => 'text/html',
                    ])
                    ->get(self::DRAMATIP_IO_ORIGIN.'/series/'.$slug.'/episode-'.$episodeNumber);
            }

            if ($pageResponse === null || ! $pageResponse->successful()) {
                return null;
            }

            if (preg_match('/vframe\.php\?data=([A-Za-z0-9+\/=]+)/', $pageResponse->body(), $dataMatches) !== 1) {
                return null;
            }

            $bloggerUrl = base64_decode($dataMatches[1], true);
            if (! is_string($bloggerUrl) || ! str_starts_with($bloggerUrl, self::BLOGGER_VIDEO_PREFIX)) {
                return null;
            }

            $playerTimeout = $this->requestTimeout($deadline);
            if ($playerTimeout === null) {
                return null;
            }

            $playerResponse = Http::timeout($playerTimeout)
                ->connectTimeout($this->connectTimeoutFor($playerTimeout))
                ->withHeaders([
                    'User-Agent' => self::BROWSER_UA,
                    'Accept' => 'text/html',
                ])
                ->get($bloggerUrl);

            if (! $playerResponse->successful()) {
                return null;
            }

            if (preg_match_all(
                '/https:\/\/[a-z0-9.-]+\.googlevideo\.com\/videoplayback\?(?:[^"&\\\\\s]|\\\\u[0-9a-fA-F]{4})+/',
                $playerResponse->body(),
                $linkMatches,
            ) < 1) {
                return null;
            }

            $links = array_map(static function (string $rawLink): string {
                return preg_replace_callback(
                    '/\\\\u([0-9a-fA-F]{4})/',
                    static fn (array $hexMatch): string => mb_chr((int) hexdec($hexMatch[1]), 'UTF-8'),
                    $rawLink,
                ) ?? $rawLink;
            }, $linkMatches[0]);

            $videoUrl = null;
            foreach (self::BLOGGER_ITAGS as $itag) {
                foreach ($links as $link) {
                    $queryString = parse_url($link, PHP_URL_QUERY);
                    if (! is_string($queryString)) {
                        continue;
                    }

                    parse_str($queryString, $params);
                    if (isset($params['itag']) && (string) $params['itag'] === $itag) {
                        $videoUrl = $link;
                        break 2;
                    }
                }
            }

            if ($videoUrl === null) {
                return null;
            }

            return [
                'url' => $videoUrl,
                'via' => 'DramaTip.io mirror',
                'format' => 'mp4',
                'headers' => ['User-Agent' => self::BROWSER_UA],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Fetch an upstream mirror URL without following redirects, honoring refusal rules and remaining deadline.
     */
    private function upstreamGet(
        string $url,
        string $scope,
        float $deadline,
        float $maxTimeoutSeconds = self::HTTP_TIMEOUT_SECONDS,
    ): ?Response {
        $timeout = $this->requestTimeout($deadline, $maxTimeoutSeconds);
        if ($timeout === null) {
            return null;
        }

        $response = Http::timeout($timeout)
            ->connectTimeout($this->connectTimeoutFor($timeout))
            ->withoutRedirecting()
            ->withHeaders(['User-Agent' => self::BROWSER_UA])
            ->get($url);

        return $this->filterUpstreamResponse($response, $scope);
    }

    private function filterUpstreamResponse(?Response $response, string $scope): ?Response
    {
        if ($response === null) {
            return null;
        }

        $status = $response->status();
        if ($response->header('cf-mitigated') !== '' || $status === 429) {
            return null;
        }

        if ($scope === 'site' && in_array($status, [401, 403, 451], true)) {
            return null;
        }

        return $response;
    }

    private function requestTimeout(float $deadline, float $maxTimeoutSeconds = self::HTTP_TIMEOUT_SECONDS): ?float
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= self::MIN_REQUEST_BUDGET_SECONDS) {
            return null;
        }

        return min($maxTimeoutSeconds, $remaining);
    }

    private function connectTimeoutFor(float $requestTimeout): float
    {
        return min(self::CONNECT_TIMEOUT_SECONDS, $requestTimeout);
    }

    private function dramaTapSearchCacheKey(string $query, string $want): string
    {
        return 'mirror:dramatap:search:'.substr(hash('sha256', $query.'|'.$want), 0, 32);
    }

    private function hepDramaSearchCacheKey(string $title, string $want): string
    {
        return 'mirror:hepdrama:search:'.substr(hash('sha256', trim($title).'|'.$want), 0, 32);
    }

    private function dramasechoSearchCacheKey(string $title, string $want): string
    {
        return 'mirror:dramasecho:search:'.substr(hash('sha256', trim($title).'|'.$want), 0, 32);
    }

    private function hasFreshCache(string $key): bool
    {
        $nowMs = (int) round(microtime(true) * 1000);

        try {
            $hit = CachedPayload::query()->find($key);

            return $hit !== null && $hit->expires_at_ms > $nowMs;
        } catch (Throwable) {
            return false;
        }
    }

    private function resolveHttpsRedirect(string $location, string $baseOrigin): ?string
    {
        if (str_starts_with($location, '//')) {
            $candidate = 'https:'.$location;
        } elseif (str_starts_with($location, '/')) {
            $candidate = rtrim($baseOrigin, '/').$location;
        } else {
            $candidate = $location;
        }

        $parts = parse_url($candidate);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if ($scheme !== 'https' || $host === '') {
            return null;
        }

        return $candidate;
    }

    private function isExpiredUrl(string $url): bool
    {
        $expiry = self::extractStreamExpiry($url);
        if ($expiry === null) {
            return false;
        }

        return $expiry <= (time() + self::EXPIRY_MARGIN_SECONDS);
    }

    /**
     * Extract signed stream expiry timestamp in epoch seconds, or null when absent.
     */
    private static function extractStreamExpiry(string $url): ?int
    {
        if (preg_match('/(?:exp|expires)=(\d{10})/i', $url, $matches) === 1) {
            return (int) $matches[1];
        }

        if (preg_match('/[?&]auth_key=(\d{10})-/i', $url, $matches) === 1) {
            return (int) $matches[1];
        }

        $queryString = parse_url($url, PHP_URL_QUERY);
        if (is_string($queryString)) {
            parse_str($queryString, $params);
            $policy = $params['Policy'] ?? null;
            if (is_string($policy) && $policy !== '') {
                $decoded = base64_decode(strtr($policy, '-_~', '+=/'), true);
                if (is_string($decoded) && preg_match('/"AWS:EpochTime"\s*:\s*(\d{10})/', $decoded, $policyMatches) === 1) {
                    return (int) $policyMatches[1];
                }
            }
        }

        if (
            preg_match('/[?&]X-Amz-Date=(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z/i', $url, $dateMatches) === 1
            && preg_match('/[?&]X-Amz-Expires=(\d{1,7})(?:&|$)/i', $url, $lifeMatches) === 1
        ) {
            $signedAt = gmmktime(
                (int) $dateMatches[4],
                (int) $dateMatches[5],
                (int) $dateMatches[6],
                (int) $dateMatches[2],
                (int) $dateMatches[3],
                (int) $dateMatches[1],
            );

            if ($signedAt !== false) {
                return $signedAt + (int) $lifeMatches[1];
            }
        }

        if (preg_match('/[?&](?:wsTime|txTime)=([0-9a-f]{8})(?:&|$)/i', $url, $hexMatches) === 1) {
            return (int) hexdec($hexMatches[1]);
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  callable(): array{cacheable: bool, value: T}  $resolver
     * @return T
     */
    private function rememberInCache(string $key, int $ttlSeconds, callable $resolver): mixed
    {
        $nowMs = (int) round(microtime(true) * 1000);

        try {
            $hit = CachedPayload::query()->find($key);
            if ($hit !== null && $hit->expires_at_ms > $nowMs) {
                $decoded = json_decode($hit->payload, true);
                if ($decoded !== null || trim($hit->payload) === 'null') {
                    return $decoded;
                }
            }
        } catch (Throwable) {
            // Skip cache read when SQLite storage is unavailable.
        }

        $result = $resolver();

        if ($result['cacheable'] && $ttlSeconds > 0) {
            $this->writeCache($key, $ttlSeconds, $result['value']);
        }

        return $result['value'];
    }

    private function writeCache(string $key, int $ttlSeconds, mixed $value): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return;
        }

        $nowMs = (int) round(microtime(true) * 1000);

        try {
            CachedPayload::query()->updateOrCreate(
                ['cache_key' => $key],
                [
                    'payload' => $encoded,
                    'expires_at_ms' => $nowMs + ($ttlSeconds * 1000),
                ],
            );
        } catch (Throwable) {
            // Skip cache write when SQLite storage is unavailable.
        }
    }
}
