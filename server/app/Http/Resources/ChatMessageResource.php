<?php

namespace App\Http\Resources;

use App\Models\ChatMessage;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ChatMessage */
class ChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $links = $this->resolveLinks($request);

        return [
            'id' => $this->id,
            'from' => $this->sender?->name,
            'to' => $this->recipient?->name,
            'system' => $this->sender_id === null,
            'whisper' => $this->recipient_id !== null,
            'text' => $this->body,
            // Items, creatures and players named in the text: each `text` shows as a link with a tooltip.
            'links' => $links,
            // Older single links, kept for clients that only know these (e.g. the Discord relay).
            // The message's subject (item_id), not whichever linked name sorts first.
            'item' => (collect($links)->first(fn ($l) => $l['type'] === 'item' && $l['item']['id'] === $this->item_id)
                ?? collect($links)->firstWhere('type', 'item'))['item'] ?? ($this->item_id ? new ItemResource($this->item) : null),
            'about' => $this->about?->name,
            'sent_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function resolveLinks(Request $request): array
    {
        $out = [];
        foreach ($this->links ?? [] as $l) {
            $row = match ($l['type'] ?? null) {
                'item' => ($item = Item::find($l['id'])) ? ['item' => (new ItemResource($item->withPlus((int) ($l['plus'] ?? 0))->withPet((int) ($l['pet_level'] ?? 1), (int) ($l['pet_xp'] ?? 0))))->resolve($request)] : null,
                'enemy' => ($enemy = Enemy::find($l['id'])) ? ['enemy' => (new EnemyResource($enemy))->resolve($request)] : null,
                'player' => ($u = User::with('character')->find($l['id'])) ? ['player' => ['name' => $u->name, 'level' => $u->character?->level, 'is_bot' => (bool) $u->is_bot]] : null,
                default => null,
            };
            if ($row) {
                $out[] = ['type' => $l['type'], 'text' => $l['text']] + $row;
            }
        }
        if (! $out) {
            // Announcements from before links existed.
            if ($this->item_id && $this->item) {
                $out[] = ['type' => 'item', 'text' => $this->item->name, 'item' => (new ItemResource($this->item))->resolve($request)];
            }
            if ($this->about) {
                $out[] = ['type' => 'player', 'text' => $this->about->name, 'player' => ['name' => $this->about->name, 'level' => null, 'is_bot' => (bool) $this->about->is_bot]];
            }
        }

        return $out;
    }
}
