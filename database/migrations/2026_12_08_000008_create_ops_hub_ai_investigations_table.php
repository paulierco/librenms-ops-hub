<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_hub_ai_investigations')) {
            return;
        }

        Schema::create('ops_hub_ai_investigations', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('investigation_ref', 32)->unique();
            $table->unsignedBigInteger('incident_db_id')->nullable()->index();
            $table->string('incident_key', 120)->default('')->index();
            $table->unsignedInteger('location_id')->default(0)->index();
            $table->string('site_name', 180)->default('');
            $table->string('scope_title', 255)->default('');
            $table->string('execution_mode', 24)->default('read_only');
            $table->string('engine', 48)->default('librenms-ai');
            $table->string('status', 24)->default('completed');
            $table->string('confidence_level', 16)->default('medium');
            $table->unsignedTinyInteger('confidence_pct')->default(50);
            $table->longText('report_json');
            $table->longText('tools_used_json')->nullable();
            $table->longText('raw_reply')->nullable();
            $table->string('requested_by', 120)->default('');
            $table->string('review_status', 32)->default('pending_review')->index();
            $table->string('reviewed_by', 120)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('semaphore_url', 255)->nullable();
            $table->timestamps();

            $table->index(['incident_key', 'created_at'], 'oh_ai_inv_inc_created_idx');
            $table->index(['location_id', 'created_at'], 'oh_ai_inv_loc_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_ai_investigations');
    }
};
