<?php

namespace App\Services\Game;

use App\Events\ChatMessagePosted;
use App\Game\GameException;
use App\Game\Mention;
use App\Models\ChatMessage;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * World chat and whispers. Commands:
 *   /w|/whisper|/msg|/tell name text   whisper someone
 *   /r|/reply text                     whisper whoever last whispered you
 */
class ChatService
{
    public static function clean(string $text): string
    {
        $text = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** Sends a line from $user, parsing whisper commands. Optional $to whispers directly. */
    public function send(User $user, string $raw, ?string $to = null): ChatMessage
    {
        $text = self::clean($raw);
        $recipient = null;
        if ($to !== null && $to !== '') {
            $recipient = User::where('name', $to)->first() ?? throw new GameException("There is nobody called “{$to}”.");
        } elseif (preg_match('~^/(w|whisper|msg|tell)\s+(\S+)\s*(.*)$~iu', $text, $m)) {
            $recipient = User::where('name', $m[2])->first() ?? throw new GameException("There is nobody called “{$m[2]}”.");
            $text = trim($m[3]);
        } elseif (preg_match('~^/(r|reply)\s*(.*)$~iu', $text, $m)) {
            $lastFrom = ChatMessage::where('recipient_id', $user->id)->whereNotNull('sender_id')->latest('id')->value('sender_id');
            $recipient = $lastFrom ? User::find($lastFrom) : null;
            if (! $recipient) {
                throw new GameException('Nobody has whispered you yet.');
            }
            $text = trim($m[2]);
        } elseif (str_starts_with($text, '/')) {
            throw new GameException('Unknown command. Use /w name message to whisper, or /r message to reply.');
        }

        if ($recipient && $recipient->id === $user->id) {
            throw new GameException('Whispering to yourself? Try a diary.');
        }
        if ($text === '') {
            throw new GameException($recipient ? 'Type a message after the name.' : 'Type a message first.');
        }
        if (mb_strlen($text) > config('game.chat.max_length')) {
            throw new GameException('Keep it under '.config('game.chat.max_length').' characters.');
        }
        $recent = ChatMessage::where('sender_id', $user->id)->where('created_at', '>', now()->subSeconds(config('game.chat.rate_window')))->count();
        if ($recent >= config('game.chat.rate_max')) {
            throw new GameException('Slow down a little.');
        }

        $msg = ChatMessage::create(['sender_id' => $user->id, 'recipient_id' => $recipient?->id, 'body' => $text]);
        event(new ChatMessagePosted($msg));

        return $msg->load('sender', 'recipient');
    }

    /**
     * An announcement from the game itself, in world chat. Each Mention used
     * in $text (an item, creature or player) becomes a link with a tooltip.
     * $item and $about are the older way to link one item and one player.
     *
     * @param  list<Mention>  $links
     */
    public function system(string $text, ?Item $item = null, ?User $about = null, array $links = []): ChatMessage
    {
        return $this->post(null, $text, $this->links($links, $item, $about), $item, $about);
    }

    /**
     * A private notice from the game to one player (shown in their notification bell).
     *
     * @param  list<Mention>  $links
     */
    public function notify(User $user, string $text, array $links = []): ChatMessage
    {
        return $this->post($user, $text, $this->links($links));
    }

    /** @param list<array<string, int|string>> $links */
    private function post(?User $to, string $text, array $links, ?Item $item = null, ?User $about = null): ChatMessage
    {
        // The older single item / player columns mirror the first of each as
        // the caller listed them (the subject), for older clients.
        $first = fn (string $type) => collect($links)->firstWhere('type', $type)['id'] ?? null;
        // Longest first, so "Sword +11" is linked before a plain "Sword" could match inside it.
        $sorted = collect($links)->sortByDesc(fn (array $l) => mb_strlen($l['text']))->values()->all();
        $msg = ChatMessage::create([
            'sender_id' => null, 'recipient_id' => $to?->id, 'item_id' => $item?->id ?? $first('item'), 'about_user_id' => $about?->id ?? $first('player'),
            'links' => $sorted ?: null, 'body' => mb_substr(self::clean($text), 0, config('game.chat.max_length')),
        ]);
        event(new ChatMessagePosted($msg));

        return $msg;
    }

    /**
     * @param  list<Mention>  $links
     * @return list<array<string, int|string>>
     */
    private function links(array $links, ?Item $item = null, ?User $about = null): array
    {
        if ($item && ! collect($links)->contains(fn (Mention $m) => $m->type === 'item')) {
            $links[] = Mention::item($item);
        }
        if ($about && ! collect($links)->contains(fn (Mention $m) => $m->type === 'player' && $m->text === $about->name)) {
            $links[] = Mention::player($about);
        }

        return collect($links)->unique(fn (Mention $m) => $m->type.'|'.$m->text)->map->toArray()->values()->all();
    }

    /** Messages $user can see newer than $after (oldest first); latest page when $after is 0. */
    public function visibleTo(User $user, int $after = 0, ?string $only = null): Collection
    {
        $q = ChatMessage::with('sender', 'recipient', 'item', 'about')->where('id', '>', $after);
        if ($only === 'whispers') {
            $q->whereNotNull('recipient_id')->where(fn ($w) => $w->where('recipient_id', $user->id)->orWhere('sender_id', $user->id));
        } else {
            $q->where(fn ($w) => $w->whereNull('recipient_id')->orWhere('recipient_id', $user->id)->orWhere('sender_id', $user->id));
        }

        return $q->latest('id')->limit(config('game.chat.history'))->get()->reverse()->values();
    }

    public function prune(): int
    {
        return ChatMessage::where(fn ($q) => $q->whereNull('recipient_id')->where('created_at', '<', now()->subDays(config('game.chat.keep_days_world'))))
            ->orWhere(fn ($q) => $q->whereNotNull('recipient_id')->where('created_at', '<', now()->subDays(config('game.chat.keep_days_whisper'))))
            ->delete();
    }
}
