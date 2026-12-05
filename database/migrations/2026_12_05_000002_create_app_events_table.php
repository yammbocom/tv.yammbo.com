<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Raw telemetry events from the apps. Pruned after 400 days (yambo:prune-app-events). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('install_id', 64)->nullable();
            $t->string('platform', 10);
            $t->string('type', 24);
            $t->string('content_id', 64)->nullable();
            $t->string('content_title', 191)->nullable();
            $t->string('content_kind', 10)->nullable();
            $t->unsignedInteger('secs')->nullable();
            $t->json('props')->nullable();
            $t->char('country', 2)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['type', 'created_at']);
            $t->index('content_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_events');
    }
};
