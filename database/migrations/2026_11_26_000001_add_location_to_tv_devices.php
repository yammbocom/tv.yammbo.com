<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where each device last connected from, and which device pushed it out of the plan limit. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tv_devices', function (Blueprint $t) {
            if (! Schema::hasColumn('tv_devices', 'ip')) {
                $t->string('ip', 45)->nullable()->after('name');
                $t->char('country', 2)->nullable()->after('ip');
                $t->string('city', 120)->nullable()->after('country');
                $t->unsignedBigInteger('revoked_by_id')->nullable()->after('revoked_by');
                $t->index('country');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tv_devices', function (Blueprint $t) {
            $t->dropIndex(['country']);
            $t->dropColumn(['ip', 'country', 'city', 'revoked_by_id']);
        });
    }
};
