<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_github_authorizations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('cloud_work_item_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('attempt_id')->unique()->constrained('github_connection_attempts')->cascadeOnDelete();
            $t->longText('token')->nullable();
            $t->longText('response')->nullable();
        });
        Schema::create('cloud_github_installations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('installation_id');
            $t->string('account_login');
            $t->unique(['cloud_work_item_id', 'installation_id'], 'cloud_github_installation_identity');
            $t->index(['cloud_work_item_id', 'id'], 'cloud_github_installation_cursor');
        });
        Schema::create('cloud_github_repositories', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('installation_id');
            $t->unsignedBigInteger('repository_id');
            $t->string('full_name');
            $t->string('default_branch');
            $t->unique(['cloud_work_item_id', 'installation_id', 'repository_id'], 'cloud_github_repository_identity');
            $t->index(['cloud_work_item_id', 'id'], 'cloud_github_repository_cursor');
        });
        Schema::create('cloud_github_webhook_removals', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('cloud_work_item_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('ordinal');
            $t->unsignedBigInteger('repository_id');
            $t->unique(['cloud_work_item_id', 'ordinal'], 'cloud_github_removal_ordinal');
            $t->index(['cloud_work_item_id', 'id'], 'cloud_github_removal_cursor');
        });
        Schema::create('cloud_github_event_fences', function (Blueprint $t): void {
            $t->string('scope')->primary();
            $t->foreignId('receipt_id')->constrained('github_webhooks')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('GitHub progress and unanswered authorization require explicit forward recovery.');
    }
};
