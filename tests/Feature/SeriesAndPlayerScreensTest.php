<?php

use App\Models\AppSetting;
use App\Models\WatchHistory;
use App\NativeComponents\PlayerScreen;
use App\Services\DramaTipClient;
use App\Services\ReelfluxSyncClient;
use App\Services\StreamOrchestratorService;
use App\Services\WatchHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Native\Mobile\AsyncTask;
use Native\Mobile\Edge\TailwindParser;
use Native\Mobile\Testing\Native;
use NativePHP\MediaPlayer\Events\PlaybackEnded;
use NativePHP\MediaPlayer\Events\PlaybackError;
use NativePHP\MediaPlayer\Events\PresentedPlayerClosed;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'reelflux.api_base_url' => 'https://reelflux.nanika.moe',
        'reelflux.discord_url' => 'https://discord.gg/R5xtRUZyK7',
        'reelflux.playback_speeds' => [1.0, 1.25, 1.5, 2.0],
        'reelflux.report_reasons' => [
            'wrong-content' => 'Wrong show or episode',
            'broken-playback' => 'Stops or does not play',
            'bad-audio-subs' => 'No sound or wrong subtitles',
            'other' => 'Other',
        ],
    ]);

    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_766_650_000));
    AsyncTask::fake();
    Native::fakeBridge();
});

