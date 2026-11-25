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

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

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
}
