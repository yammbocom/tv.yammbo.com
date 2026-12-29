<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each account is watching on yammbo.tv: one row per title, with the last episode and position. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('yambo_watching', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Title and episode ids can carry YouTube ids, which are case sensitive
            $t->string('meta_id', 191)->collation('utf8mb4_bin');
            $t->string('meta_type', 16);
            $t->string('name', 255);
            $t->string('poster', 512)->nullable();
            $t->string('video_id', 191)->collation('utf8mb4_bin')->nullable();
            $t->unsignedInteger('season')->nullable();
            $t->unsignedInteger('episode')->nullable();
            $t->string('episode_title', 255)->nullable();
            // Seconds
            $t->unsignedInteger('position')->default(0);
            $t->unsignedInteger('duration')->default(0);
            $t->timestamp('last_at')->useCurrent();
            $t->timestamps();
            // TMDB numbers films and series separately: the same id can be one of each
            $t->unique(['user_id', 'meta_id', 'meta_type']);
            $t->index(['user_id', 'last_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yambo_watching');
    }
};
