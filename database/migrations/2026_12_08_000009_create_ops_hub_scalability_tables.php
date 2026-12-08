<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_site_history_rollups')) {
            Schema::create('ops_hub_site_history_rollups', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('location_id')->index();
                $table->string('granularity', 16); // 'hourly' | 'daily'
                $table->dateTime('bucket_start');  // Always UTC (YYYY-MM-DD HH:00:00 or YYYY-MM-DD 00:00:00)
                $table->decimal('avg_score', 5, 2)->nullable();
                $table->unsignedTinyInteger('min_score')->nullable();
                $table->unsignedTinyInteger('max_score')->nullable();
                $table->unsignedInteger('max_devices_down')->default(0);
                $table->unsignedInteger('max_active_alerts')->default(0);
                $table->unsignedInteger('sample_count')->default(1);
                $table->dateTime('updated_at');

                $table->unique(['location_id', 'granularity', 'bucket_start'], 'oh_rollup_loc_gran_bucket_uq');
                $table->index(['granularity', 'bucket_start'], 'oh_rollup_gran_bucket_idx');
            });
        }

        if (! Schema::hasTable('ops_hub_query_metrics')) {
            Schema::create('ops_hub_query_metrics', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('operation_key', 64)->index();
                $table->unsignedInteger('duration_ms');
                $table->unsignedInteger('target_ms');
                $table->boolean('exceeded_slo')->default(false)->index();
                $table->string('context', 160)->nullable();
                $table->dateTime('recorded_at')->index(); // Always UTC

                $table->index(['operation_key', 'recorded_at'], 'oh_qmetrics_op_recorded_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_query_metrics');
        Schema::dropIfExists('ops_hub_site_history_rollups');
    }
};
