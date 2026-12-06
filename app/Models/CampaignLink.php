<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CampaignLink extends Model
{
    use HasFactory;

    protected $fillable = [
        'campaign_id',
        'url',
        'url_hash',
        'clicks_count',
        'unique_clicks_count',
    ];

    protected $casts = [
        'clicks_count' => 'integer',
        'unique_clicks_count' => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(OneTimeSender::class, 'campaign_id');
    }

    public function clicks(): HasMany
    {
        return $this->hasMany(CampaignLinkClick::class, 'campaign_link_id');
    }
}
