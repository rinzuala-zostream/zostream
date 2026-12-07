<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->string('revocation_state')->nullable()->index();
            $table->timestamp('revoked_at')->nullable();
        });
        Schema::create('chat_session_revocation_outbox', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_token_id');
            $table->string('user_id');
            $table->string('device_id');
            $table->string('binding', 64);
            $table->string('reason')->default('logout');
            $table->string('status')->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['session_token_id', 'binding']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('chat_session_revocation_outbox');
        Schema::table('session_tokens', function (Blueprint $table): void {
            $table->dropColumn(['revocation_state', 'revoked_at']);
        });
    }
};
