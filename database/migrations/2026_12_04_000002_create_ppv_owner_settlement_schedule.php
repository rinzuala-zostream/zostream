<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ppv_owner_schedules', function (Blueprint $t) {
            $t->string('scope_key')->primary();
            $t->string('cadence', 16);
            $t->string('owner_name');
            $t->date('starts_on');
            $t->date('next_start');
            $t->string('created_by');
            $t->timestamps();
        });
        Schema::create('ppv_owner_periods', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('scope_key');
            $t->string('cadence', 16);
            $t->string('owner_name');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->timestamp('closed_at')->nullable();
            $t->foreignUuid('invoice_id')->nullable()->constrained('ppv_owner_invoices');
            $t->timestamps();
            $t->unique(['scope_key', 'starts_on']);
            $t->index(['scope_key', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppv_owner_periods');
        Schema::dropIfExists('ppv_owner_schedules');
    }
};
