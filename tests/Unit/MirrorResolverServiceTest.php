<?php

use App\Models\CachedPayload;
use App\Services\DramaTipClient;
use App\Services\MirrorResolverService;
use App\Services\StreamCryptoService;
use App\Services\StreamOrchestratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Reelflux\StreamServer\StreamServer;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('title matching and lookup guard', function (): void {
    it('detects searchable titles using unicode letters and digits', function (): void {
        expect(MirrorResolverService::hasSearchableTitle('Secret Heir'))->toBeTrue();
        expect(MirrorResolverService::hasSearchableTitle('2026'))->toBeTrue();
        expect(MirrorResolverService::hasSearchableTitle('愛'))->toBeTrue();
        expect(MirrorResolverService::hasSearchableTitle('   --- !!!   '))->toBeFalse();
        expect(MirrorResolverService::hasSearchableTitle(''))->toBeFalse();
    });

    it('normalizes accents, ampersands, apostrophes, and punctuation consistently', function (): void {
        expect(MirrorResolverService::normalizeTitle("L'Amour & Café: Part-1!"))
            ->toBe('lamour and cafe part 1');

        expect(MirrorResolverService::titlesMatch(
            'The CEO’s Secret & Café',
            "the ceo's secret and cafe!",
        ))->toBeTrue();

        expect(MirrorResolverService::titlesMatch(
            'The CEO Secret Returns',
            'The CEO Secret',
        ))->toBeFalse();
    });

    it('enforces episode count bounds for completed and ongoing series', function (): void {
        expect(MirrorResolverService::matchesEpisodeBounds(60, 10, 60, false))->toBeTrue();
        expect(MirrorResolverService::matchesEpisodeBounds(61, 10, 60, false))->toBeTrue();
        expect(MirrorResolverService::matchesEpisodeBounds(63, 10, 60, false))->toBeFalse();
        expect(MirrorResolverService::matchesEpisodeBounds(8, 10, null, false))->toBeFalse();

        expect(MirrorResolverService::matchesEpisodeBounds(20, 10, 60, true))->toBeTrue();
        expect(MirrorResolverService::matchesEpisodeBounds(62, 10, 60, true))->toBeFalse();

        expect(MirrorResolverService::matchesEpisodeBounds(60, 0, 60, false))->toBeFalse();
        expect(MirrorResolverService::matchesEpisodeBounds(60, MirrorResolverService::MAX_EPISODE + 1, 60, false))->toBeFalse();
    });
});

