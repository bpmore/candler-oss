<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_queue_holds', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 64);
            $table->unsignedBigInteger('source_id');
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('source_created_at');
            $table->string('reason', 40);
            $table->unsignedInteger('held_at');
            $table->unsignedInteger('restored_at')->nullable();
            $table->unsignedBigInteger('restored_job_id')->nullable();
            $table->index(['scope', 'restored_at']);
        });
        Schema::create('cloud_queue_admission_states', function (Blueprint $table): void {
            $table->string('scope', 64)->primary();
            $table->unsignedInteger('failures')->default(0);
            $table->unsignedInteger('blocked_until')->default(0);
            $table->unsignedInteger('halted_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Cloud queue safety records require a reviewed forward migration; held payloads must be preserved.');
    }
};
