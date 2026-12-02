<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::table('dependabot_repositories',function (Blueprint $t) {
            $t->boolean('automatic_refresh')->default(false);
            $t->index(['automatic_refresh','enabled','status','last_attempt_at'],'dependabot_due_index');
        });
    }
    public function down(): void
    {
        Schema::table('dependabot_repositories',function (Blueprint $t) {
            $t->dropIndex('dependabot_due_index');$t->dropColumn('automatic_refresh');
        });
    }
};
