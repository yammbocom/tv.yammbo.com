<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Push notification tokens registered by the apps. A token belongs to one account at a time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_tokens', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('install_id', 64)->nullable();
            $t->string('platform', 10);
            $t->string('token', 255)->unique();
            $t->timestamps();
            $t->timestamp('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
    }
};
