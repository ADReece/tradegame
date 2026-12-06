<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ChatMessage extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['links' => 'array', 'hidden_at' => 'datetime'];

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** An item the message links to, shown with its stats on hover. */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** The player an announcement is about, shown as a clickable name. */
    public function about(): BelongsTo
    {
        return $this->belongsTo(User::class, 'about_user_id');
    }

    public function guild(): BelongsTo
    {
        return $this->belongsTo(Guild::class);
    }

    /** Silver or items sent with this notice, to collect. */
    public function parcel(): HasOne
    {
        return $this->hasOne(Parcel::class);
    }

    public function isWhisper(): bool
    {
        return $this->recipient_id !== null;
    }
}
