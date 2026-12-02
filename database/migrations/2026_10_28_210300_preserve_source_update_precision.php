<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('advisories', fn (Blueprint $table) => $table->string('source_updated_key', 40)->nullable());
    }

    public function down(): void
    {
        Schema::table('advisories', fn (Blueprint $table) => $table->dropColumn('source_updated_key'));
    }
};
