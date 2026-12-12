<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Create the private IVR prompt revision table. */
    public function up(): void
    {
        Schema::create('ivr_menu_prompts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('ivr_menu_id')->nullable()->constrained('ivr_menus')->nullOnDelete();
            $table->string('slot', 16);
            $table->string('state', 16);
            $table->timestamp('cleanup_at')->nullable();
            $table->timestamps();

            $table->unique(['ivr_menu_id', 'slot']);
            $table->index('cleanup_at');
        });
    }

    /** Drop the IVR prompt revision table. */
    public function down(): void
    {
        Schema::dropIfExists('ivr_menu_prompts');
    }
};
