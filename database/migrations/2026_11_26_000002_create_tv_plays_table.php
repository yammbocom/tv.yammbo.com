<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What each account watches: one row per user, title and day (seconds and sessions add up). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tv_plays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('device_id', 191)->nullable();
            $t->string('platform', 10)->default('tv');
            $t->string('content_id', 64);
            $t->string('title', 191);
            $t->string('kind', 10)->default('movie');
            $t->string('episode', 120)->nullable();
            $t->unsignedInteger('seconds')->default(0);
            $t->unsignedInteger('plays')->default(0);
            $t->date('day');
            $t->timestamp('last_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'content_id', 'day']);
            $t->index('day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tv_plays');
    }
};
