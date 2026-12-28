<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wp_sites', function (Blueprint $table) {
            $table->boolean('bots_only')->nullable()->after('block_inspect_supported');
            $table->boolean('bots_only_desired')->nullable()->after('bots_only');
            $table->timestamp('bots_only_synced_at')->nullable()->after('bots_only_desired');
            $table->boolean('bots_only_supported')->default(true)->after('bots_only_synced_at');
            $table->text('bots_only_last_error')->nullable()->after('bots_only_supported');
        });
    }

    public function down(): void
    {
        Schema::table('wp_sites', function (Blueprint $table) {
            $table->dropColumn([
                'bots_only',
                'bots_only_desired',
                'bots_only_synced_at',
                'bots_only_supported',
                'bots_only_last_error',
            ]);
        });
    }
};