describe('MirrorResolverService scrapers', function (): void {
    it('scrapes DramaTap directly with progressive fallback queries and rejects wrong titles', function (): void {
        $futureExp = time() + 3600;
        $streamUrl = "https://cdn.dramatap.example/ep-3/master.m3u8?exp={$futureExp}";

        Http::fake(function (Request $request) use ($streamUrl) {
            $url = $request->url();

            if (str_starts_with($url, 'https://dramatap.app/api/search?q=')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $q = (string) ($query['q'] ?? '');

                if ($q === "the billionaire's secret: reborn!") {
                    return Http::response(['items' => []], 200);
                }

                return Http::response([
                    'items' => [
                        ['id' => 101, 'title' => "The Billionaire's Secret: Reborn Season 2"],
                        ['id' => 202, 'title' => 'The Billionaires Secret Reborn'],
                    ],
                ], 200);
            }

            if ($url === 'https://dramatap.app/api/episodes?id=202') {
                return Http::response([
                    'items' => [
                        ['ep' => 1, 'url' => 'https://cdn.dramatap.example/ep-1/master.m3u8'],
                        ['ep' => 3, 'url' => $streamUrl],
                    ],
                ], 200);
            }

            return Http::response('', 404);
        });

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors("The Billionaire's Secret: Reborn!", 3);

        expect($mirrors)->toHaveCount(1);
        expect($mirrors[0])->toBe([
            'url' => $streamUrl,
            'via' => 'DramaTap mirror',
            'format' => 'hls',
            'headers' => [],
        ]);

        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://dramatap.app/api/episodes?id=101');
    });

    it('rejects expired DramaTap links and Cloudflare challenge responses', function (): void {
        $expiredExp = time() - 60;

        Http::fake([
            'https://dramatap.app/api/search*' => Http::response([
                'items' => [
                    ['id' => 303, 'title' => 'Hidden Heir'],
                ],
            ], 200),
            'https://dramatap.app/api/episodes?id=303' => Http::response([
                'items' => [
                    ['ep' => 1, 'url' => "https://cdn.dramatap.example/video.m3u8?exp={$expiredExp}"],
                ],
            ], 200),
            'https://hepdrama.com/*' => Http::response('<html>Just a moment...</html>', 503, ['cf-mitigated' => 'challenge']),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 403),
        ]);

        $resolver = new MirrorResolverService;

        expect($resolver->resolveMirrors('Hidden Heir', 1))->toBe([]);
    });

    it('scrapes HepDrama search, watch page, redirect, and probes extensionless MP4 magic bytes', function (): void {
        $uuid = '12345678-1234-1234-1234-1234567890ab';
        $cdnUrl = 'https://cdn.goodshort.example/stream/token_without_ext';

        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/api/search*' => Http::response([
                'items' => [
                    ['slug' => 'INVALID SLUG', 'title' => 'Return of the Queen', 'episodeCount' => 50],
                    ['slug' => 'return-of-the-queen-wrong-cut', 'title' => 'Return of the Queen', 'episodeCount' => 80],
                    ['slug' => 'return-of-the-queen', 'title' => 'Return of the Queen', 'episodeCount' => 51],
                ],
            ], 200),
            'https://hepdrama.com/en/watch/return-of-the-queen/4' => Http::response(
                '<script type="application/ld+json">{"contentUrl":"https://hepdrama.com/api/stream/'.$uuid.'/ep4_token"}</script>',
                200,
            ),
            "https://hepdrama.com/api/stream/{$uuid}/ep4_token" => Http::response('', 302, [
                'Location' => $cdnUrl,
                'Content-Type' => 'application/octet-stream',
            ]),
            $cdnUrl => Http::response("\x00\x00\x00\x18ftypisom\x00\x00\x02\x00", 206),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 200),
        ]);

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors('Return of the Queen', 4, '', 50);

        expect($mirrors)->toHaveCount(1);
        expect($mirrors[0])->toBe([
            'url' => $cdnUrl,
            'via' => 'HepDrama mirror',
            'format' => 'mp4',
            'headers' => [],
        ]);
    });

    it('skips HepDrama 302 missing episodes and probes extensionless HLS magic bytes on the next match', function (): void {
        $uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
        $hlsCdnUrl = 'https://cdn.goodshort.example/stream/hls_without_ext';

        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/api/search*' => Http::response([
                'items' => [
                    ['slug' => 'secret-bride-old', 'title' => 'Secret Bride', 'episodeCount' => 30],
                    ['slug' => 'secret-bride-live', 'title' => 'Secret Bride', 'episodeCount' => 30],
                ],
            ], 200),
            'https://hepdrama.com/en/watch/secret-bride-old/5' => Http::response('', 302, [
                'Location' => 'https://hepdrama.com/en/series/secret-bride-old',
            ]),
            'https://hepdrama.com/en/watch/secret-bride-live/5' => Http::response(
                '{"contentUrl":"https://hepdrama.com/api/stream/'.$uuid.'/ep5_hls"}',
                200,
            ),
            "https://hepdrama.com/api/stream/{$uuid}/ep5_hls" => Http::response('', 302, [
                'Location' => $hlsCdnUrl,
                'Content-Type' => 'application/octet-stream',
            ]),
            $hlsCdnUrl => Http::response("#EXTM3U\n#EXT-X-VERSION:3\n", 206),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 200),
        ]);

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors('Secret Bride', 5, '', 30);

        expect($mirrors)->toHaveCount(1);
        expect($mirrors[0])->toBe([
            'url' => $hlsCdnUrl,
            'via' => 'HepDrama mirror',
            'format' => 'hls',
            'headers' => [],
        ]);
    });

    it('scrapes Dramasecho WordPress search, decodes HTML entities, verifies series cut, and extracts MP4', function (): void {
        $mp4Url = 'https://dramasecho.oled-saver.com/wp-content/uploads/2026/05/love-and-revenge-ch-2.mp4';

        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/*' => Http::response(['items' => []], 200),
            'https://dramasecho.oled-saver.com/wp-json/wp/v2/search*' => Http::response([
                [
                    'title' => 'Love &amp; Revenge',
                    'url' => 'https://dramasecho.oled-saver.com/love-and-revenge-ep-1/',
                    'subtype' => 'post',
                ],
                [
                    'title' => 'Love &amp; Revenge&#8217;s Vow',
                    'url' => 'https://dramasecho.oled-saver.com/series/love-revenges-vow/',
                    'subtype' => 'series',
                ],
            ], 200),
            'https://dramasecho.oled-saver.com/series/love-revenges-vow/' => Http::response(
                '<div><b>Status:</b> Ongoing</div>'
                .'<a href="https://dramasecho.oled-saver.com/love-vow-ep-1/"><div class="epl-num">Ch. 1</div></a>'
                .'<a href="https://dramasecho.oled-saver.com/love-vow-ep-2/"><div class="epl-num">Ch. 2</div></a>',
                200,
            ),
            'https://dramasecho.oled-saver.com/wp-json/wp/v2/posts*' => Http::response([
                [
                    'content' => [
                        'rendered' => '<video><source type="video/mp4" src="'.$mp4Url.'?_=1"></video>',
                    ],
                ],
            ], 200),
        ]);

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors("Love & Revenge's Vow", 2, '', 40);

        expect($mirrors)->toHaveCount(1);
        expect($mirrors[0])->toBe([
            'url' => $mp4Url,
            'via' => 'Dramasecho mirror',
            'format' => 'mp4',
            'headers' => [],
        ]);
    });

    it('scrapes DramaTip.io Blogger embed, unescapes googlevideo links, and prefers 720p itag 22', function (): void {
        $bloggerUrl = 'https://www.blogger.com/video.g?token=AD6v5dxEXAMPLE';
        $encoded = base64_encode($bloggerUrl);
        $sdLink = 'https://rr1---sn-test.googlevideo.com/videoplayback?id=abc\u0026itag=18\u0026mime=video/mp4';
        $hdLink = 'https://rr2---sn-test.googlevideo.com/videoplayback?id=abc\u0026itag=22\u0026mime=video/mp4';

        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/*' => Http::response(['items' => []], 200),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 200),
            'https://dramatip.io/series/ceo-secret-123/episode-5' => Http::response(
                '<iframe src="https://dramatip.io/vframe.php?data='.$encoded.'"></iframe>',
                200,
            ),
            'https://www.blogger.com/video.g*' => Http::response(
                'var VIDEO_CONFIG = {"streams":[{"play_url":"'.$sdLink.'"},{"play_url":"'.$hdLink.'"}]};',
                200,
            ),
        ]);

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors('CEO Secret', 5, 'ceo-secret-123');

        expect($mirrors)->toHaveCount(1);
        expect($mirrors[0])->toBe([
            'url' => 'https://rr2---sn-test.googlevideo.com/videoplayback?id=abc&itag=22&mime=video/mp4',
            'via' => 'DramaTip.io mirror',
            'format' => 'mp4',
            'headers' => ['User-Agent' => MirrorResolverService::BROWSER_UA],
        ]);
    });

    it('falls back to itag 18 on DramaTip.io and rejects non-Blogger embed URLs', function (): void {
        $bloggerUrl = 'https://www.blogger.com/video.g?token=FALLBACK360';
        $encodedGood = base64_encode($bloggerUrl);
        $encodedBad = base64_encode('https://evil.example/video.g?token=nope');
        $sdLink = 'https://rr3---sn-test.googlevideo.com/videoplayback?id=xyz\u0026itag=18';

        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/*' => Http::response(['items' => []], 200),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 200),
            'https://dramatip.io/series/sd-show/episode-1' => Http::response(
                '<iframe src="/vframe.php?data='.$encodedGood.'"></iframe>',
                200,
            ),
            'https://www.blogger.com/video.g*' => Http::response(
                '{"play_url":"'.$sdLink.'"}',
                200,
            ),
            'https://dramatip.io/series/bad-embed/episode-1' => Http::response(
                '<iframe src="/vframe.php?data='.$encodedBad.'"></iframe>',
                200,
            ),
        ]);

        $resolver = new MirrorResolverService;

        $sdMirrors = $resolver->resolveMirrors('', 1, 'sd-show');
        expect($sdMirrors)->toHaveCount(1);
        expect($sdMirrors[0]['url'])->toBe('https://rr3---sn-test.googlevideo.com/videoplayback?id=xyz&itag=18');

        expect($resolver->resolveMirrors('', 1, 'bad-embed'))->toBe([]);
    });

    it('isolates mirror timeouts and caches series lookups in CachedPayload', function (): void {
        $mp4Url = 'https://dramasecho.oled-saver.com/wp-content/uploads/2026/05/cached-show-1.mp4';
        $dramasechoSearchCalls = 0;

        Http::fake(function (Request $request) use ($mp4Url, &$dramasechoSearchCalls) {
            $url = $request->url();

            if (str_starts_with($url, 'https://dramatap.app/')) {
                throw new ConnectionException('DramaTap timed out');
            }

            if (str_starts_with($url, 'https://hepdrama.com/')) {
                throw new ConnectionException('HepDrama timed out');
            }

            if (str_starts_with($url, 'https://dramasecho.oled-saver.com/wp-json/wp/v2/search')) {
                $dramasechoSearchCalls++;

                return Http::response([
                    [
                        'title' => 'Cached Show',
                        'url' => 'https://dramasecho.oled-saver.com/series/cached-show/',
                        'subtype' => 'series',
                    ],
                ], 200);
            }

            if ($url === 'https://dramasecho.oled-saver.com/series/cached-show/') {
                return Http::response(
                    '<a href="https://dramasecho.oled-saver.com/cached-show-1/"><div class="epl-num">Ch. 1</div></a>'
                    .'<a href="https://dramasecho.oled-saver.com/cached-show-2/"><div class="epl-num">Ch. 2</div></a>',
                    200,
                );
            }

            if (str_starts_with($url, 'https://dramasecho.oled-saver.com/wp-json/wp/v2/posts')) {
                return Http::response([
                    [
                        'content' => [
                            'rendered' => '<source type="video/mp4" src="'.$mp4Url.'">',
                        ],
                    ],
                ], 200);
            }

            return Http::response('', 404);
        });

        $resolver = new MirrorResolverService;
        $first = $resolver->resolveMirrors('Cached Show', 1);
        $second = $resolver->resolveMirrors('Cached Show', 2);

        expect($first)->toHaveCount(1);
        expect($second)->toHaveCount(1);
        expect($dramasechoSearchCalls)->toBe(1);
        expect(CachedPayload::query()->where('cache_key', 'like', 'mirror:dramasecho:%')->count())->toBe(2);
    });

    it('dispatches all four uncached mirror searches via Http::pool concurrently', function (): void {
        $futureExp = time() + 3600;
        $dramaTapUrl = "https://cdn.dramatap.example/ep-2/master.m3u8?exp={$futureExp}";
        $uuid = '11111111-2222-3333-4444-555555555555';
        $hepUrl = 'https://cdn.hepdrama.example/ep-2/index.m3u8';
        $echoUrl = 'https://dramasecho.oled-saver.com/wp-content/uploads/2026/05/pool-drama-2.mp4';
        $bloggerUrl = 'https://www.blogger.com/video.g?token=POOLTOKEN';
        $googleUrl = 'https://rr1---sn-pool.googlevideo.com/videoplayback?id=pool\u0026itag=22';

        $seenHosts = [];

        Http::fake(function (Request $request) use (
            &$seenHosts,
            $dramaTapUrl,
            $uuid,
            $hepUrl,
            $echoUrl,
            $bloggerUrl,
            $googleUrl,
        ) {
            $url = $request->url();
            $host = (string) parse_url($url, PHP_URL_HOST);
            $seenHosts[$host] = true;

            if (str_starts_with($url, 'https://dramatap.app/api/search')) {
                return Http::response(['items' => [['id' => 91, 'title' => 'Pool Drama']]], 200);
            }

            if ($url === 'https://dramatap.app/api/episodes?id=91') {
                return Http::response(['items' => [['ep' => 2, 'url' => $dramaTapUrl]]], 200);
            }

            if (str_starts_with($url, 'https://hepdrama.com/api/search')) {
                return Http::response([
                    'items' => [['slug' => 'pool-drama', 'title' => 'Pool Drama', 'episodeCount' => 20]],
                ], 200);
            }

            if ($url === 'https://hepdrama.com/en/watch/pool-drama/2') {
                return Http::response('{"contentUrl":"https://hepdrama.com/api/stream/'.$uuid.'/ep2"}', 200);
            }

            if ($url === "https://hepdrama.com/api/stream/{$uuid}/ep2") {
                return Http::response('', 302, ['Location' => $hepUrl, 'Content-Type' => 'application/vnd.apple.mpegurl']);
            }

            if (str_starts_with($url, 'https://dramasecho.oled-saver.com/wp-json/wp/v2/search')) {
                return Http::response([
                    ['title' => 'Pool Drama', 'url' => 'https://dramasecho.oled-saver.com/series/pool-drama/', 'subtype' => 'series'],
                ], 200);
            }

            if ($url === 'https://dramasecho.oled-saver.com/series/pool-drama/') {
                return Http::response(
                    '<div><b>Status:</b> Ongoing</div>'
                    .'<a href="https://dramasecho.oled-saver.com/pool-drama-2/"><div class="epl-num">Ch. 2</div></a>',
                    200,
                );
            }

            if (str_starts_with($url, 'https://dramasecho.oled-saver.com/wp-json/wp/v2/posts')) {
                return Http::response([
                    ['content' => ['rendered' => '<source type="video/mp4" src="'.$echoUrl.'">']],
                ], 200);
            }

            if ($url === 'https://dramatip.io/series/pool-drama/episode-2') {
                return Http::response('<iframe src="/vframe.php?data='.base64_encode($bloggerUrl).'"></iframe>', 200);
            }

            if (str_starts_with($url, 'https://www.blogger.com/video.g')) {
                return Http::response('{"play_url":"'.$googleUrl.'"}', 200);
            }

            return Http::response('', 404);
        });

        $resolver = new MirrorResolverService;
        $mirrors = $resolver->resolveMirrors('Pool Drama', 2, 'pool-drama', 20);

        expect(array_column($mirrors, 'via'))->toBe([
            'DramaTap mirror',
            'HepDrama mirror',
            'Dramasecho mirror',
            'DramaTip.io mirror',
        ]);
        expect($seenHosts)->toHaveKeys([
            'dramatap.app',
            'hepdrama.com',
            'dramasecho.oled-saver.com',
            'dramatip.io',
        ]);
    });
});

describe('StreamOrchestratorService', function (): void {
    it('plays primary HLS directly with upstream headers without invoking mirrors or StreamServer', function (): void {
        $rawUrl = 'https://cdn.flareshort.com/ep1/master.m3u8?exp='.(time() + 1800);

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('book-99', 1001, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'FlareShort',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'FlareShort HLS', 'format' => 'hls'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'flareshort-drama',
            'bookId' => 'book-99',
            'title' => 'FlareShort Drama',
            'episodesCount' => 10,
            'source' => 'FlareShort',
            'episodes' => [
                ['number' => 1, 'serial' => 1001, 'title' => 'Episode 1', 'locked' => false],
            ],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe($rawUrl);
        expect($resolved['rawUrl'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('hls');
        expect($resolved['via'])->toBe('FlareShort HLS');
        expect($resolved['host'])->toBe('cdn.flareshort.com');
        expect($resolved['source'])->toBe('FlareShort');
        expect($resolved['headers'])->toMatchArray([
            'User-Agent' => StreamCryptoService::USER_AGENT,
            'Referer' => 'https://reelsolis.com/',
        ]);
        expect($resolved['loopbackConfig'])->toBeNull();
        expect($resolved['candidateIndex'])->toBe(0);
        expect($resolved['candidatesCount'])->toBe(1);
    });

    it('routes Vigloo signed HLS streams through StreamServer with propagateQuery enabled', function (): void {
        $rawUrl = 'https://edge.vigloo.com/ep1/master.m3u8?Policy=abc&Signature=def&Key-Pair-Id=K123';
        $expectedConfig = [
            'mode' => 'hls',
            'headers' => [
                'User-Agent' => StreamCryptoService::USER_AGENT,
                'Origin' => 'https://www.vigloo.com',
            ],
            'propagateQuery' => true,
        ];

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('book-vigloo', 1, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'Vigloo',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'Vigloo HLS', 'format' => 'hls'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($rawUrl, $expectedConfig)
            ->andReturn('http://127.0.0.1:48291/stream/vigloo-1.m3u8');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'vigloo-drama',
            'bookId' => 'book-vigloo',
            'title' => 'Vigloo Drama',
            'episodesCount' => 10,
            'source' => 'Vigloo',
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe('http://127.0.0.1:48291/stream/vigloo-1.m3u8');
        expect($resolved['rawUrl'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('hls');
        expect($resolved['loopbackConfig'])->toBe($expectedConfig);
    });

    it('routes GoodShort HLS streams through StreamServer with hlsKeyBase64 and failClosed', function (): void {
        $rawUrl = 'https://v2-akm.goodreels.com/video/ep1/playlist.m3u8';
        $goodShortKeyBase64 = base64_encode('0123456789abcdef');
        $expectedConfig = [
            'mode' => 'hls',
            'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
            'hlsKeyBase64' => $goodShortKeyBase64,
        ];

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('gs-1', 1, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'GoodShort',
                'expiresAt' => null,
                'goodShortKey' => $goodShortKeyBase64,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'dramatip', 'format' => 'hls'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($rawUrl, $expectedConfig, true)
            ->andReturn('http://127.0.0.1:48291/stream/gs-1.m3u8');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'goodshort-drama',
            'bookId' => 'gs-1',
            'title' => 'GoodShort Drama',
            'episodesCount' => 40,
            'source' => 'GoodShort',
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe('http://127.0.0.1:48291/stream/gs-1.m3u8');
        expect($resolved['rawUrl'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('hls');
        expect($resolved['loopbackConfig'])->toBe($expectedConfig);
    });

    it('fails closed on GoodShort HLS when StreamServer fails and skips to the next candidate', function (): void {
        $goodShortUrl = 'https://v2-akm.goodreels.com/video/ep1/playlist.m3u8';
        $backupMp4Url = 'https://cdn.backup.example/video/ep1.mp4';
        $goodShortKeyBase64 = base64_encode('0123456789abcdef');

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('gs-2', 1, false)
            ->andReturn([
                'url' => $goodShortUrl,
                'source' => 'GoodShort',
                'expiresAt' => null,
                'goodShortKey' => $goodShortKeyBase64,
                'chain' => [
                    ['url' => $goodShortUrl, 'via' => 'dramatip', 'format' => 'hls'],
                    ['url' => $backupMp4Url, 'via' => 'backup', 'format' => 'mp4'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($goodShortUrl, [
                'mode' => 'hls',
                'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
                'hlsKeyBase64' => $goodShortKeyBase64,
            ], true)
            ->andReturnNull();

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'goodshort-failover',
            'bookId' => 'gs-2',
            'title' => 'GoodShort Failover',
            'episodesCount' => 30,
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe($backupMp4Url);
        expect($resolved['format'])->toBe('mp4');
        expect($resolved['candidateIndex'])->toBe(1);
    });

    it('lazily fetches GoodShort key when goodreels.com HLS URL has no key in playData', function (): void {
        $goodShortUrl = 'https://v2-akm.goodreels.com/video/ep3/playlist.m3u8';
        $fetchedKeyBase64 = base64_encode('abcdef0123456789');

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('gs-lazy', 3, false)
            ->andReturn([
                'url' => $goodShortUrl,
                'source' => 'Unknown',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $goodShortUrl, 'via' => 'dramatip', 'format' => 'hls'],
                ],
            ]);
        $dramaTip->shouldReceive('getGoodShortKey')
            ->once()
            ->with(false)
            ->andReturn($fetchedKeyBase64);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($goodShortUrl, [
                'mode' => 'hls',
                'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
                'hlsKeyBase64' => $fetchedKeyBase64,
            ], true)
            ->andReturn('http://127.0.0.1:48291/stream/gs-lazy.m3u8');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'goodshort-lazy',
            'bookId' => 'gs-lazy',
            'title' => 'GoodShort Lazy',
            'episodesCount' => 20,
            'episodes' => [],
        ], 3);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe('http://127.0.0.1:48291/stream/gs-lazy.m3u8');
        expect($resolved['loopbackConfig']['hlsKeyBase64'])->toBe($fetchedKeyBase64);
    });

    it('routes DramaBox encrypted MP4 streams through StreamServer loopback', function (): void {
        $rawUrl = 'https://cdn.dramaboxdb.com/videos/ep1_encrypt.mp4';
        $loopbackConfig = [
            'mode' => 'dramabox',
            'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
            'dramaBox' => [
                'totalSize' => 1024000,
                'moovStart' => 32,
                'moovEnd' => 4096,
                'keyBase64' => base64_encode('0123456789abcdef'),
                'samplesBase64' => base64_encode(pack('JN', 4096, 1024)),
            ],
        ];

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('db-1', 2, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'DramaBox',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'DramaBox', 'format' => 'mp4'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $crypto = Mockery::mock(StreamCryptoService::class)->makePartial();
        $crypto->shouldReceive('buildDramaBoxLoopbackConfig')
            ->once()
            ->with($rawUrl, ['User-Agent' => StreamCryptoService::USER_AGENT])
            ->andReturn($loopbackConfig);

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($rawUrl, $loopbackConfig, true)
            ->andReturn('http://127.0.0.1:48291/stream/db-1.mp4');

        $orchestrator = new StreamOrchestratorService($dramaTip, $mirrors, $crypto, $streamServer);

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'dramabox-show',
            'bookId' => 'db-1',
            'title' => 'DramaBox Show',
            'episodes' => [],
        ], 2);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe('http://127.0.0.1:48291/stream/db-1.mp4');
        expect($resolved['rawUrl'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('mp4');
        expect($resolved['loopbackConfig'])->toBe($loopbackConfig);
    });

    it('skips DramaBox encrypted candidates when decryption config or StreamServer fails closed', function (): void {
        $encryptedOne = 'https://cdn.dramaboxdb.com/videos/ep1.encrypt.mp4';
        $encryptedTwo = 'https://cdn.storeel.app/videos/ep1.encrypt.mp4';
        $mirrorUrl = 'https://cdn.hepdrama.example/ep1/index.m3u8';
        $secondConfig = [
            'mode' => 'dramabox',
            'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
            'dramaBox' => [
                'totalSize' => 2048000,
                'moovStart' => 32,
                'moovEnd' => 4096,
                'keyBase64' => base64_encode('fedcba9876543210'),
                'samplesBase64' => base64_encode(pack('JN', 4096, 1024)),
            ],
        ];

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('db-fail', 1, false)
            ->andReturn([
                'url' => $encryptedOne,
                'source' => 'DramaBox',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $encryptedOne, 'via' => 'DramaBox 1', 'format' => 'mp4'],
                    ['url' => $encryptedTwo, 'via' => 'DramaBox 2', 'format' => 'mp4'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldReceive('resolveMirrors')
            ->once()
            ->with('DramaBox Failover', 1, 'dramabox-failover', 50)
            ->andReturn([
                [
                    'url' => $mirrorUrl,
                    'via' => 'HepDrama mirror',
                    'format' => 'hls',
                    'headers' => [],
                ],
            ]);

        $crypto = Mockery::mock(StreamCryptoService::class)->makePartial();
        $crypto->shouldReceive('buildDramaBoxLoopbackConfig')
            ->once()
            ->with($encryptedOne, ['User-Agent' => StreamCryptoService::USER_AGENT])
            ->andReturnNull();
        $crypto->shouldReceive('buildDramaBoxLoopbackConfig')
            ->once()
            ->with($encryptedTwo, ['User-Agent' => StreamCryptoService::USER_AGENT])
            ->andReturn($secondConfig);

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($encryptedTwo, $secondConfig, true)
            ->andReturnNull();

        $orchestrator = new StreamOrchestratorService($dramaTip, $mirrors, $crypto, $streamServer);

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'dramabox-failover',
            'bookId' => 'db-fail',
            'title' => 'DramaBox Failover',
            'episodesCount' => 50,
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe($mirrorUrl);
        expect($resolved['via'])->toBe('HepDrama mirror');
        expect($resolved['candidateIndex'])->toBe(2);
        expect($resolved['candidatesCount'])->toBe(3);
    });

    it('routes ShortMax HLS streams through StreamServer loopback', function (): void {
        $rawUrl = 'https://vod.shorttv.live/hls-enc/ep1/playlist.m3u8';

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('sm-1', 1, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'ShortMax',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'ShortMax', 'format' => 'hls'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldReceive('prepareStream')
            ->once()
            ->with($rawUrl, [
                'mode' => 'shortmax',
                'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
            ], true)
            ->andReturn('http://127.0.0.1:48291/stream/sm-1.m3u8');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'shortmax-show',
            'bookId' => 'sm-1',
            'title' => 'ShortMax Show',
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe('http://127.0.0.1:48291/stream/sm-1.m3u8');
        expect($resolved['rawUrl'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('hls');
        expect($resolved['loopbackConfig'])->toBe([
            'mode' => 'shortmax',
            'headers' => ['User-Agent' => StreamCryptoService::USER_AGENT],
        ]);
    });

    it('preserves mp4 format for ShortMax plain MP4 candidates without forcing HLS loopback', function (): void {
        $rawUrl = 'https://cdn.shortmax.app/videos/ep1.mp4';

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('sm-mp4', 1, false)
            ->andReturn([
                'url' => $rawUrl,
                'source' => 'ShortMax',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $rawUrl, 'via' => 'ShortMax', 'format' => 'mp4'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'shortmax-mp4',
            'bookId' => 'sm-mp4',
            'title' => 'ShortMax MP4',
            'episodesCount' => 25,
            'source' => 'ShortMax',
            'episodes' => [],
        ], 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe($rawUrl);
        expect($resolved['format'])->toBe('mp4');
        expect($resolved['loopbackConfig'])->toBeNull();
    });

    it('fails over across candidateIndex from primary chain into mirrors and clamps overflow index', function (): void {
        $primaryUrl = 'https://cdn.primary.example/ep1/master.m3u8';
        $mirrorOneUrl = 'https://cdn.hepdrama.example/ep1/index.m3u8';
        $mirrorTwoUrl = 'https://rr1---sn-test.googlevideo.com/videoplayback?itag=22';

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->twice()
            ->with('book-55', 1, false)
            ->andReturn([
                'url' => $primaryUrl,
                'source' => 'ReelShort',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $primaryUrl, 'via' => 'Primary HLS', 'format' => 'hls'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldReceive('resolveMirrors')
            ->twice()
            ->with('Failover Drama', 1, 'failover-drama', 24)
            ->andReturn([
                [
                    'url' => $mirrorOneUrl,
                    'via' => 'HepDrama mirror',
                    'format' => 'hls',
                    'headers' => [],
                ],
                [
                    'url' => $mirrorTwoUrl,
                    'via' => 'DramaTip.io mirror',
                    'format' => 'mp4',
                    'headers' => ['User-Agent' => MirrorResolverService::BROWSER_UA],
                ],
            ]);

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $series = [
            'slug' => 'failover-drama',
            'bookId' => 'book-55',
            'title' => 'Failover Drama',
            'episodesCount' => 24,
            'episodes' => [
                ['number' => 1, 'serial' => 1, 'title' => 'Ep 1', 'locked' => false],
            ],
        ];

        $firstMirror = $orchestrator->resolveEpisodeStream($series, 1, false, 1);
        expect($firstMirror)->not->toBeNull();
        expect($firstMirror['url'])->toBe($mirrorOneUrl);
        expect($firstMirror['via'])->toBe('HepDrama mirror');
        expect($firstMirror['format'])->toBe('hls');
        expect($firstMirror['candidateIndex'])->toBe(1);
        expect($firstMirror['candidatesCount'])->toBe(3);

        $clampedMirror = $orchestrator->resolveEpisodeStream($series, 1, false, 99);
        expect($clampedMirror)->not->toBeNull();
        expect($clampedMirror['url'])->toBe($mirrorTwoUrl);
        expect($clampedMirror['via'])->toBe('DramaTip.io mirror');
        expect($clampedMirror['format'])->toBe('mp4');
        expect($clampedMirror['headers'])->toHaveKey('User-Agent', MirrorResolverService::BROWSER_UA);
        expect($clampedMirror['candidateIndex'])->toBe(2);
        expect($clampedMirror['candidatesCount'])->toBe(3);
    });

    it('falls back to mirrors immediately when primary returns empty and returns null if all fail', function (): void {
        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('book-empty', 7, true)
            ->andReturn([
                'url' => null,
                'source' => 'Unknown',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldReceive('resolveMirrors')
            ->once()
            ->with('Missing Show', 7, 'missing-show', 0)
            ->andReturn([]);

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'missing-show',
            'bookId' => 'book-empty',
            'title' => 'Missing Show',
            'episodes' => [],
        ], 7, true, 0);

        expect($resolved)->toBeNull();
    });

    it('forwards episodesCount into MirrorResolverService so mismatched cuts are rejected', function (): void {
        Http::fake([
            'https://dramatap.app/*' => Http::response(['items' => []], 200),
            'https://hepdrama.com/api/search*' => Http::response([
                'items' => [
                    ['slug' => 'wrong-cut-show', 'title' => 'Count Guard Show', 'episodeCount' => 95],
                ],
            ], 200),
            'https://dramasecho.oled-saver.com/*' => Http::response([], 200),
            'https://dramatip.io/*' => Http::response('', 404),
        ]);

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('book-guard', 5, false)
            ->andReturn([
                'url' => null,
                'source' => 'Unknown',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [],
            ]);

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            new MirrorResolverService,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'count-guard-show',
            'bookId' => 'book-guard',
            'title' => 'Count Guard Show',
            'episodesCount' => 40,
            'episodes' => [],
        ], 5);

        expect($resolved)->toBeNull();
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/en/watch/wrong-cut-show/'));
    });

    it('steps through multi-item primary chain before calling mirrors', function (): void {
        $primaryOne = 'https://cdn.primary-one.example/ep1.m3u8';
        $primaryTwo = 'https://cdn.flareshort.com/ep1/video.mp4';

        $dramaTip = Mockery::mock(DramaTipClient::class);
        $dramaTip->shouldReceive('getEpisodePlayData')
            ->once()
            ->with('book-multi', 3, false)
            ->andReturn([
                'url' => $primaryOne,
                'source' => 'FlareShort',
                'expiresAt' => null,
                'goodShortKey' => null,
                'chain' => [
                    ['url' => $primaryOne, 'via' => 'Primary 1', 'format' => 'hls'],
                    ['url' => $primaryTwo, 'via' => 'Primary 2', 'format' => 'mp4'],
                ],
            ]);

        $mirrors = Mockery::mock(MirrorResolverService::class);
        $mirrors->shouldNotReceive('resolveMirrors');

        $streamServer = Mockery::mock(StreamServer::class);
        $streamServer->shouldNotReceive('prepareStream');

        $orchestrator = new StreamOrchestratorService(
            $dramaTip,
            $mirrors,
            new StreamCryptoService,
            $streamServer,
        );

        $resolved = $orchestrator->resolveEpisodeStream([
            'slug' => 'multi-chain',
            'bookId' => 'book-multi',
            'title' => 'Multi Chain',
            'episodes' => [],
        ], 3, false, 1);

        expect($resolved)->not->toBeNull();
        expect($resolved['url'])->toBe($primaryTwo);
        expect($resolved['via'])->toBe('Primary 2');
        expect($resolved['format'])->toBe('mp4');
        expect($resolved['headers'])->toMatchArray([
            'Referer' => 'https://reelsolis.com/',
        ]);
        expect($resolved['candidateIndex'])->toBe(1);
        expect($resolved['candidatesCount'])->toBe(2);
    });
});
