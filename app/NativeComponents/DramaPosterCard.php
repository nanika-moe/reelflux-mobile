<?php

namespace App\NativeComponents;

use Illuminate\View\View;
use Native\Mobile\Attributes\Memo;
use Native\Mobile\Edge\NativeComponent;

#[Memo]
class DramaPosterCard extends NativeComponent
{
    public string $slug = '';

    public string $title = '';

    public string $poster = '';

    public int $episodesCount = 0;

    public ?float $rating = null;

    public ?string $language = null;

    public function open(): void
    {
        $slug = trim($this->slug);

        if ($slug === '') {
            return;
        }

        $this->emit('select', $slug);
        $this->navigate('/series/'.rawurlencode($slug));
    }

    public function render(): View
    {
        $displayLanguage = $this->language !== null ? trim($this->language) : '';

        return view('native.drama-poster-card', [
            'formattedRating' => $this->rating !== null ? number_format($this->rating, 1) : null,
            'displayTitle' => $this->title !== '' ? $this->title : $this->slug,
            'displayLanguage' => $displayLanguage !== '' ? $displayLanguage : null,
        ]);
    }
}
