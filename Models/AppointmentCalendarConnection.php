<?php

namespace Modules\Appointments\Models;

use Carbon\Carbon;
use Celios\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppointmentCalendarConnection extends Model
{
    use HasFactory;

    protected $table = 'appointment_calendar_connections';

    public const SYNC_MODE_TWO_WAY = 'two_way';

    public const SYNC_MODE_PUSH_ONLY = 'push_only';

    public const SYNC_MODE_PULL_BUSY_ONLY = 'pull_busy_only';

    protected $fillable = [
        'user_id',
        'provider',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'calendar_id',
        'sync_mode',
        'last_synced_at',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    /**
     * @return array<string, string>
     */
    public static function syncModes(): array
    {
        return [
            self::SYNC_MODE_TWO_WAY => __('appointments.sync_mode_two_way'),
            self::SYNC_MODE_PUSH_ONLY => __('appointments.sync_mode_push_only'),
            self::SYNC_MODE_PULL_BUSY_ONLY => __('appointments.sync_mode_pull_busy_only'),
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        if (! $this->token_expires_at) {
            return false;
        }

        return Carbon::now()->gte($this->token_expires_at->copy()->subMinutes(5));
    }

    public function needsReauthorization(): bool
    {
        if (blank($this->access_token) && blank($this->refresh_token)) {
            return true;
        }

        return $this->isExpired() && blank($this->refresh_token);
    }

    public function isActive(): bool
    {
        return ! $this->needsReauthorization();
    }

    public function canPush(): bool
    {
        return in_array($this->sync_mode ?: self::SYNC_MODE_TWO_WAY, [
            self::SYNC_MODE_TWO_WAY,
            self::SYNC_MODE_PUSH_ONLY,
        ], true);
    }

    public function canPull(): bool
    {
        return in_array($this->sync_mode ?: self::SYNC_MODE_TWO_WAY, [
            self::SYNC_MODE_TWO_WAY,
            self::SYNC_MODE_PULL_BUSY_ONLY,
        ], true);
    }
}
