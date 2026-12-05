<?php

namespace App\Http\Resources;

use App\Models\Enemy;
use App\Models\Item;
use App\Models\RaidParticipant;
use App\Models\RaidStrike;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Raid */
class RaidResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user()?->character?->id;
        $mine = $me ? RaidParticipant::where('raid_id', $this->id)->where('character_id', $me)->first() : null;
        // A raid's bosses in order: those already down, the one up now, and those still to come.
        $ids = array_column($this->stages ?? [], 'enemy_id');
        $enemies = $ids ? Enemy::whereIn('id', $ids)->get()->keyBy('id') : collect();
        $tier = $this->tier ? config("game.raids.tiers.{$this->tier}") : null;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'label' => $this->label(),
            'title' => $this->title(),
            'tier' => $this->tier ? ['tier' => (int) $this->tier, 'name' => $tier['name'], 'min' => $tier['min'], 'max' => $tier['max']] : null,
            'stage' => (int) $this->stage + 1,
            'stage_count' => $this->stageCount(),
            'stages' => collect($ids)->map(fn ($id, $i) => [
                'name' => $enemies[$id]?->name, 'level' => $enemies[$id]?->level,
                'state' => $this->status === 'slain' || $i < $this->stage ? 'down' : ($i === (int) $this->stage ? 'up' : 'ahead'),
            ])->values(),
            'boss' => new EnemyResource($this->enemy),
            // Who may join: the world boss is for those up to a little above it.
            'max_level' => $this->isEvent() ? ($tier['max'] ?? null) : \App\Services\Game\RaidService::worldMaxLevel($this->resource),
            'hp' => (int) $this->hp,
            'max_hp' => (int) $this->max_hp,
            'status' => $this->status,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'participants' => $this->participants()->count(),
            'my_damage' => $mine ? (int) $mine->damage : 0,
            'my_hits' => $mine ? (int) $mine->hits : 0,
            'my_silver' => $mine ? (int) $mine->silver : 0,
            'my_xp' => $mine ? (int) $mine->xp : 0,
            'my_rank' => $mine ? RaidParticipant::where('raid_id', $this->id)->where('damage', '>', $mine->damage)->count() + 1 : null,
            // What you took home when it fell (empty until then).
            'my_loot' => $this->myLoot($mine),
            'leaderboard' => RaidParticipant::with('character.user')->where('raid_id', $this->id)->orderByDesc('damage')->limit(10)->get()
                ->map(fn ($p) => ['name' => $p->character?->name(), 'damage' => (int) $p->damage, 'hits' => (int) $p->hits, 'is_me' => $p->character_id === $me]),
            // The live log: everyone's latest strikes, newest first (kept current by raid.struck broadcasts).
            'feed' => RaidStrike::feed($this->resource),
        ];
    }

    /** @return list<array{item: ItemResource, quantity: int}> */
    private function myLoot(?RaidParticipant $mine): array
    {
        $loot = $mine?->loot ?? [];
        $items = $loot ? Item::whereIn('id', array_keys($loot))->get()->sortByDesc('rarity') : collect();

        return $items->map(fn (Item $i) => ['item' => new ItemResource($i), 'quantity' => (int) $loot[$i->id]])->values()->all();
    }
}
