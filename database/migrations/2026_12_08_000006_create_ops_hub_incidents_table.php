<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_incidents')) {
            Schema::create('ops_hub_incidents', function (Blueprint $table): void {
                $table->id();
                $table->string('fingerprint', 128)->index();
                $table->unsignedBigInteger('location_id')->default(0)->index();
                $table->string('site_name', 180)->default('');
                $table->string('category', 32)->default('other');
                $table->string('title', 255)->default('');
                $table->string('severity', 24)->default('warning');
                $table->string('escalation_reason', 255)->nullable();
                // 7-state lifecycle: new -> acknowledged -> investigating -> mitigated -> monitoring_recovery -> resolved -> archived
                $table->string('state', 32)->default('new')->index();
                $table->timestamp('first_occurrence_at')->nullable();
                $table->timestamp('last_occurrence_at')->nullable();
                $table->string('acknowledged_by', 120)->nullable();
                $table->timestamp('acknowledged_at')->nullable();
                $table->string('assigned_engineer', 120)->nullable();
                $table->string('servicenow_ticket', 64)->nullable();
                $table->json('related_alert_ids_json')->nullable();
                $table->json('investigation_history_json')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->unsignedSmallInteger('reopened_count')->default(0);
                $table->timestamp('reopened_at')->nullable();
                $table->timestamps();

                $table->index(['fingerprint', 'state']);
                $table->index(['location_id', 'state']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_incidents');
    }
};
