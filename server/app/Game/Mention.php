<?php

namespace App\Game;

use App\Models\Character;
use App\Models\Enemy;
use App\Models\Item;
use App\Models\User;
use Stringable;

/**
 * Something a game message names: an item (exactly the copy meant, with its
 * upgrade, pet level and reforged suffix), a creature or a player. Use it in the text like a
 * string and pass it to ChatService, and the client shows that bit of text as
 * a link with a tooltip:
 *
 *   $who = Mention::player($user); $what = Mention::item($sword->withPlus(11));
 *   $chat->system("🔨 {$who} upgraded their {$what}!", links: [$who, $what]);
 */
final class Mention implements Stringable
{
    /** @param array<string, int|string> $data */
    private function __construct(public readonly string $type, public readonly string $text, public readonly array $data) {}

    public static function item(Item $item): self
    {
        $pet = $item->isPet() ? $item->petLevel : 1;
        $text = $item->displayName().($item->plus ? " +{$item->plus}" : '').($pet > 1 ? " Lv {$pet}" : '');

        return new self('item', $text, ['id' => $item->id, 'plus' => (int) $item->plus, 'pet_level' => $pet, 'pet_xp' => $item->isPet() ? (int) $item->petXp : 0, 'suffix' => $item->suffix]);
    }

    public static function enemy(Enemy $enemy): self
    {
        return new self('enemy', $enemy->name, ['id' => $enemy->id]);
    }

    public static function player(User|Character $who): self
    {
        $user = $who instanceof Character ? $who->user : $who;

        return new self('player', $user?->name ?? '?', ['id' => (int) $user?->id]);
    }

    public function __toString(): string
    {
        return $this->text;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'text' => $this->text] + $this->data;
    }
}
