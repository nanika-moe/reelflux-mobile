<?php

use App\Models\AppSetting;
use App\Models\WatchHistory;
use App\Services\ReelfluxSyncClient;
use App\Services\WatchHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'reelflux.api_base_url' => 'https://reelflux.nanika.moe',
        'reelflux.deeplink_scheme' => 'reelflux',
    ]);
    Carbon::setTestNow(Carbon::createFromTimestampMs(1_766_650_000_000));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function seedSignedInUser(string $token = 'tok_test_123', string $userId = 'user_1'): void
{
    AppSetting::setValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN, Crypt::encryptString($token));
    AppSetting::setValue(ReelfluxSyncClient::SETTING_USER_JSON, json_encode([
        'id' => $userId,
        'name' => 'Vikas',
        'email' => 'vikas@example.com',
        'image' => 'https://example.com/avatar.png',
    ], JSON_THROW_ON_ERROR));
    AppSetting::setValue(ReelfluxSyncClient::SETTING_LAST_USER_ID, $userId);
    AppSetting::setValue(ReelfluxSyncClient::SETTING_LAST_SESSION_CHECK_MS, (string) now()->getTimestampMs());
}

it('deletes locally when signed out and moves to archive when signed in', function (): void {
    $history = app(WatchHistoryService::class);

    $history->recordProgress([
        'slug' => 'local-show',
        'title' => 'Local Show',
        'poster' => 'https://cdn.example.com/local.jpg',
        'episodesCount' => 10,
    ], 2, 12);

    expect($history->getForSeries('local-show'))->not->toBeNull();
    expect($history->getForSeries('local-show')['watched'])->toBe([2]);

    $history->removeOrArchive('local-show', false);

    expect(WatchHistory::query()->where('slug', 'local-show')->exists())->toBeFalse();
    expect($history->listArchive())->toBe([]);

    seedSignedInUser();

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => Http::response([
            'items' => [
                ['slug' => 'cloud-show', 'updatedAt' => 1_766_650_005_000],
            ],
        ], 200),
    ]);

    $history->recordProgress([
        'slug' => 'cloud-show',
        'title' => 'Cloud Show',
        'poster' => 'https://cdn.example.com/cloud.jpg',
        'episodesCount' => 24,
    ], 5, 30);

    $history->removeOrArchive('cloud-show', true);

    $row = WatchHistory::query()->where('slug', 'cloud-show')->first();
    expect($row)->not->toBeNull();
    expect($row->deleted)->toBeTrue();
    expect($row->dirty)->toBeFalse();
    expect($row->synced)->toBeTrue();
    expect($history->getForSeries('cloud-show'))->toBeNull();
    expect($history->continueWatching())->toBe([]);

    Http::assertSent(function (Request $request): bool {
        return $request->method() === 'PUT'
            && $request->url() === 'https://reelflux.nanika.moe/api/history'
            && ($request->data()['items'][0]['deleted'] ?? null) === true
            && ($request->data()['items'][0]['slug'] ?? null) === 'cloud-show';
    });
});

it('only marks episodes watched when markWatched is true or position reaches 5 seconds', function (): void {
    $history = app(WatchHistoryService::class);

    $item = $history->recordProgress([
        'slug' => 'threshold-show',
        'title' => 'Threshold Show',
        'poster' => 'https://cdn.example.com/t.jpg',
        'episodesCount' => 8,
    ], 1, 4);

    expect($item['watched'])->toBe([]);

    $item = $history->recordProgress([
        'slug' => 'threshold-show',
        'title' => 'Threshold Show',
        'poster' => 'https://cdn.example.com/t.jpg',
        'episodesCount' => 8,
    ], 1, 5);

    expect($item['watched'])->toBe([1]);

    $item = $history->recordProgress([
        'slug' => 'threshold-show',
        'title' => 'Threshold Show',
        'poster' => 'https://cdn.example.com/t.jpg',
        'episodesCount' => 8,
    ], 3, 0, true);

    expect($item['watched'])->toBe([1, 3]);
    expect($item['episodeNumber'])->toBe(3);
    expect($item['resumeSeconds'])->toBe(0);
});

