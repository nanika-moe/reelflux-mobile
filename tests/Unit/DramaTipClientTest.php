<?php

use App\Models\AppSetting;
use App\Models\CachedPayload;
use App\Services\DramaTipClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function encryptDramaTipPayload(string $plaintext): string
{
    $key = base64_decode('QC6Ir2trghxRAyyyWZEOEFR4GgLhnfQ4A19I3QBlQkc=', true);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        '',
        16,
    );

    expect($ciphertext)->toBeString();
    expect(strlen($tag))->toBe(16);

    return base64_encode($iv.$ciphertext.$tag);
}

function buildSignedCoverUrl(string $origin, string $objectKey): string
{
    $payload = base64_encode(json_encode([
        'key' => $objectKey,
        'edits' => ['resize' => ['width' => 640]],
    ], JSON_UNESCAPED_SLASHES));

    return "{$origin}/{$payload}?sign=expired-token";
}

function sampleCatalogHtml(): string
{
    $signedPoster = buildSignedCoverUrl('https://img.example.cdn', 'covers/spine-sss.jpg');

    return <<<HTML
    <html>
      <body>
        <main>
          <article class="card">
            <a href="/en/series/my-family-rip-out-my-s-rank-spine">
              <img
                src="https://img.example.cdn/fallback.jpg"
                srcSet="https://img.example.cdn/p.jpg?image_process=resize,w_320/format,webp 320w, {$signedPoster} 640w, https://img.example.cdn/p.jpg?image_process=resize,w_960/format,webp 960w"
                alt="Fallback Title"
              />
              <h3>My Family Rip Out My S-Rank Spine &amp; More</h3>
            </a>
            <span>EP 50</span>
            <span><svg></svg> 9.6 </span>
            <span class="badge bg-[#1f6f7e]">English</span>
            <a href="/category/revenge">Revenge</a>
            <a href="/category/fantasy">Fantasy</a>
          </article>
          <article class="card">
            <a href="/series/my-family-rip-out-my-s-rank-spine">
              <img src="https://img.example.cdn/duplicate.jpg" alt="Duplicate Should Be Ignored" />
              <h3>Duplicate</h3>
            </a>
          </article>
          <article class="card">
            <a href="/series/contract-wife-31002007329">
              <img src="https://img.example.cdn/contract.jpg" alt="Contract Wife&#39;s Secret" />
            </a>
          </article>
        </main>
      </body>
    </html>
    HTML;
}

function sampleSeriesHtml(): string
{
    $signedPoster = buildSignedCoverUrl('https://img.example.cdn', 'covers/funeral-cover.jpg');
    $chunkOne = '{"bookId":"31002028062","title":"I Only Loved Her After the Funeral","currentSerial":1,"firstSerial":1,"poster":"'.$signedPoster.'","sourceFirst":{"source":"GoodShort"},"episodes":[{"serial_number":2},{"serial_number":1},{"serial_number":2},{"serial_number":3}]}';
    $chunkTwo = '{"@type":"TVSeries","name":"I Only Loved Her After the Funeral","description":"On the eve of her wedding, Thea&#39;s mother\\u2014secrets surface.","inLanguage":"English","genre":["Second Chance","Revenge","Revenge"]}';
    $chunkThree = '[{"children":"Rating"}],["$","span",null,{"className":"text-sm","children":"9.3"}]';

    $encodedOne = json_encode($chunkOne, JSON_UNESCAPED_SLASHES);
    $encodedTwo = json_encode($chunkTwo, JSON_UNESCAPED_SLASHES);
    $encodedThree = json_encode($chunkThree, JSON_UNESCAPED_SLASHES);

    return <<<HTML
    <html>
      <body>
        <script>self.__next_f.push([1,{$encodedOne}])</script>
        <script>self.__next_f.push([1,{$encodedTwo}])</script>
        <script>self.__next_f.push([1,{$encodedThree}])</script>
      </body>
    </html>
    HTML;
}

