<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['movie', 'seasons', 'episodes'];

    private array $columns = [
        'ppv_gst_enabled',
        'ppv_gst_amount',
        'ppv_platform_fee_enabled',
        'ppv_platform_fee_amount',
        'ppv_share_enabled',
        'ppv_zostream_share_percent',
        'ppv_owner_share_percent',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_values(array_filter($this->columns, fn ($column) => ! Schema::hasColumn($table, $column)));
            if ($missing === []) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $column) {
                    match ($column) {
                        'ppv_gst_enabled', 'ppv_platform_fee_enabled', 'ppv_share_enabled' => $blueprint->boolean($column)->default(false),
                        'ppv_gst_amount', 'ppv_platform_fee_amount' => $blueprint->decimal($column, 10, 2)->default(0),
                        default => $blueprint->decimal($column, 5, 2)->nullable(),
                    };
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $existing = array_values(array_filter($this->columns, fn ($column) => Schema::hasColumn($table, $column)));
            if ($existing !== []) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($existing));
            }
        }
    }
};
