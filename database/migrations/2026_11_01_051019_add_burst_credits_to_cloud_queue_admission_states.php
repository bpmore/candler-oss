<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloud_queue_admission_states', function (Blueprint $table): void {
            $table->unsignedTinyInteger('burst_count')->default(0);
            $table->unsignedBigInteger('burst_resume_after')->default(0);
            $table->unsignedBigInteger('last_ingress_started_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Persisted admission credits require a reviewed forward migration.');
    }
};
