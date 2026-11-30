<?php

namespace App\Game;

final class Hit
{
    public function __construct(
        public readonly int $damage,
        public readonly bool $crit = false,
        public readonly bool $dodged = false,
    ) {}
}
