<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Existing SQLite installations already have this constraint. Preserve it without duplication.
        if (!Schema::hasForeignKey('findings', ['advisory_id'])) {
            Schema::table('findings', function (Blueprint $table) {
                $table->foreign('advisory_id')->references('id')->on('advisories');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasForeignKey('findings', ['advisory_id'])) {
            Schema::table('findings', fn (Blueprint $table) => $table->dropForeign(['advisory_id']));
        }
    }
};