it('lists merged archive and restores an archived series', function (): void {
    seedSignedInUser();

    WatchHistory::query()->create([
        'slug' => 'local-archived',
        'title' => 'Local Archived',
        'poster' => 'https://cdn.example.com/la.jpg',
        'episode_number' => 4,
        'episodes_count' => 12,
        'watched' => [1, 2, 3, 4],
        'resume_seconds' => 45,
        'deleted' => true,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => 1_766_650_002_000,
    ]);

    Http::fake([
        'https://reelflux.nanika.moe/api/history/archive' => Http::response([
            'items' => [
                [
                    'slug' => 'remote-archived',
                    'title' => 'Remote Archived',
                    'poster' => 'https://cdn.example.com/ra.jpg',
                    'episodeNumber' => 7,
                    'episodesCount' => 20,
                    'archivedAt' => 1_766_650_010_000,
                ],
                [
                    'slug' => 'local-archived',
                    'title' => 'Local Archived',
                    'poster' => 'https://cdn.example.com/la.jpg',
                    'episodeNumber' => 4,
                    'episodesCount' => 12,
                    'archivedAt' => 1_766_650_001_000,
                ],
            ],
        ], 200),
        'https://reelflux.nanika.moe/api/history' => function (Request $request) {
            if ($request->method() === 'PUT') {
                return Http::response([
                    'items' => [
                        ['slug' => 'local-archived', 'updatedAt' => 1_766_650_020_000],
                    ],
                ], 200);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'local-archived',
                        'title' => 'Local Archived',
                        'poster' => 'https://cdn.example.com/la.jpg',
                        'episodeNumber' => 4,
                        'episodesCount' => 12,
                        'watched' => [1, 2, 3, 4],
                        'resumeSeconds' => 45,
                        'updatedAt' => 1_766_650_020_000,
                        'deleted' => false,
                    ],
                ],
            ], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $archive = $history->listArchive();

    expect($archive)->toHaveCount(2);
    expect($archive[0]['slug'])->toBe('remote-archived');
    expect($archive[1]['slug'])->toBe('local-archived');
    expect($archive[1]['archivedAt'])->toBe(1_766_650_002_000);

    $restored = $history->restoreFromArchive('local-archived');

    expect($restored)->not->toBeNull();
    expect($restored['deleted'])->toBeFalse();
    expect($restored['dirty'])->toBeFalse();
    expect($restored['synced'])->toBeTrue();
    expect($history->getForSeries('local-archived'))->not->toBeNull();

    $restoredRemote = $history->restoreFromArchive('remote-archived', [
        'title' => 'Remote Archived',
        'poster' => 'https://cdn.example.com/ra.jpg',
        'episodeNumber' => 7,
        'episodesCount' => 20,
    ]);

    expect($restoredRemote)->not->toBeNull();
    expect($restoredRemote['slug'])->toBe('remote-archived');
    expect($restoredRemote['episodeNumber'])->toBe(7);
    expect($restoredRemote['deleted'])->toBeFalse();
});

it('performs two-way sync merge, batches uploads by 50, and drops stale synced rows', function (): void {
    seedSignedInUser();

    WatchHistory::query()->create([
        'slug' => 'shared-merge',
        'title' => 'Shared Merge',
        'poster' => 'https://cdn.example.com/shared.jpg',
        'episode_number' => 2,
        'episodes_count' => 16,
        'watched' => [1, 2],
        'resume_seconds' => 30,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => 1_766_650_000_000,
    ]);

    WatchHistory::query()->create([
        'slug' => 'stale-synced',
        'title' => 'Stale Synced',
        'poster' => 'https://cdn.example.com/stale.jpg',
        'episode_number' => 1,
        'episodes_count' => 10,
        'watched' => [1],
        'resume_seconds' => 10,
        'deleted' => false,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => 1_766_600_000_000,
    ]);

    WatchHistory::query()->create([
        'slug' => 'remote-tombstone',
        'title' => 'Remote Tombstone',
        'poster' => 'https://cdn.example.com/tomb.jpg',
        'episode_number' => 3,
        'episodes_count' => 12,
        'watched' => [1, 2, 3],
        'resume_seconds' => 20,
        'deleted' => false,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => 1_766_610_000_000,
    ]);

    $bulkBatchSizes = [];

    for ($i = 1; $i <= 54; $i++) {
        WatchHistory::query()->create([
            'slug' => "bulk-{$i}",
            'title' => "Bulk {$i}",
            'poster' => 'https://cdn.example.com/b.jpg',
            'episode_number' => 1,
            'episodes_count' => 5,
            'watched' => [1],
            'resume_seconds' => 15,
            'deleted' => false,
            'dirty' => true,
            'synced' => false,
            'updated_at_ms' => 1_766_640_000_000 + $i,
        ]);
    }

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$bulkBatchSizes) {
            if ($request->method() === 'PUT') {
                $items = $request->data()['items'];
                $bulkBatchSizes[] = count($items);
                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => 1_766_650_001_000,
                    ],
                    $items,
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'shared-merge',
                        'title' => 'Shared Merge',
                        'poster' => 'https://cdn.example.com/shared.jpg',
                        'episodeNumber' => 4,
                        'episodesCount' => 16,
                        'watched' => [1, 3, 4],
                        'resumeSeconds' => 90,
                        'updatedAt' => 1_766_650_009_000,
                        'deleted' => false,
                    ],
                    [
                        'slug' => 'remote-only',
                        'title' => 'Remote Only',
                        'poster' => 'https://cdn.example.com/remote.jpg',
                        'episodeNumber' => 6,
                        'episodesCount' => 20,
                        'watched' => [5, 6],
                        'resumeSeconds' => 55,
                        'updatedAt' => 1_766_650_008_000,
                        'deleted' => false,
                    ],
                    [
                        'slug' => 'remote-tombstone',
                        'title' => 'Remote Tombstone',
                        'poster' => 'https://cdn.example.com/tomb.jpg',
                        'episodeNumber' => 3,
                        'episodesCount' => 12,
                        'watched' => [1, 2, 3],
                        'resumeSeconds' => 20,
                        'updatedAt' => 1_766_650_007_000,
                        'deleted' => true,
                    ],
                ],
            ], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $history->syncWithServer();

    expect($bulkBatchSizes)->toBe([50, 5]);

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'PUT' || $request->url() !== 'https://reelflux.nanika.moe/api/history') {
            return false;
        }

        foreach ($request->data()['items'] as $item) {
            if (($item['slug'] ?? null) === 'shared-merge') {
                return $item['episodeNumber'] === 4
                    && $item['resumeSeconds'] === 90
                    && $item['watched'] === [1, 2, 3, 4];
            }
        }

        return false;
    });

    $shared = $history->getForSeries('shared-merge');
    expect($shared)->not->toBeNull();
    expect($shared['episodeNumber'])->toBe(4);
    expect($shared['resumeSeconds'])->toBe(90);
    expect($shared['watched'])->toBe([1, 2, 3, 4]);
    expect($shared['dirty'])->toBeFalse();
    expect($shared['synced'])->toBeTrue();

    expect($history->getForSeries('remote-only'))->not->toBeNull();
    expect(WatchHistory::query()->where('slug', 'stale-synced')->exists())->toBeFalse();

    $tombstone = WatchHistory::query()->where('slug', 'remote-tombstone')->first();
    expect($tombstone)->not->toBeNull();
    expect($tombstone->deleted)->toBeTrue();
    expect($tombstone->synced)->toBeTrue();

    expect(WatchHistory::query()->where('slug', 'bulk-1')->exists())->toBeTrue();
    expect(WatchHistory::query()->where('slug', 'bulk-54')->exists())->toBeTrue();
});

it('exchanges one-time token with PKCE verifier, encrypts token at rest, refreshes session, and signs out cleanly', function (): void {
    $client = app(ReelfluxSyncClient::class);

    $authUrl = $client->startGoogleSignIn();
    $parsedUrl = parse_url($authUrl);
    parse_str((string) ($parsedUrl['query'] ?? ''), $query);

    expect($parsedUrl['scheme'].'://'.$parsedUrl['host'].$parsedUrl['path'])
        ->toBe('https://reelflux.nanika.moe/api/auth/mobile/google');
    expect($query['scheme'] ?? null)->toBe('reelflux');
    expect($query['code_challenge'] ?? null)->toBeString()->not->toBe('');

    $storedEncryptedVerifier = AppSetting::getValue(ReelfluxSyncClient::SETTING_PKCE_VERIFIER);
    expect($storedEncryptedVerifier)->toBeString()->not->toBe('');
    $expectedVerifier = Crypt::decryptString($storedEncryptedVerifier);
    $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $expectedVerifier, true)), '+/', '-_'), '=');
    expect($query['code_challenge'])->toBe($expectedChallenge);

    Http::fake([
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'bearer_abc_999',
            'expiresAt' => now()->addDays(7)->getTimestamp(),
            'user' => [
                'id' => 'usr_42',
                'name' => 'Test Viewer',
                'email' => 'viewer@nanika.moe',
                'image' => 'https://cdn.example.com/u.png',
            ],
        ], 200),
        'https://reelflux.nanika.moe/api/history' => Http::response([
            'items' => [
                [
                    'slug' => 'synced-on-login',
                    'title' => 'Synced On Login',
                    'poster' => 'https://cdn.example.com/s.jpg',
                    'episodeNumber' => 2,
                    'episodesCount' => 15,
                    'watched' => [1, 2],
                    'resumeSeconds' => 12,
                    'updatedAt' => 1_766_650_000_000,
                    'deleted' => false,
                ],
            ],
        ], 200),
        'https://reelflux.nanika.moe/api/auth/get-session' => Http::response([
            'user' => [
                'id' => 'usr_42',
                'name' => 'Updated Viewer',
                'email' => 'viewer@nanika.moe',
                'image' => 'https://cdn.example.com/u2.png',
            ],
            'session' => [
                'expiresAt' => now()->addDays(14)->getTimestamp(),
            ],
        ], 200),
        'https://reelflux.nanika.moe/api/auth/sign-out' => Http::response(null, 200),
    ]);

    $user = $client->completeSignInWithOneTimeToken('ott_xyz');

    expect($user)->toBe([
        'id' => 'usr_42',
        'name' => 'Test Viewer',
        'email' => 'viewer@nanika.moe',
        'image' => 'https://cdn.example.com/u.png',
    ]);
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_PKCE_VERIFIER))->toBeNull();
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_PKCE_EXPIRES_AT_MS))->toBeNull();

    $rawStoredToken = AppSetting::getValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN);
    expect($rawStoredToken)->not->toBeNull()->not->toBe('bearer_abc_999');
    expect(Crypt::decryptString((string) $rawStoredToken))->toBe('bearer_abc_999');
    expect($client->bearerToken())->toBe('bearer_abc_999');
    expect($client->isSignedIn())->toBeTrue();
    expect($client->currentUser())->toBe($user);
    expect(WatchHistory::query()->where('slug', 'synced-on-login')->exists())->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://reelflux.nanika.moe/api/auth/mobile/exchange'
        && ($request->data()['token'] ?? null) === 'ott_xyz'
        && ($request->data()['codeVerifier'] ?? null) === $expectedVerifier);

    $refreshed = $client->currentUser(true);
    expect($refreshed)->toBe([
        'id' => 'usr_42',
        'name' => 'Updated Viewer',
        'email' => 'viewer@nanika.moe',
        'image' => 'https://cdn.example.com/u2.png',
    ]);

    WatchHistory::query()->create([
        'slug' => 'archived-before-logout',
        'title' => 'Archived',
        'poster' => '',
        'episode_number' => 1,
        'episodes_count' => 1,
        'watched' => [],
        'resume_seconds' => 0,
        'deleted' => true,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => 1_766_650_000_000,
    ]);

    $client->signOut();

    expect($client->bearerToken())->toBeNull();
    expect($client->currentUser())->toBeNull();
    expect($client->isSignedIn())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'archived-before-logout')->exists())->toBeFalse();

    $kept = WatchHistory::query()->where('slug', 'synced-on-login')->first();
    expect($kept)->not->toBeNull();
    expect($kept->synced)->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://reelflux.nanika.moe/api/auth/sign-out'
        && $request->hasHeader('Authorization', 'Bearer bearer_abc_999'));
});

