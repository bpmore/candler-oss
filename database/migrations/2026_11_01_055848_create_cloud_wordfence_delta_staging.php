<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_wordfence_receipt_heads', function (Blueprint $table): void {
            $table->foreignId('receipt_id')->primary()->constrained('wordfence_webhooks')->restrictOnDelete();
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
        });
        Schema::create('cloud_wordfence_advisories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $id = $table->string('source_id');
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $id->collation('utf8mb4_bin');
            }
            $table->string('operation', 6);
            $table->boolean('ready')->default(false);
            $table->boolean('eligible')->default(false);
            $table->text('title');
            $table->longText('summary')->nullable();
            $table->json('cve_ids');
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->text('cvss_vector')->nullable();
            $table->string('severity')->default('Unknown');
            $table->timestamp('published_at', 6)->nullable();
            $table->timestamp('source_updated_at', 6)->nullable();
            $table->string('source_updated_key', 40)->nullable();
            $table->longText('raw');
            $table->unique(['cloud_work_item_id', 'source_id'], 'cloud_wordfence_delta_identity');
        });
        Schema::create('cloud_wordfence_ranges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('cloud_work_item_id');
            $id = $table->string('source_id');
            if (Schema::getConnection()->getDriverName() === 'mysql') {
                $id->collation('utf8mb4_bin');
            }
            $table->string('ecosystem');
            $table->string('package_name');
            $table->text('range_label');
            $table->text('from_version');
            $table->boolean('from_inclusive');
            $table->text('to_version');
            $table->boolean('to_inclusive');
            $table->foreign(['cloud_work_item_id', 'source_id'], 'cloud_wordfence_range_owner')->references(['cloud_work_item_id', 'source_id'])
                ->on('cloud_wordfence_advisories')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Webhook progress and receipt ownership require a reviewed forward migration.');
    }
};
