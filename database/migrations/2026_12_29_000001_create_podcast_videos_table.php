<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Whether each podcast episode can be played on yammbo.tv, as answered by YouTube's embed page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('podcast_videos', function (Blueprint $t) {
            // YouTube ids are case sensitive
            $t->string('video_id', 11)->charset('ascii')->collation('ascii_bin')->primary();
            $t->boolean('playable');
            $t->string('reason', 120)->nullable();
            $t->timestamp('checked_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('podcast_videos');
    }
};
