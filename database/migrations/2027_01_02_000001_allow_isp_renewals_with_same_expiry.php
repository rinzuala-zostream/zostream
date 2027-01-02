<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Renewals start today, so distinct requests can legitimately end on the same date.
        // request_key continues to prevent duplicate submissions from billing twice.
        Schema::table('isp_service_periods', function (Blueprint $table): void {
            $table->index('customer_id', 'isp_service_periods_customer_lookup');
            $table->dropUnique(['customer_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        // Retain legitimate renewal history; restoring uniqueness could discard records.
    }
};
