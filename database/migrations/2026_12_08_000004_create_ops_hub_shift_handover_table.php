<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_shift_handover')) {
            Schema::create('ops_hub_shift_handover', function (Blueprint $table): void {
                $table->id();
                $table->string('shift_direction', 64)->default('EMEA -> Americas')->index();
                $table->unsignedBigInteger('location_id')->nullable()->index();
                $table->string('site_name', 160)->nullable();
                $table->string('author', 120);
                $table->string('owner', 120)->nullable();
                $table->string('severity', 24)->default('info'); // critical | degraded | info
                $table->string('status', 24)->default('open')->index(); // open | resolved
                $table->text('note');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ops_hub_site_maps')) {
            Schema::create('ops_hub_site_maps', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('location_id')->index();
                $table->unsignedBigInteger('custom_map_id')->index();
                $table->string('label', 120)->nullable();
                $table->timestamps();
                $table->unique(['location_id', 'custom_map_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_site_maps');
        Schema::dropIfExists('ops_hub_shift_handover');
    }
};
