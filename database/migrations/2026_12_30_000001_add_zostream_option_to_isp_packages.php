<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table): void {
            $table->boolean('includes_zostream')->default(true);
        });
        Schema::table('payment_checkouts', function (Blueprint $table): void {
            // Keep the purchased benefit even if the package is edited before payment completes.
            $table->boolean('includes_zostream')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('payment_checkouts', fn (Blueprint $table) => $table->dropColumn('includes_zostream'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('includes_zostream'));
    }
};