it('submits normalized playback reports and playback failures', function (): void {
    Http::fake([
        'https://reelflux.nanika.moe/api/playback-report' => Http::response(null, 204),
        'https://reelflux.nanika.moe/api/playback-failure' => Http::response(null, 204),
    ]);

    $client = app(ReelfluxSyncClient::class);
    $longNote = str_repeat('a', 350);

    $reported = $client->sendPlaybackReport([
        'slug' => 'my-drama',
        'bookId' => 'book_123',
        'episode' => 3,
        'serial' => 3,
        'reason' => 'broken-playback',
        'note' => $longNote,
        'source' => 'dramabox',
        'host' => 'cdn.example.com',
        'via' => 'direct',
        'status' => 'playing',
        'position' => 42,
    ]);

    expect($reported)->toBeTrue();

    Http::assertSent(function (Request $request): bool {
        if ($request->url() !== 'https://reelflux.nanika.moe/api/playback-report') {
            return false;
        }

        $data = $request->data();

        return $data['reason'] === 'stops'
            && strlen($data['note']) === 300
            && $data['status'] === 'playing'
            && $data['position'] === 42;
    });

    $failed = $client->sendPlaybackFailure([
        'slug' => 'my-drama',
        'bookId' => 'book_123',
        'episode' => 3,
        'serial' => 3,
        'source' => 'dramabox',
        'stage' => 'chain',
        'refreshed' => true,
        'attempts' => [
            ['host' => 'cdn.example.com', 'via' => 'mirror', 'error' => '403'],
        ],
    ]);

    expect($failed)->toBeTrue();

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://reelflux.nanika.moe/api/playback-failure'
            && $request->data()['stage'] === 'chain'
            && $request->data()['refreshed'] === true
            && count($request->data()['attempts']) === 1;
    });
});

it('enforces 14-day later and 400-day joined discord prompt rules', function (): void {
    $history = app(WatchHistoryService::class);

    expect($history->shouldPromptDiscord())->toBeTrue();
    expect($history->discordStatus())->toBeNull();

    $history->markDiscordPromptAnswer('later');
    expect($history->shouldPromptDiscord())->toBeFalse();
    expect($history->discordStatus())->toBe('later');

    Carbon::setTestNow(now()->addDays(13));
    expect($history->shouldPromptDiscord())->toBeFalse();

    Carbon::setTestNow(now()->addDay());
    expect($history->shouldPromptDiscord())->toBeTrue();
    expect($history->discordStatus())->toBeNull();

    $history->markDiscordPromptAnswer('joined');
    expect($history->shouldPromptDiscord())->toBeFalse();
    expect($history->discordStatus())->toBe('joined');

    Carbon::setTestNow(now()->addDays(399));
    expect($history->shouldPromptDiscord())->toBeFalse();

    Carbon::setTestNow(now()->addDay());
    expect($history->shouldPromptDiscord())->toBeTrue();
    expect($history->discordStatus())->toBeNull();
});

it('clears local auth when session refresh returns 401', function (): void {
    seedSignedInUser('expired_tok');

    Http::fake([
        'https://reelflux.nanika.moe/api/auth/get-session' => Http::response(['error' => 'Unauthorized'], 401),
    ]);

    $client = app(ReelfluxSyncClient::class);

    expect($client->currentUser(true))->toBeNull();
    expect($client->bearerToken())->toBeNull();
    expect($client->isSignedIn())->toBeFalse();
});

it('pulls before pushing so stale local progress never overwrites newer server progress', function (): void {
    seedSignedInUser();

    WatchHistory::query()->create([
        'slug' => 'long-drama',
        'title' => 'Long Drama',
        'poster' => 'https://cdn.example.com/long.jpg',
        'episode_number' => 1,
        'episodes_count' => 80,
        'watched' => [1],
        'resume_seconds' => 12,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => 1_766_650_000_000,
    ]);

    $methods = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$methods) {
            $methods[] = $request->method();

            if ($request->method() === 'PUT') {
                return Http::response(['items' => []], 200);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'long-drama',
                        'title' => 'Long Drama',
                        'poster' => 'https://cdn.example.com/long.jpg',
                        'episodeNumber' => 50,
                        'episodesCount' => 80,
                        'watched' => [1, 2, 49, 50],
                        'resumeSeconds' => 120,
                        'updatedAt' => 1_766_650_060_000,
                        'deleted' => false,
                    ],
                ],
            ], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $history->syncWithServer();

    expect($methods)->toBe(['GET']);

    $item = $history->getForSeries('long-drama');
    expect($item)->not->toBeNull();
    expect($item['episodeNumber'])->toBe(50);
    expect($item['resumeSeconds'])->toBe(120);
    expect($item['watched'])->toBe([1, 2, 49, 50]);
    expect($item['dirty'])->toBeFalse();
    expect($item['synced'])->toBeTrue();
    expect($item['updatedAt'])->toBe(1_766_650_060_000);
});

