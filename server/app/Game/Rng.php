<?php

namespace App\Game;

/** Source of randomness for game rules, swappable in tests. */
interface Rng
{
    /** Uniform integer in [min, max]. */
    public function int(int $min, int $max): int;

    /** Uniform float in [0, 1). */
    public function float(): float;

    /** A random element of a non-empty list. */
    public function pick(array $items): mixed;
}
