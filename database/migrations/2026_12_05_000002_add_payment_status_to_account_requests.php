<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('account_requests', 'payment_status')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->string('payment_status', 16)->default('unpaid')->index();
            });
        }
        if (!Schema::hasColumn('account_requests', 'payment_method')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->string('payment_method', 16)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('account_requests', 'payment_method')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->dropColumn('payment_method');
            });
        }
        if (Schema::hasColumn('account_requests', 'payment_status')) {
            Schema::table('account_requests', function (Blueprint $table) {
                $table->dropIndex(['payment_status']);
                $table->dropColumn('payment_status');
            });
        }
    }
};
