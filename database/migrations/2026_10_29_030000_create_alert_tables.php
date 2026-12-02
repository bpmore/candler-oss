<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up(): void
    {
        Schema::create('alert_channels',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->string('type'); $t->string('name'); $t->text('config');
            $t->unsignedInteger('revision')->default(1); $t->timestamp('verified_at')->nullable();
            $t->text('last_error')->nullable(); $t->timestamps(); $t->softDeletes(); $t->unique(['id','team_id']);
        });
        Schema::create('alert_rules',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('min_severity')->default('High'); $t->string('mode')->default('immediate');
            $t->unsignedTinyInteger('digest_hour')->default(9); $t->string('timezone')->default('UTC'); $t->timestamps();
        });
        Schema::create('digest_runs',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('alert_channel_id'); $t->date('local_date'); $t->timestamp('created_at');
            $t->unique(['alert_channel_id','local_date']); $t->unique(['id','team_id']);
            $t->foreign(['alert_channel_id','team_id'])->references(['id','team_id'])->on('alert_channels');
        });
        Schema::create('notifications_log',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('finding_id')->nullable(); $t->unsignedBigInteger('alert_channel_id');
            $t->unsignedBigInteger('digest_run_id')->nullable(); $t->string('delivery_key',64)->unique();
            $t->string('kind'); $t->unsignedInteger('channel_revision');
            $t->string('result')->default('pending'); $t->timestamp('attempted_at')->nullable();
            $t->timestamp('sent_at')->nullable(); $t->text('error')->nullable(); $t->timestamps();
            $t->index(['team_id','result']);
            $t->foreign(['finding_id','team_id'])->references(['id','team_id'])->on('findings');
            $t->foreign(['alert_channel_id','team_id'])->references(['id','team_id'])->on('alert_channels');
            $t->foreign(['digest_run_id','team_id'])->references(['id','team_id'])->on('digest_runs');
        });
        Schema::table('finding_events',fn (Blueprint $t)=>$t->timestamp('alerts_dispatched_at')->nullable());
        // Existing events establish the baseline. Enabling alerts must not replay the entire inventory.
        DB::table('finding_events')->update(['alerts_dispatched_at'=>now()]);
    }
    public function down(): void
    {
        Schema::table('finding_events',fn (Blueprint $t)=>$t->dropColumn('alerts_dispatched_at'));
        foreach (['notifications_log','digest_runs','alert_rules','alert_channels'] as $table) Schema::dropIfExists($table);
    }
};
