@use('App\Icons\Android')
@use('App\Icons\Ios')

<native:pressable
    @press="open"
    :a11y-label="$displayTitle"
    class="w-full"
>
    <native:column class="w-full gap-1.5">
        <native:stack class="w-full aspect-[2/3] rounded-xl overflow-hidden bg-theme-surface-variant border border-theme-outline-variant">
            @if ($poster !== '')
                <native:image
                    :src="$poster"
                    fit="cover"
                    class="w-full h-full"
                    :alt="$displayTitle"
                />
            @else
                <native:column class="w-full h-full items-center justify-center bg-theme-surface">
                    <native:icon :ios="Ios::Film" :android="Android::Movie" :size="24" class="text-theme-muted" />
                </native:column>
            @endif

            <native:rect class="absolute bottom-0 left-0 w-full h-[64] bg-gradient-to-t from-black/90 via-black/40 to-transparent" />

            @if ($episodesCount > 0)
                <native:row class="absolute bottom-2 right-2 items-center px-1.5 py-0.5 rounded-md bg-black/80 border border-white/15">
                    <native:text class="text-[10] font-mono font-medium text-theme-on-surface" max-lines="1">
                        {{ $episodesCount }} eps
                    </native:text>
                </native:row>
            @endif
        </native:stack>

        <native:column class="w-full gap-0.5">
            <native:text class="text-[13] font-semibold text-theme-on-surface leading-snug" max-lines="2">
                {{ $displayTitle }}
            </native:text>

            @if ($formattedRating !== null || $displayLanguage !== null)
                <native:row class="items-center gap-1">
                    @if ($formattedRating !== null)
                        <native:icon :ios="Ios::StarFill" :android="Android::Star" :size="10" color="#FBBF24" />
                        <native:text class="text-[11] font-mono font-medium text-theme-on-surface-variant" max-lines="1">
                            {{ $formattedRating }}
                        </native:text>
                    @endif

                    @if ($displayLanguage !== null)
                        @if ($formattedRating !== null)
                            <native:text class="text-[11] font-mono text-theme-muted" max-lines="1">·</native:text>
                        @endif
                        <native:text class="text-[11] font-mono text-theme-muted" max-lines="1">
                            {{ $displayLanguage }}
                        </native:text>
                    @endif
                </native:row>
            @endif
        </native:column>
    </native:column>
</native:pressable>
