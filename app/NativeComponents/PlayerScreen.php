<?php

namespace App\NativeComponents;

use App\Models\AppSetting;
use App\Models\WatchHistory;
use App\Services\DramaTipClient;
use App\Services\ReelfluxSyncClient;
use App\Services\StreamCryptoService;
use App\Services\StreamOrchestratorService;
use App\Services\WatchHistoryService;
use Illuminate\View\View;
use Native\Mobile\Attributes\Lazy;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Facades\Dialog;
use NativePHP\MediaPlayer\Events\PlaybackEnded;
use NativePHP\MediaPlayer\Events\PlaybackError;
use NativePHP\MediaPlayer\Events\PresentedPlayerClosed;
use NativePHP\MediaPlayer\Facades\MediaPlayer;
use Throwable;

#[Lazy]
class PlayerScreen extends NativeComponent
{
    public const string SETTING_AUTO_NEXT = 'player.auto_next';

    public const string SETTING_PLAYBACK_RATE = 'player.rate';

    public const int EPISODE_RANGE_SIZE = 100;

    public const int SEEK_STEP_SECONDS = 10;

    public const int REPORT_NOTE_MAX = 300;

    private const int PROGRESS_SAVE_INTERVAL_SECONDS = 5;

    private const int RESUME_MIN_SECONDS = 5;

    private const int SEEK_BURST_TTL_MS = 1200;

    private const int EXPIRED_STALL_THRESHOLD_TICKS = 3;

    public string $slug = '';

    public int $episodeNumber = 1;

    public string $seriesTitle = '';

    public string $bookId = '';

    public string $poster = '';

    public string $seriesSource = '';

    public int $episodesCount = 0;

    public int $episodeSerial = 0;

    /**
     * @var list<int>
     */
    public array $watchedEpisodes = [];

    public bool $seriesMissing = false;

    public string $streamUrl = '';

    public string $streamRawUrl = '';

    public string $streamFormat = 'hls';

    public string $streamVia = '';

    public string $streamHost = '';

    public string $streamSource = '';

    /**
     * @var array<string, string>
     */
    public array $streamHeaders = [];

    public ?int $expiresAt = null;

    public int $candidateIndex = 0;

    public int $candidatesCount = 0;

    public bool $autoRefreshedCurrentEpisode = false;

    public int $streamKey = 1;

    public bool $isLoadingStream = true;

    public bool $hasError = false;

    public string $errorTitle = 'Stream failed or expired';

    public string $errorMessage = 'The signed URL no longer works. Fetch a fresh one to keep watching.';

    public string $playerState = 'idle';

    public float $positionSeconds = 0.0;

    public float $durationSeconds = 0.0;

    public bool $muted = false;

    public float $playbackRate = 1.0;

    public bool $autoNext = true;

    public bool $controlsVisible = true;

    public bool $presentedFullscreen = false;

    public string $seekBurstSide = '';

    public int $seekBurstSeconds = 0;

    public int $seekBurstUntilMs = 0;

    public bool $episodeSheetOpen = false;

    public int $episodeRangeIndex = 0;

    public bool $reportSheetOpen = false;

    public string $reportReason = '';

    public string $reportNote = '';

    public bool $reportSending = false;

    public bool $reportSubmitted = false;

    public string $reportError = '';

    /**
     * @var array{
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
     * }|null
     */
    protected ?array $series = null;

    protected int $lastSavedPosition = -1;

    protected int $lastSavedEpisode = 0;

    protected bool $lastSaveSynced = false;

    protected float $pendingResumeSeconds = 0.0;

    protected bool $appliedInitialResume = false;

    protected float $lastObservedPosition = -1.0;

    protected int $expiredStallTicks = 0;

    protected bool $failureReportedForEpisode = false;

    protected bool $refreshedForEpisode = false;

    /**
     * @var list<array{host: string, via: string, error: string}>
     */
    protected array $failedAttempts = [];

    /**
     * @var array<string, true>
     */
    protected array $failedUrls = [];

    public function mount(): void
    {
        $this->slug = trim((string) ($this->param('slug') ?? ''));
        $this->episodeNumber = max(1, (int) ($this->param('episode') ?? 1));

        $this->loadPlayerPreferences();
        $this->loadSeriesAndStartPlayback();
    }

    public function unmount(): void
    {
        $this->persistProgress((int) floor($this->positionSeconds), markWatched: false, syncRemote: false);
        $this->dispatchBackgroundHistoryPush();

        try {
            MediaPlayer::stop();
        } catch (Throwable) {
            // Player bridge may already be released off-device.
        }

        parent::unmount();
    }

