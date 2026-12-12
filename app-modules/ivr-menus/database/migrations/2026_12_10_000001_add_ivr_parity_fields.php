<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Add tenant-scoped IVR numbers, settings, and typed option fields. */
    public function up(): void
    {
        Schema::table('ivr_menus', function (Blueprint $table): void {
            $table->string('extension', 20)->nullable();
            $table->string('legacy_name')->nullable();
            $table->text('greet_short')->nullable();
            $table->text('invalid_sound')->nullable();
            $table->text('exit_sound')->nullable();
            $table->json('prompt_recordings')->nullable();
            $table->unsignedInteger('inter_digit_timeout')->default(3);
            $table->unsignedInteger('max_timeouts')->default(3);
            $table->boolean('direct_dial')->default(false);
            $table->string('ringback')->nullable();
            $table->string('cid_prefix', 20)->nullable();
            $table->string('exit_kind')->nullable();
            $table->string('exit_data')->nullable();
            $table->string('invalid_kind')->nullable();
            $table->string('invalid_data')->nullable();
            $table->string('timeout_kind')->nullable();
            $table->string('timeout_data')->nullable();

            $table->unique(['tenant_id', 'extension']);
        });

        // Keep the original dialplan alias even if the menu is renamed later.
        DB::table('ivr_menus')->update(['legacy_name' => DB::raw('name')]);

        Schema::table('ivr_menu_options', function (Blueprint $table): void {
            $table->text('description')->nullable();
            $table->boolean('return_to_menu')->default(false);
        });
    }

    /** Remove the IVR fields and their extension constraint. */
    public function down(): void
    {
        Schema::table('ivr_menu_options', function (Blueprint $table): void {
            $table->dropColumn(['description', 'return_to_menu']);
        });

        Schema::table('ivr_menus', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'extension']);
            $table->dropColumn([
                'extension',
                'legacy_name',
                'greet_short',
                'invalid_sound',
                'exit_sound',
                'prompt_recordings',
                'inter_digit_timeout',
                'max_timeouts',
                'direct_dial',
                'ringback',
                'cid_prefix',
                'exit_kind',
                'exit_data',
                'invalid_kind',
                'invalid_data',
                'timeout_kind',
                'timeout_data',
            ]);
        });
    }
};
