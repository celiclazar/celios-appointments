<?php

namespace Modules\Appointments\DTO;

use Carbon\CarbonInterface;

class SlotData
{
    public function __construct(
        public string $start_at,
        public string $end_at,
        public bool $is_available,
        public string $formatted_time,
        public ?string $reason = null
    ) {}

    public static function make(CarbonInterface $start, CarbonInterface $end, bool $isAvailable = true, ?string $reason = null): self
    {
        return new self(
            start_at: $start->toIso8601String(),
            end_at: $end->toIso8601String(),
            is_available: $isAvailable,
            formatted_time: $start->format('H:i') . ' - ' . $end->format('H:i'),
            reason: $reason
        );
    }

    public function toArray(): array
    {
        return [
            'start_at' => $this->start_at,
            'end_at' => $this->end_at,
            'is_available' => $this->is_available,
            'formatted_time' => $this->formatted_time,
            'reason' => $this->reason,
        ];
    }
}
