<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['n_payment_histories', 'ppv_payment', 'temp_payments'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'ppv_pricing_snapshot')) {
                Schema::table($name, fn (Blueprint $t) => $t->json('ppv_pricing_snapshot')->nullable());
            }
        }
        Schema::table('ppv_owner_earnings', function (Blueprint $t) {
            $t->string('review_reason')->nullable();
            $t->string('excluded_reason')->nullable();
            $t->char('transaction_key', 64)->nullable()->index();
            $t->unsignedSmallInteger('snapshot_version')->default(0);
        });
        Schema::create('ppv_owner_pricing_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('earning_id')->constrained('ppv_owner_earnings');
            $t->uuid('request_id')->unique();
            $t->char('request_hash', 64);
            $t->json('before');
            $t->json('after');
            $t->text('note');
            $t->string('created_by');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ppv_owner_pricing_reviews');
        Schema::table('ppv_owner_earnings', function (Blueprint $t) {
            $t->dropIndex(['transaction_key']);
            $t->dropColumn(['review_reason', 'excluded_reason', 'transaction_key', 'snapshot_version']);
        });
        foreach (['n_payment_histories', 'ppv_payment', 'temp_payments'] as $name) {
            if (Schema::hasColumn($name, 'ppv_pricing_snapshot')) {
                Schema::table($name, fn (Blueprint $t) => $t->dropColumn('ppv_pricing_snapshot'));
            }
        }
    }
};
