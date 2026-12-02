<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_work_items', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 40);
            $table->string('identity', 64)->unique();
            $table->string('state', 20)->default('pending');
            $table->string('phase', 40)->default('start');
            $table->longText('payload');
            $table->longText('progress')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('claim_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamps();
            $table->index(['kind', 'state', 'id']);
        });
        Schema::create('cloud_osv_queries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $table->string('query_key', 64);
            $table->unsignedInteger('position');
            $table->longText('query');
            $table->longText('descriptors')->nullable();
            $table->longText('page_tokens')->nullable();
            $table->text('next_page_token')->nullable();
            $table->unsignedInteger('pages')->default(0);
            $table->timestamp('checked_at')->nullable();
            $table->boolean('complete')->default(false);
            $table->unique(['cloud_work_item_id', 'query_key']);
        });
        Schema::create('cloud_osv_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $table->string('source_id');
            $table->string('modified', 40);
            $table->string('state', 20)->default('pending');
            $table->longText('response')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->foreignId('advisory_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['cloud_work_item_id', 'source_id']);
        });
        Schema::create('cloud_feed_heads', function (Blueprint $table): void {
            $table->string('source', 40)->primary();
            $table->foreignId('cloud_work_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('published_work_item_id')->nullable()->constrained('cloud_work_items')->restrictOnDelete();
        });
        Schema::create('cloud_feed_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('record_key');
            $table->longText('record');
            $table->unique(['cloud_work_item_id', 'position']);
            $table->unique(['cloud_work_item_id', 'record_key']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Cloud progress and unanswered request evidence require a reviewed forward migration.');
    }
};
