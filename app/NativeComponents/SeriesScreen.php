<?php

namespace App\NativeComponents;

use App\Services\DramaTipClient;
use App\Services\WatchHistoryService;
use Illuminate\View\View;
use Native\Mobile\Attributes\Locked;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Facades\Browser;
use Native\Mobile\Facades\Share;
use Throwable;

class SeriesScreen extends NativeComponent
{
    private const int EPISODE_RANGE_SIZE = 100;

    private const int EPISODE_GRID_COLUMNS = 6;

    protected bool $hidesTabBar = true;

    #[Locked]
    public string $slug = '';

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
    public ?array $series = null;

    /**
     * @var array{
     *     slug: string,
     *     title: string,
     *     poster: string,
     *     episodeNumber: int,
     *     episodesCount: int,
     *     watched: list<int>,
     *     resumeSeconds: int,
     *     updatedAt: int,
     *     deleted: bool,
     *     dirty: bool,
     *     synced: bool
     * }|null
     */
    public ?array $history = null;

    public string $errorMessage = '';

    public bool $synopsisExpanded = false;

    public int $selectedRangeIndex = 0;

    public bool $showDiscordSheet = false;

    public function mount(): void
    {
        $this->slug = trim((string) $this->param('slug', ''));

        if ($this->slug === '') {
            $this->errorMessage = 'Series not found.';

            return;
        }

        $this->loadSeries();
        $this->refreshHistory(syncRange: true);
        $this->maybePromptDiscord();
    }

    public function onResume(): void
    {
        if ($this->slug === '') {
            return;
        }

        if ($this->series === null) {
            $this->loadSeries();
        }

        $this->refreshHistory(syncRange: true);
        $this->maybePromptDiscord();
    }

    public function retry(): void
    {
        if ($this->slug === '') {
            return;
        }

        $this->errorMessage = '';
        $this->loadSeries();
        $this->refreshHistory(syncRange: true);
        $this->maybePromptDiscord();
    }

    public function toggleSynopsis(): void
    {
        $this->synopsisExpanded = ! $this->synopsisExpanded;
    }

    public function selectRange(int $index): void
    {
        $rangeCount = $this->rangeCount();
        $this->selectedRangeIndex = max(0, min($index, max(0, $rangeCount - 1)));
    }

    public function playPrimary(): void
    {
        $targetEpisode = $this->history !== null
            ? max(1, (int) $this->history['episodeNumber'])
            : 1;

        $this->openEpisode($targetEpisode);
    }

    public function openEpisode(int $episodeNumber): void
    {
        if ($this->slug === '') {
            return;
        }

        $totalEpisodes = $this->totalEpisodes();
        $clampedEpisode = max(1, $episodeNumber);

        if ($totalEpisodes > 0) {
            $clampedEpisode = min($clampedEpisode, $totalEpisodes);
        }

        $this->navigate('/watch/'.$this->slug.'/'.$clampedEpisode);
    }

    public function shareSeries(): void
    {
        if ($this->slug === '') {
            return;
        }

        $webBaseUrl = rtrim((string) config('reelflux.web_base_url', ''), '/');
        $baseUrl = $webBaseUrl !== ''
            ? $webBaseUrl
            : rtrim((string) config('reelflux.api_base_url', 'https://reelflux.nanika.moe'), '/');
        $url = $baseUrl.'/series/'.$this->slug;
        $title = trim((string) ($this->series['title'] ?? ''));

        if ($title === '') {
            $title = 'Reelflux Series';
        }

        Share::url(
            title: $title,
            text: 'Watch '.$title.' on Reelflux',
            url: $url,
        );
    }

    public function joinDiscord(): void
    {
        app(WatchHistoryService::class)->markDiscordPromptAnswer('joined');
        $this->showDiscordSheet = false;

        $discordUrl = trim((string) config('reelflux.discord_url', 'https://discord.gg/R5xtRUZyK7'));

        if ($discordUrl !== '') {
            Browser::open($discordUrl);
        }
    }

