<?php

namespace App\Http\Resources;

use App\Models\RaidParticipant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Raid */
class RaidResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user()?->character?->id;
        $mine = $me ? RaidParticipant::where('raid_id', $this->id)->where('character_id', $me)->first() : null;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'label' => $this->label(),
            'boss' => new EnemyResource($this->enemy),
            'hp' => (int) $this->hp,
            'max_hp' => (int) $this->max_hp,
            'status' => $this->status,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'participants' => $this->participants()->count(),
            'my_damage' => $mine ? (int) $mine->damage : 0,
            'my_hits' => $mine ? (int) $mine->hits : 0,
            'leaderboard' => RaidParticipant::with('character.user')->where('raid_id', $this->id)->orderByDesc('damage')->limit(10)->get()
                ->map(fn ($p) => ['name' => $p->character?->name(), 'damage' => (int) $p->damage, 'hits' => (int) $p->hits, 'is_me' => $p->character_id === $me]),
        ];
    }
}
