<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CampaignRecipient extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BOUNCED = 'bounced';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'campaign_id',
        'email',
        'status',
        'attempts',
        'error',
        'sent_at',
        'message_id',
        'smtp_response',
        'bounced_at',
        'tracking_token',
        'opened_at',
        'last_opened_at',
        'open_count',
        'click_count',
        'first_clicked_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'open_count' => 'integer',
        'click_count' => 'integer',
        'sent_at' => 'datetime',
        'bounced_at' => 'datetime',
        'opened_at' => 'datetime',
        'last_opened_at' => 'datetime',
        'first_clicked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $recipient) {
            if (empty($recipient->tracking_token)) {
                $recipient->tracking_token = Str::random(32);
            }
        });
    }

    public function ensureTrackingToken(): string
    {
        if (empty($this->tracking_token)) {
            $this->tracking_token = Str::random(32);
            $this->saveQuietly();
        }

        return $this->tracking_token;
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(OneTimeSender::class, 'campaign_id');
    }

    public function linkClicks(): HasMany
    {
        return $this->hasMany(CampaignLinkClick::class, 'recipient_id');
    }

    public function scopeForCampaign($query, int $campaignId)
    {
        return $query->where('campaign_id', $campaignId);
    }

    public function scopeWithStatus($query, string $status)
    {
        return $query->where('status', $status);
    }
}
