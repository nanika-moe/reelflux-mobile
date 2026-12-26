<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\WatchHistory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Facades\Browser;
use Throwable;

class ReelfluxSyncClient
{
    public const SETTING_BEARER_TOKEN = 'auth.bearer_token';

    public const SETTING_USER_JSON = 'auth.user_json';

    public const SETTING_EXPIRES_AT = 'auth.expires_at';

    public const SETTING_LAST_USER_ID = 'auth.last_user_id';

    public const SETTING_LAST_SESSION_CHECK_MS = 'auth.last_session_check_ms';

    public const SETTING_LAST_VERIFIED_AT_MS = 'auth.last_verified_at_ms';

    public const SETTING_PKCE_VERIFIER = 'auth.pkce_verifier';

    public const SETTING_PKCE_EXPIRES_AT_MS = 'auth.pkce_expires_at_ms';

    private const SETTING_PREVIOUS_SYNCED_SLUGS = 'auth.previous_synced_slugs';

    private const SETTING_OWNED_SLUGS_PREFIX = 'auth.owned_slugs.';

    private const PKCE_TTL_MS = 600_000;

    private const HISTORY_BATCH_SIZE = 50;

    private const REPORT_NOTE_MAX = 300;

    /**
     * @var list<string>
     */
    private const REPORT_REASONS = [
        'wrong-video',
        'stops',
        'audio-subtitles',
        'other',
    ];

    /**
     * @var array<string, string>
     */
    private const REPORT_REASON_ALIASES = [
        'wrong-content' => 'wrong-video',
        'broken-playback' => 'stops',
        'bad-audio-subs' => 'audio-subtitles',
    ];

    /**
     * @var list<string>
     */
    private const REPORT_STATUSES = [
        'loading',
        'playing',
        'paused',
        'error',
    ];

    /**
     * @var list<string>
     */
    private const FAILURE_STAGES = [
        'chain',
        'no-sources',
        'episode-api',
    ];

    public function startGoogleSignIn(): string
    {
        $verifier = $this->base64UrlEncode(random_bytes(32));
        $challenge = $this->base64UrlEncode(hash('sha256', $verifier, true));

        AppSetting::setValue(self::SETTING_PKCE_VERIFIER, Crypt::encryptString($verifier));
        AppSetting::setValue(self::SETTING_PKCE_EXPIRES_AT_MS, (string) (now()->getTimestampMs() + self::PKCE_TTL_MS));

        $scheme = (string) config('reelflux.deeplink_scheme', 'reelflux');
        $url = $this->webBaseUrl()
            .'/api/auth/mobile/google?scheme='.rawurlencode($scheme)
            .'&code_challenge='.rawurlencode($challenge);

        try {
            Browser::auth($url);
        } catch (Throwable) {
            // Browser bridge may be unavailable off-device.
        }

        return $url;
    }

