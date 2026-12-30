<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notes on the MCP tool calls in mcp_request_log: the names of the arguments
 * (never their values), the message of a call that failed, the name the client
 * gave itself, the address it called from, and when the call started.
 * tool_call_id is the id there; it has no foreign key, as that table belongs to
 * another package.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('agent_tool_call')) {
            return;
        }
        Schema::create('agent_tool_call', function (Blueprint $table) {
            $table->unsignedBigInteger('tool_call_id')->primary();
            $table->string('arguments', 300)->nullable();
            $table->string('error', 300)->nullable();
            $table->string('client', 80)->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->unsignedBigInteger('started_ms')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_tool_call');
    }
};
