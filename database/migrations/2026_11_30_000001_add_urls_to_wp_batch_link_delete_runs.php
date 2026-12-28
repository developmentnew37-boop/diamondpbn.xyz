<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wp_batch_link_delete_runs', function (Blueprint $table) {
            $table->json('urls')->nullable()->after('link_ids');
        });

        Schema::table('wp_batch_link_delete_run_sites', function (Blueprint $table) {
            $table->json('urls')->nullable()->after('urls_count');
        });
    }

    public function down(): void
    {
        Schema::table('wp_batch_link_delete_runs', function (Blueprint $table) {
            $table->dropColumn('urls');
        });

        Schema::table('wp_batch_link_delete_run_sites', function (Blueprint $table) {
            $table->dropColumn('urls');
        });
    }
};