    /**
     * @return array{id: string, name: string, email: string, image: ?string}|null
     */
    public function completeSignInWithOneTimeToken(string $ott): ?array
    {
        $tokenInput = trim($ott);

        if ($tokenInput === '') {
            return null;
        }

        $codeVerifier = $this->consumePkceVerifier();

        if ($codeVerifier === null) {
            return null;
        }

        try {
            $response = $this->http()->post($this->apiBaseUrl().'/api/auth/mobile/exchange', [
                'token' => $tokenInput,
                'codeVerifier' => $codeVerifier,
            ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data)) {
            return null;
        }

        $bearerToken = $data['token'] ?? null;
        $user = $this->normalizeUser($data['user'] ?? null);

        if (! is_string($bearerToken) || trim($bearerToken) === '' || $user === null) {
            return null;
        }

        $lastUserId = AppSetting::getValue(self::SETTING_LAST_USER_ID);
        $activeUserId = $this->readStoredUserId();
        $previousUserId = ($lastUserId !== null && $lastUserId !== '') ? $lastUserId : $activeUserId;

        if ($activeUserId !== null && $activeUserId !== $user['id']) {
            $this->rememberSyncedSlugsForLastUser($activeUserId);
        }

        if ($previousUserId !== null && $previousUserId !== '' && $previousUserId !== $user['id']) {
            $previousSlugs = [
                ...$this->loadPreviousSyncedSlugs(),
                ...$this->loadOwnedSlugs($previousUserId),
            ];

            if ($activeUserId !== null && $activeUserId !== $previousUserId && $activeUserId !== $user['id']) {
                $previousSlugs = [...$previousSlugs, ...$this->loadOwnedSlugs($activeUserId)];
            }

            $previousSlugs = array_values(array_unique($previousSlugs));

            WatchHistory::query()->where('synced', true)->delete();

            foreach (array_chunk($previousSlugs, 500) as $chunk) {
                WatchHistory::query()->whereIn('slug', $chunk)->delete();
            }

            AppSetting::setValue($this->ownedSlugsKey($previousUserId), null);

            if ($activeUserId !== null && $activeUserId !== $previousUserId && $activeUserId !== $user['id']) {
                AppSetting::setValue($this->ownedSlugsKey($activeUserId), null);
            }

            AppSetting::setValue(self::SETTING_PREVIOUS_SYNCED_SLUGS, null);
        } else {
            $previousSlugs = $this->loadPreviousSyncedSlugs();

            if ($previousSlugs !== []) {
                $this->saveOwnedSlugs(
                    $user['id'],
                    [...$this->loadOwnedSlugs($user['id']), ...$previousSlugs],
                );
            }

            AppSetting::setValue(self::SETTING_PREVIOUS_SYNCED_SLUGS, null);
        }

        AppSetting::setValue(self::SETTING_LAST_USER_ID, $user['id']);
        AppSetting::setValue(self::SETTING_BEARER_TOKEN, Crypt::encryptString(trim($bearerToken)));
        AppSetting::setValue(self::SETTING_USER_JSON, json_encode($user, JSON_THROW_ON_ERROR));
        $this->setLastVerifiedAtMs(now()->getTimestampMs());

        $expiresAtSeconds = $this->normalizeExpiresAtToSeconds($data['expiresAt'] ?? $data['expires_at'] ?? null);
        AppSetting::setValue(self::SETTING_EXPIRES_AT, $expiresAtSeconds !== null ? (string) $expiresAtSeconds : null);

        try {
            app(WatchHistoryService::class)->syncWithServer();
        } catch (Throwable) {
            // Sync failure must not invalidate a completed sign-in.
        }

        return $user;
    }

    /**
     * @return array{id: string, name: string, email: string, image: ?string}|null
     */
    public function verifySessionIfStale(int $maxAgeSeconds = 300): ?array
    {
        if ($this->bearerToken() === null) {
            return null;
        }

        $lastVerifiedAtMs = $this->getLastVerifiedAtMs();

        if ($lastVerifiedAtMs !== null) {
            $elapsedMs = now()->getTimestampMs() - $lastVerifiedAtMs;

            if ($elapsedMs >= 0 && $elapsedMs < ($maxAgeSeconds * 1000)) {
                return $this->currentUser(false);
            }
        }

        return $this->currentUser(true);
    }

    /**
     * @return array{id: string, name: string, email: string, image: ?string}|null
     */
    public function currentUser(bool $refresh = false): ?array
    {
        $bearerToken = $this->bearerToken();

        if ($bearerToken === null) {
            return null;
        }

        if ($refresh) {
            $refreshed = $this->refreshSession($bearerToken);

            if ($refreshed['resolved']) {
                return $refreshed['user'];
            }
        }

        if ($this->isSessionExpired()) {
            $this->clearAuthSettings();

            return null;
        }

        $raw = AppSetting::getValue(self::SETTING_USER_JSON);

        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return $this->normalizeUser($decoded);
    }

    public function bearerToken(): ?string
    {
        if ($this->isSessionExpired()) {
            $this->clearAuthSettings();

            return null;
        }

        $encrypted = AppSetting::getValue(self::SETTING_BEARER_TOKEN);

        if ($encrypted === null || trim($encrypted) === '') {
            return null;
        }

        try {
            $token = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            $this->clearAuthSettings();

            return null;
        }

        $trimmed = trim($token);

        return $trimmed !== '' ? $trimmed : null;
    }

    public function isSignedIn(): bool
    {
        return $this->bearerToken() !== null && $this->currentUser() !== null;
    }

    public function signOut(): void
    {
        $activeUserId = $this->readStoredUserId();
        $token = $this->bearerToken();

        if ($activeUserId !== null) {
            AppSetting::setValue(self::SETTING_LAST_USER_ID, $activeUserId);
        }

        if ($token !== null) {
            try {
                app(WatchHistoryService::class)->flushPendingChanges();
            } catch (Throwable) {
                // Best-effort flush must not block sign-out.
            }

            try {
                $this->http($token)
                    ->withBody('{}', 'application/json')
                    ->post($this->apiBaseUrl().'/api/auth/sign-out');
            } catch (Throwable) {
                // Local sign-out always succeeds even when offline.
            }
        }

        $this->rememberSyncedSlugsForLastUser();
        $this->clearAuthSettings();

        WatchHistory::query()->where('deleted', true)->where('dirty', false)->delete();
        WatchHistory::query()->update(['synced' => false]);
    }

    /**
     * @return list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool}>|null
     */
    public function fetchRemoteHistory(): ?array
    {
        $token = $this->bearerToken();

        if ($token === null) {
            return null;
        }

        try {
            $response = $this->http($token)->get($this->apiBaseUrl().'/api/history');
        } catch (Throwable) {
            return null;
        }

        if ($response->status() === 401) {
            $this->clearAuthSettings();

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
            return null;
        }

        $items = [];

        foreach ($data['items'] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $slug = trim((string) ($raw['slug'] ?? ''));

            if ($slug === '') {
                continue;
            }

            $items[] = [
                'slug' => $slug,
                'title' => (string) ($raw['title'] ?? ''),
                'poster' => (string) ($raw['poster'] ?? ''),
                'episodeNumber' => max(1, (int) ($raw['episodeNumber'] ?? 1)),
                'episodesCount' => max(0, (int) ($raw['episodesCount'] ?? 0)),
                'watched' => $this->normalizeWatched($raw['watched'] ?? []),
                'resumeSeconds' => max(0, (int) ($raw['resumeSeconds'] ?? 0)),
                'updatedAt' => max(0, (int) ($raw['updatedAt'] ?? 0)),
                'deleted' => (bool) ($raw['deleted'] ?? false),
            ];
        }

        return $items;
    }

    /**
     * @param  list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, deleted: bool}>  $items
     * @return list<array{slug: string, updatedAt: int}>|null
     */
    public function pushRemoteHistory(array $items): ?array
    {
        $token = $this->bearerToken();

        if ($token === null) {
            return null;
        }

        $normalized = [];

        foreach ($items as $item) {
            $slug = mb_substr(trim((string) ($item['slug'] ?? '')), 0, 200);

            if ($slug === '') {
                continue;
            }

            $normalized[] = [
                'slug' => $slug,
                'title' => mb_substr((string) ($item['title'] ?? ''), 0, 500),
                'poster' => mb_substr((string) ($item['poster'] ?? ''), 0, 2000),
                'episodeNumber' => max(1, (int) ($item['episodeNumber'] ?? 1)),
                'episodesCount' => max(0, (int) ($item['episodesCount'] ?? 0)),
                'watched' => array_slice($this->normalizeWatched($item['watched'] ?? []), 0, 5000),
                'resumeSeconds' => max(0, (int) ($item['resumeSeconds'] ?? 0)),
                'deleted' => (bool) ($item['deleted'] ?? false),
            ];
        }

        if ($normalized === []) {
            return [];
        }

        $confirmed = [];
        $hadFailure = false;
        $maxServerMs = 0;

        foreach (array_chunk($normalized, self::HISTORY_BATCH_SIZE) as $batch) {
            try {
                $response = $this->http($token)->put($this->apiBaseUrl().'/api/history', [
                    'items' => $batch,
                ]);
            } catch (Throwable) {
                $hadFailure = true;

                continue;
            }

            if (! $response->successful()) {
                $hadFailure = true;

                continue;
            }

            $dateHeader = trim($response->header('Date'));

            if ($dateHeader !== '') {
                $parsedDate = strtotime($dateHeader);

                if ($parsedDate !== false && $parsedDate > 0) {
                    $maxServerMs = max($maxServerMs, $parsedDate * 1000);
                }
            }

            $data = $response->json();

            if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
                $hadFailure = true;

                continue;
            }

            foreach ($data['items'] as $saved) {
                if (! is_array($saved)) {
                    continue;
                }

                $slug = trim((string) ($saved['slug'] ?? ''));

                if ($slug === '') {
                    continue;
                }

                $updatedAt = max(0, (int) ($saved['updatedAt'] ?? 0));

                if ($updatedAt > $maxServerMs) {
                    $maxServerMs = $updatedAt;
                }

                $confirmed[] = [
                    'slug' => $slug,
                    'updatedAt' => $updatedAt,
                ];
            }
        }

        if ($maxServerMs > 0) {
            WatchHistoryService::recordServerTimestampMs($maxServerMs);
        }

        if ($hadFailure && $confirmed === []) {
            return null;
        }

        return $confirmed;
    }

