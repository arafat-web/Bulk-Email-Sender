<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarmupLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'from_account_id',
        'to_account_id',
        'warmup_token',
        'message_id',
        'subject',
        'status',
        'moved_from_spam',
        'sent_at',
        'replied_at',
        'error_message',
    ];

    protected $casts = [
        'moved_from_spam' => 'boolean',
        'sent_at' => 'datetime',
        'replied_at' => 'datetime',
    ];

    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class, 'from_account_id');
    }

    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(EmailAccount::class, 'to_account_id');
    }
}
