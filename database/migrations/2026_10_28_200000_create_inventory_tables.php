<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->string('type'); $t->string('name'); $t->text('url');
            $t->unsignedBigInteger('github_installation_id')->nullable();
            $t->string('github_repo_full_name')->nullable(); $t->string('default_branch')->nullable();
            $t->timestamp('last_scanned_at')->nullable();
            $t->string('last_scan_status')->default('not_checked');
            $t->text('last_scan_error')->nullable(); $t->text('last_scan_reason')->nullable();
            $t->unsignedBigInteger('inventory_revision')->default(0);
            $t->timestamps(); $t->softDeletes();
            $t->unique(['id', 'team_id']); $t->index(['team_id', 'type']);
        });
        Schema::create('components', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('asset_id'); $t->string('ecosystem'); $t->string('name');
            $t->string('version'); $t->boolean('is_dev')->default(false);
            $t->string('status')->default('matchable'); $t->text('unmatchable_reason')->nullable();
            $t->string('check_status')->default('pending'); $t->text('check_error')->nullable();
            $t->string('checked_version')->nullable(); $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('removed_at')->nullable(); $t->timestamps();
            $t->unique(['id', 'team_id']);
            $t->index(['team_id', 'asset_id', 'removed_at']);
            $t->foreign(['asset_id', 'team_id'])->references(['id', 'team_id'])->on('assets')->cascadeOnDelete();
        });
        Schema::create('findings', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('component_id');
            // The advisory catalog is created by a later migration. Add its FK after that catalog exists.
            $t->foreignId('advisory_id');
            $t->string('status')->default('open'); $t->boolean('kev')->default(false);
            $t->boolean('affects_current_version')->nullable();
            $t->string('detected_version'); $t->json('matched_ranges');
            $t->timestamp('first_seen_at'); $t->timestamp('last_seen_at');
            $t->timestamp('resolved_at')->nullable(); $t->text('ignored_reason')->nullable();
            $t->foreignId('ignored_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps(); $t->unique(['component_id', 'advisory_id']); $t->unique(['id', 'team_id']);
            $t->index(['team_id', 'status']);
            $t->foreign(['component_id', 'team_id'])->references(['id', 'team_id'])->on('components')->cascadeOnDelete();
        });
        Schema::create('finding_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('finding_id'); $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event'); $t->json('details'); $t->timestamp('created_at');
            $t->foreign(['finding_id', 'team_id'])->references(['id', 'team_id'])->on('findings')->cascadeOnDelete();
        });
    }
    public function down(): void
    {
        foreach (['finding_events','findings','components','assets'] as $table) Schema::dropIfExists($table);
    }
};
