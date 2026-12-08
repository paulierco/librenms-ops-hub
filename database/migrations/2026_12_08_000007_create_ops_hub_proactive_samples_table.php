<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_hub_proactive_samples')) {
            return;
        }

        Schema::create('ops_hub_proactive_samples', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->date('sample_date')->index();
            $table->unsignedInteger('location_id')->default(0)->index();
            $table->unsignedInteger('device_id')->index();
            $table->string('metric_type', 32)->index(); // optical_rx, crc_errors, utilization, poe_budget, temperature, cpu, mac_movement, stp_changes, nac_failures, uptime
            $table->string('entity_key', 120);
            $table->string('entity_label', 180)->default('');
            $table->double('metric_value');
            $table->double('warn_threshold')->nullable();
            $table->string('unit', 24)->default('');
            $table->timestamp('updated_at')->nullable();

            $table->unique(['sample_date', 'device_id', 'metric_type', 'entity_key'], 'oh_proactive_unique_day');
            $table->index(['metric_type', 'sample_date'], 'oh_proactive_metric_date_idx');
            $table->index(['location_id', 'metric_type', 'sample_date'], 'oh_proactive_loc_metric_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_proactive_samples');
    }
};
