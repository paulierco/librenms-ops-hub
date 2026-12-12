<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_change_calendar')) {
            Schema::create('ops_hub_change_calendar', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('source', 32)->index(); // semaphore | servicenow | nautobot | librenms | site_shutdown | firmware_campaign
                $table->string('external_ref', 120)->nullable()->index();
                $table->string('title', 200);
                $table->text('description')->nullable();
                $table->unsignedBigInteger('location_id')->default(0)->index();
                $table->string('site_name', 180)->default('');
                $table->string('region', 80)->default('');
                $table->json('device_ids_json')->nullable();
                $table->json('infrastructure_tags_json')->nullable();
                $table->dateTime('start_at')->index(); // UTC
                $table->dateTime('end_at')->index();   // UTC
                $table->string('status', 32)->default('scheduled')->index();
                $table->string('risk_level', 24)->default('medium');
                $table->string('owner', 120)->default('');
                $table->string('url', 512)->nullable();
                $table->string('created_by', 120)->default('');
                $table->timestamps();

                $table->index(['start_at', 'end_at'], 'oh_chcal_window_idx');
                $table->index(['location_id', 'start_at'], 'oh_chcal_loc_start_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_change_calendar');
    }
};