afterEach(function (): void {
    AsyncTask::clearFake();
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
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
function makeSeriesFixture(string $slug, int $episodesCount = 10, array $overrides = []): array
{
    $episodes = [];

    for ($number = 1; $number <= $episodesCount; $number++) {
        $episodes[] = [
            'number' => $number,
            'serial' => $number,
            'title' => "Episode {$number}",
            'locked' => false,
        ];
    }

    return array_merge([
        'slug' => $slug,
        'bookId' => 'book_9001',
        'title' => 'Midnight Heir',
        'poster' => 'https://cdn.example.com/posters/midnight-heir.jpg',
        'synopsis' => 'After ten years in exile, a forgotten heiress returns to reclaim her family empire and expose the conspiracy behind her fall.',
        'episodesCount' => $episodesCount,
        'rating' => 9.2,
        'language' => 'English',
        'source' => 'DramaBox',
        'genres' => ['Revenge', 'Romance', 'CEO & Billionaire'],
        'episodes' => $episodes,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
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
 * }
 */
function makeResolvedStreamFixture(string $url, array $overrides = []): array
{
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: 'cdn.example.com'));

    return array_merge([
        'url' => $url,
        'rawUrl' => $url,
        'format' => 'hls',
        'via' => 'DramaTip',
        'host' => $host,
        'source' => 'DramaBox',
        'headers' => [
            'User-Agent' => 'ReelfluxTest/1.0',
            'Referer' => 'https://dramatip.net/',
        ],
        'expiresAt' => Carbon::now()->addHour()->getTimestamp(),
        'loopbackConfig' => null,
        'chain' => [
            [
                'url' => $url,
                'via' => 'DramaTip',
                'format' => 'hls',
                'source' => 'DramaBox',
                'host' => $host,
                'headers' => [],
            ],
        ],
        'candidatesCount' => 1,
        'candidateIndex' => 0,
    ], $overrides);
}

/**
 * @param  array<string, array<string, mixed>>  $seriesBySlug
 */
function bindFakeDramaTipSeries(array $seriesBySlug): void
{
    $client = Mockery::mock(DramaTipClient::class);
    $client->shouldReceive('getSeries')
        ->andReturnUsing(static fn (string $slug): ?array => $seriesBySlug[$slug] ?? null);

    app()->instance(DramaTipClient::class, $client);
}

/**
 * @param  callable(array<string, mixed>, int, bool, int): ?array<string, mixed>  $resolver
 */
function bindFakeStreamResolver(callable $resolver): void
{
    $service = Mockery::mock(StreamOrchestratorService::class);
    $service->shouldReceive('resolveEpisodeStream')
        ->andReturnUsing($resolver);

    app()->instance(StreamOrchestratorService::class, $service);
}

it('renders SeriesScreen metadata, expandable synopsis, and watched progress', function (): void {
    $series = makeSeriesFixture('midnight-heir', 24);
    bindFakeDramaTipSeries(['midnight-heir' => $series]);

    WatchHistory::query()->create([
        'slug' => 'midnight-heir',
        'title' => $series['title'],
        'poster' => $series['poster'],
        'episode_number' => 7,
        'episodes_count' => 24,
        'watched' => [1, 2, 3, 4, 5, 6],
        'resume_seconds' => 32,
        'deleted' => false,
        'dirty' => false,
        'synced' => false,
        'updated_at_ms' => Carbon::now()->getTimestampMs(),
    ]);

    app(WatchHistoryService::class)->markDiscordPromptAnswer('later');

    $screen = Native::visit('/series/midnight-heir')
        ->assertSee('SERIES')
        ->assertSee('24 eps')
        ->assertSee('9.2')
        ->assertSee('DramaBox')
        ->assertSee('English')
        ->assertSee('Midnight Heir')
        ->assertSee('Revenge')
        ->assertSee('Romance')
        ->assertSee('CEO & Billionaire')
        ->assertSee('6 of 24 watched')
        ->assertSee('25%')
        ->assertSee('Continue EP 7')
        ->assertSee('EP 7')
        ->assertDontSee('1–100')
        ->assertSet('synopsisExpanded', false)
        ->assertSee('Show more')
        ->assertDontSee('Show less')
        ->assertElement('progress_bar', fn (array $node): bool => abs((float) ($node['props']['value'] ?? 0) - 0.25) < 0.001)
        ->assertElement('text', fn (array $node): bool => ($node['props']['text'] ?? null) === $series['synopsis']
            && (int) ($node['props']['max_lines'] ?? 0) === 3);

    $screen->tap('toggle-synopsis')
        ->assertSet('synopsisExpanded', true)
        ->assertSee('Show less')
        ->assertDontSee('Show more')
        ->assertElement('text', fn (array $node): bool => ($node['props']['text'] ?? null) === $series['synopsis']
            && ! isset($node['props']['max_lines']));

    $screen->tap('toggle-synopsis')
        ->assertSet('synopsisExpanded', false)
        ->assertSee('Show more')
        ->assertDontSee('Show less');
});

it('renders 100-episode range tabs defaulting to the current episode range and navigates to the episode player', function (): void {
    $series = makeSeriesFixture('empress-return', 140, [
        'title' => 'Empress Return',
    ]);
    bindFakeDramaTipSeries(['empress-return' => $series]);

    WatchHistory::query()->create([
        'slug' => 'empress-return',
        'title' => $series['title'],
        'poster' => $series['poster'],
        'episode_number' => 115,
        'episodes_count' => 140,
        'watched' => [1, 2, 114],
        'resume_seconds' => 18,
        'deleted' => false,
        'dirty' => false,
        'synced' => false,
        'updated_at_ms' => Carbon::now()->getTimestampMs(),
    ]);

    app(WatchHistoryService::class)->markDiscordPromptAnswer('later');

    $screen = Native::visit('/series/empress-return')
        ->assertSee('140 eps')
        ->assertSee('3 of 140 watched')
        ->assertSee('Continue EP 115')
        ->assertSee('1–100')
        ->assertSee('101–140')
        ->assertSet('selectedRangeIndex', 1)
        ->assertElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 115, playing')
        ->assertElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 140')
        ->assertMissingElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 1, watched');

    $screen->tap('range-0')
        ->assertSet('selectedRangeIndex', 0)
        ->assertElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 1, watched')
        ->assertElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 100')
        ->assertMissingElement('pressable', fn (array $node): bool => ($node['props']['a11y_label'] ?? null) === 'Episode 115, playing');

    $screen->tap('episode-12')
        ->assertNavigatedTo('/watch/empress-return/12');

    Native::visit('/series/empress-return')
        ->assertSet('selectedRangeIndex', 1)
        ->tap('episode-115')
        ->assertNavigatedTo('/watch/empress-return/115');
});

it('handles SeriesScreen Discord prompt gating on watched history, Maybe later, and Join Discord actions', function (): void {
    $series = makeSeriesFixture('midnight-heir', 12);
    bindFakeDramaTipSeries(['midnight-heir' => $series]);

    // First-time cold visit (no WatchHistory yet) must not pop the Discord sheet.
    $coldScreen = Native::visit('/series/midnight-heir')
        ->assertSee('0 of 12 watched')
        ->assertSee('0%')
        ->assertSee('Play Episode 1')
        ->assertSet('showDiscordSheet', false)
        ->assertElement('bottom_sheet', fn (array $node): bool => ($node['props']['visible'] ?? true) === false
            && ($node['props']['title'] ?? null) === 'Join us on Discord');

    // After watching Episode 1 and returning (onResume) or reopening Series, the Discord prompt appears naturally.
    WatchHistory::query()->create([
        'slug' => 'midnight-heir',
        'title' => $series['title'],
        'poster' => $series['poster'],
        'episode_number' => 1,
        'episodes_count' => 12,
        'watched' => [1],
        'resume_seconds' => 24,
        'deleted' => false,
        'dirty' => false,
        'synced' => false,
        'updated_at_ms' => Carbon::now()->getTimestampMs(),
    ]);

    $coldScreen->instance()->onResume();
    expect($coldScreen->instance()->showDiscordSheet)->toBeTrue();

    $screen = Native::visit('/series/midnight-heir')
        ->assertSee('1 of 12 watched')
        ->assertSee('Continue EP 1')
        ->assertSet('showDiscordSheet', true)
        ->assertSee('Join Discord')
        ->assertSee('Maybe later')
        ->assertElement('bottom_sheet', fn (array $node): bool => ($node['props']['visible'] ?? false) === true
            && ($node['props']['title'] ?? null) === 'Join us on Discord');

    $screen->tap('discord-later')
        ->assertSet('showDiscordSheet', false)
        ->assertNativeNotCalled('Browser.Open')
        ->assertElement('bottom_sheet', fn (array $node): bool => ($node['props']['visible'] ?? true) === false
            && ($node['props']['title'] ?? null) === 'Join us on Discord');

    expect(AppSetting::getValue(WatchHistoryService::SETTING_DISCORD_ANSWER))->toBe('later');
    expect(app(WatchHistoryService::class)->shouldPromptDiscord())->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addDays(14));

    $reopened = Native::visit('/series/midnight-heir')
        ->assertSet('showDiscordSheet', true);

    $reopened->tap('discord-join')
        ->assertSet('showDiscordSheet', false)
        ->assertNativeCalled('Browser.Open', fn (array $params): bool => ($params['url'] ?? null) === 'https://discord.gg/R5xtRUZyK7');

    expect(AppSetting::getValue(WatchHistoryService::SETTING_DISCORD_ANSWER))->toBe('joined');
    expect(app(WatchHistoryService::class)->shouldPromptDiscord())->toBeFalse();
});

it('renders PlayerScreen video_player node with expected props and supports Tap to unmute', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $streamUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';
    $expectedHeaders = [
        'User-Agent' => 'ReelfluxTest/1.0',
        'Referer' => 'https://dramatip.net/',
    ];

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl, [
        'headers' => $expectedHeaders,
    ]));

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('slug', 'midnight-heir')
        ->assertSet('episodeNumber', 2)
        ->assertSet('muted', false)
        ->assertDontSee('Tap to unmute')
        ->assertElement('video_player', function (array $node) use ($streamUrl, $expectedHeaders): bool {
            $props = $node['props'] ?? [];
            $decodedHeaders = is_string($props['headers'] ?? null)
                ? json_decode($props['headers'], true)
                : null;

            return ($props['src'] ?? null) === $streamUrl
                && $decodedHeaders === $expectedHeaders
                && abs((float) ($props['rate'] ?? 0) - 1.0) < 0.001
                && ! array_key_exists('pip', $props)
                && ($props['controls'] ?? null) === false
                && ($props['autoplay'] ?? null) === true
                && ($props['muted'] ?? null) === false;
        });

    $screen->tap('btn-mute-toggle')
        ->assertSet('muted', true)
        ->assertSee('Tap to unmute')
        ->assertNativeCalled('MediaPlayer.SetVolume', fn (array $params): bool => (float) ($params['volume'] ?? 1.0) === 0.0)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['muted'] ?? false) === true);

    $screen->tap('Tap to unmute')
        ->assertSet('muted', false)
        ->assertDontSee('Tap to unmute')
        ->assertNativeCalled('MediaPlayer.SetVolume', fn (array $params): bool => (float) ($params['volume'] ?? 0.0) === 1.0)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['muted'] ?? true) === false);
});

it('persists playback speed 1.5x to AppSetting and calls MediaPlayer.SetRate', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $streamUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl));

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('playbackRate', 1.0)
        ->assertSee('1×')
        ->tap('btn-speed')
        ->assertSet('playbackRate', 1.25)
        ->assertSee('1.25×')
        ->tap('btn-speed')
        ->assertSet('playbackRate', 1.5)
        ->assertSee('1.5×')
        ->assertNativeCalled('MediaPlayer.SetRate', fn (array $params): bool => abs((float) ($params['rate'] ?? 0) - 1.5) < 0.001)
        ->assertElement('video_player', fn (array $node): bool => abs((float) ($node['props']['rate'] ?? 0) - 1.5) < 0.001);

    expect(AppSetting::getValue(PlayerScreen::SETTING_PLAYBACK_RATE))->toBe('1.5');

    $reopened = Native::visit('/watch/midnight-heir/2')
        ->assertSet('playbackRate', 1.5)
        ->assertSee('1.5×')
        ->assertElement('video_player', fn (array $node): bool => abs((float) ($node['props']['rate'] ?? 0) - 1.5) < 0.001);

    $reopened->instance()->setSpeed(2.0);
    expect($reopened->instance()->playbackRate)->toBe(2.0);
    expect(AppSetting::getValue(PlayerScreen::SETTING_PLAYBACK_RATE))->toBe('2');
});

