<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_site_health_history')) {
            Schema::create('ops_hub_site_health_history', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('location_id')->index();
                $table->unsignedSmallInteger('health_score')->nullable();
                $table->string('status', 24)->default('healthy');
                $table->unsignedInteger('devices_online')->default(0);
                $table->unsignedInteger('devices_down')->default(0);
                $table->unsignedInteger('alerts_active')->default(0);
                $table->timestamp('recorded_at')->index();
                $table->index(['location_id', 'recorded_at']);
            });
        }

        if (! Schema::hasTable('ops_hub_incident_states')) {
            Schema::create('ops_hub_incident_states', function (Blueprint $table): void {
                $table->string('incident_key', 96)->primary();
                $table->string('state', 24)->default('new'); // new | investigating | mitigated | resolved
                $table->string('owner', 120)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_incident_states');
        Schema::dropIfExists('ops_hub_site_health_history');
    }
};
