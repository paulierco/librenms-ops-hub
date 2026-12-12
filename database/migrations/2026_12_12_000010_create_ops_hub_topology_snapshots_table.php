<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ops_hub_topology_snapshots')) {
            Schema::create('ops_hub_topology_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('location_id')->index();
                $table->string('trigger_type', 32)->default('periodic')->index();
                $table->string('label', 160)->nullable();
                $table->string('reference_id', 96)->nullable()->index();
                $table->string('graph_hash', 64)->index();
                $table->unsignedInteger('node_count')->default(0);
                $table->unsignedInteger('edge_count')->default(0);
                $table->longText('snapshot_json');
                $table->text('diff_summary_json')->nullable();
                $table->timestamp('captured_at')->index();
                $table->timestamps();

                $table->index(['location_id', 'captured_at'], 'oh_topo_snap_loc_time_idx');
                $table->index(['location_id', 'trigger_type', 'captured_at'], 'oh_topo_snap_loc_trig_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_topology_snapshots');
    }
};