it('parses catalog series cards directly without proxy wrapping and caches them', function (): void {
    Http::fake([
        'https://www.dramatip.net/category/ceo-billionaire/page/2' => Http::response(sampleCatalogHtml(), 200),
    ]);

    $client = new DramaTipClient;
    $items = $client->listSeries(2, 'ceo-billionaire');

    expect($items)->toHaveCount(2);
    expect($items[0])->toBe([
        'slug' => 'my-family-rip-out-my-s-rank-spine',
        'title' => 'My Family Rip Out My S-Rank Spine & More',
        'poster' => 'https://img.example.cdn/covers/spine-sss.jpg',
        'episodesCount' => 50,
        'rating' => 9.6,
        'language' => 'English',
        'genres' => ['Revenge', 'Fantasy'],
    ]);
    expect($items[1])->toBe([
        'slug' => 'contract-wife-31002007329',
        'title' => "Contract Wife's Secret",
        'poster' => 'https://img.example.cdn/contract.jpg',
        'episodesCount' => 0,
        'rating' => null,
        'language' => null,
        'genres' => [],
    ]);
    expect($items[0]['poster'])->not->toContain('wsrv.nl')
        ->and($items[0]['poster'])->not->toContain('/api/poster');

    // Second call must hit SQLite CachedPayload without issuing another HTTP request.
    $cached = $client->listSeries(2, 'ceo-billionaire');
    expect($cached)->toBe($items);
    Http::assertSentCount(1);
    expect(CachedPayload::query()->find('dramatip:list:ceo-billionaire:p2'))->not->toBeNull();
});

it('maps empty or all category to /series and returns empty array on missing list page', function (): void {
    Http::fake([
        'https://www.dramatip.net/series' => Http::response(sampleCatalogHtml(), 200),
        'https://www.dramatip.net/series/page/99' => Http::response('<html>NEXT_HTTP_ERROR_FALLBACK;404</html>', 200),
        'https://www.dramaexpress.net/series/page/99' => Http::response('<html>NEXT_HTTP_ERROR_FALLBACK;404</html>', 200),
    ]);

    $client = new DramaTipClient;

    expect($client->listSeries(1, 'all'))->toHaveCount(2);
    expect($client->listSeries(99, ''))->toBe([]);
});

it('parses search results, handles empty states, and fails over on bot-check html', function (): void {
    Http::fake([
        'https://www.dramatip.net/search?q=Mafia%20Boss' => Http::response('<html><title>Just a moment...</title></html>', 200),
        'https://www.dramaexpress.net/search?q=Mafia%20Boss' => Http::response(sampleCatalogHtml(), 200),
        'https://www.dramaexpress.net/search?q=NothingHere' => Http::response('<html><div>No results found</div></html>', 200),
    ]);

    $client = new DramaTipClient;

    expect($client->searchSeries('   '))->toBe([]);

    $results = $client->searchSeries('Mafia Boss');
    expect($results)->toHaveCount(2);
    expect($results[0]['slug'])->toBe('my-family-rip-out-my-s-rank-spine');

    // Working host should now be dramaexpress.net, so next search hits it directly.
    expect($client->searchSeries('NothingHere'))->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.dramaexpress.net/search?q=NothingHere');
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://www.dramatip.net/search?q=NothingHere');
});

it('parses series detail metadata and episodes from Next.js flight chunks', function (): void {
    Http::fake([
        'https://www.dramatip.net/series/i-only-loved-her-after-the-funeral-31002028062' => Http::response(sampleSeriesHtml(), 200),
    ]);

    $client = new DramaTipClient;
    $detail = $client->getSeries('https://reelflux.nanika.moe/series/i-only-loved-her-after-the-funeral-31002028062/episode-4');

    expect($detail)->toBe([
        'slug' => 'i-only-loved-her-after-the-funeral-31002028062',
        'bookId' => '31002028062',
        'title' => 'I Only Loved Her After the Funeral',
        'poster' => 'https://img.example.cdn/covers/funeral-cover.jpg',
        'synopsis' => "On the eve of her wedding, Thea's mother—secrets surface.",
        'episodesCount' => 3,
        'rating' => 9.3,
        'language' => 'English',
        'source' => 'GoodShort',
        'genres' => ['Second Chance', 'Revenge'],
        'episodes' => [
            ['number' => 1, 'serial' => 1, 'title' => 'Episode 1', 'locked' => false],
            ['number' => 2, 'serial' => 2, 'title' => 'Episode 2', 'locked' => false],
            ['number' => 3, 'serial' => 3, 'title' => 'Episode 3', 'locked' => false],
        ],
    ]);

    // Cached for 1 hour: second call makes no HTTP request.
    expect($client->getSeries('i-only-loved-her-after-the-funeral-31002028062'))->toBe($detail);
    Http::assertSentCount(1);
});

