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
        // Purchases made in the native apps' stores (docs/saas.md#google-play), verified by the server with the store.
        // Server-only: never synced to clients.
        Schema::create('store_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // `google_play` (later `app_store`).
            $table->string('store', 32);
            // plainweek_weekly, plainweek_monthly or plainweek_lifetime.
            $table->string('product_id', 64);
            // Identifies the purchase in the store; one purchase belongs to one account.
            $table->string('purchase_token', 512);
            $table->string('order_id')->nullable();
            // App\Billing\StorePurchaseState.
            $table->string('state', 32);
            // When the paid period ends; null for lifetime.
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->timestamps();

            $table->unique(['store', 'purchase_token']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('store_purchases');
    }
};
