<?php

namespace App\NativeComponents;

use App\Models\AppSetting;
use App\Models\WatchHistory;
use App\Services\ReelfluxSyncClient;
use App\Services\WatchHistoryService;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Native\Mobile\Attributes\Lazy;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Facades\Dialog;
use Throwable;

#[Lazy]
class ArchiveScreen extends NativeComponent
{
    private const int HISTORY_SYNC_THROTTLE_MS = 30_000;

    public bool $signedIn = false;

    /**
     * @var list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, archivedAt: int}>
     */
    public array $items = [];

    public function mount(): void
    {
        $this->reloadLocalState();

        if ($this->signedIn) {
            $this->dispatchRemoteSync();
        }
    }

    public function onResume(): void
    {
        $this->reloadLocalState();

        if ($this->signedIn) {
            $this->dispatchRemoteSync();
        }
    }

    public function signInWithGoogle(): void
    {
        app(ReelfluxSyncClient::class)->startGoogleSignIn();
    }

    public function restoreAndPlay(string $slug): void
    {
        $meta = $this->findItem($slug);
        $restored = app(WatchHistoryService::class)->restoreFromArchive($slug, $meta);

        $episode = max(1, (int) ($restored['episodeNumber'] ?? $meta['episodeNumber'] ?? 1));
        $this->navigate('/watch/'.rawurlencode($slug).'/'.$episode);
    }

    public function restoreOnly(string $slug): void
    {
        $meta = $this->findItem($slug);
        $restored = app(WatchHistoryService::class)->restoreFromArchive($slug, $meta);

        $this->reloadLocalState();

        if ($this->signedIn) {
            $this->dispatchRemoteSync();
        }

        if ($restored !== null) {
            $title = trim((string) ($restored['title'] ?? $meta['title'] ?? $slug));
            $this->showToast('Restored "'.$title.'" to Continue Watching');
        }
    }

    public function goHome(): void
    {
        $this->navigate('/');
    }

    public function formatArchiveDate(int $timestamp): string
    {
        if ($timestamp <= 0) {
            return 'Archived recently';
        }

        $seconds = $timestamp > 1_000_000_000_000 ? intdiv($timestamp, 1000) : $timestamp;
        $date = Carbon::createFromTimestamp($seconds);

        if ($date->year !== now()->year) {
            return 'Archived '.$date->format('M j, Y');
        }

        return 'Archived '.$date->format('M j');
    }

    public function progressRatio(int $episodeNumber, int $episodesCount): float
    {
        if ($episodesCount <= 0) {
            return 0.0;
        }

        return min(1.0, max(0.0, $episodeNumber / $episodesCount));
    }

    public function render(): View
    {
        return view('native.archive-screen');
    }

    private function reloadLocalState(): void
    {
        try {
            $syncClient = app(ReelfluxSyncClient::class);
            $user = $syncClient->currentUser(false);
            $this->signedIn = $user !== null && $syncClient->isSignedIn();
        } catch (Throwable) {
            $this->signedIn = false;
        }

        if (! $this->signedIn) {
            $this->items = [];

            return;
        }

        $this->items = $this->loadLocalArchiveItems();
    }

    private function dispatchRemoteSync(): void
    {
        $this->async(static function (): array {
            try {
                $syncClient = app(ReelfluxSyncClient::class);
                $user = $syncClient->verifySessionIfStale(300);

                if ($user === null || ! $syncClient->isSignedIn()) {
                    return ['signedIn' => false, 'items' => []];
                }
            } catch (Throwable) {
                return ['signedIn' => false, 'items' => null];
            }

            $nowMs = now()->getTimestampMs();
            $lastSyncRaw = AppSetting::getValue(HomeScreen::SETTING_LAST_HISTORY_SYNC_MS);
            $shouldSync = true;

            if ($lastSyncRaw !== null && is_numeric($lastSyncRaw)) {
                $elapsedMs = $nowMs - (int) $lastSyncRaw;

                if ($elapsedMs >= 0 && $elapsedMs < self::HISTORY_SYNC_THROTTLE_MS) {
                    $shouldSync = false;
                }
            }

            if ($shouldSync) {
                try {
                    app(WatchHistoryService::class)->syncWithServer();
                    AppSetting::setValue(HomeScreen::SETTING_LAST_HISTORY_SYNC_MS, (string) $nowMs);
                } catch (Throwable) {
                    // Keep Archive screen responsive when offline or sync endpoint fails.
                }
            }

            try {
                $items = app(WatchHistoryService::class)->listArchive();
            } catch (Throwable) {
                $items = null;
            }

            return ['signedIn' => true, 'items' => $items];
        })
            ->finished(function (mixed $result): void {
                if (! is_array($result)) {
                    $this->reloadLocalState();

                    return;
                }

                $this->signedIn = (bool) ($result['signedIn'] ?? false);

                if (! $this->signedIn) {
                    $this->items = [];

                    return;
                }

                if (is_array($result['items'] ?? null)) {
                    $this->items = array_values($result['items']);
                } else {
                    $this->items = $this->loadLocalArchiveItems();
                }
            })
            ->failed(static function (): void {});
    }

    /**
     * @return list<array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, archivedAt: int}>
     */
    private function loadLocalArchiveItems(): array
    {
        try {
            $rows = WatchHistory::query()
                ->where('deleted', true)
                ->orderByDesc('updated_at_ms')
                ->get();
        } catch (Throwable) {
            return [];
        }

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'slug' => (string) $row->slug,
                'title' => (string) $row->title,
                'poster' => (string) $row->poster,
                'episodeNumber' => max(1, (int) $row->episode_number),
                'episodesCount' => max(0, (int) $row->episodes_count),
                'archivedAt' => max(0, (int) $row->updated_at_ms),
            ];
        }

        return $items;
    }

    /**
     * @return array{slug: string, title: string, poster: string, episodeNumber: int, episodesCount: int, archivedAt: int}|null
     */
    private function findItem(string $slug): ?array
    {
        foreach ($this->items as $item) {
            if ($item['slug'] === $slug) {
                return $item;
            }
        }

        return null;
    }

    private function showToast(string $message): void
    {
        try {
            Dialog::toast($message);
        } catch (Throwable) {
            // Toast bridge may be unavailable off-device.
        }
    }
}