it('returns null without caching when series is missing', function (): void {
    Http::fake([
        'https://www.dramatip.net/series/missing-drama' => Http::response('Not found', 404),
    ]);

    $client = new DramaTipClient;

    expect($client->getSeries('missing-drama'))->toBeNull();
    expect(CachedPayload::query()->find('dramatip:series:missing-drama'))->toBeNull();
    // 404 must stop immediately without failing over to dramaexpress.net.
    Http::assertSentCount(1);
});

it('decrypts AES-256-GCM episode descriptors, unwraps proxies, normalizes GoodShort host, and fetches GoodShort key', function (): void {
    $futureExpiry = time() + 7200;
    $wrappedGoodShortUrl = 'https://cdn.dramadizilerim.xyz/?url='.rawurlencode("https://acfs2.goodreels.com/video/ep1/playlist.m3u8?exp={$futureExpiry}");
    $fallbackMp4Url = "https://cdn.example.com/episodes/ep1.mp4?expires={$futureExpiry}";
    $goodShortRawKey = random_bytes(16);

    Http::fake([
        'https://www.dramatip.net/api/episode-source/31002028062/1?lang=en' => Http::response([
            'descriptor' => [
                'source' => 'GoodShort',
                'chain' => [
                    [
                        'enc' => encryptDramaTipPayload($wrappedGoodShortUrl),
                        'type' => 'goodshort',
                        'source' => 'GoodShort',
                    ],
                    [
                        'enc' => encryptDramaTipPayload($fallbackMp4Url),
                        'type' => 'mp4',
                        'source' => 'Backup',
                    ],
                ],
            ],
        ], 200),
        'https://www.dramatip.net/api/goodshort-key' => Http::response($goodShortRawKey, 200, [
            'Content-Type' => 'application/octet-stream',
        ]),
    ]);

    $client = new DramaTipClient;
    $playData = $client->getEpisodePlayData('31002028062', 1);

    expect($playData['url'])->toBe("https://v2-akm.goodreels.com/video/ep1/playlist.m3u8?exp={$futureExpiry}");
    expect($playData['source'])->toBe('GoodShort');
    expect($playData['expiresAt'])->toBe($futureExpiry);
    expect($playData['goodShortKey'])->toBe(base64_encode($goodShortRawKey));
    expect($playData['chain'])->toBe([
        [
            'url' => "https://v2-akm.goodreels.com/video/ep1/playlist.m3u8?exp={$futureExpiry}",
            'via' => 'dramatip',
            'format' => 'hls',
        ],
        [
            'url' => $fallbackMp4Url,
            'via' => 'dramatip',
            'format' => 'mp4',
        ],
    ]);

    // Cached call should not hit the network again.
    expect($client->getEpisodePlayData('31002028062', 1))->toBe($playData);
    Http::assertSentCount(2);
});

it('bypasses cache when refresh is true and retries expired descriptor links', function (): void {
    $past = time() - 60;
    $future = time() + 3600;
    $staleUrl = "https://cdn.example.com/stale.m3u8?exp={$future}";
    $freshUrl = "https://cdn.example.com/fresh.m3u8?exp={$future}";
    $refreshedUrl = "https://cdn.example.com/manual-refresh.m3u8?exp={$future}";

    $callCount = 0;

    Http::fake(function (Request $request) use (&$callCount, $past, $future, $staleUrl, $freshUrl, $refreshedUrl) {
        $callCount++;

        if ($request->url() === 'https://www.dramatip.net/api/episode-source/19989/5?lang=en') {
            return Http::response([
                'descriptor' => [
                    'source' => 'FlickReels',
                    'chain' => [
                        [
                            'enc' => encryptDramaTipPayload($staleUrl),
                            'type' => 'hls',
                            'refresh' => true,
                            'refreshAfter' => $past,
                        ],
                    ],
                ],
            ], 200);
        }

        if ($request->url() === 'https://www.dramatip.net/api/episode-source/19989/5?lang=en&refresh=1') {
            $chosen = $callCount <= 2 ? $freshUrl : $refreshedUrl;

            return Http::response([
                'descriptor' => [
                    'source' => 'FlickReels',
                    'chain' => [
                        [
                            'enc' => encryptDramaTipPayload($chosen),
                            'type' => 'hls',
                            'refresh' => true,
                            'refreshAfter' => $future,
                        ],
                    ],
                ],
            ], 200);
        }

        return Http::response('', 404);
    });

    $client = new DramaTipClient;

    // Initial request sees expired refreshAfter and automatically retries with refresh=1.
    $initial = $client->getEpisodePlayData('19989', 5, false);
    expect($initial['url'])->toBe($freshUrl);
    expect($initial['goodShortKey'])->toBeNull();

    // Explicit refresh=true bypasses CachedPayload and fetches fresh URL.
    $refreshed = $client->getEpisodePlayData('19989', 5, true);
    expect($refreshed['url'])->toBe($refreshedUrl);
    expect($callCount)->toBe(3);
});

