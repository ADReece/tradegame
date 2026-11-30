<?php

namespace App\Game;

final class Hit
{
    /**
     * @param  string  $result  hit, miss, dodge, parry or block (PvP rolls); hunting and raids only use hit and dodge
     */
    public function __construct(
        public readonly int $damage,
        public readonly bool $crit = false,
        public readonly bool $dodged = false,
        public readonly string $result = 'hit',
    ) {}

    /** True when the blow did nothing: a miss, dodge or parry. */
    public function avoided(): bool
    {
        return in_array($this->result, ['miss', 'dodge', 'parry'], true);
    }
}
