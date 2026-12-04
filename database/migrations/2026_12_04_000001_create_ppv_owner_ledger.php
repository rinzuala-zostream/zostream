<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppv_owner_earnings', function (Blueprint $t) {
            $t->id();
            $t->string('source', 16);
            $t->unsignedBigInteger('source_id');
            $t->string('content_type', 16);
            $t->unsignedBigInteger('content_num');
            $t->date('earned_on')->nullable();
            $t->string('currency', 3);
            $t->bigInteger('amount_cents');
            $t->boolean('eligible')->default(true);
            $t->json('pricing');
            $t->timestamps();
            $t->unique(['source', 'source_id']);
            $t->index(['content_type', 'content_num', 'earned_on'], 'ppv_earnings_scope');
        });
        Schema::create('ppv_owner_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('request_id')->unique();
            $t->char('request_hash', 64);
            $t->string('owner_name');
            $t->date('period_start');
            $t->date('period_end');
            $t->date('paid_on');
            $t->string('currency', 3);
            $t->bigInteger('amount_cents');
            $t->string('method', 32);
            $t->string('reference')->nullable();
            $t->text('note')->nullable();
            $t->string('created_by');
            $t->timestamps();
        });
        Schema::create('ppv_owner_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('payment_id')->constrained('ppv_owner_payments');
            $t->foreignId('earning_id')->constrained('ppv_owner_earnings');
            $t->bigInteger('amount_cents');
            $t->unique(['payment_id', 'earning_id']);
        });
        Schema::create('ppv_owner_invoices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('number')->unique();
            $t->string('scope_key')->index();
            $t->uuid('request_id')->unique();
            $t->char('request_hash', 64);
            $t->json('snapshot');
            $t->string('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppv_owner_invoices');
        Schema::dropIfExists('ppv_owner_allocations');
        Schema::dropIfExists('ppv_owner_payments');
        Schema::dropIfExists('ppv_owner_earnings');
    }
};
