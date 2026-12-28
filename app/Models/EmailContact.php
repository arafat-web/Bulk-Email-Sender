<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class EmailContact extends Model
{
    use HasFactory;

    protected $fillable = [
        'email',
        'first_name',
        'last_name',
        'phone',
        'whatsapp_chat_id',
        'whatsapp_exists',
        'whatsapp_checked_at',
        'company',
        'notes',
        'status',
        'last_emailed_at',
        'user_id',
    ];

    protected $casts = [
        'last_emailed_at' => 'datetime',
        'whatsapp_exists' => 'boolean',
        'whatsapp_checked_at' => 'datetime',
    ];

    /**
     * Get the user that owns the contact.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The tags that belong to the contact.
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ContactTag::class, 'email_contact_tag_pivot');
    }

    /**
     * Get the contact's full name.
     */
    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name) ?: $this->email;
    }

    /**
     * Scope to filter by status.
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope to filter by tag (or 'untagged' for contacts without any tag).
     */
    public function scopeWithTag($query, $tagId)
    {
        if ($tagId === 'untagged') {
            return $query->whereDoesntHave('tags');
        }

        return $query->whereHas('tags', function ($q) use ($tagId) {
            $q->where('contact_tags.id', $tagId);
        });
    }

    /**
     * Scope to search by email, name, company, phone, notes or tag name.
     */
    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('email', 'like', "%{$search}%")
                ->orWhere('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('company', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")
                ->orWhere('notes', 'like', "%{$search}%")
                ->orWhereHas('tags', function ($t) use ($search) {
                    $t->where('name', 'like', "%{$search}%");
                });
        });
    }
}
