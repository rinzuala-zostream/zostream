<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('n_subscription_grants', function (Blueprint $table): void {
            $table->index(['source', 'kind', 'user_id', 'plan_id'], 'subscription_grant_isp_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::table('n_subscription_grants', function (Blueprint $table): void {
            $table->dropIndex('subscription_grant_isp_owner_idx');
        });
    }
};
