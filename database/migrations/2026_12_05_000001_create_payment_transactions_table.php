<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payment_transactions')) {
            Schema::create('payment_transactions', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('account_request_id')->index();
                $table->string('provider', 16);
                $table->string('provider_reference', 128)->nullable()->unique();
                $table->unsignedInteger('amount_cents');
                $table->char('currency', 3)->default('USD');
                $table->string('status', 16)->default('pending')->index();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('payment_webhook_events')) {
            Schema::create('payment_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 16);
                $table->string('event_id', 128);
                $table->timestamps();
                $table->unique(['provider', 'event_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_transactions');
    }
};