it('keeps dirty local progress and skips push when pull fails or returns 401', function (): void {
    seedSignedInUser();

    WatchHistory::query()->create([
        'slug' => 'offline-drama',
        'title' => 'Offline Drama',
        'poster' => 'https://cdn.example.com/off.jpg',
        'episode_number' => 3,
        'episodes_count' => 10,
        'watched' => [1, 2, 3],
        'resume_seconds' => 44,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => 1_766_650_000_000,
    ]);

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => Http::sequence()
            ->push(['error' => 'Server Error'], 500)
            ->push(['error' => 'Unauthorized'], 401),
    ]);

    $history = app(WatchHistoryService::class);
    $history->syncWithServer();

    $row = WatchHistory::query()->where('slug', 'offline-drama')->first();
    expect($row->dirty)->toBeTrue();
    expect(app(ReelfluxSyncClient::class)->isSignedIn())->toBeTrue();

    $history->syncWithServer();

    $row->refresh();
    expect($row->dirty)->toBeTrue();
    expect(app(ReelfluxSyncClient::class)->bearerToken())->toBeNull();
    expect(app(ReelfluxSyncClient::class)->isSignedIn())->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('keeps newer local dirty progress while unioning watched episodes', function (): void {
    seedSignedInUser();

    WatchHistory::query()->create([
        'slug' => 'local-newer',
        'title' => 'Local Newer',
        'poster' => 'https://cdn.example.com/ln.jpg',
        'episode_number' => 10,
        'episodes_count' => 20,
        'watched' => [8, 9, 10],
        'resume_seconds' => 75,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => 1_766_650_050_000,
    ]);

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) {
            if ($request->method() === 'PUT') {
                return Http::response([
                    'items' => [
                        ['slug' => 'local-newer', 'updatedAt' => 1_766_650_090_000],
                    ],
                ], 200);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'local-newer',
                        'title' => 'Local Newer',
                        'poster' => 'https://cdn.example.com/ln.jpg',
                        'episodeNumber' => 4,
                        'episodesCount' => 20,
                        'watched' => [1, 2, 4],
                        'resumeSeconds' => 15,
                        'updatedAt' => 1_766_650_010_000,
                        'deleted' => false,
                    ],
                ],
            ], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $history->syncWithServer();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && ($request->data()['items'][0]['episodeNumber'] ?? null) === 10
        && ($request->data()['items'][0]['resumeSeconds'] ?? null) === 75
        && ($request->data()['items'][0]['watched'] ?? null) === [1, 2, 4, 8, 9, 10]);

    $item = $history->getForSeries('local-newer');
    expect($item['episodeNumber'])->toBe(10);
    expect($item['watched'])->toBe([1, 2, 4, 8, 9, 10]);
    expect($item['dirty'])->toBeFalse();
    expect($item['synced'])->toBeTrue();
    expect($item['updatedAt'])->toBe(1_766_650_090_000);
});

it('throttles remote pushes during playback ticks and bypasses throttle on markWatched', function (): void {
    seedSignedInUser();

    $putCount = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$putCount) {
            if ($request->method() === 'PUT') {
                $putCount++;
                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => now()->getTimestampMs(),
                    ],
                    $request->data()['items'],
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response(['items' => []], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $series = ['slug' => 'tick-show', 'title' => 'Tick Show', 'poster' => 'https://cdn.example.com/t.jpg', 'episodesCount' => 12];

    $history->recordProgress($series, 1, 5, false, false);
    expect($putCount)->toBe(0);

    $history->recordProgress($series, 1, 10);
    expect($putCount)->toBe(1);

    Carbon::setTestNow(now()->addSeconds(5));
    $saved = $history->recordProgress($series, 1, 15);
    expect($putCount)->toBe(1);
    expect($saved['resumeSeconds'])->toBe(15);
    expect($saved['dirty'])->toBeTrue();

    Carbon::setTestNow(now()->addSeconds(24));
    $history->recordProgress($series, 1, 39);
    expect($putCount)->toBe(1);

    Carbon::setTestNow(now()->addSecond());
    $saved = $history->recordProgress($series, 1, 40);
    expect($putCount)->toBe(2);
    expect($saved['dirty'])->toBeFalse();

    Carbon::setTestNow(now()->addSeconds(3));
    $saved = $history->recordProgress($series, 2, 0, true);
    expect($putCount)->toBe(3);
    expect($saved['watched'])->toBe([1, 2]);
    expect($saved['dirty'])->toBeFalse();
});

it('preserves watched and resumeSeconds when restoring an archived drama on a fresh device', function (): void {
    seedSignedInUser();

    $methods = [];
    $pushedItems = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history/archive' => Http::response([
            'items' => [
                [
                    'slug' => 'fresh-restore-meta',
                    'title' => 'Fresh Restore Meta',
                    'poster' => 'https://cdn.example.com/fm.jpg',
                    'episodeNumber' => 8,
                    'episodesCount' => 20,
                    'watched' => [1, 2, 3, 8],
                    'resumeSeconds' => 64,
                    'archivedAt' => 1_766_640_000_000,
                ],
            ],
        ], 200),
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$methods, &$pushedItems) {
            $methods[] = $request->method();

            if ($request->method() === 'PUT') {
                $pushedItems = array_merge($pushedItems, $request->data()['items']);
                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => 1_766_660_005_000,
                    ],
                    $request->data()['items'],
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'fresh-restore-pull',
                        'title' => 'Fresh Restore Pull',
                        'poster' => 'https://cdn.example.com/fp.jpg',
                        'episodeNumber' => 9,
                        'episodesCount' => 30,
                        'watched' => [1, 2, 5, 9],
                        'resumeSeconds' => 88,
                        'updatedAt' => 1_766_660_000_000,
                        'deleted' => true,
                    ],
                ],
            ], 200);
        },
    ]);

    $client = app(ReelfluxSyncClient::class);
    $archive = $client->fetchRemoteArchive();
    expect($archive[0]['watched'])->toBe([1, 2, 3, 8]);
    expect($archive[0]['resumeSeconds'])->toBe(64);

    $history = app(WatchHistoryService::class);

    $restoredMeta = $history->restoreFromArchive('fresh-restore-meta', $archive[0]);
    expect($restoredMeta['watched'])->toBe([1, 2, 3, 8]);
    expect($restoredMeta['resumeSeconds'])->toBe(64);
    expect($restoredMeta['deleted'])->toBeFalse();

    $methods = [];
    $pushedItems = [];

    $restoredPulled = $history->restoreFromArchive('fresh-restore-pull', [
        'title' => 'Fresh Restore Pull',
        'poster' => 'https://cdn.example.com/fp.jpg',
        'episodeNumber' => 9,
        'episodesCount' => 30,
    ]);

    expect($methods)->toBe(['GET', 'PUT']);
    expect($restoredPulled['watched'])->toBe([1, 2, 5, 9]);
    expect($restoredPulled['resumeSeconds'])->toBe(88);
    expect($restoredPulled['deleted'])->toBeFalse();
    expect($pushedItems[0]['watched'])->toBe([1, 2, 5, 9]);
    expect($pushedItems[0]['resumeSeconds'])->toBe(88);
});

