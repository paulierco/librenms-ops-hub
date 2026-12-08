<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_hub_integration_health')) {
            return;
        }

        Schema::create('ops_hub_integration_health', function (Blueprint $table): void {
            $table->string('integration_key', 96)->primary();
            $table->string('name', 160);
            $table->string('category', 64)->default('plugin')->index(); // plugin | infrastructure | external_tool
            $table->string('status', 24)->default('unknown')->index();  // connected | degraded | down | not_installed | unconfigured
            $table->string('summary', 255)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('p95_latency_ms')->nullable();
            $table->unsignedInteger('error_count_1h')->default(0);
            $table->string('version', 64)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_checked_at')->nullable()->index();
            $table->longText('details_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_integration_health');
    }
};
