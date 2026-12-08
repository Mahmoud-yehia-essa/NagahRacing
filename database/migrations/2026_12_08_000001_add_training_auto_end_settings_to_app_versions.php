<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_versions')) {
            return;
        }

        Schema::table('app_versions', function (Blueprint $table) {
            if (!Schema::hasColumn('app_versions', 'max_training_duration_minutes')) {
                $table->unsignedSmallInteger('max_training_duration_minutes')->default(180);
            }
            if (!Schema::hasColumn('app_versions', 'idle_warning_minutes')) {
                $table->unsignedSmallInteger('idle_warning_minutes')->default(15);
            }
            if (!Schema::hasColumn('app_versions', 'idle_auto_end_minutes')) {
                $table->unsignedSmallInteger('idle_auto_end_minutes')->default(30);
            }
            if (!Schema::hasColumn('app_versions', 'stale_session_timeout_hours')) {
                $table->unsignedSmallInteger('stale_session_timeout_hours')->default(6);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('app_versions')) {
            return;
        }

        Schema::table('app_versions', function (Blueprint $table) {
            foreach ([
                'max_training_duration_minutes',
                'idle_warning_minutes',
                'idle_auto_end_minutes',
                'stale_session_timeout_hours',
            ] as $col) {
                if (Schema::hasColumn('app_versions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