it('keeps fresh restore dirty without pushing empty watched when remote pull fails', function (): void {
    seedSignedInUser();

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => Http::response(['error' => 'Unavailable'], 503),
    ]);

    $history = app(WatchHistoryService::class);
    $restored = $history->restoreFromArchive('offline-restore', [
        'title' => 'Offline Restore',
        'poster' => 'https://cdn.example.com/or.jpg',
        'episodeNumber' => 4,
        'episodesCount' => 12,
    ]);

    expect($restored)->not->toBeNull();
    expect($restored['deleted'])->toBeFalse();
    expect($restored['dirty'])->toBeTrue();
    expect($restored['synced'])->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('rejects unsolicited or expired PKCE deep links and corrupted encrypted tokens', function (): void {
    Http::fake();

    $client = app(ReelfluxSyncClient::class);

    expect($client->completeSignInWithOneTimeToken('unsolicited_ott'))->toBeNull();
    Http::assertNothingSent();

    $client->startGoogleSignIn();
    Carbon::setTestNow(now()->addMinutes(11));

    expect($client->completeSignInWithOneTimeToken('expired_pkce_ott'))->toBeNull();
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_PKCE_VERIFIER))->toBeNull();
    Http::assertNothingSent();

    AppSetting::setValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN, 'not-valid-ciphertext');
    AppSetting::setValue(ReelfluxSyncClient::SETTING_USER_JSON, json_encode([
        'id' => 'usr_1',
        'name' => 'Test',
        'email' => 'test@example.com',
        'image' => null,
    ], JSON_THROW_ON_ERROR));

    expect($client->bearerToken())->toBeNull();
    expect($client->isSignedIn())->toBeFalse();
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN))->toBeNull();
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_USER_JSON))->toBeNull();
});

it('clears auth on expired timestamp, 200 null session, and refreshes only when stale', function (): void {
    seedSignedInUser('tok_valid');
    AppSetting::setValue(ReelfluxSyncClient::SETTING_EXPIRES_AT, (string) now()->subMinute()->getTimestamp());

    $client = app(ReelfluxSyncClient::class);

    expect($client->bearerToken())->toBeNull();
    expect($client->isSignedIn())->toBeFalse();
    expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_BEARER_TOKEN))->toBeNull();

    seedSignedInUser('tok_live');
    $sessionCalls = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/auth/get-session' => function () use (&$sessionCalls) {
            $sessionCalls++;

            if ($sessionCalls === 1) {
                return Http::response([
                    'user' => [
                        'id' => 'user_1',
                        'name' => 'Vikas',
                        'email' => 'vikas@example.com',
                        'image' => null,
                    ],
                ], 200);
            }

            return Http::response('null', 200, ['Content-Type' => 'application/json']);
        },
    ]);

    expect($client->verifySessionIfStale(300))->not->toBeNull();
    expect($sessionCalls)->toBe(0);

    Carbon::setTestNow(now()->addSeconds(301));
    expect($client->verifySessionIfStale(300))->not->toBeNull();
    expect($sessionCalls)->toBe(1);

    Carbon::setTestNow(now()->addSeconds(301));
    expect($client->verifySessionIfStale(300))->toBeNull();
    expect($sessionCalls)->toBe(2);
    expect($client->bearerToken())->toBeNull();
    expect($client->isSignedIn())->toBeFalse();
});

it('flushes dirty rows on sign-out and isolates synced history across different accounts', function (): void {
    seedSignedInUser('tok_user_a', 'user_a');

    WatchHistory::query()->create([
        'slug' => 'user-a-dirty',
        'title' => 'User A Dirty',
        'poster' => '',
        'episode_number' => 2,
        'episodes_count' => 10,
        'watched' => [1, 2],
        'resume_seconds' => 30,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    WatchHistory::query()->create([
        'slug' => 'user-a-synced',
        'title' => 'User A Synced',
        'poster' => '',
        'episode_number' => 4,
        'episodes_count' => 10,
        'watched' => [1, 2, 3, 4],
        'resume_seconds' => 20,
        'deleted' => false,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    $events = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$events) {
            $events[] = $request->method().' /api/history';

            if ($request->method() === 'PUT') {
                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => now()->getTimestampMs(),
                    ],
                    $request->data()['items'],
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response(['items' => []], 200);
        },
        'https://reelflux.nanika.moe/api/auth/sign-out' => function () use (&$events) {
            $events[] = 'POST /api/auth/sign-out';

            return Http::response(null, 200);
        },
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'tok_user_b',
            'user' => [
                'id' => 'user_b',
                'name' => 'User B',
                'email' => 'b@example.com',
                'image' => null,
            ],
        ], 200),
    ]);

    $client = app(ReelfluxSyncClient::class);
    $client->signOut();

    expect($events)->toBe(['PUT /api/history', 'POST /api/auth/sign-out']);
    expect(WatchHistory::query()->where('slug', 'user-a-synced')->exists())->toBeTrue();

    WatchHistory::query()->create([
        'slug' => 'guest-local-show',
        'title' => 'Guest Local',
        'poster' => '',
        'episode_number' => 1,
        'episodes_count' => 8,
        'watched' => [1],
        'resume_seconds' => 10,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    $client->startGoogleSignIn();
    $userB = $client->completeSignInWithOneTimeToken('ott_user_b');

    expect($userB['id'])->toBe('user_b');
    expect(WatchHistory::query()->where('slug', 'user-a-synced')->exists())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'user-a-dirty')->exists())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'guest-local-show')->exists())->toBeTrue();
});

it('isolates failed-to-flush dirty rows from user b on 503 sign-out but retains and uploads them for user a', function (): void {
    $client = app(ReelfluxSyncClient::class);
    $history = app(WatchHistoryService::class);

    // Scenario 1: User A signs out while PUT /api/history fails with 503, then User B signs in.
    seedSignedInUser('tok_user_a', 'user_a');

    $history->recordProgress([
        'slug' => 'user-a-unsent-progress',
        'title' => 'User A Unsent',
        'poster' => '',
        'episodesCount' => 12,
    ], 3, 25, false, false);

    WatchHistory::query()->create([
        'slug' => 'user-a-unsent-direct',
        'title' => 'User A Direct Dirty',
        'poster' => '',
        'episode_number' => 2,
        'episodes_count' => 8,
        'watched' => [1, 2],
        'resume_seconds' => 15,
        'deleted' => false,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    $uploadedToUserB = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$uploadedToUserB) {
            $auth = $request->header('Authorization')[0] ?? '';

            if ($request->method() === 'PUT') {
                if ($auth === 'Bearer tok_user_a') {
                    return Http::response(['error' => 'Service Unavailable'], 503);
                }

                $uploadedToUserB = array_merge(
                    $uploadedToUserB,
                    array_column($request->data()['items'] ?? [], 'slug'),
                );

                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => now()->getTimestampMs(),
                    ],
                    $request->data()['items'] ?? [],
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response(['items' => []], 200);
        },
        'https://reelflux.nanika.moe/api/auth/sign-out' => Http::response(null, 200),
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'tok_user_b',
            'user' => [
                'id' => 'user_b',
                'name' => 'User B',
                'email' => 'b@example.com',
                'image' => null,
            ],
        ], 200),
    ]);

    $client->signOut();

    expect(WatchHistory::query()->where('slug', 'user-a-unsent-progress')->exists())->toBeTrue();
    expect(WatchHistory::query()->where('slug', 'user-a-unsent-direct')->exists())->toBeTrue();

    // Guest row recorded after sign-out must still merge into User B.
    $history->recordProgress([
        'slug' => 'guest-after-logout',
        'title' => 'Guest After Logout',
        'poster' => '',
        'episodesCount' => 6,
    ], 1, 12, false, false);

    $client->startGoogleSignIn();
    $userB = $client->completeSignInWithOneTimeToken('ott_user_b');

    expect($userB['id'])->toBe('user_b');
    expect(WatchHistory::query()->where('slug', 'user-a-unsent-progress')->exists())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'user-a-unsent-direct')->exists())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'guest-after-logout')->exists())->toBeTrue();
    expect($uploadedToUserB)->toBe(['guest-after-logout']);
});

