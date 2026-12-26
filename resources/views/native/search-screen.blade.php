@use('App\Icons\Android')
@use('App\Icons\Ios')

<native:top-bar title="Search" subtitle="{{ $isSignedIn ? 'Synced · Reelflux Studio' : 'On-device · Reelflux Studio' }}" />

<native:column class="w-full h-full bg-theme-background">
    <native:column class="w-full pt-3 pb-2 gap-3 bg-theme-background border-b border-theme-outline-variant">
        <native:row class="w-full px-4 items-center gap-2">
            <native:outlined-text-input
                class="flex-1"
                ref="search-input"
                leading-icon="search"
                :placeholder="$searchPlaceholder"
                submit-label="search"
                autocapitalize="none"
                a11y-label="Search dramas or paste a Reelflux series link"
                native:model.debounce.300ms="query"
                @submit="runSearch"
            />
            @if ($query !== '')
                <native:pressable
                    ref="clear-search-btn"
                    a11y-label="Clear search"
                    @press="clearSearch"
                    class="w-[44] h-[44] rounded-xl bg-theme-surface-variant border border-theme-outline items-center justify-center shrink-0"
                >
                    <native:icon :ios="Ios::Xmark" :android="Android::Close" :size="18" class="text-theme-on-surface-variant" />
                </native:pressable>
            @endif
        </native:row>

        @if ($detectedLink !== null)
            <native:column class="w-full px-4">
            <native:column
                ref="direct-link-card"
                class="w-full rounded-2xl bg-theme-primary/15 border border-theme-primary p-3.5 gap-3"
            >
                <native:row class="w-full items-center justify-between gap-2">
                    <native:row class="items-center gap-2.5 flex-1">
                        <native:column class="w-[36] h-[36] rounded-xl bg-theme-surface border border-theme-primary/50 items-center justify-center shrink-0">
                            <native:icon :ios="Ios::Link" :android="Android::Link" :size="18" class="text-theme-primary" />
                        </native:column>
                        <native:column class="flex-1 gap-0.5">
                            <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-primary">Direct Link Detected</native:text>
                            @if ($detectedTitle !== null)
                                <native:text class="text-sm font-semibold text-theme-on-surface" max-lines="1">{{ $detectedTitle }}</native:text>
                            @endif
                        </native:column>
                    </native:row>
                    @if ($detectedLink['episode'] !== null)
                        <native:badge :label="'EP '.$detectedLink['episode']" variant="primary" />
                    @endif
                </native:row>

                <native:column class="w-full rounded-xl bg-theme-card border border-theme-outline px-3 py-2 gap-1">
                    <native:text class="font-mono text-xs text-theme-on-surface" max-lines="2">Series: {{ $detectedLink['slug'] }}</native:text>
                    @if ($detectedLink['episode'] !== null)
                        <native:text class="font-mono text-xs font-semibold text-theme-primary">Episode {{ $detectedLink['episode'] }}</native:text>
                    @endif
                </native:column>

                <native:row class="w-full items-center gap-2">
                    @if ($detectedLink['episode'] !== null)
                        <native:button
                            ref="open-detected-link-btn"
                            variant="primary"
                            size="lg"
                            class="flex-1"
                            :ios-icon="Ios::PlayFill"
                            :android-icon="Android::PlayArrow"
                            @press="openDetectedLink"
                        >Open Episode {{ $detectedLink['episode'] }}</native:button>
                        <native:button
                            ref="open-detected-series-btn"
                            variant="secondary"
                            size="lg"
                            @press="openDetectedSeries"
                        >Series</native:button>
                    @else
                        <native:button
                            ref="open-detected-link-btn"
                            variant="primary"
                            size="lg"
                            class="w-full"
                            :ios-icon="Ios::PlayFill"
                            :android-icon="Android::PlayArrow"
                            @press="openDetectedLink"
                        >Open Series</native:button>
                    @endif
                </native:row>
            </native:column>
            </native:column>
        @endif

        @if ($activeQuery === '' && $categories !== [])
            <native:column class="w-full gap-1.5">
                <native:row class="w-full px-4 items-center justify-between gap-2">
                    <native:row class="items-center gap-2">
                        <native:rect class="w-[24] h-[2] bg-theme-primary rounded-sm" />
                        <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-on-surface-variant">Browse Genres</native:text>
                    </native:row>
                    @if ($selectedCategory !== '')
                        <native:pressable @press="clearCategory" a11y-label="Clear genre filter" class="min-w-[44] min-h-[44] px-3 items-center justify-center">
                            <native:text class="text-[11] font-mono font-semibold uppercase tracking-wider text-theme-primary">Reset</native:text>
                        </native:pressable>
                    @else
                        <native:text class="text-[11] font-mono text-theme-muted">{{ count($categories) }}</native:text>
                    @endif
                </native:row>
                <native:scroll-view horizontal :shows-indicators="false" class="w-full">
                    <native:row class="items-center gap-2 px-4 pb-1">
                        @foreach ($categories as $category)
                            <native:chip
                                :native:key="'cat-'.$category['key']"
                                :label="$category['label']"
                                :selected="$activeCategory === $category['key']"
                                @change="selectCategory({{ json_encode($category['key']) }})"
                            />
                        @endforeach
                    </native:row>
                </native:scroll-view>
            </native:column>
        @endif
    </native:column>

    @if ($loading)
        <native:column class="w-full flex-1 items-center justify-center gap-3 px-6">
            <native:activity-indicator size="md" />
            <native:text class="text-sm text-theme-on-surface-variant">
                {{ $selectedCategoryLabel !== '' ? 'Loading '.$selectedCategoryLabel.' dramas...' : 'Searching dramas...' }}
            </native:text>
        </native:column>
    @elseif ($errorMessage !== null)
        <native:column class="w-full flex-1 items-center justify-center px-6">
            <native:column ref="search-error-card" class="w-full rounded-2xl bg-theme-surface border border-theme-outline p-5 items-center gap-3">
                <native:column class="w-[48] h-[48] rounded-xl bg-theme-surface-variant border border-theme-outline items-center justify-center">
                    <native:icon :ios="Ios::ArrowClockwise" :android="Android::Refresh" :size="22" class="text-theme-primary" />
                </native:column>
                <native:text class="text-base font-semibold text-theme-on-surface text-center">Connection error</native:text>
                <native:text class="text-sm text-theme-on-surface-variant text-center">{{ $errorMessage }}</native:text>
                <native:row class="items-center gap-2 pt-1">
                    <native:button ref="search-retry-btn" variant="primary" size="lg" class="min-w-[44] min-h-[44]" @press="retrySearch">Retry</native:button>
                    <native:button variant="secondary" size="lg" class="min-w-[44] min-h-[44]" @press="clearSearch">Reset</native:button>
                </native:row>
            </native:column>
        </native:column>
    @elseif ($results !== [])
        <native:row class="w-full items-center justify-between gap-2 px-4 pt-3 pb-2">
            <native:row class="items-center gap-2 flex-1">
                <native:rect class="w-[24] h-[2] bg-theme-primary rounded-sm" />
                <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-on-surface-variant" max-lines="1">
                    {{ $selectedCategoryLabel !== '' ? $selectedCategoryLabel : 'Results for "'.$activeQuery.'"' }}
                </native:text>
            </native:row>
            <native:text class="text-[11] font-mono text-theme-muted">{{ count($results) }}</native:text>
        </native:row>

        <native:lazy-grid :columns="2" :gap="12" class="w-full flex-1 px-4 pb-12">
            @foreach ($results as $series)
                <native:pressable
                    :native:key="'series-'.$series['slug']"
                    @press="openSeries({{ json_encode($series['slug']) }})"
                    :a11y-label="$series['title'] !== '' ? $series['title'] : $series['slug']"
                    class="w-full"
                >
                    <native:column class="w-full gap-1.5 pb-2">
                        <native:stack class="w-full aspect-[2/3] rounded-xl overflow-hidden bg-theme-surface-variant border border-theme-outline-variant">
                            @if ($series['poster'] !== '')
                                <native:image
                                    :src="$series['poster']"
                                    fit="cover"
                                    class="w-full h-full"
                                    :alt="$series['title']"
                                />
                            @else
                                <native:column class="w-full h-full items-center justify-center bg-theme-surface">
                                    <native:icon :ios="Ios::Film" :android="Android::Movie" :size="24" class="text-theme-muted" />
                                </native:column>
                            @endif

                            <native:rect class="absolute bottom-0 left-0 w-full h-[56] bg-gradient-to-t from-black/85 to-transparent" />

                            @if ($series['rating'] !== null)
                                <native:row class="absolute top-2 left-2 items-center gap-1 px-1.5 py-0.5 rounded-md bg-theme-background/85 border border-theme-outline">
                                    <native:icon :ios="Ios::StarFill" :android="Android::Star" :size="10" color="#FBBF24" />
                                    <native:text class="text-[10] font-mono font-semibold text-amber-400">{{ number_format((float) $series['rating'], 1) }}</native:text>
                                </native:row>
                            @endif
                            @if ($series['episodesCount'] > 0)
                                <native:row class="absolute bottom-2 right-2 items-center px-1.5 py-0.5 rounded-md bg-theme-background/85 border border-theme-outline">
                                    <native:text class="text-[10] font-mono font-medium text-theme-on-surface">{{ $series['episodesCount'] }} eps</native:text>
                                </native:row>
                            @endif
                        </native:stack>

                        <native:column class="w-full gap-0.5">
                            <native:text class="text-[13] font-semibold text-theme-on-surface leading-snug" max-lines="2">{{ $series['title'] }}</native:text>
                            <native:row class="items-center gap-1">
                                @if ($series['episodesCount'] > 0)
                                    <native:text class="text-[11] font-mono text-theme-muted">{{ $series['episodesCount'] }} eps</native:text>
                                @endif
                                @if ($series['rating'] !== null)
                                    @if ($series['episodesCount'] > 0)
                                        <native:text class="text-[11] font-mono text-theme-muted">·</native:text>
                                    @endif
                                    <native:icon :ios="Ios::StarFill" :android="Android::Star" :size="10" color="#FBBF24" />
                                    <native:text class="text-[11] font-mono text-theme-on-surface-variant">{{ number_format((float) $series['rating'], 1) }}</native:text>
                                @elseif (($series['language'] ?? null) !== null && $series['language'] !== '')
                                    @if ($series['episodesCount'] > 0)
                                        <native:text class="text-[11] font-mono text-theme-muted">·</native:text>
                                    @endif
                                    <native:text class="text-[11] font-mono text-theme-muted" max-lines="1">{{ $series['language'] }}</native:text>
                                @endif
                            </native:row>
                        </native:column>
                    </native:column>
                </native:pressable>
            @endforeach
        </native:lazy-grid>
    @elseif (($hasSearched && $detectedLink === null) || $selectedCategory !== '')
        <native:column class="w-full flex-1 items-center justify-center px-6">
            <native:column class="w-full rounded-2xl bg-theme-surface border border-theme-outline p-6 items-center gap-3">
                <native:column class="w-[52] h-[52] rounded-2xl bg-theme-primary/15 border border-theme-primary/40 items-center justify-center">
                    <native:icon :ios="Ios::Magnifyingglass" :android="Android::Search" :size="24" class="text-theme-primary" />
                </native:column>
                <native:text class="text-base font-bold text-theme-on-surface text-center">
                    @if ($selectedCategoryLabel !== '')
                        No dramas found in {{ $selectedCategoryLabel }}
                    @else
                        No dramas found for "{{ $activeQuery }}"
                    @endif
                </native:text>
                <native:text class="text-sm text-theme-on-surface-variant text-center">
                    Try another keyword, pick a genre chip, or paste a Reelflux URL like /series/slug/episode-12.
                </native:text>
                <native:button variant="secondary" size="md" @press="clearSearch">Clear search</native:button>
            </native:column>
        </native:column>
    @else
        <native:scroll-view class="w-full flex-1">
            <native:column class="w-full pt-4 pb-12 gap-5">
                @if ($detectedLink === null)
                    <native:column class="w-full px-4">
                        <native:column class="w-full rounded-2xl bg-theme-card border border-theme-outline p-3.5 gap-2.5">
                            <native:row class="w-full items-center gap-2">
                                <native:icon :ios="Ios::Link" :android="Android::Link" :size="15" class="text-theme-primary" />
                                <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-on-surface-variant">Direct Link Shortcut</native:text>
                            </native:row>
                            <native:text class="text-xs text-theme-on-surface-variant">
                                Paste any Reelflux URL or path into the search box to jump straight to a series or episode.
                            </native:text>
                            <native:column class="w-full rounded-xl bg-theme-surface-variant border border-theme-outline-variant px-3 py-2 gap-1">
                                <native:text class="font-mono text-xs text-theme-on-surface-variant">/series/your-drama-slug</native:text>
                                <native:text class="font-mono text-xs text-theme-on-surface-variant">/series/your-drama-slug/episode-12</native:text>
                            </native:column>
                        </native:column>
                    </native:column>
                @endif

                @if ($historyCards !== [])
                    <native:column class="w-full gap-2.5">
                        <native:row class="w-full px-4 items-center justify-between gap-2">
                            <native:row class="items-center gap-2">
                                <native:rect class="w-[24] h-[2] bg-theme-primary rounded-sm" />
                                <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-on-surface-variant">Recently Watched</native:text>
                            </native:row>
                            <native:row class="items-center gap-1">
                                <native:icon :ios="Ios::ClockArrowCirclepath" :android="Android::History" :size="13" class="text-theme-muted" />
                                <native:text class="text-[11] font-mono text-theme-muted">{{ count($historyCards) }}</native:text>
                            </native:row>
                        </native:row>

                        <native:scroll-view horizontal :shows-indicators="false" class="w-full">
                            <native:row class="items-start gap-3 px-4">
                                @foreach ($historyCards as $item)
                                    <native:pressable
                                        :native:key="'recent-'.$item['slug']"
                                        @press="resumeSeries({{ json_encode($item['slug']) }}, {{ $item['episodeNumber'] }})"
                                        :a11y-label="'Resume '.($item['title'] !== '' ? $item['title'] : $item['slug']).' Episode '.$item['episodeNumber']"
                                        class="w-[116]"
                                    >
                                        <native:column class="w-[116] gap-1.5">
                                            <native:stack class="w-[116] aspect-[2/3] rounded-xl overflow-hidden bg-theme-surface-variant border border-theme-outline-variant">
                                                @if ($item['poster'] !== '')
                                                    <native:image
                                                        :src="$item['poster']"
                                                        fit="cover"
                                                        class="w-full h-full"
                                                        :alt="$item['title']"
                                                    />
                                                @else
                                                    <native:column class="w-full h-full items-center justify-center bg-theme-surface">
                                                        <native:icon :ios="Ios::Film" :android="Android::Movie" :size="24" class="text-theme-muted" />
                                                    </native:column>
                                                @endif

                                                <native:rect class="absolute bottom-0 left-0 w-full h-[56] bg-gradient-to-t from-black/90 to-transparent" />

                                                <native:column class="absolute bottom-0 left-0 w-full px-2 pb-2 gap-1.5">
                                                    <native:row class="items-center px-1.5 py-0.5 rounded bg-theme-background/85 border border-theme-outline self-start">
                                                        <native:text class="font-mono text-[10] font-semibold text-theme-primary" max-lines="1">EP {{ $item['episodeNumber'] }}</native:text>
                                                        <native:text class="font-mono text-[10] text-theme-on-surface" max-lines="1"> / {{ $item['episodesCount'] }}</native:text>
                                                    </native:row>
                                                    <native:progress-bar :value="$item['progress']" class="w-full" />
                                                </native:column>
                                            </native:stack>
                                            <native:text class="text-xs font-medium text-theme-on-surface leading-snug" max-lines="2">{{ $item['title'] }}</native:text>
                                            <native:text class="font-mono text-[11] text-theme-muted">{{ $item['timeLabel'] }}</native:text>
                                        </native:column>
                                    </native:pressable>
                                @endforeach
                            </native:row>
                        </native:scroll-view>
                    </native:column>
                @endif

                @if ($historyCards === [])
                    <native:column class="w-full px-4">
                        <native:column class="w-full rounded-2xl bg-theme-surface border border-theme-outline-variant p-4 items-center gap-2">
                            <native:icon :ios="Ios::Film" :android="Android::Movie" :size="20" class="text-theme-muted" />
                            <native:text class="text-sm font-semibold text-theme-on-surface">Search titles or pick a genre</native:text>
                            <native:text class="text-xs text-theme-on-surface-variant text-center">
                                Find vertical short dramas by title, explore genres above, or paste a Reelflux episode link.
                            </native:text>
                        </native:column>
                    </native:column>
                @endif
            </native:column>
        </native:scroll-view>
    @endif
</native:column>