it('rejects tampered AES-256-GCM ciphertexts cleanly', function (): void {
    $valid = encryptDramaTipPayload('https://cdn.example.com/secret.m3u8');
    $bytes = base64_decode($valid, true);
    $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 0xFF);
    $tampered = base64_encode($bytes);

    Http::fake([
        'https://www.dramatip.net/api/episode-source/999/1?lang=en*' => Http::response([
            'descriptor' => [
                'source' => 'FlickReels',
                'chain' => [
                    ['enc' => $tampered, 'type' => 'hls'],
                ],
            ],
        ], 200),
    ]);

    $client = new DramaTipClient;
    $result = $client->getEpisodePlayData('999', 1);

    expect($result)->toBe([
        'url' => null,
        'source' => '',
        'expiresAt' => null,
        'goodShortKey' => null,
        'chain' => [],
    ]);
});

it('fails over from dramatip.net to dramaexpress.net and remembers the working host', function (): void {
    Http::fake([
        'https://www.dramatip.net/series' => Http::response('Service Unavailable', 503),
        'https://www.dramaexpress.net/series' => Http::response(sampleCatalogHtml(), 200),
        'https://www.dramaexpress.net/category/revenge' => Http::response(sampleCatalogHtml(), 200),
    ]);

    $client = new DramaTipClient;
    $first = $client->listSeries(1, '');

    expect($first)->toHaveCount(2);
    expect(AppSetting::getValue('dramatip_preferred_host'))->toBe('https://www.dramaexpress.net');

    // A brand-new client instance remembers dramaexpress.net as preferred host.
    $freshClient = new DramaTipClient;
    $second = $freshClient->listSeries(1, 'revenge');

    expect($second)->toHaveCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://www.dramatip.net/category/revenge');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.dramaexpress.net/category/revenge');
});

it('includes dramatip-cdn fallback ahead of direct url for shorttv.live streams', function (): void {
    $future = time() + 3600;
    $directUrl = "https://cdn.shorttv.live/streams/ep1.m3u8?exp={$future}";

    Http::fake([
        'https://www.dramatip.net/api/episode-source/short-1/1?lang=en' => Http::response([
            'descriptor' => [
                'source' => 'ShortMax',
                'chain' => [
                    ['enc' => encryptDramaTipPayload($directUrl), 'type' => 'hls'],
                ],
            ],
        ], 200),
    ]);

    $client = new DramaTipClient;
    $playData = $client->getEpisodePlayData('short-1', 1);

    expect($playData['chain'])->toBe([
        [
            'url' => "https://cdn.dramadizilerim.xyz/https/cdn.shorttv.live/streams/ep1.m3u8?exp={$future}",
            'via' => 'dramatip-cdn',
            'format' => 'hls',
        ],
        [
            'url' => $directUrl,
            'via' => 'dramatip',
            'format' => 'hls',
        ],
    ]);
});

