<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('dependabot_repositories',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('asset_id'); $t->boolean('enabled')->default(false);
            $t->unsignedBigInteger('revision')->default(0); $t->string('status')->default('not_imported');
            $t->timestamp('last_attempt_at')->nullable(); $t->timestamp('last_success_at')->nullable();
            $t->string('last_error')->nullable(); $t->timestamps();
            $t->unique(['asset_id','team_id']); $t->unique(['id','team_id']);
            $t->foreign(['asset_id','team_id'])->references(['id','team_id'])->on('assets')->cascadeOnDelete();
        });
        Schema::create('dependabot_imports',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('dependabot_repository_id'); $t->string('status')->default('running');
            $t->unsignedInteger('records')->default(0); $t->timestamp('started_at'); $t->timestamp('finished_at')->nullable();
            $t->foreign(['dependabot_repository_id','team_id'])->references(['id','team_id'])->on('dependabot_repositories')->cascadeOnDelete();
        });
        Schema::create('dependabot_reports',function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('dependabot_repository_id'); $t->unsignedBigInteger('alert_number');
            $t->string('state'); $t->string('ecosystem'); $t->string('package_name');
            $t->string('ghsa_id'); $t->string('severity')->nullable(); $t->text('manifest_path')->nullable();
            $t->text('version_requirement')->nullable(); $t->text('source_url')->nullable();
            $t->timestamp('source_updated_at',6); $t->string('content_hash',64);
            $t->longText('evidence'); $t->boolean('seen_in_latest')->default(true); $t->timestamps();
            $t->unique(['dependabot_repository_id','alert_number']);
            $t->foreign(['dependabot_repository_id','team_id'])->references(['id','team_id'])->on('dependabot_repositories')->cascadeOnDelete();
        });
    }
    public function down(): void
    {
        foreach (['dependabot_reports','dependabot_imports','dependabot_repositories'] as $table) Schema::dropIfExists($table);
    }
};
