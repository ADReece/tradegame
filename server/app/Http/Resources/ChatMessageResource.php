<?php

namespace App\Http\Resources;

use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ChatMessage */
class ChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'from' => $this->sender?->name,
            'to' => $this->recipient?->name,
            'system' => $this->sender_id === null,
            'whisper' => $this->recipient_id !== null,
            'text' => $this->body,
            // Linked from an announcement: their names in the text are clickable.
            'item' => $this->item_id ? new ItemResource($this->item) : null,
            'about' => $this->about?->name,
            'sent_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
