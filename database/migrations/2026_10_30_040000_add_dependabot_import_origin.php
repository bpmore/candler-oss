<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::table('dependabot_imports',function (Blueprint $t) {
            $t->string('origin',16)->default('legacy');
            $t->unsignedBigInteger('requested_revision')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('dependabot_imports',fn (Blueprint $t)=>$t->dropColumn(['origin','requested_revision']));
    }
};