it('retains and uploads user a dirty rows when user a signs back in after a failed 503 sign-out', function (): void {
    $client = app(ReelfluxSyncClient::class);
    $history = app(WatchHistoryService::class);

    seedSignedInUser('tok_user_a_1', 'user_a');

    $history->recordProgress([
        'slug' => 'user-a-retry-show',
        'title' => 'User A Retry',
        'poster' => '',
        'episodesCount' => 10,
    ], 4, 40, false, false);

    $uploadedToUserA = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$uploadedToUserA) {
            $auth = $request->header('Authorization')[0] ?? '';

            if ($request->method() === 'PUT') {
                if ($auth === 'Bearer tok_user_a_1') {
                    return Http::response(['error' => 'Service Unavailable'], 503);
                }

                $uploadedToUserA = array_merge(
                    $uploadedToUserA,
                    array_column($request->data()['items'] ?? [], 'slug'),
                );

                $saved = array_map(
                    static fn (array $item): array => [
                        'slug' => $item['slug'],
                        'updatedAt' => now()->getTimestampMs(),
                    ],
                    $request->data()['items'] ?? [],
                );

                return Http::response(['items' => $saved], 200);
            }

            return Http::response(['items' => []], 200);
        },
        'https://reelflux.nanika.moe/api/auth/sign-out' => Http::response(null, 200),
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'tok_user_a_2',
            'user' => [
                'id' => 'user_a',
                'name' => 'User A',
                'email' => 'a@example.com',
                'image' => null,
            ],
        ], 200),
    ]);

    $client->signOut();

    expect(WatchHistory::query()->where('slug', 'user-a-retry-show')->first()?->dirty)->toBeTrue();

    $client->startGoogleSignIn();
    $userA = $client->completeSignInWithOneTimeToken('ott_user_a_2');

    expect($userA['id'])->toBe('user_a');
    expect($uploadedToUserA)->toBe(['user-a-retry-show']);

    $row = WatchHistory::query()->where('slug', 'user-a-retry-show')->first();
    expect($row)->not->toBeNull();
    expect($row->dirty)->toBeFalse();
    expect($row->synced)->toBeTrue();
});

it('isolates dirty rows owned by an expired session when a different user signs in', function (): void {
    $client = app(ReelfluxSyncClient::class);
    $history = app(WatchHistoryService::class);

    seedSignedInUser('tok_user_a_exp', 'user_a');
    AppSetting::setValue(ReelfluxSyncClient::SETTING_EXPIRES_AT, (string) now()->addHour()->getTimestamp());

    $history->recordProgress([
        'slug' => 'user-a-expired-dirty',
        'title' => 'User A Expired Dirty',
        'poster' => '',
        'episodesCount' => 10,
    ], 2, 20, false, false);

    WatchHistory::query()->create([
        'slug' => 'user-a-expired-tombstone',
        'title' => 'User A Expired Tombstone',
        'poster' => '',
        'episode_number' => 1,
        'episodes_count' => 10,
        'watched' => [1],
        'resume_seconds' => 10,
        'deleted' => true,
        'dirty' => true,
        'synced' => false,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    // Session expires naturally before User A signs out.
    Carbon::setTestNow(now()->addHours(2));
    expect($client->bearerToken())->toBeNull();

    // Pure guest row added after expiry must survive User B sign-in.
    $history->recordProgress([
        'slug' => 'guest-after-expiry',
        'title' => 'Guest After Expiry',
        'poster' => '',
        'episodesCount' => 5,
    ], 1, 10, false, false);

    $uploadedToUserB = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$uploadedToUserB) {
            if ($request->method() === 'PUT') {
                $uploadedToUserB = array_merge(
                    $uploadedToUserB,
                    array_column($request->data()['items'] ?? [], 'slug'),
                );

                return Http::response([
                    'items' => array_map(
                        static fn (array $item): array => [
                            'slug' => $item['slug'],
                            'updatedAt' => now()->getTimestampMs(),
                        ],
                        $request->data()['items'] ?? [],
                    ),
                ], 200);
            }

            return Http::response(['items' => []], 200);
        },
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'tok_user_b',
            'user' => [
                'id' => 'user_b',
                'name' => 'User B',
                'email' => 'b@example.com',
                'image' => null,
            ],
        ], 200),
    ]);

    $client->startGoogleSignIn();
    $client->completeSignInWithOneTimeToken('ott_user_b');

    expect(WatchHistory::query()->where('slug', 'user-a-expired-dirty')->exists())->toBeFalse();
    expect(WatchHistory::query()->where('slug', 'user-a-expired-tombstone')->exists())->toBeFalse();
    expect($uploadedToUserB)->toBe(['guest-after-expiry']);
});

