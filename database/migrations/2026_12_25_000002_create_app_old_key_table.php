<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API keys that were replaced or whose app was deleted, as SHA-256 digests with
 * the app they belonged to. A client that still sends such a key can then be
 * named in the request log. app_id has no foreign key: the app may be gone.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('app_old_key')) {
            return;
        }

        Schema::create('app_old_key', function (Blueprint $table) {
            $table->id();
            $table->char('digest', 64)->unique();
            $table->unsignedInteger('app_id');
            $table->string('name', 80);
            $table->timestamp('retired_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_old_key');
    }
};
