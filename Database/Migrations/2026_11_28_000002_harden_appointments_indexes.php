<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->index(['host_user_id', 'status', 'start_at', 'end_at'], 'appointments_host_status_window_idx');
                $table->index(['appointment_type_id', 'status', 'start_at', 'end_at'], 'appointments_type_status_window_idx');
            });
        }

        if (Schema::hasTable('appointment_schedules')) {
            Schema::table('appointment_schedules', function (Blueprint $table) {
                $table->index(['user_id', 'is_active'], 'appointment_schedules_user_active_idx');
            });
        }

        if (Schema::hasTable('appointment_schedule_periods')) {
            Schema::table('appointment_schedule_periods', function (Blueprint $table) {
                $table->index(['schedule_id', 'day_of_week'], 'appointment_schedule_periods_sched_day_idx');
            });
        }

        if (Schema::hasTable('appointment_schedule_overrides')) {
            Schema::table('appointment_schedule_overrides', function (Blueprint $table) {
                $table->index(['schedule_id', 'date'], 'appointment_schedule_overrides_sched_date_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('appointment_schedule_overrides')) {
            Schema::table('appointment_schedule_overrides', function (Blueprint $table) {
                $table->dropIndex('appointment_schedule_overrides_sched_date_idx');
            });
        }

        if (Schema::hasTable('appointment_schedule_periods')) {
            Schema::table('appointment_schedule_periods', function (Blueprint $table) {
                $table->dropIndex('appointment_schedule_periods_sched_day_idx');
            });
        }

        if (Schema::hasTable('appointment_schedules')) {
            Schema::table('appointment_schedules', function (Blueprint $table) {
                $table->dropIndex('appointment_schedules_user_active_idx');
            });
        }

        if (Schema::hasTable('appointments')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->dropIndex('appointments_type_status_window_idx');
                $table->dropIndex('appointments_host_status_window_idx');
            });
        }
    }
};
