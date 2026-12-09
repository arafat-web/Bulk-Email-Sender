<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboxMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'email_account_id',
        'campaign_id',
        'contact_id',
        'imap_uid',
        'folder',
        'direction',
        'message_id',
        'in_reply_to',
        'thread_key',
        'from_email',
        'from_name',
        'to_email',
        'subject',
        'body_text',
        'body_html',
        'snippet',
        'is_read',
        'is_starred',
        'is_archived',
        'is_warmup',
        'is_bounce',
        'received_at',
    ];

    protected $casts = [
        'imap_uid' => 'integer',
        'is_read' => 'boolean',
        'is_starred' => 'boolean',
        'is_archived' => 'boolean',
        'is_warmup' => 'boolean',
        'is_bounce' => 'boolean',
        'received_at' => 'datetime',
    ];

    public function emailAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(OneTimeSender::class, 'campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(EmailContact::class, 'contact_id');
    }

    /**
     * Real messages visible in Unibox (hides warmup chatter and bounce DSNs).
     */
    public function scopeVisibleInUnibox(Builder $query): Builder
    {
        return $query->where('is_warmup', false)->where('is_bounce', false);
    }

    public function scopeInbound(Builder $query): Builder
    {
        return $query->where('direction', 'inbound');
    }

    public function scopeUnread(Builder $query): Builder
    {
        return $query->where('is_read', false)->where('is_archived', false);
    }

    /**
     * Normalize subject (strip Re:/Fwd: prefixes) to compute stable thread keys.
     */
    public static function buildThreadKey(string $subject, string $emailA, string $emailB): string
    {
        $cleanSubject = trim((string) preg_replace('/^(?:(?:re|fwd|fw)\s*:\s*)+/i', '', trim($subject)));
        $cleanSubject = mb_strtolower($cleanSubject !== '' ? $cleanSubject : '(no subject)');
        $participants = [strtolower(trim($emailA)), strtolower(trim($emailB))];
        sort($participants);

        return hash('sha256', $participants[0].'|'.$participants[1].'|'.$cleanSubject);
    }
}