it('advances to episode + 1 on PlaybackEnded when Auto-next is enabled and marks watched in WatchHistory', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (array $s, int $episodeNumber): array => makeResolvedStreamFixture(
        "https://cdn-1.example.com/midnight-heir/ep{$episodeNumber}.m3u8",
    ));

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('episodeNumber', 2)
        ->assertSet('autoNext', true)
        ->emitNative(PlaybackEnded::class, [
            'source' => 'https://cdn-1.example.com/midnight-heir/ep2.m3u8',
        ])
        ->assertSet('episodeNumber', 3)
        ->assertSet('streamUrl', 'https://cdn-1.example.com/midnight-heir/ep3.m3u8')
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === 'https://cdn-1.example.com/midnight-heir/ep3.m3u8');

    $history = WatchHistory::query()->where('slug', 'midnight-heir')->first();
    expect($history)->not->toBeNull();
    expect($history->watched)->toContain(2);
    expect($history->episode_number)->toBe(3);

    $screen->toggle('autoNext', false)
        ->assertSet('autoNext', false)
        ->emitNative(PlaybackEnded::class, [
            'source' => 'https://cdn-1.example.com/midnight-heir/ep3.m3u8',
        ])
        ->assertSet('episodeNumber', 3)
        ->assertSet('playerState', 'paused');

    expect(AppSetting::getValue(PlayerScreen::SETTING_AUTO_NEXT))->toBe('0');

    $history->refresh();
    expect($history->watched)->toBe([2, 3]);
});

it('seeks backward 10s and forward 10s via MediaPlayer.Seek', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $streamUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl));

    Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 35.0,
        duration: 120.0,
        source: $streamUrl,
    );

    $screen = Native::visit('/watch/midnight-heir/2')
        ->firePolls()
        ->assertSet('positionSeconds', 35.0)
        ->assertSet('durationSeconds', 120.0);

    $screen->tap('btn-seek-back')
        ->assertSet('positionSeconds', 25.0)
        ->assertSet('seekBurstSide', 'left')
        ->assertSet('seekBurstSeconds', 10)
        ->assertSee('-10s')
        ->assertNativeCalled('MediaPlayer.Seek', fn (array $params): bool => abs((float) ($params['seconds'] ?? -1) - 25.0) < 0.001);

    $screen->tap('btn-seek-forward')
        ->assertSet('positionSeconds', 35.0)
        ->assertSet('seekBurstSide', 'right')
        ->assertSet('seekBurstSeconds', 10)
        ->assertSee('+10s')
        ->assertNativeCalled('MediaPlayer.Seek', fn (array $params): bool => abs((float) ($params['seconds'] ?? -1) - 35.0) < 0.001);
});

it('auto-refreshes once, fails over to mirror on PlaybackError, and recovers from all-failed overlay via Fetch fresh URL', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $candidate0Url = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';
    $autoFreshUrl = 'https://cdn-auto-fresh.example.com/midnight-heir/ep2.m3u8';
    $candidate1Url = 'https://cdn-2.example.com/midnight-heir/ep2.m3u8';
    $manualFreshUrl = 'https://cdn-manual-fresh.example.com/midnight-heir/ep2.m3u8';
    $refreshCalls = 0;

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use ($candidate0Url, $autoFreshUrl, $candidate1Url, $manualFreshUrl, &$refreshCalls): array {
        if ($refresh) {
            $refreshCalls++;

            if ($refreshCalls === 1) {
                return makeResolvedStreamFixture($autoFreshUrl, [
                    'via' => 'DramaTipAutoFresh',
                    'candidateIndex' => 0,
                    'candidatesCount' => 2,
                ]);
            }

            return makeResolvedStreamFixture($manualFreshUrl, [
                'via' => 'DramaTipFresh',
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        if ($candidateIndex === 0) {
            return makeResolvedStreamFixture($candidate0Url, [
                'via' => 'DramaTip',
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        return makeResolvedStreamFixture($candidate1Url, [
            'via' => 'MirrorB',
            'candidateIndex' => 1,
            'candidatesCount' => 2,
        ]);
    });

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('candidateIndex', 0)
        ->assertSet('autoRefreshedCurrentEpisode', false)
        ->assertSet('streamUrl', $candidate0Url)
        ->assertSet('streamVia', 'DramaTip')
        ->assertSet('hasError', false);

    $screen->emitNative(PlaybackError::class, [
        'source' => 'https://unrelated.example.com/other.m3u8',
        'message' => 'Ignored stale error',
    ])
        ->assertSet('candidateIndex', 0)
        ->assertSet('autoRefreshedCurrentEpisode', false)
        ->assertSet('streamUrl', $candidate0Url);

    // First failure on primary triggers one automatic uncached refresh first.
    $screen->emitNative(PlaybackError::class, [
        'source' => $candidate0Url,
        'message' => 'HTTP 403',
    ])
        ->assertSet('candidateIndex', 0)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('streamUrl', $autoFreshUrl)
        ->assertSet('streamVia', 'DramaTipAutoFresh')
        ->assertSet('hasError', false)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $autoFreshUrl);

    expect($refreshCalls)->toBe(1);

    // If the auto-refreshed primary also fails, fail over to candidate 1 (mirror).
    $screen->emitNative(PlaybackError::class, [
        'source' => $autoFreshUrl,
        'message' => 'HTTP 502',
    ])
        ->assertSet('candidateIndex', 1)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('streamUrl', $candidate1Url)
        ->assertSet('streamVia', 'MirrorB')
        ->assertSet('hasError', false)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $candidate1Url);

    // Once all mirrors are exhausted, show the recovery overlay and report telemetry.
    $screen->emitNative(PlaybackError::class, [
        'source' => $candidate1Url,
        'message' => 'Connection timed out',
    ])
        ->assertSet('hasError', true)
        ->assertSet('playerState', 'idle')
        ->assertSee('Stream failed or expired')
        ->assertSee('Last mirror: MirrorB')
        ->assertSee('Fetch fresh URL')
        ->assertMissingElement('video_player');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://reelflux.nanika.moe/api/playback-failure'
            && ($request->data()['stage'] ?? null) === 'chain'
            && ($request->data()['refreshed'] ?? false) === true
            && count($request->data()['attempts'] ?? []) === 3;
    });

    // Manual Fetch fresh URL resets autoRefreshedCurrentEpisode and recovers.
    $screen->tap('btn-refresh-stream')
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', false)
        ->assertSet('playerState', 'playing')
        ->assertSet('candidateIndex', 0)
        ->assertSet('streamUrl', $manualFreshUrl)
        ->assertSet('streamVia', 'DramaTipFresh')
        ->assertNativeCalled('MediaPlayer.Stop')
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $manualFreshUrl);

    expect($refreshCalls)->toBe(2);
});

