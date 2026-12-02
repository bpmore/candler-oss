<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('feed_syncs', function (Blueprint $table) {
            $table->id();
            $table->string('source');
            $table->string('mode');
            $table->string('status')->default('running');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('data_as_of')->nullable();
            $table->timestamp('retry_after')->nullable();
            $table->unsignedInteger('records')->default(0);
            $table->text('error')->nullable();
            $table->index(['source', 'status', 'finished_at']);
        });

        Schema::create('advisories', function (Blueprint $table) {
            $table->id();
            $table->string('source');
            $sourceId = $table->string('source_id');
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $sourceId->collation('utf8mb4_bin');
            }
            $table->text('title');
            $table->longText('summary')->nullable();
            $table->json('cve_ids');
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->text('cvss_vector')->nullable();
            $table->string('severity')->default('Unknown');
            $table->timestamp('published_at', 6)->nullable();
            $table->timestamp('source_updated_at', 6)->nullable();
            $table->timestamp('withdrawn_at', 6)->nullable();
            $table->timestamp('last_ingested_at');
            $table->foreignId('last_seen_sync_id')->nullable()->constrained('feed_syncs');
            // MySQL JSON and PostgreSQL JSON map to large native storage; SQLite uses text.
            $table->json('raw');
            $table->timestamps();
            $table->unique(['source', 'source_id']);
        });

        Schema::create('advisory_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advisory_id')->constrained()->cascadeOnDelete();
            $table->string('ecosystem');
            $table->string('package_name');
            $table->text('range_label');
            $table->text('from_version');
            $table->boolean('from_inclusive');
            $table->text('to_version');
            $table->boolean('to_inclusive');
            $table->index(['ecosystem', 'package_name']);
        });

        Schema::create('kev_entries', function (Blueprint $table) {
            $table->id();
            $table->string('cve_id')->unique();
            $table->date('date_added');
            $table->date('due_date');
            $table->string('known_ransomware_use');
            $table->foreignId('last_seen_sync_id')->constrained('feed_syncs');
        });

        Schema::create('osv_queries', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->string('ecosystem');
            $table->string('package_name');
            $table->string('version');
            $table->json('advisories');
            $table->timestamp('checked_at');
        });

        Schema::create('wordfence_webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('payload_hash', 64)->unique();
            $table->longText('payload');
            $table->string('status')->default('pending');
            $table->timestamp('received_at', 6);
            $table->timestamp('processed_at', 6)->nullable();
            $table->text('error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wordfence_webhooks');
        Schema::dropIfExists('osv_queries');
        Schema::dropIfExists('kev_entries');
        Schema::dropIfExists('advisory_ranges');
        Schema::dropIfExists('advisories');
        Schema::dropIfExists('feed_syncs');
    }
};