it('renews auth.expires_at via verifySessionIfStale across 7+ days without signing out', function (): void {
    seedSignedInUser('tok_rolling', 'user_1');
    // Initial 7-day expiry.
    AppSetting::setValue(ReelfluxSyncClient::SETTING_EXPIRES_AT, (string) now()->addDays(7)->getTimestamp());
    AppSetting::setValue(ReelfluxSyncClient::SETTING_LAST_VERIFIED_AT_MS, (string) now()->getTimestampMs());

    $sessionCalls = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/auth/get-session' => function () use (&$sessionCalls) {
            $sessionCalls++;

            // Exercise ISO string, epoch ms, and epoch seconds formats.
            $expiresAt = match ($sessionCalls % 3) {
                1 => now()->addDays(7)->toISOString(),
                2 => now()->addDays(7)->getTimestampMs(),
                default => now()->addDays(7)->getTimestamp(),
            };

            return Http::response([
                'user' => [
                    'id' => 'user_1',
                    'name' => 'Vikas',
                    'email' => 'vikas@example.com',
                    'image' => null,
                ],
                'session' => [
                    'expiresAt' => $expiresAt,
                ],
            ], 200);
        },
    ]);

    $client = app(ReelfluxSyncClient::class);

    // Within 5 minutes: no HTTP call.
    Carbon::setTestNow(now()->addSeconds(120));
    expect($client->verifySessionIfStale(300))->not->toBeNull();
    expect($sessionCalls)->toBe(0);

    // Daily usage across 10 days (past the original 7-day expiry).
    for ($day = 1; $day <= 10; $day++) {
        Carbon::setTestNow(now()->addDay());
        $user = $client->verifySessionIfStale(300);

        expect($user)->not->toBeNull();
        expect($client->isSignedIn())->toBeTrue();
        expect($sessionCalls)->toBe($day);
        expect(AppSetting::getValue(ReelfluxSyncClient::SETTING_LAST_VERIFIED_AT_MS))
            ->toBe((string) now()->getTimestampMs());
        expect((int) AppSetting::getValue(ReelfluxSyncClient::SETTING_EXPIRES_AT))
            ->toBe(now()->addDays(7)->getTimestamp());
    }

    // Immediate follow-up call within 5 minutes does not hit the server again.
    Carbon::setTestNow(now()->addSeconds(299));
    expect($client->verifySessionIfStale(300))->not->toBeNull();
    expect($sessionCalls)->toBe(10);
});

it('clamps local write timestamps above server updatedAt and Date header for slow device clocks', function (): void {
    seedSignedInUser('tok_clock', 'user_1');

    $serverFutureMs = now()->addMinutes(2)->getTimestampMs();
    $serverDateHeaderMs = now()->addMinutes(5)->getTimestamp() * 1000;
    $serverDateHeader = gmdate('D, d M Y H:i:s \G\M\T', intdiv($serverDateHeaderMs, 1000));

    $putCalls = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use ($serverFutureMs, $serverDateHeader, &$putCalls) {
            if ($request->method() === 'PUT') {
                $putCalls++;

                return Http::response([
                    'items' => [
                        ['slug' => 'clock-show', 'updatedAt' => $serverFutureMs],
                    ],
                ], 200, ['Date' => $serverDateHeader]);
            }

            return Http::response([
                'items' => [
                    [
                        'slug' => 'clock-show',
                        'title' => 'Clock Show',
                        'poster' => '',
                        'episodeNumber' => 1,
                        'episodesCount' => 12,
                        'watched' => [1],
                        'resumeSeconds' => 10,
                        'updatedAt' => $serverFutureMs,
                        'deleted' => false,
                    ],
                ],
            ], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $series = ['slug' => 'clock-show', 'title' => 'Clock Show', 'poster' => '', 'episodesCount' => 12];

    // First write pushes to server and learns server timestamp + Date header (5 minutes ahead).
    $history->recordProgress($series, 1, 10);
    expect($putCalls)->toBe(1);
    expect((int) AppSetting::getValue(WatchHistoryService::SETTING_MAX_SERVER_UPDATED_AT_MS))
        ->toBe($serverDateHeaderMs);

    // Local clock advances only 5 seconds (still far behind server clock).
    Carbon::setTestNow(now()->addSeconds(5));
    $local = $history->recordProgress($series, 2, 20, false, false);

    expect($local['updatedAt'])->toBe($serverDateHeaderMs + 1);

    // Syncing must keep the fresh local episode 2 instead of reverting to server's older episode 1.
    $history->syncWithServer();

    $afterSync = $history->getForSeries('clock-show');
    expect($afterSync)->not->toBeNull();
    expect($afterSync['episodeNumber'])->toBe(2);
    expect($afterSync['resumeSeconds'])->toBe(20);
    expect($putCalls)->toBe(2);
});

it('does not regress or prune clean rows updated by a newer PUT while GET is in flight', function (): void {
    seedSignedInUser('tok_race', 'user_1');

    $t0 = 1_766_600_000_000;
    $t1 = 1_766_650_010_000;
    $t2 = 1_766_650_050_000;
    $t3 = 1_766_650_055_000;
    $t4 = 1_766_650_060_000;

    WatchHistory::query()->create([
        'slug' => 'concurrent-updated',
        'title' => 'Concurrent Updated',
        'poster' => '',
        'episode_number' => 2,
        'episodes_count' => 20,
        'watched' => [1, 2],
        'resume_seconds' => 15,
        'deleted' => false,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => $t1,
    ]);

    WatchHistory::query()->create([
        'slug' => 'concurrent-restored',
        'title' => 'Concurrent Restored',
        'poster' => '',
        'episode_number' => 1,
        'episodes_count' => 10,
        'watched' => [1],
        'resume_seconds' => 5,
        'deleted' => true,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => $t1,
    ]);

    WatchHistory::query()->create([
        'slug' => 'stale-absent',
        'title' => 'Stale Absent',
        'poster' => '',
        'episode_number' => 1,
        'episodes_count' => 8,
        'watched' => [1],
        'resume_seconds' => 10,
        'deleted' => false,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => $t0,
    ]);

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use ($t1, $t2, $t3, $t4) {
            if ($request->method() === 'GET') {
                // Simulate concurrent PUT finishing and cleaning rows while GET is in flight.
                WatchHistory::query()->where('slug', 'concurrent-updated')->update([
                    'episode_number' => 5,
                    'resume_seconds' => 90,
                    'watched' => json_encode([1, 2, 5], JSON_THROW_ON_ERROR),
                    'deleted' => false,
                    'dirty' => false,
                    'synced' => true,
                    'updated_at_ms' => $t2,
                ]);

                WatchHistory::query()->where('slug', 'concurrent-restored')->update([
                    'deleted' => false,
                    'dirty' => false,
                    'synced' => true,
                    'updated_at_ms' => $t4,
                ]);

                WatchHistory::query()->create([
                    'slug' => 'concurrent-new',
                    'title' => 'Concurrent New',
                    'poster' => '',
                    'episode_number' => 1,
                    'episodes_count' => 12,
                    'watched' => [1],
                    'resume_seconds' => 30,
                    'deleted' => false,
                    'dirty' => false,
                    'synced' => true,
                    'updated_at_ms' => $t3,
                ]);

                return Http::response([
                    'items' => [
                        [
                            'slug' => 'concurrent-updated',
                            'title' => 'Concurrent Updated',
                            'poster' => '',
                            'episodeNumber' => 2,
                            'episodesCount' => 20,
                            'watched' => [1, 3],
                            'resumeSeconds' => 15,
                            'updatedAt' => $t1,
                            'deleted' => false,
                        ],
                    ],
                ], 200);
            }

            return Http::response(['items' => []], 200);
        },
    ]);

    $history = app(WatchHistoryService::class);
    $history->syncWithServer();

    $updated = $history->getForSeries('concurrent-updated');
    expect($updated)->not->toBeNull();
    expect($updated['episodeNumber'])->toBe(5);
    expect($updated['resumeSeconds'])->toBe(90);
    expect($updated['watched'])->toBe([1, 2, 3, 5]);
    expect($updated['updatedAt'])->toBe($t2);
    expect($updated['dirty'])->toBeFalse();
    expect($updated['synced'])->toBeTrue();

    $newRow = $history->getForSeries('concurrent-new');
    expect($newRow)->not->toBeNull();
    expect($newRow['updatedAt'])->toBe($t3);
    expect($newRow['dirty'])->toBeFalse();
    expect($newRow['synced'])->toBeTrue();

    $restored = $history->getForSeries('concurrent-restored');
    expect($restored)->not->toBeNull();
    expect($restored['updatedAt'])->toBe($t4);
    expect($restored['deleted'])->toBeFalse();

    expect(WatchHistory::query()->where('slug', 'stale-absent')->exists())->toBeFalse();
});