it('auto-refreshes expired stream once during poll, tries mirrors when refresh is also expired, and recovers with Fetch fresh URL', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $initialUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8?exp=short';
    $autoFreshUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8?exp=auto-fresh';
    $expiredMirrorUrl = 'https://cdn-2.example.com/midnight-heir/ep2.m3u8?exp=mirror-expired';
    $recoveredUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8?exp=recovered';
    $upstreamRecovered = false;
    $refreshCalls = 0;

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use (
        $initialUrl,
        $autoFreshUrl,
        $expiredMirrorUrl,
        $recoveredUrl,
        &$upstreamRecovered,
        &$refreshCalls,
    ): array {
        if ($refresh) {
            $refreshCalls++;

            if ($upstreamRecovered) {
                return makeResolvedStreamFixture($recoveredUrl, [
                    'via' => 'DramaTipRecovered',
                    'expiresAt' => Carbon::now()->addHour()->getTimestamp(),
                    'candidateIndex' => 0,
                    'candidatesCount' => 2,
                ]);
            }

            return makeResolvedStreamFixture($autoFreshUrl, [
                'via' => 'DramaTipAutoFresh',
                'expiresAt' => Carbon::now()->addSeconds(60)->getTimestamp(),
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        if ($candidateIndex === 0) {
            return makeResolvedStreamFixture($initialUrl, [
                'via' => 'DramaTip',
                'expiresAt' => Carbon::now()->addSeconds(60)->getTimestamp(),
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        return makeResolvedStreamFixture($expiredMirrorUrl, [
            'via' => 'MirrorExpired',
            'expiresAt' => Carbon::now()->subSeconds(10)->getTimestamp(),
            'candidateIndex' => 1,
            'candidatesCount' => 2,
        ]);
    });

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', false)
        ->assertSet('streamUrl', $initialUrl);

    // Primary expires during poll -> automatically refreshes once seamlessly.
    Carbon::setTestNow(Carbon::now()->addSeconds(120));

    $screen->firePolls()
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('playerState', 'playing')
        ->assertSet('streamUrl', $autoFreshUrl)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $autoFreshUrl);

    expect($refreshCalls)->toBe(1);

    // Refreshed primary later expires too, and mirror is also expired -> show recovery overlay.
    Carbon::setTestNow(Carbon::now()->addSeconds(120));

    $screen->firePolls()
        ->assertSet('hasError', true)
        ->assertSet('playerState', 'idle')
        ->assertNativeCalled('MediaPlayer.Pause')
        ->assertSee('Stream failed or expired')
        ->assertSee('The signed URL no longer works. Fetch a fresh one to keep watching.')
        ->assertSee('Fetch fresh URL')
        ->assertMissingElement('video_player');

    // Upstream recovers -> user taps Fetch fresh URL and playback resumes cleanly.
    $upstreamRecovered = true;

    $screen->tap('btn-refresh-stream')
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', false)
        ->assertSet('playerState', 'playing')
        ->assertSet('streamUrl', $recoveredUrl)
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $recoveredUrl);
});

it('handles Picture-in-Picture, Fullscreen MediaPlayer.Present, and PresentedPlayerClosed sync', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $ep2Url = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';
    $ep3Url = 'https://cdn-1.example.com/midnight-heir/ep3.m3u8';
    $streamHeaders = [
        'User-Agent' => 'ReelfluxTest/1.0',
        'Referer' => 'https://dramatip.net/',
    ];

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (array $s, int $ep): array => makeResolvedStreamFixture(
        "https://cdn-1.example.com/midnight-heir/ep{$ep}.m3u8",
        ['headers' => $streamHeaders],
    ));

    Native::fakeBridge()
        ->withPlaybackStatus('playing', position: 24.0, duration: 120.0, source: $ep2Url)
        ->respondTo('MediaPlayer.Present', ['success' => true]);

    $screen = Native::visit('/watch/midnight-heir/2', platform: 'ios')
        ->firePolls()
        ->assertSet('positionSeconds', 24.0);

    $screen->assertMissingElement('pressable', fn (array $node): bool => ($node['props']['ref'] ?? null) === 'btn-pip');

    $screen->tap('btn-fullscreen')
        ->assertSet('presentedFullscreen', true)
        ->assertSet('playerState', 'paused')
        ->assertNativeNotCalled('MediaPlayer.StartPip')
        ->assertNativeCalled('MediaPlayer.Pause')
        ->assertNativeCalled('MediaPlayer.Present', function (array $params) use ($ep2Url, $streamHeaders): bool {
            return ($params['source'] ?? null) === $ep2Url
                && ($params['pip'] ?? false) === false
                && abs((float) ($params['position'] ?? -1) - 24.0) < 0.001
                && abs((float) ($params['rate'] ?? 0) - 1.0) < 0.001
                && ($params['headers'] ?? null) === $streamHeaders;
        });

    $screen->emitNative(PresentedPlayerClosed::class, [
        'source' => $ep2Url,
        'position' => 48.5,
        'duration' => 120.0,
        'finished' => false,
    ])
        ->assertSet('presentedFullscreen', false)
        ->assertSet('positionSeconds', 48.5)
        ->assertSet('durationSeconds', 120.0)
        ->assertSet('playerState', 'paused')
        ->assertNativeCalled('MediaPlayer.Seek', fn (array $params): bool => abs((float) ($params['seconds'] ?? -1) - 48.5) < 0.001);

    $history = WatchHistory::query()->where('slug', 'midnight-heir')->first();
    expect($history)->not->toBeNull();
    expect($history->resume_seconds)->toBe(48);
    expect($history->watched)->toContain(2);

    $screen->tap('btn-fullscreen')
        ->assertSet('presentedFullscreen', true)
        ->assertNativeCalled('MediaPlayer.Present', fn (array $params): bool => ($params['source'] ?? null) === $ep2Url
            && ($params['pip'] ?? false) === false
            && abs((float) ($params['position'] ?? -1) - 48.5) < 0.001);

    $screen->emitNative(PresentedPlayerClosed::class, [
        'source' => $ep2Url,
        'position' => 120.0,
        'duration' => 120.0,
        'finished' => true,
    ])
        ->assertSet('presentedFullscreen', false)
        ->assertSet('episodeNumber', 3)
        ->assertSet('streamUrl', $ep3Url);
});

