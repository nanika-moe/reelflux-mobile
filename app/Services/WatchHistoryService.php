<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\WatchHistory;
use Throwable;

class WatchHistoryService
{
    public const HISTORY_LIMIT = 16;

    public const SETTING_DISCORD_ANSWER = 'discord.answer';

    public const SETTING_DISCORD_EXPIRES_AT_MS = 'discord.expires_at_ms';

    public const SETTING_LAST_REMOTE_PUSH_MS = 'history.last_remote_push_ms';

    public const SETTING_MAX_SERVER_UPDATED_AT_MS = 'history.max_server_updated_at_ms';

    private const REMOTE_PUSH_THROTTLE_MS = 30_000;

    private const DISCORD_JOINED_DAYS = 400;

    private const DISCORD_LATER_DAYS = 14;

    private const DAY_MS = 86_400_000;

    public function __construct(public ReelfluxSyncClient $syncClient) {}

    /**
     * @return list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool, dirty: bool, synced: bool}>
     */
    public function continueWatching(int $limit = self::HISTORY_LIMIT): array
    {
        $rows = WatchHistory::query()
            ->where('deleted', false)
            ->orderByDesc('updated_at_ms')
            ->limit(max(1, $limit))
            ->get();

        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->toHistoryItem($row);
        }