it('preserves unsent dirty archive tombstones on failed 503 sign-out and syncs them when user a signs back in', function (): void {
    $client = app(ReelfluxSyncClient::class);
    $history = app(WatchHistoryService::class);

    seedSignedInUser('tok_a_1', 'user_a');

    $history->recordProgress([
        'slug' => 'user-a-archived-unsent',
        'title' => 'User A Archived Unsent',
        'poster' => '',
        'episodesCount' => 10,
    ], 3, 25, false, false);

    WatchHistory::query()->create([
        'slug' => 'user-a-archived-synced',
        'title' => 'User A Archived Synced',
        'poster' => '',
        'episode_number' => 2,
        'episodes_count' => 10,
        'watched' => [1, 2],
        'resume_seconds' => 10,
        'deleted' => true,
        'dirty' => false,
        'synced' => true,
        'updated_at_ms' => now()->getTimestampMs(),
    ]);

    $pushedToUserA = [];

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use (&$pushedToUserA) {
            $auth = $request->header('Authorization')[0] ?? '';

            if ($request->method() === 'PUT') {
                if ($auth === 'Bearer tok_a_1') {
                    return Http::response(['error' => 'Service Unavailable'], 503);
                }

                $items = $request->data()['items'] ?? [];
                $pushedToUserA = array_merge($pushedToUserA, $items);

                return Http::response([
                    'items' => array_map(
                        static fn (array $item): array => [
                            'slug' => $item['slug'],
                            'updatedAt' => now()->getTimestampMs() + 10_000,
                        ],
                        $items,
                    ),
                ], 200);
            }

            // Server still has the older active row until the dirty tombstone pushes.
            return Http::response([
                'items' => [
                    [
                        'slug' => 'user-a-archived-unsent',
                        'title' => 'User A Archived Unsent',
                        'poster' => '',
                        'episodeNumber' => 3,
                        'episodesCount' => 10,
                        'watched' => [1, 2, 3],
                        'resumeSeconds' => 25,
                        'updatedAt' => now()->getTimestampMs() - 10_000,
                        'deleted' => false,
                    ],
                ],
            ], 200);
        },
        'https://reelflux.nanika.moe/api/auth/sign-out' => Http::response(null, 200),
        'https://reelflux.nanika.moe/api/auth/mobile/exchange' => Http::response([
            'token' => 'tok_a_2',
            'user' => [
                'id' => 'user_a',
                'name' => 'User A',
                'email' => 'a@example.com',
                'image' => null,
            ],
        ], 200),
    ]);

    $history->removeOrArchive('user-a-archived-unsent', true);
    $client->signOut();

    $unsentRow = WatchHistory::query()->where('slug', 'user-a-archived-unsent')->first();
    expect($unsentRow)->not->toBeNull();
    expect($unsentRow->deleted)->toBeTrue();
    expect($unsentRow->dirty)->toBeTrue();
    expect(WatchHistory::query()->where('slug', 'user-a-archived-synced')->exists())->toBeFalse();

    $client->startGoogleSignIn();
    $userA = $client->completeSignInWithOneTimeToken('ott_a_2');

    expect($userA['id'])->toBe('user_a');
    expect($pushedToUserA)->toHaveCount(1);
    expect($pushedToUserA[0]['slug'])->toBe('user-a-archived-unsent');
    expect($pushedToUserA[0]['deleted'])->toBeTrue();

    $unsentRow->refresh();
    expect($unsentRow->deleted)->toBeTrue();
    expect($unsentRow->dirty)->toBeFalse();
    expect($unsentRow->synced)->toBeTrue();
    expect($history->getForSeries('user-a-archived-unsent'))->toBeNull();
});

it('strictly increments per-row updated_at_ms across consecutive writes on a slow device clock and keeps dirty flag', function (): void {
    seedSignedInUser('tok_mono', 'user_1');

    $serverAheadMs = now()->addMinutes(5)->getTimestampMs();
    AppSetting::setValue(WatchHistoryService::SETTING_MAX_SERVER_UPDATED_AT_MS, (string) $serverAheadMs);

    $history = app(WatchHistoryService::class);
    $series = ['slug' => 'mono-show', 'title' => 'Mono Show', 'poster' => '', 'episodesCount' => 12];

    $first = $history->recordProgress($series, 1, 10, false, false);
    $second = $history->recordProgress($series, 1, 20, false, false);

    expect($first['updatedAt'])->toBe($serverAheadMs + 1);
    expect($second['updatedAt'])->toBe($first['updatedAt'] + 1);
    expect($second['dirty'])->toBeTrue();

    $concurrentWrite = null;
    $putAttempts = 0;

    Http::fake([
        'https://reelflux.nanika.moe/api/history' => function (Request $request) use ($history, $series, &$concurrentWrite, &$putAttempts) {
            if ($request->method() === 'PUT') {
                $putAttempts++;

                if ($putAttempts === 1) {
                    // Simulate a newer write occurring while the first push is in flight.
                    $concurrentWrite = $history->recordProgress($series, 2, 30, false, false);

                    return Http::response([
                        'items' => [
                            ['slug' => 'mono-show', 'updatedAt' => now()->addMinutes(5)->getTimestampMs()],
                        ],
                    ], 200);
                }

                return Http::response(['error' => 'Service Unavailable'], 503);
            }

            return Http::response(['items' => []], 503);
        },
    ]);

    $history->flushPendingChanges();

    $afterPush = WatchHistory::query()->where('slug', 'mono-show')->first();
    expect($concurrentWrite)->not->toBeNull();
    expect($concurrentWrite['updatedAt'])->toBe($second['updatedAt'] + 1);
    expect($afterPush->episode_number)->toBe(2);
    expect($afterPush->resume_seconds)->toBe(30);
    expect($afterPush->updated_at_ms)->toBe($concurrentWrite['updatedAt']);
    expect($afterPush->dirty)->toBeTrue();

    $history->removeOrArchive('mono-show', true);
    $archived = WatchHistory::query()->where('slug', 'mono-show')->first();
    expect($archived->deleted)->toBeTrue();
    expect($archived->dirty)->toBeTrue();
    expect($archived->updated_at_ms)->toBe($concurrentWrite['updatedAt'] + 1);

    $restored = $history->restoreFromArchive('mono-show');
    expect($restored)->not->toBeNull();
    expect($restored['deleted'])->toBeFalse();
    expect($restored['dirty'])->toBeTrue();
    expect($restored['updatedAt'])->toBe($archived->updated_at_ms + 1);
});