it('submits the 4-reason Report a problem form and displays the confirmation message', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-report' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $streamUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl, [
        'via' => 'DramaTip',
        'host' => 'cdn-1.example.com',
        'source' => 'DramaBox',
    ]));

    $screen = Native::visit('/watch/midnight-heir/2')
        ->tap('btn-report')
        ->assertSet('reportSheetOpen', true)
        ->assertSee('What is wrong with Episode 2?')
        ->assertSee('Wrong show or episode')
        ->assertSee('Stops or does not play')
        ->assertSee('No sound or wrong subtitles')
        ->assertSee('Other')
        ->assertSee('Select a reason above to send report')
        ->assertElement('button', fn (array $node): bool => ($node['props']['label'] ?? null) === 'Send report'
            && ($node['props']['disabled'] ?? false) === true);

    $screen->tap('Stops or does not play')
        ->assertSet('reportReason', 'broken-playback')
        ->assertDontSee('Select a reason above to send report')
        ->assertElement('button', fn (array $node): bool => ($node['props']['label'] ?? null) === 'Send report'
            && ($node['props']['disabled'] ?? false) === false)
        ->input('report-note-input', 'Video freezes at 0:20')
        ->assertSet('reportNote', 'Video freezes at 0:20')
        ->assertSee('21/300')
        ->tap('btn-submit-report')
        ->assertSet('reportSubmitted', true)
        ->assertSet('reportNote', '')
        ->assertSee('Thanks. We got your report for Episode 2.')
        ->assertNativeCalled('Dialog.Toast', fn (array $params): bool => ($params['message'] ?? null) === 'Thanks. We got your report for Episode 2.');

    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== 'https://reelflux.nanika.moe/api/playback-report') {
            return false;
        }

        $data = $request->data();

        return ($data['slug'] ?? null) === 'midnight-heir'
            && ($data['bookId'] ?? null) === 'book_9001'
            && ($data['episode'] ?? null) === 2
            && ($data['serial'] ?? null) === 2
            && ($data['reason'] ?? null) === 'stops'
            && ($data['note'] ?? null) === 'Video freezes at 0:20'
            && ($data['source'] ?? null) === 'DramaBox'
            && ($data['host'] ?? null) === 'cdn-1.example.com'
            && ($data['via'] ?? null) === 'DramaTip'
            && ($data['status'] ?? null) === 'playing';
    });

    $screen->tap('Done')
        ->assertSet('reportSheetOpen', false);
});

