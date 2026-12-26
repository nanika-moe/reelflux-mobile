<?php

use App\NativeComponents\AccountScreen;
use App\NativeComponents\ArchiveScreen;
use App\NativeComponents\AuthCallbackScreen;
use App\NativeComponents\HomeScreen;
use App\NativeComponents\PlayerScreen;
use App\NativeComponents\SearchScreen;
use App\NativeComponents\SeriesScreen;
use App\NativeLayouts\MainTabsLayout;
use Illuminate\Support\Facades\Route;

Route::nativeGroup(MainTabsLayout::class, function (): void {
    Route::native('/', HomeScreen::class)->name('native.home');
    Route::native('/search', SearchScreen::class)->name('native.search');
    Route::native('/archive', ArchiveScreen::class)->name('native.archive');
    Route::native('/account', AccountScreen::class)->name('native.account');
});

Route::native('/series/{slug}', SeriesScreen::class)->name('native.series');
Route::native('/watch/{slug}/{episode}', PlayerScreen::class)->name('native.player');
Route::native('/auth/callback', AuthCallbackScreen::class)->name('native.auth.callback');
