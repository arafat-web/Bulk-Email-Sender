<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class EmailAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'email',
        'smtp_host',
        'smtp_port',
        'smtp_username',
        'smtp_password',
        'smtp_encryption',
        'from_name',
        'is_default',
        'is_active',
        'last_used_at',
        'emails_sent',
        'daily_limit',
        'sent_today',
        'sent_today_date',
        'min_delay_seconds',
        'max_delay_seconds',
        'warmup_enabled',
        'warmup_started_at',
        'warmup_start_limit',
        'warmup_daily_increment',
        'warmup_max_limit',
        'warmup_reply_rate',
        'notes',
        'imap_host',
        'imap_port',
        'imap_encryption',
        'imap_username',
        'imap_password',
        'last_imap_uid',
        'last_imap_synced_at',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
        'emails_sent' => 'integer',
        'daily_limit' => 'integer',
        'sent_today' => 'integer',
        'sent_today_date' => 'date',
        'min_delay_seconds' => 'integer',
        'max_delay_seconds' => 'integer',
        'warmup_enabled' => 'boolean',
        'warmup_started_at' => 'date',
        'warmup_start_limit' => 'integer',
        'warmup_daily_increment' => 'integer',
        'warmup_max_limit' => 'integer',
        'warmup_reply_rate' => 'integer',
        'imap_port' => 'integer',
        'last_imap_uid' => 'integer',
        'last_imap_synced_at' => 'datetime',
    ];

    // Encrypt password when setting
    public function setSmtpPasswordAttribute($value)
    {
        $this->attributes['smtp_password'] = Crypt::encryptString($value);
    }

    // Decrypt password when getting - handles legacy plaintext values gracefully
    public function getSmtpPasswordAttribute($value)
    {
        return $this->decryptCredential($value);
    }

    public function setImapPasswordAttribute($value)
    {
        $this->attributes['imap_password'] = empty($value) ? null : Crypt::encryptString($value);
    }

    public function getImapPasswordAttribute($value)
    {
        return $this->decryptCredential($value);
    }

    private function decryptCredential(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $e) {
            // Legacy plaintext password stored before encryption was added
            Log::warning('EmailAccount legacy plaintext password detected', ['account_id' => $this->id ?? 'unknown']);

            return $value;
        }
    }

    // Scope to get only active accounts
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    // Scope to get default account
    public function scopeDefault($query)
    {
        return $query->where('is_default', true)->where('is_active', true);
    }

    // Set this account as default (and unset others)
    public function setAsDefault()
    {
        // First, unset all other default accounts
        self::where('id', '!=', $this->id)->update(['is_default' => false]);

        // Then set this one as default
        $this->update(['is_default' => true, 'is_active' => true]);
    }

    // Increment emails sent count (total + daily counter)
    public function incrementEmailsSent()
    {
        $today = now()->toDateString();
        $isSameDay = $this->sent_today_date && $this->sent_today_date->toDateString() === $today;

        if ($isSameDay) {
            self::where('id', $this->id)->update([
                'emails_sent' => \Illuminate\Support\Facades\DB::raw('emails_sent + 1'),
                'sent_today' => \Illuminate\Support\Facades\DB::raw('sent_today + 1'),
                'last_used_at' => now(),
            ]);
            $this->emails_sent = (int) $this->emails_sent + 1;
            $this->sent_today = (int) $this->sent_today + 1;
        } else {
            self::where('id', $this->id)->update([
                'emails_sent' => \Illuminate\Support\Facades\DB::raw('emails_sent + 1'),
                'sent_today' => 1,
                'sent_today_date' => $today,
                'last_used_at' => now(),
            ]);
            $this->emails_sent = (int) $this->emails_sent + 1;
            $this->sent_today = 1;
            $this->sent_today_date = now()->startOfDay();
        }

        $this->last_used_at = now();
    }

    public function inboxMessages()
    {
        return $this->hasMany(InboxMessage::class);
    }

    public function sentWarmupLogs()
    {
        return $this->hasMany(WarmupLog::class, 'from_account_id');
    }

    public function receivedWarmupLogs()
    {
        return $this->hasMany(WarmupLog::class, 'to_account_id');
    }

    public function hasImapConfigured(): bool
    {
        return ! empty($this->imap_host);
    }

    /**
     * How many emails this account has sent today (auto-resets on date rollover).
     */
    public function sentTodayCount(): int
    {
        if (! $this->sent_today_date || $this->sent_today_date->toDateString() !== now()->toDateString()) {
            return 0;
        }

        return (int) $this->sent_today;
    }

    /**
     * Current warmup day (1-indexed). Returns 0 when warmup is disabled.
     */
    public function warmupDayNumber(): int
    {
        if (! $this->warmup_enabled) {
            return 0;
        }

        $started = $this->warmup_started_at ?? $this->created_at ?? now();

        return max(1, (int) $started->startOfDay()->diffInDays(now()->startOfDay()) + 1);
    }

    /**
     * Warmup daily cap for today: min(max_limit, start_limit + (day - 1) * increment).
     */
    public function warmupDailyLimit(): ?int
    {
        if (! $this->warmup_enabled) {
            return null;
        }

        $start = max(1, (int) ($this->warmup_start_limit ?: 5));
        $increment = max(0, (int) ($this->warmup_daily_increment ?? 5));
        $max = max($start, (int) ($this->warmup_max_limit ?: 50));
        $daysElapsed = max(0, $this->warmupDayNumber() - 1);

        return min($max, $start + ($daysElapsed * $increment));
    }

    /**
     * Warmup completion percentage (0..100).
     */
    public function warmupProgressPercent(): int
    {
        if (! $this->warmup_enabled) {
            return 0;
        }

        $max = max(1, (int) ($this->warmup_max_limit ?: 50));
        $current = (int) ($this->warmupDailyLimit() ?? 0);

        return (int) min(100, round(($current / $max) * 100));
    }

    /**
     * Effective daily sending limit considering account cap, global default, and active warmup ramp-up.
     * Returns null when unlimited.
     */
    public function effectiveDailyLimit(): ?int
    {
        $limits = [];

        if ($this->daily_limit !== null && (int) $this->daily_limit > 0) {
            $limits[] = (int) $this->daily_limit;
        } else {
            $globalDefault = (int) config('email_sender.default_daily_limit', 0);
            if ($globalDefault > 0) {
                $limits[] = $globalDefault;
            }
        }

        $warmupCap = $this->warmupDailyLimit();
        if ($warmupCap !== null) {
            $limits[] = $warmupCap;
        }

        return empty($limits) ? null : min($limits);
    }

    /**
     * Remaining sends available today (null means unlimited).
     */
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
     * Effective randomized delay range [min, max] in seconds, or null if using fixed rate_per_minute.
     *
     * @return array{0:int, 1:int}|null
     */
    public function effectiveDelayRange(): ?array
    {
        $min = $this->min_delay_seconds;
        $max = $this->max_delay_seconds;

        if ($min === null && $max === null) {
            $cfgMin = (int) config('email_sender.min_delay_seconds', 0);
            $cfgMax = (int) config('email_sender.max_delay_seconds', 0);
            if ($cfgMin > 0 || $cfgMax > 0) {
                $min = $cfgMin;
                $max = $cfgMax;
            }
        }

        if ($min === null && $max === null) {
            return null;
        }

        $minVal = max(0, (int) ($min ?? 0));
        $maxVal = max($minVal, (int) ($max ?? $minVal));

        if ($minVal === 0 && $maxVal === 0) {
            return null;
        }

        return [$minVal, $maxVal];
    }

    // Get the default email account
    public static function getDefault()
    {
        return self::default()->first();
    }
}
