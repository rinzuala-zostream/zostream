<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->foreignId('parent_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->decimal('parent_share_percentage', 5, 2)->nullable();
            $table->boolean('access_suspended')->default(false);
        });
        Schema::create('isp_service_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('parent_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('isp_users')->nullOnDelete();
            $table->string('customer_name');
            $table->string('username');
            $table->string('package_name');
            $table->uuid('request_key')->nullable()->unique();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->decimal('service_value', 12, 2);
            $table->decimal('parent_percentage', 5, 2);
            $table->decimal('parent_share', 12, 2);
            $table->decimal('branch_share', 12, 2);
            $table->timestamps();
            $table->unique(['customer_id', 'ends_on']);
            $table->index(['branch_id', 'parent_branch_id']);
        });
        Schema::create('isp_partner_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('isp_users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('isp_users')->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('reference');
            $table->string('status', 20)->default('pending');
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'reference']);
        });
        Schema::create('isp_partner_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('isp_users')->nullOnDelete();
            $table->string('actor_name')->nullable();
            $table->string('action');
            $table->json('details');
            $table->timestamps();
        });
        Schema::create('isp_partner_settlement_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('settlement_id')->constrained('isp_partner_settlements')->restrictOnDelete();
            $table->foreignId('service_period_id')->constrained('isp_service_periods')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unique(['settlement_id', 'service_period_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('isp_partner_settlement_allocations');
        Schema::dropIfExists('isp_partner_audits');
        Schema::dropIfExists('isp_partner_settlements');
        Schema::dropIfExists('isp_service_periods');
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_branch_id');
            $table->dropColumn(['parent_share_percentage', 'access_suspended']);
        });
    }
};
