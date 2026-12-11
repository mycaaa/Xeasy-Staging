<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** APP-TOKEN-01 (testing point 89): Xeasy app login tokens, a few per employee (see App\Support\AppToken). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_login_tokens')) {
            return;
        }
        Schema::create('app_login_tokens', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('employee_id');
            $t->char('token_hash', 64);
            $t->string('platform', 20)->default('');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->unique(['employee_id', 'token_hash']);
            $t->index('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_login_tokens');
    }
};