    #[Poll(1000)]
    public function syncPlaybackStatus(): void
    {
        if ($this->seekBurstSide !== '' && $this->nowMs() >= $this->seekBurstUntilMs) {
            $this->seekBurstSide = '';
            $this->seekBurstSeconds = 0;
        }

        if ($this->seriesMissing || $this->hasError || $this->streamUrl === '' || $this->presentedFullscreen) {
            return;
        }

        try {
            $status = MediaPlayer::getStatus();
        } catch (Throwable) {
            return;
        }

        $state = (string) ($status['state'] ?? 'idle');
        $position = max(0.0, (float) ($status['position'] ?? 0.0));
        $duration = max(0.0, (float) ($status['duration'] ?? 0.0));

        if ($state === 'playing' || $state === 'paused' || $state === 'idle') {
            $this->playerState = $state;
        }

        if ($duration > 0.0) {
            $this->durationSeconds = $duration;
        }

        $hasPendingResume = ! $this->appliedInitialResume && $this->pendingResumeSeconds > 0.0;

        if ($hasPendingResume && ($state === 'playing' || $duration > 0.0)) {
            $resumeTarget = $this->durationSeconds > 10.0
                ? min($this->pendingResumeSeconds, max(0.0, $this->durationSeconds - 5.0))
                : $this->pendingResumeSeconds;

            $this->appliedInitialResume = true;
            $this->pendingResumeSeconds = 0.0;
            $hasPendingResume = false;

            if ($resumeTarget > 0.0) {
                try {
                    MediaPlayer::seek($resumeTarget);
                    $this->positionSeconds = $resumeTarget;
                } catch (Throwable) {
                    // Ignore initial seek failures if surface is still buffering.
                }
            }
        } elseif (! $hasPendingResume && ($state === 'playing' || $state === 'paused' || $position > 0.0)) {
            $this->positionSeconds = $position;
        }

        if ($this->isCurrentStreamExpired()) {
            if ($this->playerState === 'playing') {
                if ($this->lastObservedPosition >= 0.0 && abs($this->positionSeconds - $this->lastObservedPosition) < 0.05) {
                    $this->expiredStallTicks++;
                } else {
                    $this->expiredStallTicks = 0;
                    $this->lastObservedPosition = $this->positionSeconds;
                }

                if ($this->expiredStallTicks >= self::EXPIRED_STALL_THRESHOLD_TICKS) {
                    $this->handleExpiredStream();

                    return;
                }
            } elseif ($this->playerState === 'idle') {
                $this->handleExpiredStream();

                return;
            }
        } else {
            $this->expiredStallTicks = 0;

            if ($state === 'playing') {
                $this->lastObservedPosition = $this->positionSeconds;
            }
        }

        if ($state === 'playing' && ! $hasPendingResume) {
            $wholeSeconds = (int) floor($this->positionSeconds);

            if (
                $wholeSeconds > 0
                && (
                    $this->lastSavedEpisode !== $this->episodeNumber
                    || abs($wholeSeconds - $this->lastSavedPosition) >= self::PROGRESS_SAVE_INTERVAL_SECONDS
                )
            ) {
                $this->persistProgress($wholeSeconds, markWatched: false, syncRemote: false);
            }
        }
    }

    public function goBack(): void
    {
        $this->persistProgress((int) floor($this->positionSeconds), markWatched: false, syncRemote: false);
        $this->dispatchBackgroundHistoryPush();
        $this->back();
    }

    public function toggleControls(): void
    {
        $this->controlsVisible = ! $this->controlsVisible;
    }

