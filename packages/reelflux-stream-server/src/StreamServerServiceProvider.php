<?php

namespace Reelflux\StreamServer;

use Illuminate\Support\ServiceProvider;

class StreamServerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(StreamServer::class, fn () => new StreamServer);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                Commands\PostCompileCommand::class,
            ]);
        }
    }
}
