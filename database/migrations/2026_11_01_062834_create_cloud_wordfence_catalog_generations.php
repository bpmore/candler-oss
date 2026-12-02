<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advisories', function (Blueprint $table): void {
            $table->boolean('catalog_identity_only')->default(false);
            $table->index(['source', 'catalog_identity_only', 'id'], 'cloud_catalog_legacy_cursor');
        });
        foreach (['cloud_wordfence_advisories', 'cloud_wordfence_ranges'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->index(['cloud_work_item_id', 'id']));
        }
        Schema::create('cloud_catalog_generations', function (Blueprint $table): void {
            $table->id();
            $table->string('source');
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $table->string('mode');
            $table->unique(['cloud_work_item_id', 'mode'], 'cloud_generation_work_mode');
            $table->unsignedBigInteger('base_sequence')->default(0);
            $table->unsignedBigInteger('published_sequence')->nullable()->unique();
            $table->string('phase')->default('bootstrap');
            $table->json('progress');
            $table->timestamps();
        });
        Schema::create('cloud_catalog_heads', function (Blueprint $table): void {
            $table->string('source')->primary();
            $table->unsignedBigInteger('published_sequence')->default(0);
            $table->foreignId('published_generation_id')->nullable()->constrained('cloud_catalog_generations')->restrictOnDelete();
            $table->foreignId('active_generation_id')->nullable()->constrained('cloud_catalog_generations')->restrictOnDelete();
        });
        Schema::create('cloud_advisory_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('generation_id')->constrained('cloud_catalog_generations')->restrictOnDelete();
            $table->foreignId('advisory_id')->constrained()->restrictOnDelete();
            $table->foreignId('stage_row_id')->nullable()->constrained('cloud_wordfence_advisories')->restrictOnDelete();
            $table->text('title');
            $table->longText('summary')->nullable();
            $table->json('cve_ids');
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->text('cvss_vector')->nullable();
            $table->string('severity');
            $table->timestamp('published_at', 6)->nullable();
            $table->timestamp('source_updated_at', 6)->nullable();
            $table->string('source_updated_key', 40)->nullable();
            $table->timestamp('withdrawn_at', 6)->nullable();
            $table->timestamp('last_ingested_at', 6);
            $table->foreignId('last_seen_sync_id')->nullable()->constrained('feed_syncs')->restrictOnDelete();
            $table->longText('raw');
            $table->timestamp('created_at', 6)->nullable();
            $table->timestamp('updated_at', 6)->nullable();
            $table->string('range_kind');
            $table->unsignedBigInteger('range_source_revision_id')->nullable();
            $table->unique(['generation_id', 'advisory_id'], 'cloud_revision_identity');
            $table->unique(['generation_id', 'stage_row_id'], 'cloud_revision_stage');
            $table->index(['advisory_id', 'generation_id'], 'cloud_revision_lookup');
            $table->index(['generation_id', 'id'], 'cloud_revision_cursor');
        });
        Schema::table('cloud_advisory_revisions', function (Blueprint $table): void {
            $table->foreign('range_source_revision_id', 'cloud_revision_prior')->references('id')->on('cloud_advisory_revisions')->restrictOnDelete();
        });
        Schema::create('cloud_advisory_revision_ranges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('revision_id')->constrained('cloud_advisory_revisions')->restrictOnDelete();
            $table->unsignedBigInteger('stage_range_id');
            $table->string('ecosystem');
            $table->string('package_name');
            $table->text('range_label');
            $table->text('from_version');
            $table->boolean('from_inclusive');
            $table->text('to_version');
            $table->boolean('to_inclusive');
            $table->unique(['revision_id', 'stage_range_id'], 'cloud_revision_range_identity');
            $table->index(['ecosystem', 'package_name', 'revision_id'], 'cloud_revision_package');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Published catalog history requires an explicit forward recovery.');
    }
};
