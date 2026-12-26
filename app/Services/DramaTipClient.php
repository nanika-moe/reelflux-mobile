<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\CachedPayload;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class DramaTipClient
{
    private const array DEFAULT_HOSTS = [
        'https://www.dramatip.net',
        'https://www.dramaexpress.net',
    ];

    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    private const int UPSTREAM_TIMEOUT_SECONDS = 6;

    /**
     * AES-256-GCM key from DramaTip's player bundle used to decrypt episode stream descriptors.
     */
    private const string DESCRIPTOR_KEY = 'QC6Ir2trghxRAyyyWZEOEFR4GgLhnfQ4A19I3QBlQkc=';

    private const string MISSING_PAGE = 'NEXT_HTTP_ERROR_FALLBACK;404';

    private const string DRAMATIP_CDN = 'https://cdn.dramadizilerim.xyz/';

    /**
     * @var list<string>
     */
    private const array DRAMATIP_CDN_HOSTS = [
        'shorttv.live',
        'storyreel.life',
        'toonory.com',
    ];

    private const int LIST_TTL_SECONDS = 900;

    private const int SEARCH_TTL_SECONDS = 600;

    private const int SERIES_TTL_SECONDS = 3600;

    private const int PLAY_DATA_TTL_SECONDS = 300;

    private const int GOODSHORT_KEY_TTL_SECONDS = 86400;

    private const int REFRESH_ATTEMPTS = 3;

    private const int REFRESH_BUDGET_MS = 8000;

    private const int EXPIRY_SKEW_SECONDS = 30;

    private const string PREFERRED_HOST_SETTING_KEY = 'dramatip_preferred_host';

    private ?string $preferredHost = null;

    private ?string $lastError = null;

    /**
     * Return the last upstream error message recorded by this client instance, or null when the last call succeeded.
     */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Fetch a page of catalog series, optionally filtered by category.
     *
     * @return list<array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     genres: list<string>,
     *     synopsis?: string
     * }>
     */
    public function listSeries(int $page = 1, string $category = ''): array
    {
        $this->lastError = null;
        $page = max(1, $page);
        $cleanCategory = $this->normalizeCategory($category);
        $cacheKey = 'dramatip:list:'.($cleanCategory !== '' ? $cleanCategory : 'all').':p'.$page;

        try {
            /** @var list<array{slug: string, title: string, poster: string, episodesCount: int, rating: ?float, language: ?string, genres: list<string>, synopsis?: string}> $items */
            $items = CachedPayload::rememberJson(
                $cacheKey,
                self::LIST_TTL_SECONDS,
                fn (): array => $this->fetchSeriesList($page, $cleanCategory),
            );

            return $items;
        } catch (Throwable $exception) {
            $this->recordError($exception);

            return [];
        }
    }

    /**
     * Search DramaTip directly for series matching a query string.
     *
     * @return list<array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     genres: list<string>,
     *     synopsis?: string
     * }>
     */
    public function searchSeries(string $query): array
    {
        $this->lastError = null;
        $trimmed = trim($query);
        if ($trimmed === '') {
            return [];
        }

        $cacheKey = 'dramatip:search:'.sha1(mb_strtolower($trimmed));

        try {
            /** @var list<array{slug: string, title: string, poster: string, episodesCount: int, rating: ?float, language: ?string, genres: list<string>, synopsis?: string}> $items */
            $items = CachedPayload::rememberJson(
                $cacheKey,
                self::SEARCH_TTL_SECONDS,
                fn (): array => $this->fetchSearchResults($trimmed),
            );

            return $items;
        } catch (Throwable $exception) {
            $this->recordError($exception);

            return [];
        }
    }

    /**
     * Fetch full metadata and episode list for a single series.
     *
     * @return ?array{
     *     slug: string,
     *     bookId: string,
     *     title: string,
     *     poster: string,
     *     synopsis: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     source: ?string,
     *     genres: list<string>,
     *     episodes: list<array{number: int, serial: int, title: string, locked: bool}>
     * }
     */
    public function getSeries(string $slug): ?array
    {
        $this->lastError = null;
        $cleanSlug = $this->cleanSeriesSlug($slug);
        if ($cleanSlug === '') {
            return null;
        }

        $cacheKey = "dramatip:series:{$cleanSlug}";

        try {
            /** @var array{slug: string, bookId: string, title: string, poster: string, synopsis: string, episodesCount: int, rating: ?float, language: ?string, source: ?string, genres: list<string>, episodes: list<array{number: int, serial: int, title: string, locked: bool}>} $detail */
            $detail = CachedPayload::rememberJson(
                $cacheKey,
                self::SERIES_TTL_SECONDS,
                fn (): array => $this->fetchSeriesDetail($cleanSlug),
            );

            return $detail;
        } catch (Throwable $exception) {
            $this->recordError($exception);

            return null;
        }
    }

    /**
     * Fetch and decrypt the episode stream descriptor directly from DramaTip / DramaExpress.
     *
     * @return array{
     *     url: ?string,
     *     source: string,
     *     expiresAt: ?int,
     *     goodShortKey: ?string,
     *     chain: list<array{url: string, via: string, format?: string}>
     * }
     */
    public function getEpisodePlayData(string $bookId, int $serial, bool $refresh = false): array
    {
        $this->lastError = null;
        $cleanBookId = trim($bookId);
        if ($cleanBookId === '') {
            return $this->emptyPlayData();
        }

        $cacheKey = "dramatip:play:{$cleanBookId}:{$serial}";

        if ($refresh) {
            try {
                $fresh = $this->fetchEpisodePlayData($cleanBookId, $serial, true);
                $this->storeCachedJson($cacheKey, self::PLAY_DATA_TTL_SECONDS, $fresh);

                return $fresh;
            } catch (Throwable $exception) {
                $this->recordError($exception);

                return $this->emptyPlayData();
            }
        }

        try {
            /** @var array{url: ?string, source: string, expiresAt: ?int, goodShortKey: ?string, chain: list<array{url: string, via: string, format?: string}>} $cached */
            $cached = CachedPayload::rememberJson(
                $cacheKey,
                self::PLAY_DATA_TTL_SECONDS,
                fn (): array => $this->fetchEpisodePlayData($cleanBookId, $serial, false),
            );

            if (
                $cached['expiresAt'] !== null
                && $cached['expiresAt'] <= (time() + self::EXPIRY_SKEW_SECONDS)
            ) {
                $fresh = $this->fetchEpisodePlayData($cleanBookId, $serial, true);
                $this->storeCachedJson($cacheKey, self::PLAY_DATA_TTL_SECONDS, $fresh);

                return $fresh;
            }

            return $cached;
        } catch (Throwable $exception) {
            $this->recordError($exception);

            return $this->emptyPlayData();
        }
    }

    /**
     * Fetch the 16-byte GoodShort AES-128 key encoded as base64.
     */
    public function getGoodShortKey(bool $refresh = false): ?string
    {
        $this->lastError = null;
        $cacheKey = 'dramatip:goodshort-key';

        if ($refresh) {
            try {
                $key = $this->fetchGoodShortKeyBase64();
                $this->storeCachedJson($cacheKey, self::GOODSHORT_KEY_TTL_SECONDS, $key);

                return $key;
            } catch (Throwable $exception) {
                $this->recordError($exception);

                return null;
            }
        }

        try {
            /** @var string $key */
            $key = CachedPayload::rememberJson(
                $cacheKey,
                self::GOODSHORT_KEY_TTL_SECONDS,
                fn (): string => $this->fetchGoodShortKeyBase64(),
            );

            return $key;
        } catch (Throwable $exception) {
            $this->recordError($exception);

            return null;
        }
    }

    /**
     * Parse a Reelflux, DramaTip, relative, bare-domain, or custom-scheme series link into slug and optional episode number.
     *
     * @return ?array{slug: string, episode: ?int}
     */
    public static function parseSeriesLink(string $input): ?array
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        $allowedHttpHosts = self::allowedLinkHosts();
        $candidate = $trimmed;

        if (
            ! str_starts_with($trimmed, '/')
            && ! str_contains($trimmed, '://')
            && preg_match('/^([a-z0-9.-]+)(?::\d+)?(\/.*)$/i', $trimmed, $bareMatch) === 1
        ) {
            $bareHost = strtolower($bareMatch[1]);
            if (! in_array($bareHost, $allowedHttpHosts, true)) {
                return null;
            }

            $candidate = 'https://'.$trimmed;
        }

        $parts = parse_url($candidate);
        if (! is_array($parts)) {
            return null;
        }

        $configuredScheme = 'reelflux';
        if (function_exists('app') && app()->bound('config')) {
            $configuredScheme = strtolower((string) config('reelflux.deeplink_scheme', 'reelflux'));
        }
        $allowedDeepSchemes = array_values(array_unique(['reelflux', $configuredScheme]));

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $rawPath = '';

        if ($scheme === 'http' || $scheme === 'https') {
            $host = isset($parts['host']) ? strtolower($parts['host']) : '';
            if ($host === '' || ! in_array($host, $allowedHttpHosts, true)) {
                return null;
            }

            $rawPath = (string) ($parts['path'] ?? '');
        } elseif ($scheme !== null && in_array($scheme, $allowedDeepSchemes, true)) {
            $host = (string) ($parts['host'] ?? '');
            $path = ltrim((string) ($parts['path'] ?? ''), '/');
            $rawPath = '/'.trim($host !== '' ? $host.'/'.$path : $path, '/');
        } elseif ($scheme === null && str_starts_with($candidate, '/')) {
            $rawPath = (string) ($parts['path'] ?? '');
        } else {
            return null;
        }

        $normalizedPath = '/'.trim($rawPath, '/');
        $queryEpisode = self::extractQueryEpisode($parts['query'] ?? null);

        if (preg_match('/^\/(?:[a-z]{2}\/)?series\/([a-z0-9][a-z0-9_-]*)(?:\/episode-([1-9]\d*))?$/i', $normalizedPath, $match) === 1) {
            $episode = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : $queryEpisode;

            return [
                'slug' => strtolower($match[1]),
                'episode' => $episode,
            ];
        }

        if (
            $scheme !== null
            && in_array($scheme, $allowedDeepSchemes, true)
            && preg_match('/^\/series\/([a-z0-9][a-z0-9_-]*)\/([1-9]\d*)$/i', $normalizedPath, $match) === 1
        ) {
            return [
                'slug' => strtolower($match[1]),
                'episode' => (int) $match[2],
            ];
        }

        if (preg_match('/^\/watch\/([a-z0-9][a-z0-9_-]*)(?:\/(?:episode-)?([1-9]\d*))?$/i', $normalizedPath, $match) === 1) {
            $episode = isset($match[2]) && $match[2] !== '' ? (int) $match[2] : $queryEpisode;

            return [
                'slug' => strtolower($match[1]),
                'episode' => $episode,
            ];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function allowedLinkHosts(): array
    {
        $hosts = [
            'reelflux.nanika.moe',
            'localhost',
            '127.0.0.1',
        ];

        $urls = self::DEFAULT_HOSTS;

        if (function_exists('app') && app()->bound('config')) {
            foreach (['reelflux.web_base_url', 'reelflux.api_base_url'] as $configKey) {
                $configuredUrl = config($configKey);
                if (is_string($configuredUrl) && trim($configuredUrl) !== '') {
                    $urls[] = trim($configuredUrl);
                }
            }

            $dramatipHosts = config('reelflux.dramatip_hosts');
            if (is_array($dramatipHosts)) {
                foreach ($dramatipHosts as $configuredHost) {
                    if (is_string($configuredHost) && trim($configuredHost) !== '') {
                        $urls[] = trim($configuredHost);
                    }
                }
            }
        }

        foreach ($urls as $url) {
            $parsedHost = parse_url($url, PHP_URL_HOST);
            if (! is_string($parsedHost) || $parsedHost === '') {
                continue;
            }

            $normalizedHost = strtolower($parsedHost);
            $hosts[] = $normalizedHost;

            if (str_starts_with($normalizedHost, 'www.')) {
                $bare = substr($normalizedHost, 4);
                if ($bare !== '') {
                    $hosts[] = $bare;
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    private function recordError(Throwable $exception): void
    {
        $message = trim($exception->getMessage());
        $this->lastError = $message !== '' ? $message : 'Upstream request failed.';
    }

    /**
     * @return list<array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     genres: list<string>,
     *     synopsis?: string
     * }>
     */
    private function fetchSeriesList(int $page, string $cleanCategory): array
    {
        if ($cleanCategory !== '') {
            $path = $page > 1 ? "/category/{$cleanCategory}/page/{$page}" : "/category/{$cleanCategory}";
        } else {
            $path = $page > 1 ? "/series/page/{$page}" : '/series';
        }

        $missing = false;

        try {
            return $this->fetchUpstream($path, 'text/html,*/*', function (Response $response) use (&$missing): array {
                $html = $response->body();
                $cards = $this->parseArticlesFromHtml($html);

                if ($cards !== []) {
                    return $cards;
                }

                if (str_contains($html, self::MISSING_PAGE)) {
                    $missing = true;
                }

                throw new RuntimeException('No series cards found on list page.');
            });
        } catch (Throwable $exception) {
            if ($missing) {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * @return list<array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     genres: list<string>,
     *     synopsis?: string
     * }>
     */
    private function fetchSearchResults(string $query): array
    {
        $path = '/search?q='.rawurlencode($query);

        return $this->fetchUpstream($path, 'text/html,*/*', function (Response $response): array {
            $html = $response->body();
            $cards = $this->parseArticlesFromHtml($html);

            if ($cards === [] && preg_match('/>(?:No results found|Search short dramas)/i', $html) !== 1) {
                throw new RuntimeException('Upstream response is not a valid search page.');
            }

            return $cards;
        });
    }

    /**
     * @return array{
     *     slug: string,
     *     bookId: string,
     *     title: string,
     *     poster: string,
     *     synopsis: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     source: ?string,
     *     genres: list<string>,
     *     episodes: list<array{number: int, serial: int, title: string, locked: bool}>
     * }
     */
    private function fetchSeriesDetail(string $cleanSlug): array
    {
        $html = $this->fetchUpstream("/series/{$cleanSlug}", 'text/html,*/*', function (Response $response): string {
            $text = $response->body();

            if (! str_contains($text, 'serial_number') && ! str_contains($text, self::MISSING_PAGE)) {
                throw new RuntimeException('Upstream response is not a valid series page.');
            }

            return $text;
        });

        $flight = $this->joinFlightChunks($html);
        $searchable = $flight !== '' ? $flight : $html;

        $bookId = '';
        if (preg_match('/"bookId":"([^"]+)"/', $searchable, $bookMatch) === 1) {
            $bookId = $bookMatch[1];
        } elseif (preg_match('/(\d{6,})$/', $cleanSlug, $slugIdMatch) === 1) {
            $bookId = $slugIdMatch[1];
        }

        $rawTitle = $cleanSlug;
        if (preg_match('/"title":"((?:[^"\\\\]++|\\\\.)*+)","currentSerial":/s', $searchable, $titleMatch) === 1) {
            $rawTitle = $this->decodeJsonEscapes($titleMatch[1]);
        } elseif (preg_match('/"@type":"TVSeries"[^}]*"name":"((?:[^"\\\\]++|\\\\.)*+)"/s', $searchable, $ldTitleMatch) === 1) {
            $rawTitle = $this->decodeJsonEscapes($ldTitleMatch[1]);
        } elseif (preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $h1Match) === 1) {
            $rawTitle = strip_tags($h1Match[1]);
        }
        $title = $this->decodeHtmlEntities($rawTitle);

        $rawPoster = '';
        if (preg_match('/"poster":"(https?:\\\\?\/\\\\?\/[^"]+)"/', $searchable, $posterMatch) === 1) {
            $rawPoster = $this->decodeJsonEscapes($posterMatch[1]);
        } elseif (preg_match('/"@type":"TVSeries"[^}]*"image":"(https?:\\\\?\/\\\\?\/[^"]+)"/', $searchable, $ldPosterMatch) === 1) {
            $rawPoster = $this->decodeJsonEscapes($ldPosterMatch[1]);
        }
        $poster = $this->findCachedCatalogPoster($cleanSlug)
            ?? $this->unsignPosterUrl($this->decodeHtmlEntities($rawPoster));

        $rawSynopsis = '';
        if (preg_match('/"@type":"TVSeries"[\s\S]{0,600}?"description":"((?:[^"\\\\]++|\\\\.)*+)"/s', $searchable, $descMatch) === 1) {
            $rawSynopsis = $this->decodeJsonEscapes($descMatch[1]);
        }
        $synopsis = $this->decodeHtmlEntities($rawSynopsis);

        $rating = null;
        if (preg_match('/"children":"Rating"\}\],\["\$","span",null,\{"className":"[^"]*","children":"([0-9]+(?:\.[0-9]+)?)"/', $searchable, $ratingMatch) === 1) {
            $rating = (float) $ratingMatch[1];
        } elseif (preg_match('/>Rating<\/span><span[^>]*>([0-9]+(?:\.[0-9]+)?)<\/span>/i', $html, $htmlRatingMatch) === 1) {
            $rating = (float) $htmlRatingMatch[1];
        }

        $language = null;
        if (preg_match('/"@type":"TVSeries"[\s\S]{0,900}?"inLanguage":"((?:[^"\\\\]++|\\\\.)*+)"/s', $searchable, $langMatch) === 1) {
            $decodedLang = $this->decodeHtmlEntities($this->decodeJsonEscapes($langMatch[1]));
            $language = $decodedLang !== '' ? $decodedLang : null;
        } elseif (preg_match('/"children":"Language"\}\],\["\$","span",null,\{"className":"[^"]*","children":"((?:[^"\\\\]++|\\\\.)*+)"/s', $searchable, $flightLangMatch) === 1) {
            $decodedLang = $this->decodeHtmlEntities($this->decodeJsonEscapes($flightLangMatch[1]));
            $language = $decodedLang !== '' ? $decodedLang : null;
        } elseif (preg_match('/>Language<\/span><span[^>]*>([^<]+)<\/span>/i', $html, $htmlLangMatch) === 1) {
            $decodedLang = $this->decodeHtmlEntities($htmlLangMatch[1]);
            $language = $decodedLang !== '' ? $decodedLang : null;
        }

        $genres = [];
        if (preg_match('/"@type":"TVSeries"[\s\S]{0,900}?"genre":\[([^\]]*)\]/', $searchable, $genreBlockMatch) === 1) {
            if (preg_match_all('/"((?:[^"\\\\]++|\\\\.)*+)"/s', $genreBlockMatch[1], $genreMatches) > 0) {
                $seenGenres = [];
                foreach ($genreMatches[1] as $rawGenre) {
                    $decodedGenre = $this->decodeHtmlEntities($this->decodeJsonEscapes($rawGenre));
                    if ($decodedGenre !== '' && ! isset($seenGenres[$decodedGenre])) {
                        $seenGenres[$decodedGenre] = true;
                        $genres[] = $decodedGenre;
                    }
                }
            }
        }

        $source = null;
        if (preg_match('/"sourceFirst":\{"source":"((?:[^"\\\\]++|\\\\.)*+)"/s', $searchable, $sourceMatch) === 1) {
            $decodedSource = $this->decodeHtmlEntities($this->decodeJsonEscapes($sourceMatch[1]));
            $source = $decodedSource !== '' ? $decodedSource : null;
        } elseif (preg_match('/href="\/source\/[^"]+">([^<]+)<\/a>/i', $html, $htmlSourceMatch) === 1) {
            $decodedSource = $this->decodeHtmlEntities($htmlSourceMatch[1]);
            $source = $decodedSource !== '' ? $decodedSource : null;
        }

        $serials = [];
        if (preg_match_all('/"serial_number":(\d+)/', $searchable, $episodeMatches) > 0) {
            $serialSet = [];
            foreach ($episodeMatches[1] as $serialStr) {
                $serialNum = (int) $serialStr;
                $serialSet[$serialNum] = $serialNum;
            }
            $serials = array_values($serialSet);
            sort($serials, SORT_NUMERIC);
        }

        if ($bookId === '' || $serials === []) {
            throw new RuntimeException("Could not parse series metadata for {$cleanSlug}.");
        }

        $episodes = [];
        foreach ($serials as $index => $serial) {
            $number = $index + 1;
            $episodes[] = [
                'number' => $number,
                'serial' => $serial,
                'title' => "Episode {$number}",
                'locked' => false,
            ];
        }

        return [
            'slug' => $cleanSlug,
            'bookId' => $bookId,
            'title' => $title,
            'poster' => $poster,
            'synopsis' => $synopsis,
            'episodesCount' => count($episodes),
            'rating' => $rating,
            'language' => $language,
            'source' => $source,
            'genres' => $genres,
            'episodes' => $episodes,
        ];
    }

    /**
     * @return array{
     *     url: ?string,
     *     source: string,
     *     expiresAt: ?int,
     *     goodShortKey: ?string,
     *     chain: list<array{url: string, via: string, format?: string}>
     * }
     */
    private function fetchEpisodePlayData(string $bookId, int $serial, bool $refresh): array
    {
        $deadlineMs = (microtime(true) * 1000) + self::REFRESH_BUDGET_MS;
        $descriptor = $this->fetchEpisodeDescriptor($bookId, $serial, $refresh);

        for (
            $attempt = 0;
            $attempt < self::REFRESH_ATTEMPTS
            && $this->needsRefresh($descriptor)
            && (microtime(true) * 1000) < $deadlineMs;
            $attempt++
        ) {
            try {
                $next = $this->fetchEpisodeDescriptor($bookId, $serial, true);
                if (is_array($next) && isset($next['chain']) && is_array($next['chain']) && $next['chain'] !== []) {
                    $descriptor = $next;
                }
            } catch (Throwable) {
                // Keep the latest descriptor and continue within retry budget.
            }
        }

        $rawChain = is_array($descriptor['chain'] ?? null) ? $descriptor['chain'] : [];
        $descriptorSource = is_string($descriptor['source'] ?? null) ? $descriptor['source'] : '';

        /** @var list<array{url: string, via: string, format?: string}> $chain */
        $chain = [];
        $seenUrls = [];
        $primarySource = $descriptorSource;
        $primaryRefreshAfter = null;
        $needsGoodShortKey = str_contains(strtolower($descriptorSource), 'goodshort');

        foreach ($rawChain as $item) {
            if (! is_array($item) || ! isset($item['enc']) || ! is_string($item['enc']) || $item['enc'] === '') {
                continue;
            }

            $decrypted = $this->decryptDescriptorPayload($item['enc']);
            if ($decrypted === null) {
                continue;
            }

            $type = is_string($item['type'] ?? null) && $item['type'] !== '' ? $item['type'] : 'hls';
            $source = is_string($item['source'] ?? null) && $item['source'] !== ''
                ? $item['source']
                : ($descriptorSource !== '' ? $descriptorSource : 'Unknown');
            $rawUrl = $this->cleanDirectStreamUrl($decrypted, $type);

            if ($chain === []) {
                $primarySource = $source;
                if (
                    ! empty($item['refresh'])
                    && isset($item['refreshAfter'])
                    && is_numeric($item['refreshAfter'])
                ) {
                    $primaryRefreshAfter = (int) $item['refreshAfter'];
                }
            }

            if (
                strtolower($type) === 'goodshort'
                || str_contains(strtolower($source), 'goodshort')
                || str_contains(strtolower($rawUrl), 'goodreels.com')
            ) {
                $needsGoodShortKey = true;
            }

            $isMp4 = in_array(strtolower($type), ['mp4', 'dramapops-mp4', 'dramabox-mp4'], true)
                || preg_match('/\.mp4(\?|$)/i', $rawUrl) === 1;
            $format = $isMp4 ? 'mp4' : 'hls';

            if (! $isMp4) {
                $cdnUrl = $this->dramatipCdnUrl($rawUrl);
                if ($cdnUrl !== null && ! isset($seenUrls[$cdnUrl])) {
                    $seenUrls[$cdnUrl] = true;
                    $chain[] = [
                        'url' => $cdnUrl,
                        'via' => 'dramatip-cdn',
                        'format' => 'hls',
                    ];
                }
            }

            if (! isset($seenUrls[$rawUrl])) {
                $seenUrls[$rawUrl] = true;
                $chain[] = [
                    'url' => $rawUrl,
                    'via' => 'dramatip',
                    'format' => $format,
                ];
            }
        }

        if ($chain === []) {
            throw new RuntimeException("No playable stream candidates for {$bookId} episode {$serial}.");
        }

        $primaryUrl = $chain[0]['url'];
        $expiresAt = $this->extractStreamExpiry($primaryUrl);
        if ($expiresAt === null && $primaryRefreshAfter !== null && $primaryRefreshAfter > 0) {
            $expiresAt = $primaryRefreshAfter;
        }

        $goodShortKey = $needsGoodShortKey ? $this->getGoodShortKey($refresh) : null;

        return [
            'url' => $primaryUrl,
            'source' => $primarySource,
            'expiresAt' => $expiresAt,
            'goodShortKey' => $goodShortKey,
            'chain' => $chain,
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    private function fetchEpisodeDescriptor(string $bookId, int $serial, bool $refresh): ?array
    {
        $path = '/api/episode-source/'.rawurlencode($bookId).'/'.$serial.'?lang=en'.($refresh ? '&refresh=1' : '');

        return $this->fetchUpstream($path, 'application/json', function (Response $response): ?array {
            $decoded = json_decode($response->body(), true);
            if (! is_array($decoded)) {
                throw new RuntimeException('Invalid JSON from episode-source endpoint.');
            }

            $descriptor = $decoded['descriptor'] ?? null;

            return is_array($descriptor) ? $descriptor : null;
        });
    }

    /**
     * @param  ?array<string, mixed>  $descriptor
     */
    private function needsRefresh(?array $descriptor): bool
    {
        if (! is_array($descriptor) || ! isset($descriptor['chain']) || ! is_array($descriptor['chain']) || $descriptor['chain'] === []) {
            return true;
        }

        $nowSeconds = time();

        foreach ($descriptor['chain'] as $item) {
            if (
                is_array($item)
                && ! empty($item['refresh'])
                && isset($item['refreshAfter'])
                && is_numeric($item['refreshAfter'])
                && (float) $item['refreshAfter'] <= $nowSeconds
            ) {
                return true;
            }
        }

        return false;
    }

    private function fetchGoodShortKeyBase64(): string
    {
        return $this->fetchUpstream('/api/goodshort-key', 'application/octet-stream', function (Response $response): string {
            $bytes = $response->body();

            if (strlen($bytes) !== 16) {
                throw new RuntimeException('GoodShort key must be exactly 16 bytes.');
            }

            return base64_encode($bytes);
        });
    }

    /**
     * Decrypt a DramaTip AES-256-GCM descriptor payload (12-byte IV + ciphertext + 16-byte auth tag).
     */
    private function decryptDescriptorPayload(string $encoded): ?string
    {
        $key = base64_decode(self::DESCRIPTOR_KEY, true);
        $raw = base64_decode(trim($encoded), true);

        if ($key === false || $raw === false || strlen($raw) <= 28) {
            return null;
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, -16);
        $ciphertext = substr($raw, 12, -16);

        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );

        if ($plaintext === false) {
            return null;
        }

        $trimmed = trim($plaintext);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Execute an upstream GET request with automatic failover across configured DramaTip hosts.
     *
     * @template T
     *
     * @param  callable(Response): T  $reader
     * @return T
     */
    private function fetchUpstream(string $path, string $accept, callable $reader): mixed
    {
        $lastError = new RuntimeException("No upstream answered {$path}.");
        $refusal = null;

        foreach ($this->orderedHosts() as $origin) {
            try {
                $response = Http::timeout(self::UPSTREAM_TIMEOUT_SECONDS)
                    ->withHeaders([
                        'User-Agent' => self::USER_AGENT,
                        'Referer' => $origin.'/',
                        'Accept' => $accept,
                    ])
                    ->get($origin.$path);
            } catch (Throwable $exception) {
                $lastError = new RuntimeException("Upstream failed for {$origin}{$path}: {$exception->getMessage()}", 0, $exception);

                continue;
            }

            if ($response->successful()) {
                try {
                    $result = $reader($response);
                    $this->rememberWorkingHost($origin);

                    return $result;
                } catch (Throwable $exception) {
                    $lastError = new RuntimeException("Upstream parse failed for {$origin}{$path}: {$exception->getMessage()}", 0, $exception);

                    continue;
                }
            }

            $status = $response->status();
            $lastError = new RuntimeException("Upstream {$status} for {$origin}{$path}.", $status);

            if ($status === 404) {
                throw $lastError;
            }

            if ($status === 403 || $status === 429) {
                $refusal = $lastError;
            }
        }

        throw $refusal ?? $lastError;
    }

    /**
     * @return list<string>
     */
    private function orderedHosts(): array
    {
        $configured = config('reelflux.dramatip_hosts', self::DEFAULT_HOSTS);
        $hosts = [];

        if (is_array($configured)) {
            foreach ($configured as $host) {
                if (is_string($host) && trim($host) !== '') {
                    $normalized = rtrim(trim($host), '/');
                    if (! in_array($normalized, $hosts, true)) {
                        $hosts[] = $normalized;
                    }
                }
            }
        }

        if ($hosts === []) {
            $hosts = self::DEFAULT_HOSTS;
        }

        $preferred = $this->resolvePreferredHost();
        if ($preferred !== null && in_array($preferred, $hosts, true)) {
            $hosts = array_values(array_merge(
                [$preferred],
                array_filter($hosts, static fn (string $host): bool => $host !== $preferred),
            ));
        }

        return $hosts;
    }

    private function resolvePreferredHost(): ?string
    {
        if ($this->preferredHost !== null) {
            return $this->preferredHost;
        }

        try {
            $stored = AppSetting::getValue(self::PREFERRED_HOST_SETTING_KEY);
            if ($stored !== null && $stored !== '') {
                $this->preferredHost = rtrim($stored, '/');
            }
        } catch (Throwable) {
            // Settings table may not be initialized in isolated environments.
        }

        return $this->preferredHost;
    }

    private function rememberWorkingHost(string $origin): void
    {
        $normalized = rtrim($origin, '/');
        if ($this->preferredHost === $normalized) {
            return;
        }

        $this->preferredHost = $normalized;

        try {
            AppSetting::setValue(self::PREFERRED_HOST_SETTING_KEY, $normalized);
        } catch (Throwable) {
            // Ignore persistence failures when settings storage is unavailable.
        }
    }

    /**
     * Parse DramaTip catalog/search `<article>` cards into SeriesSummary DTOs.
     *
     * @return list<array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodesCount: int,
     *     rating: ?float,
     *     language: ?string,
     *     genres: list<string>,
     *     synopsis?: string
     * }>
     */
    private function parseArticlesFromHtml(string $html): array
    {
        $cards = [];
        $seen = [];

        if (preg_match_all('/<article\b[^>]*>(.*?)<\/article>/is', $html, $matches) <= 0) {
            return [];
        }

        $flight = $this->joinFlightChunks($html);

        foreach ($matches[1] as $block) {
            if (preg_match('/href="(?:\/[a-z]{2})?\/series\/([a-z0-9-]+)"/i', $block, $slugMatch) !== 1) {
                continue;
            }

            $slug = strtolower($slugMatch[1]);
            if (isset($seen[$slug])) {
                continue;
            }

            $rawTitle = '';
            if (preg_match('/<h[23][^>]*>(.*?)<\/h[23]>/is', $block, $headingMatch) === 1) {
                $rawTitle = strip_tags($headingMatch[1]);
            } elseif (preg_match('/alt="([^"]+)"/i', $block, $altMatch) === 1) {
                $rawTitle = $altMatch[1];
            }

            $title = $this->decodeHtmlEntities($rawTitle);
            $poster = $this->pickPosterFromArticle($block);

            if ($title === '' || $poster === '') {
                continue;
            }

            $episodesCount = 0;
            if (preg_match('/>EP\s*(\d+)</i', $block, $epMatch) === 1) {
                $episodesCount = (int) $epMatch[1];
            }

            $rating = null;
            if (preg_match('/<\/svg>\s*([0-9]+(?:\.[0-9]+)?)\s*<\/span>/i', $block, $ratingMatch) === 1) {
                $rating = (float) $ratingMatch[1];
            }

            $language = null;
            if (preg_match('/bg-\[#1f6f7e\][^>]*>([^<]+)</i', $block, $langMatch) === 1) {
                $decodedLang = $this->decodeHtmlEntities($langMatch[1]);
                $language = $decodedLang !== '' ? $decodedLang : null;
            }

            $genres = [];
            if (preg_match_all('/<a[^>]+href="(?:\/[a-z]{2})?\/category\/[^"]+"[^>]*>([^<]+)<\/a>/i', $block, $genreMatches) > 0) {
                $seenGenres = [];
                foreach ($genreMatches[1] as $rawGenre) {
                    $decodedGenre = $this->decodeHtmlEntities($rawGenre);
                    if ($decodedGenre !== '' && ! isset($seenGenres[$decodedGenre])) {
                        $seenGenres[$decodedGenre] = true;
                        $genres[] = $decodedGenre;
                    }
                }
            }

            $synopsis = $this->extractCardSynopsis($block, $slug, $flight);

            $seen[$slug] = true;
            $card = [
                'slug' => $slug,
                'title' => $title,
                'poster' => $poster,
                'episodesCount' => $episodesCount,
                'rating' => $rating,
                'language' => $language,
                'genres' => $genres,
            ];

            if ($synopsis !== '') {
                $card['synopsis'] = $synopsis;
            }

            $cards[] = $card;
        }

        return $cards;
    }

    private function extractCardSynopsis(string $articleHtml, string $slug, string $flight): string
    {
        if (preg_match('/<p\b[^>]*>(.*?)<\/p>/is', $articleHtml, $paragraphMatch) === 1) {
            $decoded = $this->decodeHtmlEntities(strip_tags($paragraphMatch[1]));
            if ($decoded !== '') {
                return $decoded;
            }
        }

        if ($flight !== '') {
            $quotedSlug = preg_quote($slug, '/');
            if (preg_match(
                '/"slug":"'.$quotedSlug.'"[\s\S]{0,600}?"(?:synopsis|description|introduction)":"((?:[^"\\\\]++|\\\\.)*+)"/is',
                $flight,
                $flightMatch,
            ) === 1) {
                $decoded = $this->decodeHtmlEntities($this->decodeJsonEscapes($flightMatch[1]));
                if ($decoded !== '') {
                    return $decoded;
                }
            }
        }

        return '';
    }

    private function pickPosterFromArticle(string $articleHtml): string
    {
        if (preg_match('/srcSet="([^"]+)"/i', $articleHtml, $srcSetMatch) === 1) {
            $decodedSrcSet = $this->decodeHtmlEntities($srcSetMatch[1]);
            if (preg_match_all('/(?:^|,\s*)(\S+)\s+(\d+)w/', $decodedSrcSet, $entries, PREG_SET_ORDER) > 0) {
                $exact = null;
                $larger = null;
                $last = null;

                foreach ($entries as $entry) {
                    $candidateUrl = $entry[1];
                    $width = (int) $entry[2];
                    $last = $candidateUrl;

                    if ($exact === null && $width === 640) {
                        $exact = $candidateUrl;
                    } elseif ($larger === null && $width > 640) {
                        $larger = $candidateUrl;
                    }
                }

                $chosen = $exact ?? $larger ?? $last;
                if ($chosen !== null && str_starts_with($chosen, 'https://')) {
                    return $this->unsignPosterUrl($chosen);
                }
            }
        }

        if (preg_match('/src="(https:\/\/[^"]+)"/i', $articleHtml, $srcMatch) === 1) {
            return $this->unsignPosterUrl($this->decodeHtmlEntities($srcMatch[1]));
        }

        return '';
    }

    /**
     * Strip expiring resize signatures on cover CDNs and return the direct underlying object URL.
     */
    private function unsignPosterUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        if (! array_key_exists('sign', $query)) {
            return $url;
        }

        $path = ltrim((string) ($parts['path'] ?? ''), '/');
        if ($path === '') {
            return $url;
        }

        $decoded = base64_decode(rawurldecode($path), true);
        if ($decoded === false) {
            return $url;
        }

        if (preg_match('/"key":"([^"]+)"/', $decoded, $match) === 1 && $match[1] !== '') {
            $port = isset($parts['port']) ? ':'.$parts['port'] : '';

            return $parts['scheme'].'://'.$parts['host'].$port.'/'.ltrim($match[1], '/');
        }

        return $url;
    }

    private function joinFlightChunks(string $html): string
    {
        if (preg_match_all('/self\.__next_f\.push\(\[1,("(?:[^"\\\\]++|\\\\.)*+")\]\)/s', $html, $matches) <= 0) {
            return '';
        }

        $chunks = [];
        foreach ($matches[1] as $literal) {
            $decoded = json_decode($literal, true);
            if (is_string($decoded)) {
                $chunks[] = $decoded;
            }
        }

        return implode('', $chunks);
    }

    private function unwrapThirdPartyProxy(string $inputUrl): string
    {
        $prefixes = [
            'https://hls-proxy-i4ic7.b-cdn.net/?url=',
            'https://cdn.dramadizilerim.xyz/?url=',
            'https://dizi1.dramadizilerim.com/?url=',
            'https://dramadizilerim.com/ts-proxy.php?url=',
        ];

        foreach ($prefixes as $prefix) {
            if (str_starts_with($inputUrl, $prefix)) {
                $queryString = parse_url($inputUrl, PHP_URL_QUERY);
                if (is_string($queryString)) {
                    $params = [];
                    parse_str($queryString, $params);
                    if (isset($params['url']) && is_string($params['url']) && $params['url'] !== '') {
                        return $params['url'];
                    }
                }
            }
        }

        if (preg_match('/^https:\/\/cdn\.dramadizilerim\.xyz\/(https?)\/(.+)$/i', $inputUrl, $match) === 1) {
            return strtolower($match[1]).'://'.$match[2];
        }

        return $inputUrl;
    }

    private function cleanDirectStreamUrl(string $decryptedUrl, string $type): string
    {
        $unwrapped = $this->unwrapThirdPartyProxy($decryptedUrl);
        $parts = parse_url($unwrapped);

        if (
            strtolower($type) === 'goodshort'
            && is_array($parts)
            && isset($parts['scheme'], $parts['host'])
            && preg_match('/(^|\.)acfs\d*\.goodreels\.com$/i', $parts['host']) === 1
        ) {
            $rebuilt = $parts['scheme'].'://v2-akm.goodreels.com';
            if (isset($parts['port'])) {
                $rebuilt .= ':'.$parts['port'];
            }
            if (isset($parts['path'])) {
                $rebuilt .= $parts['path'];
            }
            if (isset($parts['query'])) {
                $rebuilt .= '?'.$parts['query'];
            }
            if (isset($parts['fragment'])) {
                $rebuilt .= '#'.$parts['fragment'];
            }

            return $rebuilt;
        }

        return $unwrapped;
    }

    private function dramatipCdnUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $matches = false;

        foreach (self::DRAMATIP_CDN_HOSTS as $cdnHost) {
            if ($host === $cdnHost || str_ends_with($host, '.'.$cdnHost)) {
                $matches = true;

                break;
            }
        }

        if (! $matches) {
            return null;
        }

        $authority = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = $parts['path'] ?? '';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return self::DRAMATIP_CDN.strtolower($parts['scheme']).'/'.$authority.$path.$query;
    }

    private function extractStreamExpiry(string $url): ?int
    {
        if (preg_match('/(?:exp|expires)=(\d{10})/i', $url, $match) === 1) {
            return (int) $match[1];
        }

        if (preg_match('/[?&]auth_key=(\d{10})-/i', $url, $match) === 1) {
            return (int) $match[1];
        }

        $cloudFrontExpiry = $this->extractCloudFrontPolicyExpiry($url);
        if ($cloudFrontExpiry !== null) {
            return $cloudFrontExpiry;
        }

        $sigV4Expiry = $this->extractSigV4Expiry($url);
        if ($sigV4Expiry !== null) {
            return $sigV4Expiry;
        }

        if (preg_match('/[?&](?:wsTime|txTime)=([0-9a-f]{8})(?:&|$)/i', $url, $match) === 1) {
            return (int) hexdec($match[1]);
        }

        return null;
    }

    private function extractCloudFrontPolicyExpiry(string $url): ?int
    {
        $queryString = parse_url($url, PHP_URL_QUERY);
        if (! is_string($queryString) || $queryString === '') {
            return null;
        }

        $params = [];
        parse_str($queryString, $params);
        if (! isset($params['Policy']) || ! is_string($params['Policy']) || $params['Policy'] === '') {
            return null;
        }

        $normalized = strtr($params['Policy'], ['-' => '+', '_' => '=', '~' => '/']);
        $decoded = base64_decode($normalized, true);
        if ($decoded === false) {
            return null;
        }

        if (preg_match('/"AWS:EpochTime"\s*:\s*(\d{10})/', $decoded, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    private function extractSigV4Expiry(string $url): ?int
    {
        if (
            preg_match('/[?&]X-Amz-Date=(\d{4})(\d\d)(\d\d)T(\d\d)(\d\d)(\d\d)Z/i', $url, $dateMatch) !== 1
            || preg_match('/[?&]X-Amz-Expires=(\d{1,7})(?:&|$)/i', $url, $lifeMatch) !== 1
        ) {
            return null;
        }

        $timestamp = gmmktime(
            (int) $dateMatch[4],
            (int) $dateMatch[5],
            (int) $dateMatch[6],
            (int) $dateMatch[2],
            (int) $dateMatch[3],
            (int) $dateMatch[1],
        );

        if ($timestamp === false) {
            return null;
        }

        return $timestamp + (int) $lifeMatch[1];
    }

    private function normalizeCategory(string $category): string
    {
        $trimmed = strtolower(trim($category));
        if ($trimmed === '' || $trimmed === 'all') {
            return '';
        }

        return preg_replace('/[^a-z0-9-]/i', '', $trimmed) ?? '';
    }

    private function cleanSeriesSlug(string $slug): string
    {
        $cleaned = trim($slug);
        $cleaned = preg_replace('/^https?:\/\/[^\/]+\/(?:[a-z]{2}\/)?series\//i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/^\/?(?:[a-z]{2}\/)?series\//i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\/episode-\d+.*$/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/[?#].*$/', '', $cleaned) ?? $cleaned;

        return trim($cleaned, '/');
    }

    private function decodeHtmlEntities(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = str_replace("\u{00A0}", ' ', $decoded);

        return trim($decoded);
    }

    private function decodeJsonEscapes(string $value): string
    {
        $controlMap = [
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'b' => "\x08",
            'f' => "\f",
        ];

        $decoded = preg_replace_callback(
            '/\\\\u([dD][89aAbB][0-9a-fA-F]{2})\\\\u([dD][cCdDeEfF][0-9a-fA-F]{2})|\\\\(?:u([0-9a-fA-F]{4})|(.))/s',
            static function (array $match) use ($controlMap): string {
                if (isset($match[1], $match[2]) && $match[1] !== '' && $match[2] !== '') {
                    $high = (int) hexdec($match[1]);
                    $low = (int) hexdec($match[2]);
                    $codePoint = 0x10000 + (($high - 0xD800) << 10) + ($low - 0xDC00);

                    return mb_chr($codePoint, 'UTF-8');
                }

                if (isset($match[3]) && $match[3] !== '') {
                    $codePoint = (int) hexdec($match[3]);

                    return mb_chr($codePoint, 'UTF-8');
                }

                $char = $match[4] ?? '';

                return $controlMap[$char] ?? $char;
            },
            $value,
        ) ?? $value;

        $decoded = str_replace("\u{00A0}", ' ', $decoded);

        return trim($decoded);
    }

    private static function extractQueryEpisode(?string $queryString): ?int
    {
        if ($queryString === null || $queryString === '') {
            return null;
        }

        $params = [];
        parse_str($queryString, $params);

        foreach (['episode', 'ep'] as $key) {
            if (isset($params[$key]) && is_string($params[$key]) && preg_match('/^[1-9]\d*$/', $params[$key]) === 1) {
                return (int) $params[$key];
            }
        }

        return null;
    }

    /**
     * Look up the canonical catalog card poster URL for a slug from active cached list pages.
     */
    private function findCachedCatalogPoster(string $slug): ?string
    {
        $targetSlug = strtolower(trim($slug));
        if ($targetSlug === '') {
            return null;
        }

        try {
            $nowMs = (int) round(microtime(true) * 1000);
            $entries = CachedPayload::query()
                ->where('cache_key', 'like', 'dramatip:list:%')
                ->where('expires_at_ms', '>', $nowMs)
                ->orderByDesc('expires_at_ms')
                ->limit(20)
                ->get(['payload']);

            foreach ($entries as $entry) {
                $decoded = json_decode($entry->payload, true);
                if (! is_array($decoded)) {
                    continue;
                }

                foreach ($decoded as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $itemSlug = isset($item['slug']) && is_string($item['slug']) ? strtolower(trim($item['slug'])) : '';
                    $itemPoster = isset($item['poster']) && is_string($item['poster']) ? trim($item['poster']) : '';

                    if ($itemSlug === $targetSlug && $itemPoster !== '') {
                        return $this->unsignPosterUrl($itemPoster);
                    }
                }
            }
        } catch (Throwable) {
            // Cache table may be unavailable in isolated test contexts.
        }

        return null;
    }

    private function storeCachedJson(string $cacheKey, int $ttlSeconds, mixed $value): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false || $ttlSeconds <= 0) {
            return;
        }

        $nowMs = (int) round(microtime(true) * 1000);

        CachedPayload::query()->updateOrCreate(
            ['cache_key' => $cacheKey],
            [
                'payload' => $encoded,
                'expires_at_ms' => $nowMs + ($ttlSeconds * 1000),
            ],
        );
    }

    /**
     * @return array{
     *     url: ?string,
     *     source: string,
     *     expiresAt: ?int,
     *     goodShortKey: ?string,
     *     chain: list<array{url: string, via: string, format?: string}>
     * }
     */
    private function emptyPlayData(): array
    {
        return [
            'url' => null,
            'source' => '',
            'expiresAt' => null,
            'goodShortKey' => null,
            'chain' => [],
        ];
    }
}
