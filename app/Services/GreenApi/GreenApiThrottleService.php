<?php

namespace App\Services\GreenApi;

use App\Models\GreenApiInstance;

class GreenApiThrottleService
{
    /**
     * Randomized anti-ban delay in seconds for the given instance.
     */
    public function nextDelaySeconds(GreenApiInstance $instance): int
    {
        [$min, $max] = $instance->effectiveDelayRange();

        if ($max <= $min) {
            return $min;
        }

        return random_int($min, $max);
    }

    public function canSend(GreenApiInstance $instance): bool
    {
        if (! $instance->is_active) {
            return false;
        }

        if ($instance->status === 'blocked') {
            return false;
        }

        return $instance->canSendToday();
    }

    /**
     * Pick an active, non-blocked instance with remaining daily quota.
     * Supports multi-inbox/instance rotation by selecting least recently used.
     *
     * @param  array<int>  $excludeIds
     */
    public function pickAvailableInstance(
        string $channel = 'whatsapp',
        ?int $preferredId = null,
        bool $rotate = false,
        array $excludeIds = []
    ): ?GreenApiInstance {
        if (! $rotate && $preferredId !== null && ! in_array($preferredId, $excludeIds, true)) {
            $preferred = GreenApiInstance::active()
                ->channel($channel)
                ->where('id', $preferredId)
                ->first();

            if ($preferred && $this->canSend($preferred)) {
                return $preferred;
            }
        }

        $candidates = GreenApiInstance::active()
            ->channel($channel)
            ->when(! empty($excludeIds), fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->where('status', '!=', 'blocked')
            ->orderByRaw('CASE WHEN last_used_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('last_used_at')
            ->orderBy('id')
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->canSend($candidate)) {
                return $candidate;
            }
        }

        // Fall back to preferred if rotation found none and preferred wasn't excluded
        if ($rotate && $preferredId !== null && ! in_array($preferredId, $excludeIds, true)) {
            $preferred = GreenApiInstance::find($preferredId);
            if ($preferred && $this->canSend($preferred)) {
                return $preferred;
            }
        }

        return null;
    }

    public function recordSent(GreenApiInstance $instance, int $count = 1): void
    {
        $instance->incrementMessagesSent($count);
    }
}