    public function dismissDiscordLater(): void
    {
        if (! $this->showDiscordSheet) {
            return;
        }

        app(WatchHistoryService::class)->markDiscordPromptAnswer('later');
        $this->showDiscordSheet = false;
    }

    public function formatLanguage(?string $language): string
    {
        $trimmed = trim((string) $language);

        if ($trimmed === '') {
            return '';
        }

        $normalized = strtolower(str_replace('_', '-', $trimmed));

        $localeMap = [
            'en' => 'English',
            'en-us' => 'English',
            'en-gb' => 'English',
            'zh' => 'Chinese',
            'zh-cn' => 'Chinese',
            'zh-tw' => 'Chinese',
            'zh-hk' => 'Chinese',
            'zh-hans' => 'Chinese',
            'zh-hant' => 'Chinese',
            'es' => 'Spanish',
            'pt' => 'Portuguese',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'id' => 'Indonesian',
            'th' => 'Thai',
            'vi' => 'Vietnamese',
            'fr' => 'French',
            'de' => 'German',
            'ar' => 'Arabic',
            'tr' => 'Turkish',
            'ru' => 'Russian',
            'hi' => 'Hindi',
            'it' => 'Italian',
            'ms' => 'Malay',
        ];

        if (isset($localeMap[$normalized])) {
            return $localeMap[$normalized];
        }

        if (preg_match('/^([a-z]{2,3})-[a-z0-9-]+$/', $normalized, $matches) === 1) {
            $primary = $matches[1];

            if (isset($localeMap[$primary])) {
                return $localeMap[$primary];
            }
        }

        return $trimmed;
    }

    public function render(): View
    {
        $episodeNumbers = $this->episodeNumbers();
        $totalEpisodes = $this->totalEpisodes($episodeNumbers);

        $watchedLookup = [];

        foreach ($this->history['watched'] ?? [] as $ep) {
            $num = (int) $ep;

            if ($num >= 1 && ($totalEpisodes === 0 || $num <= $totalEpisodes)) {
                $watchedLookup[$num] = true;
            }
        }

        $watchedCount = count($watchedLookup);
        $watchedFraction = $totalEpisodes > 0
            ? min(1.0, max(0.0, $watchedCount / $totalEpisodes))
            : 0.0;
        $watchedPercent = (int) round($watchedFraction * 100);

        $currentEpisode = null;

        if ($this->history !== null) {
            $historyEpisode = max(1, (int) $this->history['episodeNumber']);
            $currentEpisode = $totalEpisodes > 0
                ? min($historyEpisode, $totalEpisodes)
                : $historyEpisode;
        }

        $primaryCtaLabel = $currentEpisode !== null
            ? 'Continue EP '.$currentEpisode
            : 'Play Episode 1';

        $ranges = $this->buildRanges($totalEpisodes);
        $activeRangeIndex = max(0, min($this->selectedRangeIndex, max(0, count($ranges) - 1)));
        $rangeEpisodes = array_slice(
            $episodeNumbers,
            $activeRangeIndex * self::EPISODE_RANGE_SIZE,
            self::EPISODE_RANGE_SIZE,
        );
        $episodeRows = array_chunk($rangeEpisodes, self::EPISODE_GRID_COLUMNS);

        $rating = $this->series['rating'] ?? null;
        $formattedRating = $rating !== null && (float) $rating > 0
            ? number_format((float) $rating, 1)
            : null;

        $genres = [];

        foreach ($this->series['genres'] ?? [] as $genre) {
            $trimmed = trim((string) $genre);

            if ($trimmed !== '') {
                $genres[] = $trimmed;
            }
        }

        return view('native.series-screen', [
            'title' => trim((string) ($this->series['title'] ?? '')),
            'poster' => trim((string) ($this->series['poster'] ?? '')),
            'synopsis' => trim((string) ($this->series['synopsis'] ?? '')),
            'source' => trim((string) ($this->series['source'] ?? '')),
            'language' => $this->formatLanguage($this->series['language'] ?? null),
            'formattedRating' => $formattedRating,
            'genres' => $genres,
            'totalEpisodes' => $totalEpisodes,
            'watchedLookup' => $watchedLookup,
            'watchedCount' => $watchedCount,
            'watchedFraction' => $watchedFraction,
            'watchedPercent' => $watchedPercent,
            'currentEpisode' => $currentEpisode,
            'primaryCtaLabel' => $primaryCtaLabel,
            'ranges' => $ranges,
            'activeRangeIndex' => $activeRangeIndex,
            'episodeRows' => $episodeRows,
        ]);
    }

