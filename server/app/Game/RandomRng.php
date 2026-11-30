<?php

namespace App\Game;

final class RandomRng implements Rng
{
    public function int(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    public function float(): float
    {
        return random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;
    }

    public function pick(array $items): mixed
    {
        $items = array_values($items);

        return $items[random_int(0, count($items) - 1)];
    }
}
