<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ChatMessage */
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
            'sent_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