it('parses valid series links and rejects invalid inputs', function (string $input, ?array $expected): void {
    expect(DramaTipClient::parseSeriesLink($input))->toBe($expected);
})->with([
    'relative series path' => ['/series/my-boss-is-a-dragon', ['slug' => 'my-boss-is-a-dragon', 'episode' => null]],
    'relative series path with trailing slash' => ['/series/my-boss-is-a-dragon/', ['slug' => 'my-boss-is-a-dragon', 'episode' => null]],
    'relative episode path' => ['/series/my-boss-is-a-dragon/episode-12', ['slug' => 'my-boss-is-a-dragon', 'episode' => 12]],
    'locale-prefixed episode path' => ['/en/series/my-boss-is-a-dragon/episode-4', ['slug' => 'my-boss-is-a-dragon', 'episode' => 4]],
    'full reelflux url' => ['https://reelflux.nanika.moe/series/my-boss-is-a-dragon/episode-12', ['slug' => 'my-boss-is-a-dragon', 'episode' => 12]],
    'bare reelflux domain with episode' => ['reelflux.nanika.moe/series/my-drama/episode-5', ['slug' => 'my-drama', 'episode' => 5]],
    'bare reelflux domain without episode' => ['reelflux.nanika.moe/series/my-drama', ['slug' => 'my-drama', 'episode' => null]],
    'localhost url with port' => ['http://localhost:8000/series/my-drama/episode-2', ['slug' => 'my-drama', 'episode' => 2]],
    'bare localhost with port' => ['localhost:8000/series/my-drama/episode-3', ['slug' => 'my-drama', 'episode' => 3]],
    'loopback ip url' => ['http://127.0.0.1/watch/my-drama/9', ['slug' => 'my-drama', 'episode' => 9]],
    'full dramatip url with query' => ['https://www.dramatip.net/series/My-Boss-Is-A-Dragon?ep=7', ['slug' => 'my-boss-is-a-dragon', 'episode' => 7]],
    'custom scheme series' => ['reelflux://series/my-boss-is-a-dragon', ['slug' => 'my-boss-is-a-dragon', 'episode' => null]],
    'custom scheme series with episode' => ['reelflux://series/my-boss-is-a-dragon/episode-8', ['slug' => 'my-boss-is-a-dragon', 'episode' => 8]],
    'custom scheme watch with episode' => ['reelflux://watch/my-boss-is-a-dragon/12', ['slug' => 'my-boss-is-a-dragon', 'episode' => 12]],
    'custom scheme watch without episode' => ['reelflux://watch/my-boss-is-a-dragon', ['slug' => 'my-boss-is-a-dragon', 'episode' => null]],
    'relative watch path' => ['/watch/my-boss-is-a-dragon/3', ['slug' => 'my-boss-is-a-dragon', 'episode' => 3]],
    'arbitrary third-party domain' => ['https://nytimes.com/series/foo', null],
    'arbitrary third-party bare domain' => ['nytimes.com/series/foo/episode-2', null],
    'spoofed suffix domain' => ['https://reelflux.nanika.moe.evil.com/series/foo', null],
    'empty string' => ['', null],
    'whitespace only' => ['   ', null],
    'plain text slug without path' => ['my-boss-is-a-dragon', null],
    'home path' => ['https://reelflux.nanika.moe/', null],
    'search url' => ['https://reelflux.nanika.moe/search?q=ceo', null],
    'empty series slug' => ['/series/', null],
    'zero episode' => ['/series/my-boss/episode-0', null],
    'unexpected trailing segment' => ['/series/my-boss/comments', null],
    'unsupported scheme' => ['ftp://reelflux.nanika.moe/series/my-boss', null],
    'javascript scheme' => ['javascript:alert(1)', null],
]);

it('honors configured api_base_url host in parseSeriesLink', function (): void {
    config(['reelflux.api_base_url' => 'https://staging.reelflux.test']);

    expect(DramaTipClient::parseSeriesLink('https://staging.reelflux.test/series/custom-host-drama/episode-6'))
        ->toBe(['slug' => 'custom-host-drama', 'episode' => 6])
        ->and(DramaTipClient::parseSeriesLink('staging.reelflux.test/series/custom-host-drama'))
        ->toBe(['slug' => 'custom-host-drama', 'episode' => null])
        ->and(DramaTipClient::parseSeriesLink('https://unrelated.test/series/custom-host-drama'))
        ->toBeNull();
});

it('ignores refreshAfter when refresh flag is false or omitted', function (): void {
    $past = time() - 300;
    $streamUrl = 'https://cdn.example.com/unsigned/ep1.m3u8';

    Http::fake([
        'https://www.dramatip.net/api/episode-source/no-refresh/1?lang=en' => Http::response([
            'descriptor' => [
                'source' => 'ReelShort',
                'chain' => [
                    [
                        'enc' => encryptDramaTipPayload($streamUrl),
                        'type' => 'hls',
                        'refresh' => false,
                        'refreshAfter' => $past,
                    ],
                ],
            ],
        ], 200),
    ]);

    $client = new DramaTipClient;
    $playData = $client->getEpisodePlayData('no-refresh', 1, false);

    expect($playData['url'])->toBe($streamUrl)
        ->and($playData['expiresAt'])->toBeNull()
        ->and($client->lastError())->toBeNull();

    // Subsequent call hits cache without triggering refresh=1 because expiresAt is null.
    expect($client->getEpisodePlayData('no-refresh', 1, false))->toBe($playData);
    Http::assertSentCount(1);
});

