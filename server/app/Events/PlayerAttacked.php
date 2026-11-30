<?php

namespace App\Events;

use App\Models\AttackLog;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a player they were just attacked, and until when they can take
 * revenge. Goes to their own channel (the web client) and, if they linked
 * Discord, to the bot's channel so it can DM them.
 */
class PlayerAttacked implements ShouldBroadcast
{
    use Dispatchable, SerializesModels;

    public function __construct(public AttackLog $log) {}

    public function broadcastOn(): array
    {
        $user = $this->log->defender->user;

        return array_values(array_filter([
            new PrivateChannel('users.'.$user->id),
            $user->discord_id ? new PrivateChannel('discord.alerts') : null,
        ]));
    }

    public function broadcastAs(): string
    {
        return 'pvp.attacked';
    }

    public function broadcastWith(): array
    {
        return self::payload($this->log) + ['discord_id' => $this->log->defender->user->discord_id];
    }

    /** An attack on you, as you see it. Also used by GET /revenge. */
    public static function payload(AttackLog $l): array
    {
        $d = $l->defender;

        return [
            'id' => $l->id,
            'attacker' => $l->attacker?->name(),
            'attacker_level' => $l->attacker?->level,
            'outcome' => $l->winner_id === null ? 'draw' : ($l->winner_id === $d->id ? 'won' : 'lost'),
            'silver' => (int) $l->silver,
            'rating_change' => $l->winner_id === $d->id ? $l->rating_change : -$l->rating_change,
            'was_revenge' => $l->revenge_of_id !== null,
            'revenge_until' => $l->revengeOpen() ? $l->revenge_until->toIso8601String() : null,
            'revenge_atk_pct' => config('game.pvp.revenge_atk_pct'),
            'at' => $l->created_at?->toIso8601String(),
        ];
    }
}
