<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payment_webhook_events')) {
            Schema::create('payment_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 16);
                $table->string('event_id', 128);
                $table->timestamps();
                $table->unique(['provider', 'event_id']);
            });
        }

        if (Schema::hasTable('account_requests') && !Schema::hasColumn('account_requests', 'payment_method')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->string('payment_method', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('account_requests') && Schema::hasColumn('account_requests', 'payment_method')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->dropColumn('payment_method');
            });
        }
    }
};