it('preserves playback position across auto-refresh, mirror failover, and Fetch fresh URL without clobbering saved progress', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $candidate0Url = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';
    $autoFreshUrl = 'https://cdn-auto-fresh.example.com/midnight-heir/ep2.m3u8';
    $candidate1Url = 'https://cdn-2.example.com/midnight-heir/ep2.m3u8';
    $freshUrl = 'https://cdn-fresh.example.com/midnight-heir/ep2.m3u8';
    $refreshCalls = 0;

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use ($candidate0Url, $autoFreshUrl, $candidate1Url, $freshUrl, &$refreshCalls): array {
        if ($refresh) {
            $refreshCalls++;

            if ($refreshCalls === 1) {
                return makeResolvedStreamFixture($autoFreshUrl, [
                    'via' => 'DramaTipAutoFresh',
                    'candidateIndex' => 0,
                    'candidatesCount' => 2,
                ]);
            }

            return makeResolvedStreamFixture($freshUrl, [
                'via' => 'DramaTipFresh',
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        if ($candidateIndex === 0) {
            return makeResolvedStreamFixture($candidate0Url, [
                'via' => 'DramaTip',
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        return makeResolvedStreamFixture($candidate1Url, [
            'via' => 'MirrorB',
            'candidateIndex' => 1,
            'candidatesCount' => 2,
        ]);
    });

    $bridge = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 42.0,
        duration: 120.0,
        source: $candidate0Url,
    );

    $screen = Native::visit('/watch/midnight-heir/2')
        ->firePolls()
        ->assertSet('positionSeconds', 42.0);

    // Candidate 0 fails at 42s -> automatic refresh preserves 42s.
    $screen->emitNative(PlaybackError::class, [
        'source' => $candidate0Url,
        'message' => 'HTTP 403',
    ])
        ->assertSet('candidateIndex', 0)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('streamUrl', $autoFreshUrl);

    $bridge->withPlaybackStatus(
        state: 'playing',
        position: 1.0,
        duration: 120.0,
        source: $autoFreshUrl,
    );

    $screen->firePolls()
        ->assertSet('positionSeconds', 42.0)
        ->assertNativeCalled('MediaPlayer.Seek', fn (array $params): bool => abs((float) ($params['seconds'] ?? -1) - 42.0) < 0.001);

    // Auto-refreshed primary fails -> automatic failover to candidate 1 preserves 42s.
    $screen->emitNative(PlaybackError::class, [
        'source' => $autoFreshUrl,
        'message' => 'HTTP 502',
    ])
        ->assertSet('candidateIndex', 1)
        ->assertSet('streamUrl', $candidate1Url);

    // New mirror reports 1s on start; PlayerScreen must seek back to 42s and not save 1s.
    $bridge->withPlaybackStatus(
        state: 'playing',
        position: 1.0,
        duration: 120.0,
        source: $candidate1Url,
    );

    $screen->firePolls()
        ->assertSet('positionSeconds', 42.0)
        ->assertNativeCalled('MediaPlayer.Seek', fn (array $params): bool => abs((float) ($params['seconds'] ?? -1) - 42.0) < 0.001);

    $history = WatchHistory::query()->where('slug', 'midnight-heir')->first();
    expect($history)->not->toBeNull();
    expect($history->resume_seconds)->toBe(42);

    // Candidate 1 fails -> error overlay -> Fetch fresh URL must also restore 42s.
    $screen->emitNative(PlaybackError::class, [
        'source' => $candidate1Url,
        'message' => 'Timeout',
    ])
        ->assertSet('hasError', true)
        ->tap('btn-refresh-stream')
        ->assertSet('hasError', false)
        ->assertSet('streamUrl', $freshUrl);

    $bridge->withPlaybackStatus(
        state: 'playing',
        position: 0.5,
        duration: 120.0,
        source: $freshUrl,
    );

    $screen->firePolls()
        ->assertSet('positionSeconds', 42.0);

    $history->refresh();
    expect($history->resume_seconds)->toBe(42);
});

it('keeps actively playing stream alive past expiry skew and silently fails over expired initial candidates when another mirror is valid', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $expiredUrl = 'https://cdn-1.example.com/midnight-heir/ep2-expired.m3u8';
    $validMirrorUrl = 'https://cdn-2.example.com/midnight-heir/ep2-valid.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use ($expiredUrl, $validMirrorUrl): array {
        if ($candidateIndex === 0) {
            return makeResolvedStreamFixture($expiredUrl, [
                'via' => 'DramaTip',
                'expiresAt' => Carbon::now()->subSeconds(5)->getTimestamp(),
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        return makeResolvedStreamFixture($validMirrorUrl, [
            'via' => 'MirrorValid',
            'expiresAt' => Carbon::now()->addSeconds(60)->getTimestamp(),
            'candidateIndex' => 1,
            'candidatesCount' => 2,
        ]);
    });

    $bridge = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 15.0,
        duration: 120.0,
        source: $validMirrorUrl,
    );

    // Silent refresh + silent failover to valid candidate 1 without showing error overlay.
    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('hasError', false)
        ->assertSet('candidateIndex', 1)
        ->assertSet('streamUrl', $validMirrorUrl)
        ->assertSet('streamVia', 'MirrorValid');

    // Advance time into the 30s expiry skew window while actively playing and progressing.
    Carbon::setTestNow(Carbon::now()->addSeconds(45));
    $bridge->withPlaybackStatus(state: 'playing', position: 16.0, duration: 120.0, source: $validMirrorUrl);

    $screen->firePolls()
        ->assertSet('hasError', false)
        ->assertSet('playerState', 'playing')
        ->assertNativeNotCalled('MediaPlayer.Pause');

    // Continue playing past expiresAt while position advances.
    Carbon::setTestNow(Carbon::now()->addSeconds(30));
    $bridge->withPlaybackStatus(state: 'playing', position: 20.0, duration: 120.0, source: $validMirrorUrl);

    $screen->firePolls()
        ->assertSet('hasError', false)
        ->assertSet('playerState', 'playing')
        ->assertNativeNotCalled('MediaPlayer.Pause');

    // If playback stalls for 3 consecutive polls after expiry, trigger expiry recovery.
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $screen->firePolls()->assertSet('hasError', false);
    $screen->firePolls()->assertSet('hasError', false);
    $screen->firePolls()
        ->assertSet('hasError', true)
        ->assertNativeCalled('MediaPlayer.Pause')
        ->assertSee('Stream failed or expired');
});

it('keeps 5-second progress ticks local without blocking remote pushes and deduplicates pushes on auto-next episode switch', function (): void {
    AppSetting::setValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN, Crypt::encryptString('tok_player_sync'));
    AppSetting::setValue(ReelfluxSyncClient::SETTING_USER_JSON, json_encode([
        'id' => 'usr_p1',
        'name' => 'Player Viewer',
        'email' => 'player@example.com',
        'image' => null,
    ], JSON_THROW_ON_ERROR));

    $putCalls = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$putCalls) {
            if ($request->method() === 'PUT') {
                $putCalls++;
                $items = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => now()->getTimestampMs(),
                    ],
                    $request->data()['items'] ?? [],
                );

                return Http::response(['items' => $items], 200);
            }

            return Http::response(['items' => []], 200);
        },
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (array $s, int $ep): array => makeResolvedStreamFixture(
        "https://cdn-1.example.com/midnight-heir/ep{$ep}.m3u8",
    ));

    $bridge = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 10.0,
        duration: 120.0,
        source: 'https://cdn-1.example.com/midnight-heir/ep2.m3u8',
    );

    $screen = Native::visit('/watch/midnight-heir/2')
        ->firePolls()
        ->assertSet('positionSeconds', 10.0);

    // Local SQLite is updated on the 5s tick, with zero remote HTTP pushes.
    $history = WatchHistory::query()->where('slug', 'midnight-heir')->first();
    expect($history)->not->toBeNull();
    expect($history->resume_seconds)->toBe(10);
    expect($putCalls)->toBe(0);

    $bridge->withPlaybackStatus(
        state: 'playing',
        position: 16.0,
        duration: 120.0,
        source: 'https://cdn-1.example.com/midnight-heir/ep2.m3u8',
    );
    $screen->firePolls()->assertSet('positionSeconds', 16.0);
    expect($putCalls)->toBe(0);

    // Episode completion + auto-next to EP 3 sends exactly 1 remote push (not 2-3).
    $screen->emitNative(PlaybackEnded::class, [
        'source' => 'https://cdn-1.example.com/midnight-heir/ep2.m3u8',
    ])
        ->assertSet('episodeNumber', 3);

    expect($putCalls)->toBe(1);
    $history->refresh();
    expect($history->episode_number)->toBe(3);
    expect($history->watched)->toContain(2);
});

it('keeps resume_seconds at 0 when tapping Back after the last episode ends and pushes history asynchronously', function (): void {
    AppSetting::setValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN, Crypt::encryptString('tok_last_ep'));
    AppSetting::setValue(ReelfluxSyncClient::SETTING_USER_JSON, json_encode([
        'id' => 'usr_last',
        'name' => 'Finale Viewer',
        'email' => 'finale@example.com',
        'image' => null,
    ], JSON_THROW_ON_ERROR));

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => Http::response([
            'items' => [
                ['slug' => 'midnight-heir', 'updatedAt' => now()->getTimestampMs()],
            ],
        ], 200),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $ep10Url = 'https://cdn-1.example.com/midnight-heir/ep10.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($ep10Url));

    Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 118.0,
        duration: 120.0,
        source: $ep10Url,
    );

    $async = AsyncTask::fake();

    $screen = Native::visit('/watch/midnight-heir/10')
        ->firePolls()
        ->assertSet('positionSeconds', 118.0)
        ->emitNative(PlaybackEnded::class, ['source' => $ep10Url])
        ->assertSet('episodeNumber', 10)
        ->assertSet('positionSeconds', 0.0)
        ->assertSet('playerState', 'paused');

    $async->assertDispatched();

    $history = WatchHistory::query()->where('slug', 'midnight-heir')->first();
    expect($history)->not->toBeNull();
    expect($history->resume_seconds)->toBe(0);
    expect($history->watched)->toContain(10);

    $screen->tap('btn-back')
        ->assertWentBack();

    $history->refresh();
    expect($history->resume_seconds)->toBe(0);
    expect($history->watched)->toContain(10);
});

