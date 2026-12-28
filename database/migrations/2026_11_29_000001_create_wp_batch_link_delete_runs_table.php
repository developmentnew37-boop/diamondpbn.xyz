<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wp_batch_link_delete_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wp_batch_id')->constrained('wp_batches')->cascadeOnDelete();
            $table->uuid('run_uuid')->unique();
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('links_requested')->default(0);
            $table->unsignedInteger('sites_total')->default(0);
            $table->unsignedInteger('sites_ok')->default(0);
            $table->unsignedInteger('sites_failed')->default(0);
            $table->json('link_ids')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['wp_batch_id', 'created_at']);
        });

        Schema::create('wp_batch_link_delete_run_sites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('wp_batch_link_delete_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('wp_site_id')->nullable();
            $table->string('api_url', 2048)->nullable();
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('urls_count')->default(0);
            $table->unsignedInteger('deleted_count')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();

            $table->index(['run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wp_batch_link_delete_run_sites');
        Schema::dropIfExists('wp_batch_link_delete_runs');
    }
};
