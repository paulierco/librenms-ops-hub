<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_hub_site_snapshots')) {
            return;
        }

        Schema::create('ops_hub_site_snapshots', function (Blueprint $table): void {
            $table->unsignedBigInteger('location_id')->primary();
            $table->string('location_name', 255)->index();
            $table->unsignedSmallInteger('health_score')->default(100)->index();
            $table->string('status', 24)->default('healthy')->index(); // healthy | degraded | critical
            $table->unsignedInteger('devices_total')->default(0);
            $table->unsignedInteger('devices_online')->default(0);
            $table->unsignedInteger('devices_down')->default(0)->index();
            $table->unsignedInteger('alerts_active')->default(0)->index();
            $table->unsignedInteger('alerts_critical')->default(0);
            $table->unsignedInteger('wan_total')->default(0);
            $table->unsignedInteger('wan_degraded')->default(0);
            $table->decimal('documentation_pct', 5, 2)->nullable();
            $table->decimal('compliance_pct', 5, 2)->nullable();
            $table->unsignedInteger('recent_changes_24h')->default(0);
            $table->longText('payload_json');
            $table->text('ai_summary')->nullable();
            $table->timestamp('ai_summary_at')->nullable();
            $table->timestamp('refreshed_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_site_snapshots');
    }
};
