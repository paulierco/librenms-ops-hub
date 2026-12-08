<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ops_hub_tools')) {
            return;
        }

        Schema::create('ops_hub_tools', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 160);
            $table->string('subtitle', 255)->nullable();
            $table->string('category', 80)->default('General')->index();
            $table->string('url', 1024);
            $table->string('site_url_template', 1024)->nullable();
            $table->string('icon', 80)->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('accent_color', 24)->default('#3b82f6');
            $table->boolean('open_new_tab')->default(true);
            $table->boolean('probe_enabled')->default(false);
            $table->string('probe_url', 1024)->nullable();
            $table->string('required_role', 64)->nullable(); // null = all authenticated users, 'admin' = admins only
            $table->boolean('show_on_site')->default(false);
            $table->integer('sort_order')->default(100)->index();
            $table->boolean('enabled')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_hub_tools');
    }
};
