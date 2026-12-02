<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('feed_syncs', fn (Blueprint $table) => $table->timestamp('request_started_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('feed_syncs', fn (Blueprint $table) => $table->dropColumn('request_started_at'));
    }
};
