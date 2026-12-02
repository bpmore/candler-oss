<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('github_connections', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('installation_id'); $t->string('account_login');
            $t->string('app_slug'); $t->string('status')->default('active');
            $t->text('last_error')->nullable(); $t->timestamp('verified_at'); $t->timestamps();
            $t->unique(['team_id','installation_id']); $t->unique(['id','team_id']);
        });
        Schema::create('github_repositories', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('github_connection_id'); $t->unsignedBigInteger('repository_id');
            $t->string('full_name'); $t->string('default_branch'); $t->boolean('available')->default(true);
            $t->timestamps(); $t->unique(['github_connection_id','repository_id']);
            $t->foreign(['github_connection_id','team_id'])->references(['id','team_id'])->on('github_connections')->cascadeOnDelete();
        });
        Schema::create('github_connection_attempts', function (Blueprint $t) {
            $t->id(); $t->foreignId('team_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('state_hash',64)->unique(); $t->text('verifier')->nullable(); $t->text('code')->nullable();
            $t->string('status')->default('authorizing'); $t->text('error')->nullable();
            $t->string('app_slug')->nullable(); $t->timestamp('expires_at'); $t->timestamps();
        });
        Schema::create('github_webhooks', function (Blueprint $t) {
            $t->id(); $t->string('delivery_id')->unique(); $t->string('event');
            $t->string('payload_hash',64); $t->longText('payload');
            $t->string('status')->default('pending'); $t->text('error')->nullable();
            $t->timestamp('received_at'); $t->timestamp('processed_at')->nullable();
        });
        Schema::table('assets', function (Blueprint $t) {
            $t->unsignedBigInteger('github_connection_id')->nullable();
            $t->unsignedBigInteger('github_repo_id')->nullable(); $t->string('github_head_sha',64)->nullable();
            $t->unique(['team_id','github_repo_id']);
            $t->foreign(['github_connection_id','team_id'])->references(['id','team_id'])->on('github_connections');
        });
    }
    public function down(): void
    {
        Schema::table('assets', function (Blueprint $t) {
            $t->dropForeign(['github_connection_id','team_id']); $t->dropUnique(['team_id','github_repo_id']);
            $t->dropColumn(['github_connection_id','github_repo_id','github_head_sha']);
        });
        foreach (['github_webhooks','github_connection_attempts','github_repositories','github_connections'] as $table) Schema::dropIfExists($table);
    }
};
