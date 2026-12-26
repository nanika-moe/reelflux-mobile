<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watch_histories', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 200)->unique();
            $table->string('title', 500)->default('');
            $table->string('poster', 2000)->default('');
            $table->unsignedInteger('episode_number')->default(1);
            $table->unsignedInteger('episodes_count')->default(0);
            $table->json('watched')->nullable();
            $table->unsignedInteger('resume_seconds')->default(0);
            $table->boolean('deleted')->default(false);
            $table->boolean('dirty')->default(false);
            $table->boolean('synced')->default(false);
            $table->unsignedBigInteger('updated_at_ms')->default(0)->index();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table): void {
            $table->string('key', 120)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('cached_payloads', function (Blueprint $table): void {
            $table->string('cache_key', 255)->primary();
            $table->longText('payload');
            $table->unsignedBigInteger('expires_at_ms')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cached_payloads');
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('watch_histories');
    }
};
