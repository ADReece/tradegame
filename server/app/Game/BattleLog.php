<?php

namespace App\Game;

/**
 * What happened during an action, as structured events clients can render
 * however they like (web animation, Discord embed, mobile...). Each event has
 * a type, a plain-text message and type-specific data.
 */
final class BattleLog
{
    /** @var list<array{type:string,message:string,data:array}> */
    private array $events = [];

    public function add(string $type, string $message, array $data = []): void
    {
        $this->events[] = ['type' => $type, 'message' => $message, 'data' => $data];
    }

    /** @return list<array{type:string,message:string,data:array}> */
    public function events(): array
    {
        return $this->events;
    }

    public function messages(): array
    {
        return array_column($this->events, 'message');
    }
}
