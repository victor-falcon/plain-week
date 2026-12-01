<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Server time at which a row first became a task the user created: stored live (not a tombstone) and standalone
        // (not an exception of a series). Never changes afterwards. The free tier counts these per week
        // (docs/saas.md#free-accounts-on-the-app-api); the client never sees it.
        Schema::table('tasks', function (Blueprint $table) {
            $table->dateTime('counted_at')->nullable();

            $table->index(['user_id', 'counted_at']);
        });

        // Existing standalone rows were created before: give them their creation time, so editing one never counts.
        DB::table('tasks')->whereNull('series_id')->update(['counted_at' => DB::raw('created_at')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'counted_at']);
            $table->dropColumn('counted_at');
        });
    }
};