it('does not overwrite manual seek or scrub performed before the initial resume poll fires', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $ep2Url = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($ep2Url));

    WatchHistory::query()->create([
        'slug' => 'midnight-heir',
        'title' => $series['title'],
        'poster' => $series['poster'],
        'episode_number' => 2,
        'episodes_count' => 10,
        'watched' => [1, 2],
        'resume_seconds' => 45,
        'deleted' => false,
        'dirty' => false,
        'synced' => false,
        'updated_at_ms' => Carbon::now()->getTimestampMs(),
    ]);

    $bridge = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 56.0,
        duration: 120.0,
        source: $ep2Url,
    );

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('positionSeconds', 45.0)
        ->tap('btn-seek-forward')
        ->assertSet('positionSeconds', 55.0)
        ->firePolls()
        ->assertSet('positionSeconds', 56.0);

    $seekCalls = $bridge->callsTo('MediaPlayer.Seek');
    expect($seekCalls)->toHaveCount(1);
    expect((float) ($seekCalls[0]['params']['seconds'] ?? -1))->toBe(55.0);

    // Also verify scrubTo clears pending initial resume.
    WatchHistory::query()->where('slug', 'midnight-heir')->update(['resume_seconds' => 45]);

    $bridge2 = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 81.0,
        duration: 120.0,
        source: $ep2Url,
    );

    $scrubScreen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('positionSeconds', 45.0);

    $scrubScreen->instance()->scrubTo(80.0);
    $scrubScreen->firePolls()
        ->assertSet('positionSeconds', 81.0);

    $scrubSeeks = array_values(array_filter(
        $bridge2->callsTo('MediaPlayer.Seek'),
        static fn (array $call): bool => abs((float) ($call['params']['seconds'] ?? -1) - 45.0) < 0.001,
    ));
    expect($scrubSeeks)->toBeEmpty();
});

it('falls over to mirror during runtime expiry stall when automatic refresh still returns an expired stream', function (): void {
    $series = makeSeriesFixture('midnight-heir', 10);
    $initialUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8?exp=short';
    $stillExpiredRefreshUrl = 'https://cdn-1.example.com/midnight-heir/ep2.m3u8?exp=still-expired';
    $validMirrorUrl = 'https://cdn-2.example.com/midnight-heir/ep2.m3u8?exp=mirror-valid';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use (
        $initialUrl,
        $stillExpiredRefreshUrl,
        $validMirrorUrl,
    ): array {
        if ($refresh) {
            return makeResolvedStreamFixture($stillExpiredRefreshUrl, [
                'via' => 'DramaTipStillExpired',
                'expiresAt' => Carbon::now()->subSeconds(5)->getTimestamp(),
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        if ($candidateIndex === 0) {
            return makeResolvedStreamFixture($initialUrl, [
                'via' => 'DramaTip',
                'expiresAt' => Carbon::now()->addSeconds(60)->getTimestamp(),
                'candidateIndex' => 0,
                'candidatesCount' => 2,
            ]);
        }

        return makeResolvedStreamFixture($validMirrorUrl, [
            'via' => 'MirrorLive',
            'expiresAt' => Carbon::now()->addHour()->getTimestamp(),
            'candidateIndex' => 1,
            'candidatesCount' => 2,
        ]);
    });

    $bridge = Native::fakeBridge()->withPlaybackStatus(
        state: 'playing',
        position: 20.0,
        duration: 120.0,
        source: $initialUrl,
    );

    $screen = Native::visit('/watch/midnight-heir/2')
        ->firePolls()
        ->assertSet('positionSeconds', 20.0)
        ->assertSet('streamUrl', $initialUrl);

    // Advance past expiry and stall for 3 ticks -> auto-refresh returns expired -> immediately fails over to mirror 1.
    Carbon::setTestNow(Carbon::now()->addSeconds(120));
    $bridge->withPlaybackStatus(state: 'playing', position: 20.0, duration: 120.0, source: $initialUrl);

    $screen->firePolls()->assertSet('streamUrl', $initialUrl);
    $screen->firePolls()->assertSet('streamUrl', $initialUrl);
    $screen->firePolls()
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('candidateIndex', 1)
        ->assertSet('streamUrl', $validMirrorUrl)
        ->assertSet('streamVia', 'MirrorLive');
});

it('skips already-failed shifted candidates after an empty primary refresh and plays the next working mirror', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('midnight-heir', 10);
    $primaryUrl = 'https://cdn-primary.example.com/midnight-heir/ep2.m3u8';
    $mirror0Url = 'https://cdn-mirror-0.example.com/midnight-heir/ep2.m3u8';
    $mirror1Url = 'https://cdn-mirror-1.example.com/midnight-heir/ep2.m3u8';

    bindFakeDramaTipSeries(['midnight-heir' => $series]);
    bindFakeStreamResolver(static function (array $s, int $ep, bool $refresh, int $candidateIndex) use (
        $primaryUrl,
        $mirror0Url,
        $mirror1Url,
    ): array {
        $candidates = $refresh
            ? [
                ['url' => $mirror0Url, 'via' => 'Mirror0'],
                ['url' => $mirror1Url, 'via' => 'Mirror1'],
            ]
            : [
                ['url' => $primaryUrl, 'via' => 'DramaTip'],
                ['url' => $mirror0Url, 'via' => 'Mirror0'],
                ['url' => $mirror1Url, 'via' => 'Mirror1'],
            ];

        $clampedIndex = max(0, min($candidateIndex, count($candidates) - 1));
        $chosen = $candidates[$clampedIndex];

        return makeResolvedStreamFixture($chosen['url'], [
            'via' => $chosen['via'],
            'candidateIndex' => $clampedIndex,
            'candidatesCount' => count($candidates),
        ]);
    });

    $screen = Native::visit('/watch/midnight-heir/2')
        ->assertSet('hasError', false)
        ->assertSet('candidateIndex', 0)
        ->assertSet('streamUrl', $primaryUrl)
        ->assertSet('streamVia', 'DramaTip');

    // Primary fails -> refresh: true returns no primary, so Mirror0 shifts to index 0 and plays.
    $screen->emitNative(PlaybackError::class, [
        'source' => $primaryUrl,
        'message' => 'HTTP 403',
    ])
        ->assertSet('hasError', false)
        ->assertSet('autoRefreshedCurrentEpisode', true)
        ->assertSet('candidateIndex', 0)
        ->assertSet('streamUrl', $mirror0Url)
        ->assertSet('streamVia', 'Mirror0')
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $mirror0Url);

    // Mirror0 fails -> refresh: false restores cached Primary at index 0 and Mirror0 at index 1;
    // PlayerScreen must skip already-failed Primary and Mirror0 and play Mirror1 at index 2.
    $screen->emitNative(PlaybackError::class, [
        'source' => $mirror0Url,
        'message' => 'HTTP 502',
    ])
        ->assertSet('hasError', false)
        ->assertSet('playerState', 'playing')
        ->assertSet('candidateIndex', 2)
        ->assertSet('streamUrl', $mirror1Url)
        ->assertSet('streamVia', 'Mirror1')
        ->assertElement('video_player', fn (array $node): bool => ($node['props']['src'] ?? null) === $mirror1Url);

    // If Mirror1 also fails, all candidates are exhausted and the failure overlay appears once.
    $screen->emitNative(PlaybackError::class, [
        'source' => $mirror1Url,
        'message' => 'Timeout',
    ])
        ->assertSet('hasError', true)
        ->assertSet('playerState', 'idle')
        ->assertSee('Stream failed or expired')
        ->assertSee('Last mirror: Mirror1')
        ->assertMissingElement('video_player');

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://reelflux.nanika.moe/api/playback-failure'
            && ($request->data()['stage'] ?? null) === 'chain'
            && count($request->data()['attempts'] ?? []) === 3;
    });
});

