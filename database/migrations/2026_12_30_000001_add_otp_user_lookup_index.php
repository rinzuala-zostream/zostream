<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('otp_requests') || Schema::hasIndex('otp_requests', 'otp_requests_user_created_index')) {
            return;
        }

        if (DB::getDriverName() === 'mysql') {
            // The production user_id column is TEXT. A prefix index preserves
            // full equality filtering while avoiding a scan of every OTP row.
            $type = Schema::getColumnType('otp_requests', 'user_id');
            $userColumn = in_array($type, ['tinytext', 'text', 'mediumtext', 'longtext'], true)
                ? '`user_id`(191)' : '`user_id`';
            DB::statement('ALTER TABLE `otp_requests` ADD INDEX `otp_requests_user_created_index` ('
                .$userColumn.', `created_at`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('otp_requests', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'otp_requests_user_created_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('otp_requests') && Schema::hasIndex('otp_requests', 'otp_requests_user_created_index')) {
            Schema::table('otp_requests', function (Blueprint $table) {
                $table->dropIndex('otp_requests_user_created_index');
            });
        }
    }
};
