<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications_log', function (Blueprint $table): void {
            $table->foreignId('cloud_delivery_work_item_id')->nullable()->constrained('cloud_work_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Delivery ownership and unanswered request evidence require a reviewed forward migration.');
    }
};
