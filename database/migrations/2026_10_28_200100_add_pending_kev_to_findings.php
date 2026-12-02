<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('findings', fn (Blueprint $t) => $t->boolean('kev_alert_pending')->default(false)); }
    public function down(): void { Schema::table('findings', fn (Blueprint $t) => $t->dropColumn('kev_alert_pending')); }
};
