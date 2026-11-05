<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('appointment_types')) {
            Schema::create('appointment_types', function (Blueprint $table) {
                $table->id();
                $table->json('title');
                $table->string('slug')->unique();
                $table->json('description')->nullable();
                $table->unsignedInteger('duration_minutes')->default(30);
                $table->unsignedInteger('slot_step_minutes')->default(30);
                $table->unsignedInteger('buffer_before_minutes')->default(0);
                $table->unsignedInteger('buffer_after_minutes')->default(10);
                $table->string('color')->default('#4474bf');
                $table->decimal('price', 10, 2)->nullable();
                $table->string('currency', 3)->default('EUR');
                $table->unsignedInteger('capacity')->default(1);
                $table->string('location_type')->default('in_person'); // in_person, phone, virtual_google_meet, virtual_zoom, custom
                $table->text('location_details')->nullable();
                $table->unsignedInteger('min_booking_notice_hours')->default(2);
                $table->unsignedInteger('max_booking_ahead_days')->default(60);
                $table->unsignedInteger('cancellation_cutoff_hours')->default(24);
                $table->json('custom_fields')->nullable();
                $table->boolean('requires_confirmation')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('appointment_schedules')) {
            Schema::create('appointment_schedules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->string('name')->default('Working Hours');
                $table->string('timezone')->default('UTC');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('appointment_schedule_periods')) {
            Schema::create('appointment_schedule_periods', function (Blueprint $table) {
                $table->id();
                $table->foreignId('schedule_id')->constrained('appointment_schedules')->cascadeOnDelete();
                $table->unsignedTinyInteger('day_of_week'); // 0=Sunday, 1=Monday ... 6=Saturday
                $table->time('start_time');
                $table->time('end_time');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('appointment_schedule_overrides')) {
            Schema::create('appointment_schedule_overrides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('schedule_id')->constrained('appointment_schedules')->cascadeOnDelete();
                $table->date('date');
                $table->boolean('is_unavailable')->default(true);
                $table->json('custom_periods')->nullable();
                $table->string('reason')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('appointments')) {
            Schema::create('appointments', function (Blueprint $table) {
                $table->id();
                $table->string('reference_code')->unique()->index();
                $table->foreignId('appointment_type_id')->constrained('appointment_types')->cascadeOnDelete();
                $table->foreignId('host_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('customer_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('customer_name');
                $table->string('customer_email')->index();
                $table->string('customer_phone')->nullable();
                $table->dateTime('start_at')->index();
                $table->dateTime('end_at')->index();
                $table->string('status')->default('confirmed')->index(); // pending, confirmed, cancelled, completed, no_show, rescheduled
                $table->json('intake_data')->nullable();
                $table->text('admin_notes')->nullable();
                $table->text('customer_notes')->nullable();
                $table->string('meeting_url')->nullable();
                $table->string('external_event_id')->nullable();
                $table->string('external_calendar_type')->nullable();
                $table->text('cancellation_reason')->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->string('cancelled_by')->nullable(); // customer, host, admin
                $table->string('manage_token')->nullable()->index();
                $table->foreignId('rescheduled_from_id')->nullable()->constrained('appointments')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('appointment_calendar_connections')) {
            Schema::create('appointment_calendar_connections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('provider')->default('google');
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->dateTime('token_expires_at')->nullable();
                $table->string('calendar_id')->default('primary');
                $table->string('sync_mode')->default('two_way'); // two_way, push_only, pull_busy_only
                $table->dateTime('last_synced_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'provider']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_calendar_connections');
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('appointment_schedule_overrides');
        Schema::dropIfExists('appointment_schedule_periods');
        Schema::dropIfExists('appointment_schedules');
        Schema::dropIfExists('appointment_types');
    }
};