    private function maybePromptDiscord(): void
    {
        if (
            $this->series !== null
            && $this->history !== null
            && app(WatchHistoryService::class)->shouldPromptDiscord()
        ) {
            $this->showDiscordSheet = true;
        }
    }

    private function loadSeries(): void
    {
        try {
            $this->series = app(DramaTipClient::class)->getSeries($this->slug);
        } catch (Throwable) {
            $this->series = null;
            $this->errorMessage = 'Could not load this series. Check your connection and try again.';

            return;
        }

        if ($this->series === null) {
            $this->errorMessage = 'This series could not be found.';
        } else {
            $this->errorMessage = '';
        }
    }

    private function refreshHistory(bool $syncRange): void
    {
        $this->history = app(WatchHistoryService::class)->getForSeries($this->slug);

        if (! $syncRange) {
            return;
        }

        $totalEpisodes = $this->totalEpisodes();
        $currentEpisode = $this->history !== null
            ? max(1, (int) $this->history['episodeNumber'])
            : 1;

        if ($totalEpisodes > 0) {
            $currentEpisode = min($currentEpisode, $totalEpisodes);
        }

        $rangeCount = $this->rangeCount();
        $targetRange = intdiv(max(0, $currentEpisode - 1), self::EPISODE_RANGE_SIZE);
        $this->selectedRangeIndex = max(0, min($targetRange, max(0, $rangeCount - 1)));
    }

    /**
     * @return list<int>
     */
    private function episodeNumbers(): array
    {
        if ($this->series === null) {
            return [];
        }

        $numbers = [];

        foreach ($this->series['episodes'] ?? [] as $episode) {
            $num = (int) ($episode['number'] ?? 0);

            if ($num >= 1) {
                $numbers[$num] = $num;
            }
        }

        if ($numbers !== []) {
            ksort($numbers);

            return array_values($numbers);
        }

        $count = max(0, (int) ($this->series['episodesCount'] ?? 0));

        if ($count === 0) {
            return [];
        }

        return range(1, $count);
    }

    /**
     * @param  list<int>|null  $episodeNumbers
     */
    private function totalEpisodes(?array $episodeNumbers = null): int
    {
        if ($this->series === null) {
            return 0;
        }

        $numbers = $episodeNumbers ?? $this->episodeNumbers();
        $reportedCount = max(0, (int) ($this->series['episodesCount'] ?? 0));

        return max($reportedCount, count($numbers));
    }

    private function rangeCount(): int
    {
        $totalEpisodes = $this->totalEpisodes();

        if ($totalEpisodes === 0) {
            return 1;
        }

        return (int) ceil($totalEpisodes / self::EPISODE_RANGE_SIZE);
    }

    /**
     * @return list<array{index: int, start: int, end: int, label: string}>
     */
    private function buildRanges(int $totalEpisodes): array
    {
        if ($totalEpisodes <= 0) {
            return [];
        }

        $ranges = [];
        $index = 0;

        for ($start = 1; $start <= $totalEpisodes; $start += self::EPISODE_RANGE_SIZE) {
            $end = min($totalEpisodes, $start + self::EPISODE_RANGE_SIZE - 1);
            $ranges[] = [
                'index' => $index,
                'start' => $start,
                'end' => $end,
                'label' => $start.'–'.$end,
            ];
            $index++;
        }

        return $ranges;
    }
}
