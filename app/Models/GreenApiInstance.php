<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GreenApiInstance extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'channel',
        'phone_number',
        'api_url',
        'media_url',
        'id_instance',
        'api_token_instance',
        'webhook_secret',
        'status',
        'status_checked_at',
        'is_active',
        'is_default',
        'daily_limit',
        'sent_today',
        'sent_today_date',
        'messages_sent',
        'min_delay_seconds',
        'max_delay_seconds',
        'last_used_at',
        'last_synced_at',
        'notes',
    ];

    protected $hidden = [
        'api_token_instance',
        'webhook_secret',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'daily_limit' => 'integer',
        'sent_today' => 'integer',
        'sent_today_date' => 'date',
        'messages_sent' => 'integer',
        'min_delay_seconds' => 'integer',
        'max_delay_seconds' => 'integer',
        'status_checked_at' => 'datetime',
        'last_used_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $instance) {
            if (empty($instance->webhook_secret)) {
                $instance->webhook_secret = Str::random(40);
            }
            if (empty($instance->api_url)) {
                $instance->api_url = (string) config('green_api.default_api_url', 'https://api.green-api.com');
            }
            $instance->api_url = rtrim((string) $instance->api_url, '/');
            if (! empty($instance->media_url)) {
                $instance->media_url = rtrim((string) $instance->media_url, '/');
            }
        });

        static::updating(function (self $instance) {
            if (! empty($instance->api_url)) {
                $instance->api_url = rtrim((string) $instance->api_url, '/');
            }
            if (! empty($instance->media_url)) {
                $instance->media_url = rtrim((string) $instance->media_url, '/');
            }
        });
    }

    public function setApiTokenInstanceAttribute($value): void
    {
        $this->attributes['api_token_instance'] = Crypt::encryptString((string) $value);
    }

    public function getApiTokenInstanceAttribute($value): ?string
    {
        if (empty($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $e) {
            Log::warning('GreenApiInstance legacy plaintext token detected', ['instance_id' => $this->id ?? 'unknown']);

            return $value;
        }
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(MessagingCampaign::class);
    }

    public function inboxMessages(): HasMany
    {
        return $this->hasMany(InboxMessage::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeChannel($query, string $channel)
    {
        return $query->where('channel', strtolower($channel));
    }

    public function setAsDefault(): void
    {
        self::where('channel', $this->channel)
            ->where('id', '!=', $this->id)
            ->update(['is_default' => false]);

        $this->update(['is_default' => true, 'is_active' => true]);
    }

    public function incrementMessagesSent(int $count = 1): void
    {
        $today = now()->toDateString();
        $isSameDay = $this->sent_today_date && $this->sent_today_date->toDateString() === $today;

        if ($isSameDay) {
            self::where('id', $this->id)->update([
                'messages_sent' => DB::raw("messages_sent + {$count}"),
                'sent_today' => DB::raw("sent_today + {$count}"),
                'last_used_at' => now(),
            ]);
            $this->messages_sent = (int) $this->messages_sent + $count;
            $this->sent_today = (int) $this->sent_today + $count;
        } else {
            self::where('id', $this->id)->update([
                'messages_sent' => DB::raw("messages_sent + {$count}"),
                'sent_today' => $count,
                'sent_today_date' => $today,
                'last_used_at' => now(),
            ]);
            $this->messages_sent = (int) $this->messages_sent + $count;
            $this->sent_today = $count;
            $this->sent_today_date = now()->startOfDay();
        }

        $this->last_used_at = now();
    }

    public function sentTodayCount(): int
    {
        if (! $this->sent_today_date || $this->sent_today_date->toDateString() !== now()->toDateString()) {
            return 0;
        }

        return (int) $this->sent_today;
    }

    public function effectiveDailyLimit(): ?int
    {
        if ($this->daily_limit !== null) {
            return (int) $this->daily_limit > 0 ? (int) $this->daily_limit : null;
        }

        $global = (int) config('green_api.default_daily_limit', 0);

        return $global > 0 ? $global : null;
    }

    public function remainingDailyQuota(): ?int
    {
        $cap = $this->effectiveDailyLimit();
        if ($cap === null) {
            return null;
        }

        return max(0, $cap - $this->sentTodayCount());
    }

    public function canSendToday(): bool
    {
        $remaining = $this->remainingDailyQuota();

        return $remaining === null || $remaining > 0;
    }

    /**
     * Effective randomized delay range [min, max] in seconds.
     *
     * @return array{0:int, 1:int}
     */
    public function effectiveDelayRange(): array
    {
        $min = $this->min_delay_seconds ?? (int) config('green_api.min_delay_seconds', 15);
        $max = $this->max_delay_seconds ?? (int) config('green_api.max_delay_seconds', 45);

        $minVal = max(0, (int) $min);
        $maxVal = max($minVal, (int) $max);

        return [$minVal, $maxVal];
    }

    public function getChannelLabelAttribute(): string
    {
        return config("green_api.channels.{$this->channel}", ucfirst($this->channel));
    }

    public function getChannelIconAttribute(): string
    {
        return match ($this->channel) {
            'whatsapp' => 'bi-whatsapp',
            'telegram' => 'bi-telegram',
            'max' => 'bi-chat-dots-fill',
            default => 'bi-chat-text',
        };
    }

    public function getMaskedTokenAttribute(): string
    {
        $token = (string) $this->api_token_instance;
        if (strlen($token) <= 8) {
            return str_repeat('•', max(4, strlen($token)));
        }

        return substr($token, 0, 4).str_repeat('•', 8).substr($token, -4);
    }

    public function getWebhookUrlAttribute(): string
    {
        return route('webhooks.green-api', [
            'instance' => $this->id,
            'secret' => $this->webhook_secret,
        ]);
    }

    public function isAuthorized(): bool
    {
        return $this->status === 'authorized';
    }

    public static function getDefault(string $channel = 'whatsapp'): ?self
    {
        return self::active()
            ->channel($channel)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }
}
