<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            if (! Schema::hasColumn('branches', 'parent_branch_id')) {
                $table->foreignId('parent_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            }
            if (! Schema::hasColumn('branches', 'parent_share_percentage')) {
                $table->decimal('parent_share_percentage', 5, 2)->nullable();
            }
            if (! Schema::hasColumn('branches', 'access_suspended')) {
                $table->boolean('access_suspended')->default(false);
            }
        });
        // MySQL commits DDL statements individually. A failed attempt can leave
        // these tables in place even though Laravel did not record the migration.
        if (! Schema::hasTable('isp_service_periods')) {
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
        }
        if (! Schema::hasTable('isp_partner_settlements')) {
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
        }
        if (! Schema::hasTable('isp_partner_audits')) {
            Schema::create('isp_partner_audits', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('isp_users')->nullOnDelete();
                $table->string('actor_name')->nullable();
                $table->string('action');
                $table->json('details');
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('isp_partner_settlement_allocations')) {
            Schema::create('isp_partner_settlement_allocations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('settlement_id');
                $table->unsignedBigInteger('service_period_id');
                $table->decimal('amount', 12, 2);
            });
        }
        if (! Schema::hasIndex('isp_partner_settlement_allocations', ['settlement_id', 'service_period_id'], 'unique')) {
            Schema::table('isp_partner_settlement_allocations', function (Blueprint $table): void {
                $table->unique(['settlement_id', 'service_period_id'], 'isp_partner_alloc_period_unique');
            });
        }
        $this->ensureAllocationForeignKey('settlement_id', 'isp_partner_settlements', 'isp_partner_alloc_settlement_fk');
        $this->ensureAllocationForeignKey('service_period_id', 'isp_service_periods', 'isp_partner_alloc_period_fk');
    }

    private function ensureAllocationForeignKey(string $column, string $target, string $name): void
    {
        foreach (Schema::getForeignKeys('isp_partner_settlement_allocations') as $foreignKey) {
            if ($foreignKey['columns'] === [$column] && $foreignKey['foreign_table'] === $target
                && $foreignKey['foreign_columns'] === ['id']) {
                return;
            }
        }
        Schema::table('isp_partner_settlement_allocations', function (Blueprint $table) use ($column, $target, $name): void {
            $table->foreign($column, $name)->references('id')->on($target)->restrictOnDelete();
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
