<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PanelStats looks up each user's most recent device.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tv_devices', function (Blueprint $t) {
            $t->index(['user_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::table('tv_devices', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'last_seen_at']);
        });
    }
};