    public function togglePlayPause(): void
    {
        if ($this->hasError || $this->streamUrl === '') {
            return;
        }

        if ($this->playerState === 'playing') {
            try {
                MediaPlayer::pause();
            } catch (Throwable) {
                // Bridge may be unavailable off-device.
            }

            $this->playerState = 'paused';
            $this->persistProgress((int) floor($this->positionSeconds), markWatched: false, syncRemote: false);
            $this->dispatchBackgroundHistoryPush();

            return;
        }

        if ($this->isCurrentStreamExpired()) {
            $this->refreshStream();

            return;
        }

        try {
            MediaPlayer::resume();
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $this->playerState = 'playing';
    }

    public function seekBackward(): void
    {
        $this->seekBy(-self::SEEK_STEP_SECONDS);
    }

    public function seekForward(): void
    {
        $this->seekBy(self::SEEK_STEP_SECONDS);
    }

    public function scrubTo(float $seconds): void
    {
        if ($this->hasError || $this->streamUrl === '') {
            return;
        }

        $target = max(0.0, $seconds);

        if ($this->durationSeconds > 0.0) {
            $target = min($this->durationSeconds, $target);
        }

        try {
            MediaPlayer::seek($target);
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $this->pendingResumeSeconds = 0.0;
        $this->appliedInitialResume = true;
        $this->positionSeconds = $target;
        $this->persistProgress((int) floor($target), markWatched: false, syncRemote: false);
    }

    public function unmute(): void
    {
        $this->muted = false;

        try {
            MediaPlayer::setVolume(1.0);
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }
    }

    public function toggleMute(): void
    {
        $this->muted = ! $this->muted;

        try {
            MediaPlayer::setVolume($this->muted ? 0.0 : 1.0);
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }
    }

    public function setSpeed(float $rate): void
    {
        $matched = $this->normalizeRate($rate);
        $this->playbackRate = $matched;

        AppSetting::setValue(
            self::SETTING_PLAYBACK_RATE,
            $this->formatSpeedLabel($matched, withSuffix: false),
        );

        try {
            MediaPlayer::setRate($matched);
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }
    }

    public function cycleSpeed(): void
    {
        $speeds = $this->allowedSpeeds();
        $currentIndex = 0;

        foreach ($speeds as $index => $candidate) {
            if (abs($candidate - $this->playbackRate) < 0.001) {
                $currentIndex = $index;

                break;
            }
        }

        $nextSpeed = $speeds[($currentIndex + 1) % count($speeds)];
        $this->setSpeed($nextSpeed);
    }

    public function updatedAutoNext(bool $value): void
    {
        AppSetting::setValue(self::SETTING_AUTO_NEXT, $value ? '1' : '0');
    }

    public function openFullscreen(): void
    {
        if ($this->hasError || $this->streamUrl === '') {
            return;
        }

        $this->persistProgress((int) floor($this->positionSeconds), markWatched: false, syncRemote: false);

        try {
            MediaPlayer::pause();
        } catch (Throwable) {
            // Ignore pause errors prior to presenting full-screen player.
        }

        try {
            $presented = MediaPlayer::present($this->streamUrl, [
                'position' => $this->positionSeconds,
                'rate' => $this->playbackRate,
                'headers' => $this->streamHeaders,
            ]);

            if ($presented) {
                $this->presentedFullscreen = true;
                $this->playerState = 'paused';
            }
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }
    }

    public function previousEpisode(): void
    {
        if ($this->episodeNumber <= 1) {
            return;
        }

        $this->selectEpisode($this->episodeNumber - 1);
    }

    public function nextEpisode(): void
    {
        if ($this->episodesCount > 0 && $this->episodeNumber >= $this->episodesCount) {
            return;
        }

        $this->selectEpisode($this->episodeNumber + 1);
    }

    public function selectEpisode(int $episode, bool $skipSavePrevious = false): void
    {
        if ($this->series === null) {
            return;
        }

        $target = max(1, $this->episodesCount > 0 ? min($this->episodesCount, $episode) : $episode);

        if ($target === $this->episodeNumber && ! $this->hasError && $this->streamUrl !== '') {
            $this->episodeSheetOpen = false;

            return;
        }

        if (! $skipSavePrevious && (int) floor($this->positionSeconds) >= self::RESUME_MIN_SECONDS) {
            $this->persistProgress((int) floor($this->positionSeconds), markWatched: false, syncRemote: false);
        }

        try {
            MediaPlayer::stop();
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $this->episodeNumber = $target;
        $this->episodeRangeIndex = intdiv(max(0, $target - 1), self::EPISODE_RANGE_SIZE);
        $this->positionSeconds = 0.0;
        $this->durationSeconds = 0.0;
        $this->pendingResumeSeconds = 0.0;
        $this->appliedInitialResume = true;
        $this->lastObservedPosition = -1.0;
        $this->expiredStallTicks = 0;
        $this->seekBurstSide = '';
        $this->seekBurstSeconds = 0;
        $this->episodeSheetOpen = false;
        $this->failureReportedForEpisode = false;
        $this->refreshedForEpisode = false;
        $this->autoRefreshedCurrentEpisode = false;
        $this->failedAttempts = [];
        $this->failedUrls = [];
        $this->reportSubmitted = false;
        $this->reportError = '';
        $this->reportReason = '';
        $this->reportNote = '';

        $this->loadEpisodeStream(refresh: false, candidateIndex: 0);
        $this->persistProgress(0, markWatched: false, syncRemote: false);
        $this->dispatchBackgroundHistoryPush();
    }

    public function openEpisodeSheet(): void
    {
        $this->reportSheetOpen = false;
        $this->episodeRangeIndex = intdiv(max(0, $this->episodeNumber - 1), self::EPISODE_RANGE_SIZE);
        $this->episodeSheetOpen = true;
    }

    public function closeEpisodeSheet(): void
    {
        $this->episodeSheetOpen = false;
    }

    public function selectEpisodeRange(int $rangeIndex): void
    {
        $ranges = $this->episodeRanges();
        $maxIndex = max(0, count($ranges) - 1);
        $this->episodeRangeIndex = max(0, min($maxIndex, $rangeIndex));
    }

    public function refreshStream(): void
    {
        if ($this->series === null) {
            $this->loadSeriesAndStartPlayback();

            return;
        }

        $this->capturePositionForResume();

        try {
            MediaPlayer::stop();
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $this->failureReportedForEpisode = false;
        $this->autoRefreshedCurrentEpisode = false;
        $this->failedAttempts = [];
        $this->failedUrls = [];

        $this->loadEpisodeStream(refresh: true, candidateIndex: 0);
    }

    public function tryNextMirror(): void
    {
        if ($this->series === null) {
            return;
        }

        $this->capturePositionForResume();

        try {
            MediaPlayer::stop();
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $nextIndex = $this->candidateIndex + 1;
        $loaded = $this->loadEpisodeStream(refresh: false, candidateIndex: $nextIndex, requireFreshCandidate: true);

        if (! $loaded) {
            $this->failedUrls = [];
            $this->loadEpisodeStream(refresh: false, candidateIndex: 0);
        }
    }

    public function openReportSheet(): void
    {
        $this->episodeSheetOpen = false;
        $this->reportError = '';
        $this->reportSheetOpen = true;
    }

    public function closeReportSheet(): void
    {
        $this->reportSheetOpen = false;
    }

    public function selectReportReason(string $reasonKey): void
    {
        $reasons = $this->reportReasons();

        if (! array_key_exists($reasonKey, $reasons)) {
            return;
        }

        $this->reportReason = $reasonKey;
        $this->reportError = '';
    }

    public function submitReport(?string $submittedNote = null): void
    {
        if ($this->reportSending || $this->reportSubmitted) {
            return;
        }

        $note = mb_substr(trim($submittedNote ?? $this->reportNote), 0, self::REPORT_NOTE_MAX);
        $this->reportNote = $note;

        if ($this->reportReason === '' || ! array_key_exists($this->reportReason, $this->reportReasons())) {
            $this->reportError = 'Select a reason before sending your report.';

            return;
        }

        $this->reportSending = true;
        $this->reportError = '';

        $status = $this->hasError
            ? 'error'
            : ($this->isLoadingStream ? 'loading' : ($this->playerState === 'playing' ? 'playing' : 'paused'));

        $sent = false;

        try {
            $sent = app(ReelfluxSyncClient::class)->sendPlaybackReport([
                'slug' => $this->slug,
                'bookId' => $this->bookId,
                'episode' => $this->episodeNumber,
                'serial' => $this->episodeSerial > 0 ? $this->episodeSerial : $this->episodeNumber,
                'reason' => $this->reportReason,
                'note' => $note,
                'source' => $this->streamSource !== '' ? $this->streamSource : $this->seriesSource,
                'host' => $this->streamHost,
                'via' => $this->streamVia,
                'status' => $status,
                'position' => (int) floor($this->positionSeconds),
            ]);
        } catch (Throwable) {
            $sent = false;
        }

        $this->reportSending = false;

        if ($sent) {
            $this->reportSubmitted = true;
            $this->reportNote = '';
            $this->showToast("Thanks. We got your report for Episode {$this->episodeNumber}.");
        } else {
            $this->reportError = 'Could not send the report. Please try again.';
        }
    }

    #[On(PlaybackEnded::class)]
    public function handlePlaybackEnded(string $source = ''): void
    {
        if ($source !== '' && $this->streamUrl !== '' && $source !== $this->streamUrl) {
            return;
        }

        $willAdvance = $this->autoNext && $this->episodesCount > 0 && $this->episodeNumber < $this->episodesCount;
        $this->persistProgress(0, markWatched: true, syncRemote: false);
        $this->positionSeconds = 0.0;
        $this->lastSavedPosition = 0;
        $this->pendingResumeSeconds = 0.0;
        $this->appliedInitialResume = true;
        $this->playerState = 'paused';

        if ($willAdvance) {
            $this->selectEpisode($this->episodeNumber + 1, skipSavePrevious: true);

            return;
        }

        $this->dispatchBackgroundHistoryPush();
    }

    #[On(PresentedPlayerClosed::class)]
    public function handlePresentedPlayerClosed(
        string $source = '',
        float $position = 0.0,
        float $duration = 0.0,
        bool $finished = false,
    ): void {
        $this->presentedFullscreen = false;

        if ($duration > 0.0) {
            $this->durationSeconds = $duration;
        }

        if ($finished) {
            $willAdvance = $this->autoNext && $this->episodesCount > 0 && $this->episodeNumber < $this->episodesCount;
            $this->persistProgress(0, markWatched: true, syncRemote: false);
            $this->positionSeconds = 0.0;
            $this->lastSavedPosition = 0;
            $this->pendingResumeSeconds = 0.0;
            $this->appliedInitialResume = true;
            $this->playerState = 'paused';

            if ($willAdvance) {
                $this->selectEpisode($this->episodeNumber + 1, skipSavePrevious: true);

                return;
            }

            $this->dispatchBackgroundHistoryPush();

            return;
        }

        $safePosition = max(0.0, $position);
        $this->pendingResumeSeconds = 0.0;
        $this->appliedInitialResume = true;
        $this->positionSeconds = $safePosition;
        $this->playerState = 'paused';
        $this->persistProgress((int) floor($safePosition), markWatched: false, syncRemote: false);
        $this->dispatchBackgroundHistoryPush();

        if ($safePosition > 0.0) {
            try {
                MediaPlayer::seek($safePosition);
            } catch (Throwable) {
                // Bridge may be unavailable off-device.
            }
        }
    }

    #[On(PlaybackError::class)]
    public function handlePlaybackError(string $source = '', string $message = ''): void
    {
        if ($source !== '' && $this->streamUrl !== '' && $source !== $this->streamUrl) {
            return;
        }

        $cleanError = trim($message) !== '' ? mb_substr(trim($message), 0, 200) : 'Playback error';

        $this->recoverFromPlaybackIssue(
            pausePlayer: false,
            errorMessage: 'All mirrors failed or the signed URL expired. Fetch a fresh URL to keep watching.',
            recordCurrentFailure: true,
            failureError: $cleanError,
        );
    }

    public function formatClock(float $seconds): string
    {
        if (! is_finite($seconds) || $seconds < 0.0) {
            return '0:00';
        }

        $whole = (int) floor($seconds);
        $minutes = intdiv($whole, 60);
        $remainder = $whole % 60;

        return sprintf('%d:%02d', $minutes, $remainder);
    }

    public function formatSpeedLabel(float $rate, bool $withSuffix = true): string
    {
        $formatted = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');

        return $withSuffix ? $formatted.'×' : $formatted;
    }

    public function displayViaLabel(): string
    {
        $raw = trim($this->streamVia);

        if ($raw === '') {
            return 'Primary';
        }

        return match (strtolower($raw)) {
            'dramatip' => 'Primary',
            'dramatip-cdn' => 'Primary CDN',
            'dramatap', 'dramatap mirror' => 'DramaTap',
            'hepdrama', 'hepdrama mirror' => 'HepDrama',
            'dramasecho', 'dramasecho mirror' => 'Dramasecho',
            'dramatip.io', 'dramatip.io mirror' => 'Mirror MP4',
            default => $raw,
        };
    }

    public function progressRatio(): float
    {
        if ($this->durationSeconds <= 0.0) {
            return 0.0;
        }

        return max(0.0, min(1.0, $this->positionSeconds / $this->durationSeconds));
    }

    /**
     * @return list<float>
     */
    public function allowedSpeeds(): array
    {
        $raw = config('reelflux.playback_speeds', [1.0, 1.25, 1.5, 2.0]);

        if (! is_array($raw) || $raw === []) {
            return [1.0, 1.25, 1.5, 2.0];
        }

        $speeds = [];

        foreach ($raw as $speed) {
            if (is_int($speed) || is_float($speed) || is_numeric($speed)) {
                $value = (float) $speed;

                if ($value > 0.0) {
                    $speeds[] = $value;
                }
            }
        }

        return $speeds !== [] ? $speeds : [1.0, 1.25, 1.5, 2.0];
    }

    /**
     * @return array<string, string>
     */
    public function reportReasons(): array
    {
        $raw = config('reelflux.report_reasons', [
            'wrong-content' => 'Wrong show or episode',
            'broken-playback' => 'Stops or does not play',
            'bad-audio-subs' => 'No sound or wrong subtitles',
            'other' => 'Other',
        ]);

        if (! is_array($raw) || $raw === []) {
            return [
                'wrong-content' => 'Wrong show or episode',
                'broken-playback' => 'Stops or does not play',
                'bad-audio-subs' => 'No sound or wrong subtitles',
                'other' => 'Other',
            ];
        }

        $reasons = [];

        foreach ($raw as $key => $label) {
            if (is_string($key) && is_string($label) && $key !== '' && $label !== '') {
                $reasons[$key] = $label;
            }
        }

        return $reasons;
    }

    /**
     * @return list<array{index: int, start: int, end: int, label: string}>
     */
    public function episodeRanges(): array
    {
        $total = max(1, $this->episodesCount);
        $ranges = [];
        $index = 0;

        for ($start = 1; $start <= $total; $start += self::EPISODE_RANGE_SIZE) {
            $end = min($total, $start + self::EPISODE_RANGE_SIZE - 1);
            $ranges[] = [
                'index' => $index,
                'start' => $start,
                'end' => $end,
                'label' => "{$start}–{$end}",
            ];
            $index++;
        }

        return $ranges;
    }

    /**
     * @return list<int>
     */
    public function visibleEpisodeNumbers(): array
    {
        $ranges = $this->episodeRanges();
        $activeRange = $ranges[$this->episodeRangeIndex] ?? $ranges[0];

        return range($activeRange['start'], $activeRange['end']);
    }

    public function render(): View
    {
        return view('native.player-screen', [
            'speeds' => $this->allowedSpeeds(),
            'reportReasons' => $this->reportReasons(),
            'episodeRanges' => $this->episodeRanges(),
            'visibleEpisodes' => $this->visibleEpisodeNumbers(),
            'watchedLookup' => array_fill_keys($this->watchedEpisodes, true),
        ]);
    }

    private function loadSeriesAndStartPlayback(): void
    {
        $series = null;

        if ($this->slug !== '') {
            try {
                $series = app(DramaTipClient::class)->getSeries($this->slug);
            } catch (Throwable) {
                $series = null;
            }
        }

        if ($series === null) {
            $this->series = null;
            $this->seriesMissing = true;
            $this->isLoadingStream = false;
            $this->hasError = true;
            $this->errorTitle = 'Unable to load drama';
            $this->errorMessage = 'Could not load this drama right now. Check your connection and try again.';

            return;
        }

        $this->series = $series;
        $this->seriesMissing = false;
        $this->seriesTitle = (string) ($series['title'] ?? $this->slug);
        $this->bookId = (string) ($series['bookId'] ?? '');
        $this->poster = (string) ($series['poster'] ?? '');
        $this->seriesSource = (string) ($series['source'] ?? '');

        $episodes = is_array($series['episodes'] ?? null) ? $series['episodes'] : [];
        $this->episodesCount = max((int) ($series['episodesCount'] ?? 0), count($episodes));

        if ($this->episodesCount > 0 && $this->episodeNumber > $this->episodesCount) {
            $this->episodeNumber = $this->episodesCount;
        }

        $this->episodeRangeIndex = intdiv(max(0, $this->episodeNumber - 1), self::EPISODE_RANGE_SIZE);

        $history = app(WatchHistoryService::class)->getForSeries($this->slug);

        if ($history !== null) {
            $this->watchedEpisodes = $history['watched'];

            if ($history['episodeNumber'] === $this->episodeNumber && $history['resumeSeconds'] >= self::RESUME_MIN_SECONDS) {
                $this->pendingResumeSeconds = (float) $history['resumeSeconds'];
                $this->positionSeconds = $this->pendingResumeSeconds;
            }
        }

        $this->loadEpisodeStream(refresh: false, candidateIndex: 0);
        $this->persistProgress((int) floor($this->pendingResumeSeconds), markWatched: false, syncRemote: false);
    }

    private function loadEpisodeStream(
        bool $refresh = false,
        int $candidateIndex = 0,
        bool $requireFreshCandidate = false,
    ): bool {
        if ($this->series === null) {
            return false;
        }

        $outcome = $this->loadSingleCandidate($refresh, $candidateIndex, $requireFreshCandidate);

        if ($outcome === 'playing') {
            return true;
        }

        if ($outcome === 'already-failed') {
            if ($this->tryMirrorsFrom(max($candidateIndex + 1, $this->candidateIndex + 1))) {
                return true;
            }

            $this->isLoadingStream = false;

            return false;
        }

        if ($outcome === 'expired') {
            $this->capturePositionForResume();

            if (! $refresh && $this->candidateIndex === 0 && ! $this->autoRefreshedCurrentEpisode) {
                $this->autoRefreshedCurrentEpisode = true;

                if ($this->loadSingleCandidate(refresh: true, candidateIndex: 0, requireFreshCandidate: true) === 'playing') {
                    return true;
                }

                if ($this->tryMirrorsFrom(0)) {
                    return true;
                }
            } elseif ($this->tryMirrorsFrom($this->candidateIndex + 1)) {
                return true;
            }

            if ($requireFreshCandidate) {
                $this->isLoadingStream = false;

                return false;
            }

            $this->showStreamFailureOverlay(
                pausePlayer: true,
                message: 'The signed URL no longer works. Fetch a fresh one to keep watching.',
                stage: 'chain',
            );

            return false;
        }

        if ($outcome === 'no-sources') {
            if ($requireFreshCandidate) {
                $this->isLoadingStream = false;

                return false;
            }

            $this->streamUrl = '';
            $this->streamRawUrl = '';
            $this->showStreamFailureOverlay(
                pausePlayer: false,
                message: "No playable mirror was returned for Episode {$this->episodeNumber}. Fetch a fresh URL to try again.",
                stage: $candidateIndex > 0 ? 'chain' : 'no-sources',
            );

            return false;
        }

        $this->isLoadingStream = false;

        return false;
    }

    /**
     * @return 'playing'|'expired'|'already-failed'|'unavailable'|'no-sources'
     */
    private function loadSingleCandidate(
        bool $refresh = false,
        int $candidateIndex = 0,
        bool $requireFreshCandidate = false,
    ): string {
        if ($this->series === null) {
            return 'unavailable';
        }

        $this->episodeSerial = $this->resolveEpisodeSerial($this->episodeNumber);
        $this->isLoadingStream = true;
        $this->hasError = false;

        if ($refresh) {
            $this->refreshedForEpisode = true;
        }

        try {
            $resolved = app(StreamOrchestratorService::class)->resolveEpisodeStream(
                $this->series,
                $this->episodeNumber,
                $refresh,
                max(0, $candidateIndex),
            );
        } catch (Throwable) {
            $resolved = null;
        }

        if ($resolved === null || trim((string) ($resolved['url'] ?? '')) === '') {
            return 'no-sources';
        }

        $resolvedIndex = max(0, (int) ($resolved['candidateIndex'] ?? $candidateIndex));
        $resolvedUrl = (string) $resolved['url'];
        $resolvedRawUrl = (string) ($resolved['rawUrl'] ?? $resolvedUrl);

        if ($requireFreshCandidate) {
            $clampedBack = $resolvedIndex < $candidateIndex;

            if ($clampedBack) {
                return 'unavailable';
            }

            $alreadyFailed = isset($this->failedUrls[$resolvedRawUrl]) || isset($this->failedUrls[$resolvedUrl]);

            if ($alreadyFailed) {
                $this->candidateIndex = $resolvedIndex;
                $this->candidatesCount = max(1, (int) ($resolved['candidatesCount'] ?? count($resolved['chain'] ?? [])));

                return 'already-failed';
            }
        }

        $this->streamUrl = $resolvedUrl;
        $this->streamRawUrl = $resolvedRawUrl;
        $this->streamFormat = (string) ($resolved['format'] ?? 'hls');
        $this->streamVia = trim((string) ($resolved['via'] ?? '')) !== '' ? (string) $resolved['via'] : 'Primary';
        $this->streamHost = (string) ($resolved['host'] ?? '');
        $this->streamSource = (string) ($resolved['source'] ?? $this->seriesSource);
        $this->streamHeaders = is_array($resolved['headers'] ?? null) ? $resolved['headers'] : [];
        $this->expiresAt = isset($resolved['expiresAt']) && is_numeric($resolved['expiresAt'])
            ? (int) $resolved['expiresAt']
            : null;
        $this->candidateIndex = $resolvedIndex;
        $this->candidatesCount = max(1, (int) ($resolved['candidatesCount'] ?? count($resolved['chain'] ?? [])));
        $this->streamKey++;
        $this->lastObservedPosition = -1.0;
        $this->expiredStallTicks = 0;

        if ($this->isCurrentStreamExpired()) {
            $this->failedUrls[$this->streamRawUrl] = true;
            $this->failedUrls[$this->streamUrl] = true;
            $this->failedAttempts[] = [
                'host' => $this->streamHost,
                'via' => $this->streamVia,
                'error' => 'Stream URL expired',
            ];

            return 'expired';
        }

        $this->isLoadingStream = false;
        $this->hasError = false;
        $this->playerState = 'playing';

        return 'playing';
    }

    private function tryMirrorsFrom(int $startIndex, bool $refresh = false): bool
    {
        $index = max(0, $startIndex);

        for ($step = 0; $step < 20; $step++) {
            $outcome = $this->loadSingleCandidate(
                refresh: $refresh,
                candidateIndex: $index,
                requireFreshCandidate: true,
            );

            if ($outcome === 'playing') {
                return true;
            }

            if ($outcome === 'expired' || $outcome === 'already-failed') {
                $index = max($index + 1, $this->candidateIndex + 1);

                continue;
            }

            return false;
        }

        return false;
    }

    private function recoverFromPlaybackIssue(
        bool $pausePlayer,
        string $errorMessage,
        bool $recordCurrentFailure = true,
        string $failureError = 'Playback error',
    ): void {
        $this->capturePositionForResume();

        if ($recordCurrentFailure) {
            if ($this->streamRawUrl !== '') {
                $this->failedUrls[$this->streamRawUrl] = true;
            }

            if ($this->streamUrl !== '') {
                $this->failedUrls[$this->streamUrl] = true;
            }

            $this->failedAttempts[] = [
                'host' => $this->streamHost,
                'via' => $this->streamVia,
                'error' => $failureError,
            ];
        }

        if ($this->series !== null) {
            if ($this->candidateIndex === 0 && ! $this->autoRefreshedCurrentEpisode) {
                $this->autoRefreshedCurrentEpisode = true;

                if ($this->loadSingleCandidate(refresh: true, candidateIndex: 0, requireFreshCandidate: true) === 'playing') {
                    return;
                }

                if ($this->tryMirrorsFrom(0)) {
                    return;
                }
            } else {
                $previousIndex = $this->candidateIndex;

                if ($this->tryMirrorsFrom($previousIndex + 1)) {
                    return;
                }

                if (! $this->autoRefreshedCurrentEpisode) {
                    $this->autoRefreshedCurrentEpisode = true;

                    if ($this->loadSingleCandidate(refresh: true, candidateIndex: 0, requireFreshCandidate: true) === 'playing') {
                        return;
                    }

                    if ($this->tryMirrorsFrom(0)) {
                        return;
                    }
                } elseif ($previousIndex > 0 && $this->tryMirrorsFrom(0)) {
                    return;
                }
            }
        }

        $this->showStreamFailureOverlay(
            pausePlayer: $pausePlayer,
            message: $errorMessage,
            stage: 'chain',
        );
    }

    private function showStreamFailureOverlay(bool $pausePlayer, string $message, string $stage): void
    {
        if ($pausePlayer) {
            try {
                MediaPlayer::pause();
            } catch (Throwable) {
                // Bridge may be unavailable off-device.
            }
        }

        $this->hasError = true;
        $this->isLoadingStream = false;
        $this->playerState = 'idle';
        $this->errorTitle = 'Stream failed or expired';
        $this->errorMessage = $message;
        $this->reportPlaybackFailureOnce($stage);
    }

    private function handleExpiredStream(): void
    {
        $this->recoverFromPlaybackIssue(
            pausePlayer: true,
            errorMessage: 'The signed URL no longer works. Fetch a fresh one to keep watching.',
            recordCurrentFailure: true,
            failureError: 'Stream URL expired',
        );
    }

    private function isCurrentStreamExpired(): bool
    {
        if ($this->expiresAt === null || $this->expiresAt <= 0) {
            return false;
        }

        return app(StreamCryptoService::class)->isStreamExpired($this->expiresAt);
    }

    private function reportPlaybackFailureOnce(string $stage): void
    {
        if ($this->failureReportedForEpisode || $this->slug === '') {
            return;
        }

        $this->failureReportedForEpisode = true;

        try {
            app(ReelfluxSyncClient::class)->sendPlaybackFailure([
                'slug' => $this->slug,
                'bookId' => $this->bookId,
                'episode' => $this->episodeNumber,
                'serial' => $this->episodeSerial > 0 ? $this->episodeSerial : $this->episodeNumber,
                'source' => $this->streamSource !== '' ? $this->streamSource : ($this->seriesSource !== '' ? $this->seriesSource : 'Unknown'),
                'stage' => $stage,
                'refreshed' => $this->refreshedForEpisode,
                'attempts' => array_slice($this->failedAttempts, -20),
            ]);
        } catch (Throwable) {
            // Telemetry failure should never block recovery UI.
        }
    }

    private function seekBy(int $delta): void
    {
        if ($this->hasError || $this->streamUrl === '') {
            return;
        }

        $target = max(0.0, $this->positionSeconds + $delta);

        if ($this->durationSeconds > 0.0) {
            $target = min($this->durationSeconds, $target);
        }

        try {
            MediaPlayer::seek($target);
        } catch (Throwable) {
            // Bridge may be unavailable off-device.
        }

        $this->pendingResumeSeconds = 0.0;
        $this->appliedInitialResume = true;
        $this->positionSeconds = $target;

        $side = $delta < 0 ? 'left' : 'right';
        $nowMs = $this->nowMs();

        if ($this->seekBurstSide === $side && $nowMs < $this->seekBurstUntilMs) {
            $this->seekBurstSeconds += abs($delta);
        } else {
            $this->seekBurstSide = $side;
            $this->seekBurstSeconds = abs($delta);
        }

        $this->seekBurstUntilMs = $nowMs + self::SEEK_BURST_TTL_MS;
    }

    private function persistProgress(int $positionSeconds, bool $markWatched, bool $syncRemote = true): void
    {
        if ($this->series === null || $this->slug === '') {
            return;
        }

        $safePosition = max(0, $positionSeconds);

        if (
            ! $markWatched
            && $this->lastSavedEpisode === $this->episodeNumber
            && $this->lastSavedPosition === $safePosition
            && (! $syncRemote || $this->lastSaveSynced)
        ) {
            return;
        }

        try {
            $saved = app(WatchHistoryService::class)->recordProgress(
                $this->series,
                $this->episodeNumber,
                $safePosition,
                $markWatched,
                $syncRemote,
            );

            $this->watchedEpisodes = $saved['watched'];
            $this->lastSavedPosition = $safePosition;
            $this->lastSavedEpisode = $this->episodeNumber;
            $this->lastSaveSynced = $syncRemote;
        } catch (Throwable) {
            // Local SQLite write error should not interrupt playback.
        }
    }

    private function dispatchBackgroundHistoryPush(): void
    {
        try {
            if (app(ReelfluxSyncClient::class)->bearerToken() === null) {
                return;
            }

            if (! WatchHistory::query()->where('dirty', true)->exists()) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        $this->async(static function (): void {
            try {
                app(WatchHistoryService::class)->flushPendingChanges();
            } catch (Throwable) {
                // Keep dirty rows locally so the next sync retries.
            }
        })
            ->anyScreen()
            ->failed(static function (): void {});
    }

    private function capturePositionForResume(): void
    {
        $captured = max($this->positionSeconds, $this->pendingResumeSeconds);

        if ($captured > 0.0) {
            $this->pendingResumeSeconds = $captured;
            $this->appliedInitialResume = false;
        }
    }

    private function loadPlayerPreferences(): void
    {
        $storedAutoNext = AppSetting::getValue(self::SETTING_AUTO_NEXT, '1');
        $this->autoNext = ! in_array(strtolower((string) $storedAutoNext), ['0', 'false', 'off', 'no'], true);

        $storedRate = AppSetting::getValue(self::SETTING_PLAYBACK_RATE, '1');
        $parsedRate = is_numeric($storedRate) ? (float) $storedRate : 1.0;
        $this->playbackRate = $this->normalizeRate($parsedRate);
    }

    private function normalizeRate(float $rate): float
    {
        foreach ($this->allowedSpeeds() as $candidate) {
            if (abs($candidate - $rate) < 0.001) {
                return $candidate;
            }
        }

        return 1.0;
    }

    private function resolveEpisodeSerial(int $episodeNumber): int
    {
        if ($this->series === null) {
            return $episodeNumber;
        }

        foreach ($this->series['episodes'] as $episode) {
            if ($episode['number'] === $episodeNumber) {
                return $episode['serial'];
            }
        }

        return $episodeNumber;
    }

    private function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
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
