<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ppv_owner_schedules', function (Blueprint $table) {
            $table->date('starts_on')->nullable()->change();
            $table->date('next_start')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ppv_owner_schedules', function (Blueprint $table) {
            $table->date('starts_on')->nullable(false)->change();
            $table->date('next_start')->nullable(false)->change();
        });
    }
};
