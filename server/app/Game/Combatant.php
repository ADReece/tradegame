<?php

namespace App\Game;

/** Anything that fights: a character with gear applied, an enemy or a raid boss. */
final class Combatant
{
    public function __construct(
        public readonly string $name,
        public readonly int $level,
        public readonly int $atk,
        public readonly int $def,
        public readonly int $maxHp,
        public int $hp,
        /** @var array<string,int> */
        public readonly array $effects = [],
    ) {}

    public function effect(string $key): int
    {
        return (int) ($this->effects[$key] ?? 0);
    }

    public function withAtk(int $atk): self
    {
        return new self($this->name, $this->level, $atk, $this->def, $this->maxHp, $this->hp, $this->effects);
    }

    public function withDef(int $def): self
    {
        return new self($this->name, $this->level, $this->atk, $def, $this->maxHp, $this->hp, $this->effects);
    }
}
