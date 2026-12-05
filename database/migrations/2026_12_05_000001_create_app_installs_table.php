<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per app installation (TV, phone, web) that reports telemetry. Not the device-limit table (tv_devices). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_installs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('install_id', 64);
            $t->string('platform', 10);
            $t->string('app_version', 32)->nullable();
            $t->integer('build')->nullable();
            $t->string('os', 16)->nullable();
            $t->string('os_version', 16)->nullable();
            $t->string('manufacturer', 40)->nullable();
            $t->string('model', 60)->nullable();
            $t->string('locale', 16)->nullable();
            $t->string('screen', 16)->nullable();
            $t->string('display_mode', 16)->nullable();
            $t->string('browser', 16)->nullable();
            $t->char('country', 2)->nullable();
            $t->string('city', 120)->nullable();
            $t->timestamp('first_seen_at')->useCurrent();
            $t->timestamp('last_seen_at')->useCurrent()->index();
            $t->timestamps();
            $t->unique(['user_id', 'install_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_installs');
    }
};
