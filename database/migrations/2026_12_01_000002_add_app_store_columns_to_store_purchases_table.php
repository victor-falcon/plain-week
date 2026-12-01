<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // App Store purchases (docs/saas.md#app-store) in `store_purchases`: `purchase_token` is the original
        // transaction id and `order_id` the newest transaction's id. Verified offline, so the row keeps what orders
        // Apple's signed copies: an older one never overwrites a newer one.
        Schema::table('store_purchases', function (Blueprint $table) {
            // Null for an App Store purchase a server notification told about before any account claimed it.
            $table->foreignId('user_id')->nullable()->change();
            // `Production` or `Sandbox` (App Store only).
            $table->string('environment', 16)->nullable()->after('state');
            // When the newest transaction stored was bought (a renewal, an upgrade): a later one replaces it.
            $table->dateTime('purchased_at')->nullable()->after('environment');
            // Apple's `signedDate` (milliseconds) of that transaction: the same one signed later replaces it.
            $table->unsignedBigInteger('signed_date')->nullable()->after('purchased_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('store_purchases', function (Blueprint $table) {
            $table->dropColumn(['environment', 'purchased_at', 'signed_date']);
        });
    }
};
