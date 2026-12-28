<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MessagingCampaignRecipient extends Model
{
    use HasFactory;

    protected $fillable = [
        'messaging_campaign_id',
        'contact_id',
        'green_api_instance_id',
        'recipient_name',
        'phone',
        'chat_id',
        'status',
        'provider_message_id',
        'error_message',
        'attempts',
        'queued_at',
        'sent_at',
        'delivered_at',
        'read_at',
        'failed_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'queued_at' => 'datetime',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MessagingCampaign::class, 'messaging_campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(EmailContact::class, 'contact_id');
    }

    public function instance(): BelongsTo
    {
        return $this->belongsTo(GreenApiInstance::class, 'green_api_instance_id');
    }
}
