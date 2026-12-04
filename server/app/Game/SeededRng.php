<?php

namespace App\Game;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/** Reproducible randomness for the simulator: the same seed gives the same rolls. */
final class SeededRng implements Rng
{
    private Randomizer $r;

    public function __construct(int $seed)
    {
        $this->r = new Randomizer(new Xoshiro256StarStar($seed));
    }

    public function int(int $min, int $max): int
    {
        return $this->r->getInt($min, $max);
    }

    public function float(): float
    {
        return $this->r->nextFloat();
    }

    public function pick(array $items): mixed
    {
        $items = array_values($items);

        return $items[$this->r->getInt(0, count($items) - 1)];
    }
}