    /**
     * @return list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, archivedAt: int}>
     */
    public function fetchRemoteArchive(): array
    {
        $token = $this->bearerToken();

        if ($token === null) {
            return [];
        }

        try {
            $response = $this->http($token)->get($this->apiBaseUrl().'/api/history/archive');
        } catch (Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $data = $response->json();

        if (! is_array($data) || ! isset($data['items']) || ! is_array($data['items'])) {
            return [];
        }

        $items = [];

        foreach ($data['items'] as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $slug = trim((string) ($raw['slug'] ?? ''));

            if ($slug === '') {
                continue;
            }

            $items[] = [
                'slug' => $slug,
                'title' => (string) ($raw['title'] ?? ''),
                'poster' => (string) ($raw['poster'] ?? ''),
                'episodeNumber' => max(1, (int) ($raw['episodeNumber'] ?? 1)),
                'episodesCount' => max(0, (int) ($raw['episodesCount'] ?? 0)),
                'watched' => $this->normalizeWatched($raw['watched'] ?? []),
                'resumeSeconds' => max(0, (int) ($raw['resumeSeconds'] ?? 0)),
                'archivedAt' => max(0, (int) ($raw['archivedAt'] ?? 0)),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendPlaybackReport(array $payload): bool
    {
        $slug = mb_substr(trim((string) ($payload['slug'] ?? '')), 0, 200);

        if ($slug === '') {
            return false;
        }

        $rawReason = (string) ($payload['reason'] ?? 'other');
        $reason = self::REPORT_REASON_ALIASES[$rawReason] ?? $rawReason;

        if (! in_array($reason, self::REPORT_REASONS, true)) {
            $reason = 'other';
        }

        $rawStatus = (string) ($payload['status'] ?? 'error');
        $status = in_array($rawStatus, self::REPORT_STATUSES, true) ? $rawStatus : 'error';

        $body = [
            'slug' => $slug,
            'bookId' => mb_substr((string) ($payload['bookId'] ?? ''), 0, 200),
            'episode' => max(0, min(100_000, (int) ($payload['episode'] ?? 0))),
            'serial' => max(0, min(100_000, (int) ($payload['serial'] ?? 0))),
            'reason' => $reason,
            'note' => mb_substr(trim((string) ($payload['note'] ?? '')), 0, self::REPORT_NOTE_MAX),
            'source' => mb_substr((string) ($payload['source'] ?? ''), 0, 100),
            'host' => mb_substr((string) ($payload['host'] ?? ''), 0, 200),
            'via' => mb_substr((string) ($payload['via'] ?? ''), 0, 200),
            'status' => $status,
            'position' => max(0, min(1_000_000, (int) ($payload['position'] ?? 0))),
        ];

        try {
            $response = $this->http($this->bearerToken())->post($this->apiBaseUrl().'/api/playback-report', $body);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function sendPlaybackFailure(array $payload): bool
    {
        $slug = mb_substr(trim((string) ($payload['slug'] ?? '')), 0, 200);

        if ($slug === '') {
            return false;
        }

        $rawStage = (string) ($payload['stage'] ?? 'chain');
        $stage = in_array($rawStage, self::FAILURE_STAGES, true) ? $rawStage : 'chain';

        $attempts = [];
        $rawAttempts = $payload['attempts'] ?? [];

        if (is_array($rawAttempts)) {
            foreach (array_slice($rawAttempts, 0, 20) as $attempt) {
                if (! is_array($attempt)) {
                    continue;
                }

                $attempts[] = [
                    'host' => mb_substr((string) ($attempt['host'] ?? ''), 0, 200),
                    'via' => mb_substr((string) ($attempt['via'] ?? ''), 0, 200),
                    'error' => mb_substr((string) ($attempt['error'] ?? ''), 0, 200),
                ];
            }
        }

        $body = [
            'slug' => $slug,
            'bookId' => mb_substr((string) ($payload['bookId'] ?? ''), 0, 200),
            'episode' => max(0, min(100_000, (int) ($payload['episode'] ?? 0))),
            'serial' => max(0, min(100_000, (int) ($payload['serial'] ?? 0))),
            'source' => mb_substr((string) ($payload['source'] ?? ''), 0, 100),
            'stage' => $stage,
            'refreshed' => (bool) ($payload['refreshed'] ?? false),
            'attempts' => $attempts,
        ];

        try {
            $response = $this->http($this->bearerToken())->post($this->apiBaseUrl().'/api/playback-failure', $body);

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{resolved: bool, user: ?array{id: string, name: string, email: string, image: ?string}}
     */
    private function refreshSession(string $bearerToken): array
    {
        try {
            $response = $this->http($bearerToken, 4, 2)->get($this->apiBaseUrl().'/api/auth/get-session');
        } catch (Throwable) {
            return ['resolved' => false, 'user' => null];
        }

        if ($response->status() === 401 || $response->status() === 403) {
            $this->clearAuthSettings();

            return ['resolved' => true, 'user' => null];
        }

        if (! $response->successful()) {
            return ['resolved' => false, 'user' => null];
        }

        $rawBody = trim($response->body());
        $data = $response->json();

        if ($rawBody === '' || $rawBody === 'null' || $data === null || $data === []) {
            $this->clearAuthSettings();

            return ['resolved' => true, 'user' => null];
        }

        if (! is_array($data)) {
            return ['resolved' => false, 'user' => null];
        }

        $user = $this->normalizeUser($data['user'] ?? null);

        if ($user === null) {
            $this->clearAuthSettings();

            return ['resolved' => true, 'user' => null];
        }

        AppSetting::setValue(self::SETTING_USER_JSON, json_encode($user, JSON_THROW_ON_ERROR));
        AppSetting::setValue(self::SETTING_LAST_USER_ID, $user['id']);
        $this->setLastVerifiedAtMs(now()->getTimestampMs());

        $session = $data['session'] ?? null;

        if (is_array($session)) {
            $expiresAtSeconds = $this->normalizeExpiresAtToSeconds($session['expiresAt'] ?? $session['expires_at'] ?? null);

            if ($expiresAtSeconds !== null) {
                AppSetting::setValue(self::SETTING_EXPIRES_AT, (string) $expiresAtSeconds);
            }
        }

        if ($this->isSessionExpired()) {
            $this->clearAuthSettings();

            return ['resolved' => true, 'user' => null];
        }

        return ['resolved' => true, 'user' => $user];
    }

    private function clearAuthSettings(): void
    {
        $activeUserId = $this->readStoredUserId();

        if ($activeUserId !== null) {
            AppSetting::setValue(self::SETTING_LAST_USER_ID, $activeUserId);
            $this->rememberSyncedSlugsForLastUser($activeUserId);
        }

        AppSetting::setValue(self::SETTING_BEARER_TOKEN, null);
        AppSetting::setValue(self::SETTING_USER_JSON, null);
        AppSetting::setValue(self::SETTING_EXPIRES_AT, null);
        AppSetting::setValue(self::SETTING_LAST_SESSION_CHECK_MS, null);
        AppSetting::setValue(self::SETTING_LAST_VERIFIED_AT_MS, null);
    }

    public function rememberOwnedSlug(string $slug, ?string $userId = null): void
    {
        $normalizedSlug = trim($slug);

        if ($normalizedSlug === '') {
            return;
        }

        $targetUserId = $userId ?? $this->readStoredUserId();

        if ($targetUserId === null || $targetUserId === '') {
            return;
        }

        $owned = $this->loadOwnedSlugs($targetUserId);

        if (in_array($normalizedSlug, $owned, true)) {
            return;
        }

        $owned[] = $normalizedSlug;
        $this->saveOwnedSlugs($targetUserId, $owned);
    }

    private function consumePkceVerifier(): ?string
    {
        $encrypted = AppSetting::getValue(self::SETTING_PKCE_VERIFIER);
        $expiresAtRaw = AppSetting::getValue(self::SETTING_PKCE_EXPIRES_AT_MS);

        AppSetting::setValue(self::SETTING_PKCE_VERIFIER, null);
        AppSetting::setValue(self::SETTING_PKCE_EXPIRES_AT_MS, null);

        if ($encrypted === null || trim($encrypted) === '' || $expiresAtRaw === null || ! is_numeric($expiresAtRaw)) {
            return null;
        }

        if (now()->getTimestampMs() >= (int) $expiresAtRaw) {
            return null;
        }

        try {
            $verifier = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return null;
        }

        $trimmed = trim($verifier);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function readStoredUserId(): ?string
    {
        $raw = AppSetting::getValue(self::SETTING_USER_JSON);

        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $user = $this->normalizeUser(json_decode($raw, true));

        return $user['id'] ?? null;
    }

    private function rememberSyncedSlugsForLastUser(?string $userId = null): void
    {
        $lastUserId = $userId ?? AppSetting::getValue(self::SETTING_LAST_USER_ID);

        if ($lastUserId === null || $lastUserId === '') {
            return;
        }

        $currentOwned = WatchHistory::query()
            ->where(function ($query): void {
                $query->where('synced', true)->orWhere('dirty', true);
            })
            ->pluck('slug')
            ->map(static fn (mixed $slug): string => (string) $slug)
            ->filter(static fn (string $slug): bool => $slug !== '')
            ->all();

        $merged = array_values(array_unique([
            ...$this->loadPreviousSyncedSlugs(),
            ...$this->loadOwnedSlugs($lastUserId),
            ...$currentOwned,
        ]));

        AppSetting::setValue(
            self::SETTING_PREVIOUS_SYNCED_SLUGS,
            $merged !== [] ? json_encode($merged, JSON_THROW_ON_ERROR) : null,
        );
        $this->saveOwnedSlugs($lastUserId, $merged);
    }

    /**
     * @return list<string>
     */
    private function loadPreviousSyncedSlugs(): array
    {
        return $this->loadSlugList(self::SETTING_PREVIOUS_SYNCED_SLUGS);
    }

    /**
     * @return list<string>
     */
    private function loadOwnedSlugs(string $userId): array
    {
        return $this->loadSlugList($this->ownedSlugsKey($userId));
    }

    /**
     * @param  list<string>  $slugs
     */
    private function saveOwnedSlugs(string $userId, array $slugs): void
    {
        $unique = array_values(array_unique(array_filter(
            $slugs,
            static fn (mixed $slug): bool => is_string($slug) && $slug !== '',
        )));

        AppSetting::setValue(
            $this->ownedSlugsKey($userId),
            $unique !== [] ? json_encode($unique, JSON_THROW_ON_ERROR) : null,
        );
    }

    /**
     * @return list<string>
     */
    private function loadSlugList(string $key): array
    {
        $raw = AppSetting::getValue($key);

        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        $slugs = [];

        foreach ($decoded as $item) {
            if (is_string($item) && $item !== '') {
                $slugs[] = $item;
            }
        }

        return array_values(array_unique($slugs));
    }

    private function ownedSlugsKey(string $userId): string
    {
        return self::SETTING_OWNED_SLUGS_PREFIX.$userId;
    }

    private function getLastVerifiedAtMs(): ?int
    {
        $raw = AppSetting::getValue(self::SETTING_LAST_VERIFIED_AT_MS)
            ?? AppSetting::getValue(self::SETTING_LAST_SESSION_CHECK_MS);

        if ($raw === null || ! is_numeric($raw)) {
            return null;
        }

        return (int) $raw;
    }

    private function setLastVerifiedAtMs(int $timestampMs): void
    {
        $value = (string) $timestampMs;

        AppSetting::setValue(self::SETTING_LAST_SESSION_CHECK_MS, $value);
        AppSetting::setValue(self::SETTING_LAST_VERIFIED_AT_MS, $value);
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function isSessionExpired(): bool
    {
        $expiresAtSeconds = $this->normalizeExpiresAtToSeconds(AppSetting::getValue(self::SETTING_EXPIRES_AT));

        if ($expiresAtSeconds === null) {
            return false;
        }

        return now()->getTimestamp() >= $expiresAtSeconds;
    }

    private function normalizeExpiresAtToSeconds(mixed $raw): ?int
    {
        if (is_int($raw)) {
            if ($raw <= 0) {
                return null;
            }

            return $raw > 1_000_000_000_000 ? intdiv($raw, 1000) : $raw;
        }

        if (is_float($raw)) {
            if (! is_finite($raw) || $raw <= 0) {
                return null;
            }

            $rounded = (int) round($raw);

            return $rounded > 1_000_000_000_000 ? intdiv($rounded, 1000) : $rounded;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            $value = (int) round((float) $trimmed);

            if ($value <= 0) {
                return null;
            }

            return $value > 1_000_000_000_000 ? intdiv($value, 1000) : $value;
        }

        $parsed = strtotime($trimmed);

        return $parsed === false || $parsed <= 0 ? null : $parsed;
    }

    /**
     * @return array{id: string, name: string, email: string, image: ?string}|null
     */
    private function normalizeUser(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $id = trim((string) ($raw['id'] ?? ''));
        $email = trim((string) ($raw['email'] ?? ''));

        if ($id === '' || $email === '') {
            return null;
        }

        $image = $raw['image'] ?? null;

        return [
            'id' => $id,
            'name' => (string) ($raw['name'] ?? $email),
            'email' => $email,
            'image' => is_string($image) && trim($image) !== '' ? trim($image) : null,
        ];
    }

    /**
     * @return list<int>
     */
    private function normalizeWatched(mixed $watched): array
    {
        if (! is_array($watched)) {
            return [];
        }

        $unique = [];

        foreach ($watched as $episode) {
            $number = (int) $episode;

            if ($number >= 1) {
                $unique[$number] = $number;
            }
        }

        ksort($unique);

        return array_values($unique);
    }

    private function webBaseUrl(): string
    {
        $configured = rtrim((string) config('reelflux.web_base_url', ''), '/');

        return $configured !== '' ? $configured : $this->apiBaseUrl();
    }

    private function apiBaseUrl(): string
    {
        return rtrim((string) config('reelflux.api_base_url', 'https://mobile-api.nanika.moe'), '/');
    }

    private function http(?string $bearerToken = null, int $timeout = 5, int $connectTimeout = 2): PendingRequest
    {
        $request = Http::acceptJson()
            ->asJson()
            ->connectTimeout($connectTimeout)
            ->timeout($timeout);

        if ($bearerToken !== null && $bearerToken !== '') {
            $request = $request->withToken($bearerToken);
        }

        return $request;
    }
}
