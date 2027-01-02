<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('n_subscriptions', function (Blueprint $table): void {
            // NULL leaves ordinary subscriptions on their existing lifecycle.
            $table->json('isp_access')->nullable();
        });
        Schema::table('n_subscription_grants', function (Blueprint $table): void {
            $table->index(['kind', 'subscription_id'], 'subscription_grant_isp_reconcile_idx');
        });
    }

    public function down(): void
    {
        // Retain source boundaries: removing these would make ISP revocation unsafe.
    }
};