        return $items;
    }

    /**
     * @return array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool, dirty: bool, synced: bool}|null
     */
    public function getForSeries(string $slug): ?array
    {
        $normalizedSlug = trim($slug);

        if ($normalizedSlug === '') {
            return null;
        }

        $row = WatchHistory::query()
            ->where('slug', $normalizedSlug)
            ->where('deleted', false)
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->toHistoryItem($row);
    }

    /**
     * @param  array{slug: string, title?: string, poster?: string, episodesCount?: int, episodes_count?: int}  $series
     * @return array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool, dirty: bool, synced: bool}
     */
    public function recordProgress(
        array $series,
        int $episodeNumber,
        int $positionSeconds,
        bool $markWatched = false,
        bool $syncRemote = true,
    ): array {
        $slug = mb_substr(trim((string) ($series['slug'] ?? '')), 0, 200);
        $episode = max(1, $episodeNumber);
        $position = max(0, $positionSeconds);
        $nowMs = $this->nowMs();
        $existing = WatchHistory::query()->where('slug', $slug)->first();
        $writeTimestampMs = $this->nextLocalWriteTimestampMs($nowMs, (int) ($existing?->updated_at_ms ?? 0));
        $watched = $this->normalizeWatched($existing?->watched ?? []);

        if ($markWatched || $position >= 5) {
            $watched = $this->mergeWatched($watched, [$episode]);
        }

        $incomingTitle = (string) ($series['title'] ?? '');
        $incomingPoster = (string) ($series['poster'] ?? '');
        $incomingCount = max(0, (int) ($series['episodesCount'] ?? $series['episodes_count'] ?? 0));

        $row = WatchHistory::query()->updateOrCreate(
            ['slug' => $slug],
            [
                'title' => $incomingTitle !== '' ? mb_substr($incomingTitle, 0, 500) : (string) ($existing?->title ?? ''),
                'poster' => $incomingPoster !== '' ? mb_substr($incomingPoster, 0, 2000) : (string) ($existing?->poster ?? ''),
                'episode_number' => $episode,
                'episodes_count' => $incomingCount > 0 ? $incomingCount : (int) ($existing?->episodes_count ?? 0),
                'watched' => $watched,
                'resume_seconds' => $position,
                'deleted' => false,
                'dirty' => true,
                'synced' => false,
                'updated_at_ms' => $writeTimestampMs,
            ],
        );

        $activeUser = $this->syncClient->currentUser();

        if ($activeUser !== null) {
            $this->syncClient->rememberOwnedSlug($slug, $activeUser['id']);
        }

        if ($syncRemote && $this->shouldPushProgress($markWatched, $nowMs) && $this->syncClient->bearerToken() !== null) {
            try {
                $this->pushDirtyRows();
                $row->refresh();
            } catch (Throwable) {
                // Keep dirty flag so next sync retries.
            }
        }

        return $this->toHistoryItem($row);
    }

    public function removeOrArchive(string $slug, bool $isSignedIn): void
    {
        $normalizedSlug = trim($slug);

        if ($normalizedSlug === '') {
            return;
        }

        if (! $isSignedIn) {
            WatchHistory::query()->where('slug', $normalizedSlug)->delete();

            return;
        }

        $row = WatchHistory::query()->where('slug', $normalizedSlug)->first();

        if ($row === null) {
            return;
        }

        $row->update([
            'deleted' => true,
            'dirty' => true,
            'synced' => false,
            'updated_at_ms' => $this->nextLocalWriteTimestampMs($this->nowMs(), (int) $row->updated_at_ms),
        ]);

        $activeUser = $this->syncClient->currentUser();

        if ($activeUser !== null) {
            $this->syncClient->rememberOwnedSlug($normalizedSlug, $activeUser['id']);
        }

        if ($this->syncClient->bearerToken() !== null) {
            try {
                $this->pushDirtyRows();
            } catch (Throwable) {
                // Keep tombstone dirty so next sync archives it remotely.
            }
        }
    }

    /**
     * @return list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, archivedAt: int}>
     */
    public function listArchive(): array
    {
        if (! $this->syncClient->isSignedIn()) {
            return [];
        }

        $bySlug = [];
        $restoredSlugs = WatchHistory::query()
            ->where('deleted', false)
            ->where('dirty', true)
            ->pluck('slug')
            ->all();
        $restoredLookup = array_fill_keys($restoredSlugs, true);

        foreach ($this->syncClient->fetchRemoteArchive() as $remoteItem) {
            if (isset($restoredLookup[$remoteItem['slug']])) {
                continue;
            }

            $bySlug[$remoteItem['slug']] = $remoteItem;
        }

        $localDeleted = WatchHistory::query()
            ->where('deleted', true)
            ->orderByDesc('updated_at_ms')
            ->get();

        foreach ($localDeleted as $row) {
            $localItem = [
                'slug' => (string) $row->slug,
                'title' => (string) $row->title,
                'poster' => (string) $row->poster,
                'episodeNumber' => max(1, (int) $row->episode_number),
                'episodesCount' => max(0, (int) $row->episodes_count),
                'watched' => $this->normalizeWatched($row->watched ?? []),
                'resumeSeconds' => max(0, (int) $row->resume_seconds),
                'archivedAt' => max(0, (int) $row->updated_at_ms),
            ];

            if (! isset($bySlug[$localItem['slug']]) || $localItem['archivedAt'] >= $bySlug[$localItem['slug']]['archivedAt']) {
                $bySlug[$localItem['slug']] = $localItem;
            }
        }

        $items = array_values($bySlug);
        usort($items, static fn (array $a, array $b): int => $b['archivedAt'] <=> $a['archivedAt']);

        return $items;
    }

    /**
     * @param  array{title?: string, poster?: string, episodeNumber?: int, episodesCount?: int, watched?: list<int>, resumeSeconds?: int}|null  $fallbackMeta
     * @return array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool, dirty: bool, synced: bool}|null
     */
    public function restoreFromArchive(string $slug, ?array $fallbackMeta = null): ?array
    {
        $normalizedSlug = trim($slug);

        if ($normalizedSlug === '') {
            return null;
        }

        $existing = WatchHistory::query()->where('slug', $normalizedSlug)->first();

        if ($existing === null && $fallbackMeta === null) {
            return null;
        }

        $title = $existing !== null && (string) $existing->title !== ''
            ? (string) $existing->title
            : mb_substr((string) ($fallbackMeta['title'] ?? ''), 0, 500);
        $poster = $existing !== null && (string) $existing->poster !== ''
            ? (string) $existing->poster
            : mb_substr((string) ($fallbackMeta['poster'] ?? ''), 0, 2000);
        $episodeNumber = $existing !== null
            ? max(1, (int) $existing->episode_number)
            : max(1, (int) ($fallbackMeta['episodeNumber'] ?? 1));
        $episodesCount = $existing !== null && (int) $existing->episodes_count > 0
            ? (int) $existing->episodes_count
            : max(0, (int) ($fallbackMeta['episodesCount'] ?? 0));

        $existingWatched = $existing !== null ? $this->normalizeWatched($existing->watched ?? []) : [];
        $fallbackWatched = $this->normalizeWatched($fallbackMeta['watched'] ?? []);
        $watched = $this->mergeWatched($existingWatched, $fallbackWatched);

        $resumeSeconds = $existing !== null
            ? max(0, (int) $existing->resume_seconds)
            : max(0, (int) ($fallbackMeta['resumeSeconds'] ?? 0));

        if ($resumeSeconds === 0 && isset($fallbackMeta['resumeSeconds'])) {
            $resumeSeconds = max(0, (int) $fallbackMeta['resumeSeconds']);
        }

        $isSignedIn = $this->syncClient->bearerToken() !== null;
        $activeUser = $isSignedIn ? $this->syncClient->currentUser() : null;
        $pulledRemote = false;
        $remotePullSucceeded = false;
        $updatedAtMs = $this->nextLocalWriteTimestampMs($this->nowMs(), (int) ($existing?->updated_at_ms ?? 0));

        if ($isSignedIn && $watched === []) {
            $pulledRemote = true;
            $remoteItems = $this->syncClient->fetchRemoteHistory();

            if ($remoteItems !== null) {
                $remotePullSucceeded = true;

                foreach ($remoteItems as $remote) {
                    if ($remote['slug'] !== $normalizedSlug) {
                        continue;
                    }

                    $watched = $this->mergeWatched($watched, $remote['watched']);
                    $updatedAtMs = max($updatedAtMs, $remote['updatedAt']);

                    if ($resumeSeconds === 0 && $remote['resumeSeconds'] > 0) {
                        $resumeSeconds = $remote['resumeSeconds'];
                    }

                    if ($title === '' && $remote['title'] !== '') {
                        $title = mb_substr($remote['title'], 0, 500);
                    }

                    if ($poster === '' && $remote['poster'] !== '') {
                        $poster = mb_substr($remote['poster'], 0, 2000);
                    }

                    if ($episodesCount === 0 && $remote['episodesCount'] > 0) {
                        $episodesCount = $remote['episodesCount'];
                    }

                    if ($existing === null && $remote['episodeNumber'] > $episodeNumber) {
                        $episodeNumber = $remote['episodeNumber'];
                    }

                    break;
                }
            }
        }

        $row = WatchHistory::query()->updateOrCreate(
            ['slug' => $normalizedSlug],
            [
                'title' => $title,
                'poster' => $poster,
                'episode_number' => $episodeNumber,
                'episodes_count' => $episodesCount,
                'watched' => $watched,
                'resume_seconds' => $resumeSeconds,
                'deleted' => false,
                'dirty' => true,
                'synced' => false,
                'updated_at_ms' => $updatedAtMs,
            ],
        );

        if ($activeUser !== null) {
            $this->syncClient->rememberOwnedSlug($normalizedSlug, $activeUser['id']);
        }

        if ($isSignedIn) {
            try {
                if ($pulledRemote) {
                    if ($remotePullSucceeded) {
                        $this->pushDirtyRows();
                    }
                } else {
                    $this->syncWithServer();
                }

                $fresh = WatchHistory::query()->where('slug', $normalizedSlug)->first();

                if ($fresh !== null) {
                    $row = $fresh;
                }
            } catch (Throwable) {
                // Keep restored row dirty locally.
            }
        }

        return $this->toHistoryItem($row);
    }

    public function flushPendingChanges(): void
    {
        if ($this->syncClient->bearerToken() === null) {
            return;
        }

        $this->pushDirtyRows();
    }

    public function syncWithServer(): void
    {
        if ($this->syncClient->bearerToken() === null) {
            return;
        }

        $preFetchCleanVersions = WatchHistory::query()
            ->where('synced', true)
            ->where('dirty', false)
            ->pluck('updated_at_ms', 'slug')
            ->all();

        $remoteItems = $this->syncClient->fetchRemoteHistory();

        if ($remoteItems === null) {
            return;
        }

        $remoteBySlug = [];

        foreach ($remoteItems as $item) {
            $remoteBySlug[$item['slug']] = $item;

            if ($item['updatedAt'] > 0) {
                self::recordServerTimestampMs($item['updatedAt']);
            }
        }

        $localRows = WatchHistory::query()->get()->keyBy('slug');

        foreach ($remoteBySlug as $slug => $remote) {
            /** @var WatchHistory|null $local */
            $local = $localRows->get($slug);

            if ($local === null) {
                if ($remote['deleted']) {
                    continue;
                }

                WatchHistory::query()->create([
                    'slug' => $remote['slug'],
                    'title' => mb_substr($remote['title'], 0, 500),
                    'poster' => mb_substr($remote['poster'], 0, 2000),
                    'episode_number' => $remote['episodeNumber'],
                    'episodes_count' => $remote['episodesCount'],
                    'watched' => $this->normalizeWatched($remote['watched']),
                    'resume_seconds' => $remote['resumeSeconds'],
                    'deleted' => false,
                    'dirty' => false,
                    'synced' => true,
                    'updated_at_ms' => $remote['updatedAt'],
                ]);

                continue;
            }

            $localWatched = $this->normalizeWatched($local->watched ?? []);
            $remoteWatched = $this->normalizeWatched($remote['watched']);
            $mergedWatched = $this->mergeWatched($localWatched, $remoteWatched);
            $localHadExtraWatched = count($mergedWatched) > count($remoteWatched);

            if (! $local->dirty) {
                if ($local->synced && $remote['updatedAt'] > 0 && (int) $local->updated_at_ms > $remote['updatedAt']) {
                    if ($mergedWatched !== $localWatched) {
                        $local->update([
                            'watched' => $mergedWatched,
                        ]);
                    }

                    continue;
                }

                $local->update([
                    'title' => $remote['title'] !== '' ? mb_substr($remote['title'], 0, 500) : (string) $local->title,
                    'poster' => $remote['poster'] !== '' ? mb_substr($remote['poster'], 0, 2000) : (string) $local->poster,
                    'episode_number' => $remote['episodeNumber'],
                    'episodes_count' => $remote['episodesCount'] > 0 ? $remote['episodesCount'] : (int) $local->episodes_count,
                    'watched' => $mergedWatched,
                    'resume_seconds' => $remote['resumeSeconds'],
                    'deleted' => $remote['deleted'],
                    'dirty' => false,
                    'synced' => true,
                    'updated_at_ms' => $remote['updatedAt'],
                ]);

                continue;
            }

            if ($remote['updatedAt'] > (int) $local->updated_at_ms) {
                $local->update([
                    'title' => $remote['title'] !== '' ? mb_substr($remote['title'], 0, 500) : (string) $local->title,
                    'poster' => $remote['poster'] !== '' ? mb_substr($remote['poster'], 0, 2000) : (string) $local->poster,
                    'episode_number' => $remote['episodeNumber'],
                    'episodes_count' => max((int) $local->episodes_count, $remote['episodesCount']),
                    'watched' => $mergedWatched,
                    'resume_seconds' => $remote['resumeSeconds'],
                    'deleted' => $remote['deleted'],
                    'dirty' => $localHadExtraWatched,
                    'synced' => ! $localHadExtraWatched,
                    'updated_at_ms' => $remote['updatedAt'],
                ]);

                continue;
            }

            $local->update([
                'title' => (string) $local->title !== '' ? (string) $local->title : mb_substr($remote['title'], 0, 500),
                'poster' => (string) $local->poster !== '' ? (string) $local->poster : mb_substr($remote['poster'], 0, 2000),
                'episodes_count' => max((int) $local->episodes_count, $remote['episodesCount']),
                'watched' => $mergedWatched,
                'dirty' => true,
                'synced' => false,
            ]);
        }

        // Drop previously-synced rows absent from GET /api/history (server stops returning tombstones after 30 days).
        foreach ($localRows as $slug => $local) {
            if (! $local->synced || $local->dirty) {
                continue;
            }

            if (isset($remoteBySlug[$slug])) {
                continue;
            }

            if (! array_key_exists($slug, $preFetchCleanVersions) || (int) $local->updated_at_ms !== (int) $preFetchCleanVersions[$slug]) {
                continue;
            }

            $local->delete();
        }

        $this->pushDirtyRows();
    }

    public function shouldPromptDiscord(): bool
    {
        return $this->discordStatus() === null;
    }

    public function discordStatus(): ?string
    {
        $answer = AppSetting::getValue(self::SETTING_DISCORD_ANSWER);

        if ($answer !== 'joined' && $answer !== 'later') {
            return null;
        }

        $expiresAtRaw = AppSetting::getValue(self::SETTING_DISCORD_EXPIRES_AT_MS);

        if ($expiresAtRaw !== null && is_numeric($expiresAtRaw)) {
            if ($this->nowMs() >= (int) $expiresAtRaw) {
                return null;
            }
        }

        return $answer;
    }

    public function markDiscordPromptAnswer(string $answer): void
    {
        $normalized = $answer === 'joined' ? 'joined' : 'later';
        $days = $normalized === 'joined' ? self::DISCORD_JOINED_DAYS : self::DISCORD_LATER_DAYS;
        $expiresAtMs = $this->nowMs() + ($days * self::DAY_MS);

        AppSetting::setValue(self::SETTING_DISCORD_ANSWER, $normalized);
        AppSetting::setValue(self::SETTING_DISCORD_EXPIRES_AT_MS, (string) $expiresAtMs);
    }

    /**
     * @return array<string, true>
     */
    private function pushDirtyRows(): array
    {
        $dirtyRows = WatchHistory::query()
            ->where('dirty', true)
            ->orderByDesc('updated_at_ms')
            ->get();

        if ($dirtyRows->isEmpty()) {
            return [];
        }

        AppSetting::setValue(self::SETTING_LAST_REMOTE_PUSH_MS, (string) $this->nowMs());

        $snapshotVersions = [];
        $uploads = [];

        foreach ($dirtyRows as $row) {
            $slug = (string) $row->slug;
            $snapshotVersions[$slug] = (int) $row->updated_at_ms;
            $uploads[] = [
                'slug' => $slug,
                'title' => (string) $row->title,
                'poster' => (string) $row->poster,
                'episodeNumber' => max(1, (int) $row->episode_number),
                'episodesCount' => max(0, (int) $row->episodes_count),
                'watched' => $this->normalizeWatched($row->watched ?? []),
                'resumeSeconds' => max(0, (int) $row->resume_seconds),
                'deleted' => (bool) $row->deleted,
            ];
        }

        $confirmed = $this->syncClient->pushRemoteHistory($uploads);

        if ($confirmed === null) {
            return [];
        }

        $confirmedSlugs = [];

        foreach ($confirmed as $saved) {
            $slug = $saved['slug'];

            if (! isset($snapshotVersions[$slug])) {
                continue;
            }

            $fresh = WatchHistory::query()->where('slug', $slug)->first();

            if ($fresh === null || (int) $fresh->updated_at_ms !== $snapshotVersions[$slug]) {
                continue;
            }

            $updateData = [
                'dirty' => false,
                'synced' => true,
            ];

            if ($saved['updatedAt'] > 0) {
                self::recordServerTimestampMs($saved['updatedAt']);
                $updateData['updated_at_ms'] = $saved['updatedAt'];
            }

            $fresh->update($updateData);
            $confirmedSlugs[$slug] = true;
        }

        return $confirmedSlugs;
    }

    /**
     * @return array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, watched: list<int>, resumeSeconds: int, updatedAt: int, deleted: bool, dirty: bool, synced: bool}
     */
    private function toHistoryItem(WatchHistory $row): array
    {
        return [
            'slug' => (string) $row->slug,
            'title' => (string) $row->title,
            'poster' => (string) $row->poster,
            'episodeNumber' => max(1, (int) $row->episode_number),
            'episodesCount' => max(0, (int) $row->episodes_count),
            'watched' => $this->normalizeWatched($row->watched ?? []),
            'resumeSeconds' => max(0, (int) $row->resume_seconds),
            'updatedAt' => max(0, (int) $row->updated_at_ms),
            'deleted' => (bool) $row->deleted,
            'dirty' => (bool) $row->dirty,
            'synced' => (bool) $row->synced,
        ];
    }

    /**
     * @param  list<int>  $left
     * @param  list<int>  $right
     * @return list<int>
     */
    private function mergeWatched(array $left, array $right): array
    {
        return $this->normalizeWatched([...$left, ...$right]);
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

    private function shouldPushProgress(bool $markWatched, int $nowMs): bool
    {
        if ($markWatched) {
            return true;
        }

        $lastPushRaw = AppSetting::getValue(self::SETTING_LAST_REMOTE_PUSH_MS);

        if ($lastPushRaw === null || ! is_numeric($lastPushRaw)) {
            return true;
        }

        $elapsedMs = $nowMs - (int) $lastPushRaw;

        return $elapsedMs < 0 || $elapsedMs >= self::REMOTE_PUSH_THROTTLE_MS;
    }

    public static function recordServerTimestampMs(int $serverMs): void
    {
        if ($serverMs <= 0) {
            return;
        }

        $existingRaw = AppSetting::getValue(self::SETTING_MAX_SERVER_UPDATED_AT_MS);

        if ($existingRaw !== null && is_numeric($existingRaw) && (int) $existingRaw >= $serverMs) {
            return;
        }

        AppSetting::setValue(self::SETTING_MAX_SERVER_UPDATED_AT_MS, (string) $serverMs);
    }

    private function nextLocalWriteTimestampMs(int $nowMs, int $existingRowUpdatedAtMs = 0): int
    {
        $maxServerRaw = AppSetting::getValue(self::SETTING_MAX_SERVER_UPDATED_AT_MS);
        $maxKnownServer = ($maxServerRaw !== null && is_numeric($maxServerRaw)) ? (int) $maxServerRaw : 0;

        $candidates = [$nowMs];

        if ($maxKnownServer > 0) {
            $candidates[] = $maxKnownServer + 1;
        }

        if ($existingRowUpdatedAtMs > 0) {
            $candidates[] = $existingRowUpdatedAtMs + 1;
        }

        return max($candidates);
    }

    private function nowMs(): int
    {
        return now()->getTimestampMs();
    }
}
