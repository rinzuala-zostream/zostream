<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('n_subscriptions', function (Blueprint $table) {
            // NULL means historical date-inclusive semantics; no historical bounds are rewritten.
            $table->string('expiry_mode', 16)->nullable();

        });
        $hasAccountIndex = collect(Schema::getIndexes('n_subscriptions'))->contains(
            fn (array $index) => array_slice($index['columns'], 0, 3) === ['user_id', 'is_active', 'end_at']
        );
        if (! $hasAccountIndex) {
            Schema::table('n_subscriptions', fn (Blueprint $table) =>
                $table->index(['user_id', 'is_active', 'end_at'], 'subscription_account_expiry_idx'));
        }
        Schema::create('n_subscription_grants', function (Blueprint $table) {
            $table->id();
            $table->char('activation_key', 64)->unique();
            // Match legacy string UIDs; intentionally no cascading deletion of audit evidence.
            $table->string('user_id');
            $table->unsignedBigInteger('subscription_id')->index();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('payment_id')->nullable()->index();
            $table->string('device_type', 32);
            $table->string('source', 64);
            $table->string('kind', 32);
            $table->string('expiry_mode', 16)->nullable();
            $table->integer('duration_days')->nullable();
            $table->dateTime('grant_start');
            $table->dateTime('grant_end');
            $table->dateTime('previous_expiry')->nullable();
            $table->dateTime('resulting_expiry');
            $table->string('reason')->nullable();
            $table->string('historical_provenance', 32)->default('unknown');
            $table->dateTime('created_at');
            $table->index(['user_id', 'created_at'], 'subscription_grant_account_idx');
        });
    }

    public function down(): void
    {
        // Deliberately retain the ledger and expiry marker on application rollback.
        // Dropping either would lose evidence or turn exact expiries into date-inclusive access.
    }
};
