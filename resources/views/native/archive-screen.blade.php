@use('App\Icons\Android')
@use('App\Icons\Ios')

@if ($signedIn)
    <native:top-bar title="Archive" :subtitle="count($items).' archived'" />
@else
    <native:top-bar title="Archive" />
@endif

<native:scroll-view class="w-full flex-1 bg-theme-background">
    <native:column class="w-full px-4 pt-4 pb-12 gap-4">
        @if ($signedIn)
            <native:row class="w-full items-center justify-between gap-2">
                <native:row class="items-center gap-2">
                    <native:rect class="w-[24] h-[2] bg-theme-primary rounded-sm" />
                    <native:text class="text-[11] font-mono font-semibold uppercase tracking-widest text-theme-on-surface">
                        Archived Dramas
                    </native:text>
                    <native:text class="text-[11] font-mono text-theme-muted">
                        {{ count($items) }}
                    </native:text>
                </native:row>

                <native:text class="text-[11] font-mono text-theme-muted">
                    Synced
                </native:text>
            </native:row>
        @endif

        @if (! $signedIn)
            <native:column class="w-full bg-theme-surface border border-theme-outline rounded-2xl p-5 items-center gap-4">
                <native:column class="w-[52] h-[52] rounded-2xl bg-theme-primary/15 border border-theme-primary/40 items-center justify-center">
                    <native:icon :ios="Ios::Archivebox" :android="Android::Inventory2" :size="24" class="text-theme-primary" />
                </native:column>

                <native:column class="w-full items-center gap-2">
                    <native:text class="text-lg font-bold text-theme-on-surface text-center">
                        Sign in to see your archive
                    </native:text>
                    <native:text class="text-sm text-theme-on-surface-variant text-center leading-snug">
                        Archived dramas sync with your Google account. Sign in to archive dramas and continue watching across devices.
                    </native:text>
                </native:column>

                <native:column class="w-full gap-2.5 pt-1">
                    <native:pressable
                        @press="signInWithGoogle"
                        a11y-label="Sign in with Google"
                        class="w-full min-h-[48] px-4 rounded-full bg-white items-center justify-center">
                        <native:row class="items-center justify-center gap-2">
                            <native:image src="img/google-g.png" fit="contain" class="w-[18] h-[18]" alt="" />
                            <native:text class="text-sm font-semibold text-black">
                                Sign in with Google
                            </native:text>
                        </native:row>
                    </native:pressable>

                    <native:button
                        variant="secondary"
                        size="lg"
                        class="w-full"
                        @press="goHome"
                        a11y-label="Browse dramas">
                        Browse dramas
                    </native:button>
                </native:column>
            </native:column>
        @elseif (count($items) === 0)
            <native:column class="w-full bg-theme-surface border border-theme-outline rounded-2xl p-5 items-center gap-4">
                <native:column class="w-[52] h-[52] rounded-2xl bg-theme-primary/15 border border-theme-primary/40 items-center justify-center">
                    <native:icon :ios="Ios::Archivebox" :android="Android::Inventory2" :size="24" class="text-theme-primary" />
                </native:column>

                <native:column class="w-full items-center gap-2">
                    <native:text class="text-lg font-bold text-theme-on-surface text-center">
                        Archive is empty
                    </native:text>
                    <native:text class="text-sm text-theme-on-surface-variant text-center leading-snug">
                        Your archive is empty. Dramas you move from Continue Watching appear here.
                    </native:text>
                </native:column>

                <native:button variant="primary" size="lg" class="w-full" @press="goHome" a11y-label="Back to Home">
                    Back to Home
                </native:button>
            </native:column>
        @else
            <native:column class="w-full gap-3">
                @foreach ($items as $item)
                    @php
                        $slug = $item['slug'];
                        $episodeNumber = max(1, (int) $item['episodeNumber']);
                        $episodesCount = max(0, (int) $item['episodesCount']);
                        $metaLabel = $episodesCount > 0
                            ? "EP {$episodeNumber} / {$episodesCount} · ".$this->formatArchiveDate((int) $item['archivedAt'])
                            : "EP {$episodeNumber} · ".$this->formatArchiveDate((int) $item['archivedAt']);
                        $progress = $this->progressRatio($episodeNumber, $episodesCount);
                    @endphp
                    <native:column
                        native:key="archive-{{ $slug }}"
                        class="w-full bg-theme-surface border border-theme-outline rounded-xl p-3 gap-3">
                        <native:pressable
                            @press="restoreAndPlay({{ json_encode($slug) }})"
                            a11y-label="Restore and play {{ $item['title'] }}"
                            class="w-full">
                            <native:row class="w-full items-start gap-3">
                                <native:column class="w-[64] aspect-[2/3] rounded-lg overflow-hidden bg-theme-surface-variant border border-theme-outline shrink-0 items-center justify-center">
                                    @if (! empty($item['poster']))
                                        <native:image :src="$item['poster']" fit="cover" class="w-full h-full" :alt="$item['title']" />
                                    @else
                                        <native:icon :ios="Ios::Film" :android="Android::Movie" :size="20" class="text-theme-muted" />
                                    @endif
                                </native:column>

                                <native:column class="flex-1 gap-2">
                                    <native:text class="text-sm font-semibold text-theme-on-surface leading-snug" max-lines="2">
                                        {{ $item['title'] !== '' ? $item['title'] : $slug }}
                                    </native:text>
                                    <native:text class="text-xs font-mono text-theme-on-surface-variant" max-lines="1">
                                        {{ $metaLabel }}
                                    </native:text>
                                    @if ($episodesCount > 0)
                                        <native:progress-bar :value="$progress" class="w-full" />
                                    @endif
                                </native:column>
                            </native:row>
                        </native:pressable>

                        <native:row class="w-full gap-2">
                            <native:button
                                variant="secondary"
                                size="sm"
                                class="flex-1"
                                :ios-icon="Ios::PlayFill"
                                :android-icon="Android::PlayArrow"
                                @press="restoreAndPlay({{ json_encode($slug) }})"
                                a11y-label="Restore and play {{ $item['title'] }}">
                                Restore &amp; Play
                            </native:button>

                            <native:button
                                variant="secondary"
                                size="sm"
                                :ios-icon="Ios::ArrowUturnBackward"
                                :android-icon="Android::Restore"
                                @press="restoreOnly({{ json_encode($slug) }})"
                                a11y-label="Restore {{ $item['title'] }} to Continue Watching">
                                Restore
                            </native:button>
                        </native:row>
                    </native:column>
                @endforeach
            </native:column>
        @endif
    </native:column>
</native:scroll-view>
