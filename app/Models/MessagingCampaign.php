<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class MessagingCampaign extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'green_api_instance_id',
        'channel',
        'name',
        'message_body',
        'media_url',
        'media_path',
        'media_filename',
        'media_type',
        'status',
        'rotate_instances',
        'only_verified',
        'use_keywords',
        'scheduled_at',
        'started_at',
        'completed_at',
        'total_recipients',
        'pending_count',
        'sent_count',
        'delivered_count',
        'read_count',
        'failed_count',
        'skipped_count',
    ];

    protected $casts = [
        'rotate_instances' => 'boolean',
        'only_verified' => 'boolean',
        'use_keywords' => 'boolean',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'total_recipients' => 'integer',
        'pending_count' => 'integer',
        'sent_count' => 'integer',
        'delivered_count' => 'integer',
        'read_count' => 'integer',
        'failed_count' => 'integer',
        'skipped_count' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(GreenApiInstance::class, 'green_api_instance_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MessagingCampaignRecipient::class);
    }

    public function getChannelLabelAttribute(): string
    {
        return config("green_api.channels.{$this->channel}", ucfirst($this->channel));
    }

    public function getProgressPercentAttribute(): int
    {
        $total = max(1, (int) $this->total_recipients);
        $done = (int) $this->sent_count + (int) $this->failed_count + (int) $this->skipped_count;

        return (int) min(100, round(($done / $total) * 100));
    }

    public function getDeliveryRateAttribute(): float
    {
        if ($this->sent_count <= 0) {
            return 0.0;
        }

        return round(($this->delivered_count / $this->sent_count) * 100, 1);
    }

    public function getReadRateAttribute(): float
    {
        if ($this->sent_count <= 0) {
            return 0.0;
        }

        return round(($this->read_count / $this->sent_count) * 100, 1);
    }

    /**
     * Recalculate aggregate counters directly from recipient statuses.
     * Note: sent_count includes delivered and read (cumulative funnel).
     */
    public function recalculateCounters(bool $finalizeIfComplete = true): void
    {
        $rows = $this->recipients()
            ->select('status', DB::raw('COUNT(*) as cnt'))
            ->groupBy('status')
            ->pluck('cnt', 'status');

        $pending = (int) ($rows['pending'] ?? 0) + (int) ($rows['queued'] ?? 0);
        $sentOnly = (int) ($rows['sent'] ?? 0);
        $deliveredOnly = (int) ($rows['delivered'] ?? 0);
        $readOnly = (int) ($rows['read'] ?? 0);
        $failed = (int) ($rows['failed'] ?? 0);
        $skipped = (int) ($rows['skipped'] ?? 0);

        $total = $pending + $sentOnly + $deliveredOnly + $readOnly + $failed + $skipped;
        $sentCumulative = $sentOnly + $deliveredOnly + $readOnly;
        $deliveredCumulative = $deliveredOnly + $readOnly;

        $updates = [
            'total_recipients' => $total,
            'pending_count' => $pending,
            'sent_count' => $sentCumulative,
            'delivered_count' => $deliveredCumulative,
            'read_count' => $readOnly,
            'failed_count' => $failed,
            'skipped_count' => $skipped,
        ];

        if ($finalizeIfComplete && $total > 0 && $pending === 0 && in_array($this->status, ['queued', 'processing'], true)) {
            $updates['status'] = ($sentCumulative === 0 && $failed > 0) ? 'failed' : 'completed';
            $updates['completed_at'] = $this->completed_at ?? now();
        }

        $this->update($updates);
    }
}