it('maps internal scraper via keys in PlayerScreen HUD while keeping raw streamVia for telemetry and hides Try next mirror when only 1 candidate exists', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-report' => Http::response(null, 204),
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $series = makeSeriesFixture('empress-return', 140);
    $streamUrl = 'https://cdn-1.example.com/empress-return/ep5.mp4';

    bindFakeDramaTipSeries(['empress-return' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl, [
        'format' => 'mp4',
        'via' => 'dramatip.io',
        'candidatesCount' => 1,
        'candidateIndex' => 0,
    ]));

    $screen = Native::visit('/watch/empress-return/5')
        ->assertSet('streamVia', 'dramatip.io')
        ->assertSee('Mirror MP4')
        ->assertDontSee('dramatip.io');

    $player = $screen->instance();
    $viaCases = [
        'dramatip' => 'Primary',
        'dramatip-cdn' => 'Primary CDN',
        'dramatap' => 'DramaTap',
        'hepdrama' => 'HepDrama',
        'dramasecho' => 'Dramasecho',
        'dramatip.io' => 'Mirror MP4',
    ];

    foreach ($viaCases as $rawKey => $friendlyLabel) {
        $player->streamVia = $rawKey;
        expect($player->displayViaLabel())->toBe($friendlyLabel);
    }

    $player->streamVia = 'dramatip.io';

    // Episode drawer shows Current: EP 5 and en-dash range labels.
    $screen->tap('btn-episodes')
        ->assertSet('episodeSheetOpen', true)
        ->assertSee('Current: EP 5')
        ->assertSee('1–100')
        ->assertSee('101–140');

    // Telemetry keeps raw streamVia ('dramatip.io').
    $screen->tap('btn-report')
        ->tap('Wrong show or episode')
        ->tap('btn-submit-report')
        ->assertSet('reportSubmitted', true);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://reelflux.nanika.moe/api/playback-report'
        && ($request->data()['via'] ?? null) === 'dramatip.io');

    // With candidatesCount === 1, error overlay hides Try next mirror.
    $screen->emitNative(PlaybackError::class, [
        'source' => $streamUrl,
        'message' => 'HTTP 404',
    ])
        ->assertSet('hasError', true)
        ->assertSee('Fetch fresh URL')
        ->assertDontSee('Try next mirror')
        ->assertMissingElement('button', fn (array $node): bool => ($node['props']['label'] ?? null) === 'Try next mirror');

    // With candidatesCount === 2, error overlay shows Try next mirror.
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl, [
        'via' => 'dramatap',
        'expiresAt' => Carbon::now()->subMinute()->getTimestamp(),
        'candidatesCount' => 2,
        'candidateIndex' => 0,
    ]));

    Native::visit('/watch/empress-return/5')
        ->assertSet('hasError', true)
        ->assertSee('Fetch fresh URL')
        ->assertSee('Try next mirror')
        ->assertElement('button', fn (array $node): bool => ($node['props']['label'] ?? null) === 'Try next mirror');
});

it('maps BCP-47 locale codes, hides Show more on short synopses, and renders 6-column episode rows on SeriesScreen', function (): void {
    $series = makeSeriesFixture('short-synopsis-drama', 14, [
        'title' => 'Short Synopsis Drama',
        'language' => 'en-US',
        'synopsis' => 'A concise vertical drama synopsis under 120 characters.',
    ]);
    bindFakeDramaTipSeries(['short-synopsis-drama' => $series]);

    $screen = Native::visit('/series/short-synopsis-drama')
        ->assertNavTitle('Series')
        ->assertSee('English')
        ->assertDontSee('en-US')
        ->assertSee('A concise vertical drama synopsis under 120 characters.')
        ->assertDontSee('Show more')
        ->assertDontSee('Show less');

    $component = $screen->instance();
    expect($component->formatLanguage('en'))->toBe('English');
    expect($component->formatLanguage('en-GB'))->toBe('English');
    expect($component->formatLanguage('zh'))->toBe('Chinese');
    expect($component->formatLanguage('zh-CN'))->toBe('Chinese');
    expect($component->formatLanguage('zh-Hans'))->toBe('Chinese');
    expect($component->formatLanguage('es'))->toBe('Spanish');
    expect($component->formatLanguage('pt'))->toBe('Portuguese');
    expect($component->formatLanguage('ja'))->toBe('Japanese');
    expect($component->formatLanguage('ko'))->toBe('Korean');
    expect($component->formatLanguage('id'))->toBe('Indonesian');
    expect($component->formatLanguage('th'))->toBe('Thai');

    // 14 episodes chunked at 6 columns = 3 rows (6 + 6 + 2 episodes, padded with 4 spacers on the 3rd row).
    $viewData = $component->render()->getData();
    expect($viewData['episodeRows'])->toHaveCount(3);
    expect($viewData['episodeRows'][0])->toHaveCount(6);
    expect($viewData['episodeRows'][1])->toHaveCount(6);
    expect($viewData['episodeRows'][2])->toHaveCount(2);
});

it('uses only NativePHP EDGE supported Tailwind classes across SeriesScreen and PlayerScreen states', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    config(['app.debug' => true]);
    TailwindParser::clearCache();
    Log::spy();

    $series = makeSeriesFixture('empress-return', 140);
    $streamUrl = 'https://cdn-1.example.com/empress-return/ep2.m3u8';

    bindFakeDramaTipSeries(['empress-return' => $series]);
    bindFakeStreamResolver(static fn (): array => makeResolvedStreamFixture($streamUrl, [
        'candidatesCount' => 2,
    ]));

    WatchHistory::query()->create([
        'slug' => 'empress-return',
        'title' => $series['title'],
        'poster' => $series['poster'],
        'episode_number' => 2,
        'episodes_count' => 140,
        'watched' => [1],
        'resume_seconds' => 12,
        'deleted' => false,
        'dirty' => false,
        'synced' => false,
        'updated_at_ms' => Carbon::now()->getTimestampMs(),
    ]);

    Native::visit('/series/empress-return')
        ->tap('toggle-synopsis');

    $player = Native::visit('/watch/empress-return/2')
        ->tap('btn-mute-toggle')
        ->tap('btn-seek-back')
        ->tap('btn-episodes')
        ->tap('btn-report');

    $player->emitNative(PlaybackError::class, [
        'source' => $streamUrl,
        'message' => 'HTTP 500',
    ]);

    Log::shouldNotHaveReceived('warning');
});