it('records lastError when every upstream host fails and clears it on success or legitimate empty results', function (): void {
    Http::fake([
        'https://www.dramatip.net/series' => Http::response('Down', 503),
        'https://www.dramaexpress.net/series' => Http::response('Down', 502),
        'https://www.dramatip.net/search?q=failing' => Http::response('Blocked', 403),
        'https://www.dramaexpress.net/search?q=failing' => Http::response('Blocked', 429),
        'https://www.dramatip.net/search?q=empty-legit' => Http::response('<html><div>No results found</div></html>', 200),
        'https://www.dramatip.net/series/page/99' => Http::response('<html>NEXT_HTTP_ERROR_FALLBACK;404</html>', 200),
        'https://www.dramaexpress.net/series/page/99' => Http::response('<html>NEXT_HTTP_ERROR_FALLBACK;404</html>', 200),
    ]);

    $client = new DramaTipClient;

    expect($client->listSeries(1, ''))->toBe([])
        ->and($client->lastError())->toBeString()->toContain('502');

    expect($client->searchSeries('failing'))->toBe([])
        ->and($client->lastError())->toBeString()->toContain('429');

    // Legitimate empty search clears lastError.
    expect($client->searchSeries('empty-legit'))->toBe([])
        ->and($client->lastError())->toBeNull();

    // Legitimate end-of-catalog missing page keeps lastError null.
    expect($client->listSeries(99, ''))->toBe([])
        ->and($client->lastError())->toBeNull();
});

it('parses optional synopsis on catalog cards when present in article markup or flight chunks', function (): void {
    $flightChunk = json_encode(
        '{"slug":"flight-drama","description":"A hidden heir returns to reclaim the family conglomerate."}',
        JSON_UNESCAPED_SLASHES,
    );

    $html = <<<HTML
    <html>
      <body>
        <article>
          <a href="/series/card-with-synopsis">
            <img src="https://img.example.cdn/a.jpg" alt="Card With Synopsis" />
            <h3>Card With Synopsis</h3>
          </a>
          <p class="line-clamp-2">Betrayed on her wedding day &amp; reborn ten years earlier.</p>
          <span>EP 60</span>
        </article>
        <article>
          <a href="/series/flight-drama">
            <img src="https://img.example.cdn/b.jpg" alt="Flight Drama" />
            <h3>Flight Drama</h3>
          </a>
          <span>EP 45</span>
        </article>
        <script>self.__next_f.push([1,{$flightChunk}])</script>
      </body>
    </html>
    HTML;

    Http::fake([
        'https://www.dramatip.net/series' => Http::response($html, 200),
    ]);

    $client = new DramaTipClient;
    $items = $client->listSeries(1, '');

    expect($items)->toHaveCount(2)
        ->and($items[0]['synopsis'] ?? null)->toBe('Betrayed on her wedding day & reborn ten years earlier.')
        ->and($items[1]['synopsis'] ?? null)->toBe('A hidden heir returns to reclaim the family conglomerate.');
});

it('parses series detail pages with 250KB single Next.js flight chunks without PCRE JIT stack exhaustion', function (): void {
    $padding = str_repeat('a', 240_000);
    $episodes = [];
    for ($i = 1; $i <= 63; $i++) {
        $episodes[] = ['serial_number' => $i, 'qualities' => []];
    }

    $flightPayload = json_encode([
        'padding' => $padding,
        'title' => 'The Bastard Who Made Kings Kneel',
        'currentSerial' => 1,
        'episodes' => $episodes,
        'bookId' => 'lJ5wmFC1i9',
        'slug' => 'the-bastard-who-made-kings-kneel',
        'poster' => 'https://img.example.cdn/bastard.jpg',
        'sourceFirst' => ['source' => 'MyDramaWave'],
    ], JSON_UNESCAPED_SLASHES);

    $flightLiteral = json_encode($flightPayload, JSON_UNESCAPED_SLASHES);
    $html = "<html><body><script>self.__next_f.push([1,{$flightLiteral}])</script></body></html>";

    Http::fake([
        'https://www.dramatip.net/series/the-bastard-who-made-kings-kneel' => Http::response($html, 200),
    ]);

    $client = new DramaTipClient;
    $detail = $client->getSeries('the-bastard-who-made-kings-kneel');

    expect($detail)->not->toBeNull()
        ->and($detail['bookId'])->toBe('lJ5wmFC1i9')
        ->and($detail['title'])->toBe('The Bastard Who Made Kings Kneel')
        ->and($detail['episodesCount'])->toBe(63)
        ->and($detail['source'])->toBe('MyDramaWave')
        ->and($client->lastError())->toBeNull();
});
