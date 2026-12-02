<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // MySQL may create this index for the foreign key; SQLite does not.
        if (!Schema::hasIndex('advisory_ranges', ['advisory_id'])) {
            Schema::table('advisory_ranges', fn (Blueprint $table) => $table->index('advisory_id', 'advisory_ranges_parent_lookup'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('advisory_ranges', 'advisory_ranges_parent_lookup')) {
            Schema::table('advisory_ranges', fn (Blueprint $table) => $table->dropIndex('advisory_ranges_parent_lookup'));
        }
    }
};
