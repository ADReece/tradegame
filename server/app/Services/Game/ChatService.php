<?php

namespace App\Services\Game;

use App\Events\ChatMessagePosted;
use App\Events\ChatMessageRemoved;
use App\Game\GameException;
use App\Game\Mention;
use App\Models\AdminAction;
use App\Models\ChatMessage;
use App\Models\Guild;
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

    /**
     * Sends a line from $user, parsing whisper commands. Optional $to whispers
     * directly; $channel 'guild' (or "/g text") talks in your guild's chat.
     */
    public function send(User $user, string $raw, ?string $to = null, ?string $channel = null): ChatMessage
    {
        if ($user->isMuted()) {
            throw new GameException('You are muted until '.$user->muted_until->format('j M H:i').' UTC'.($user->mute_reason ? " ({$user->mute_reason})" : '').'.');
        }
        $text = self::clean($raw);
        $recipient = null;
        $guildId = null;
        if (($to === null || $to === '') && preg_match('~^/(g|guild|gc)(\s+(.*))?$~isu', $text, $m)) {
            $channel = 'guild';
            $text = trim($m[3] ?? '');
        }
        if ($channel === 'guild') {
            $guildId = $user->character?->guild_id ?? throw new GameException('You are not in a guild.');
        } elseif ($to !== null && $to !== '') {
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
            throw new GameException('Unknown command. Use /w name message to whisper, /r message to reply, or /g message for guild chat.');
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

        $msg = ChatMessage::create(['sender_id' => $user->id, 'recipient_id' => $recipient?->id, 'guild_id' => $guildId, 'body' => $text]);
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
     * An announcement from the game in one guild's chat.
     *
     * @param  list<Mention>  $links
     */
    public function guild(Guild $guild, string $text, array $links = []): ChatMessage
    {
        return $this->post(null, $text, $this->links($links), guildId: $guild->id);
    }

    /**
     * A private notice from the game to one player (shown in their notification bell).
     * $parcel (Parcel attributes: character_id, silver, item_id, quantity...) attaches
     * silver or items for them to collect from the notification.
     *
     * @param  list<Mention>  $links
     * @param  array<string, int|string>|null  $parcel
     */
    public function notify(User $user, string $text, array $links = [], ?array $parcel = null): ChatMessage
    {
        return $this->post($user, $text, $this->links($links), parcel: $parcel);
    }

    /**
     * @param  list<array<string, int|string>>  $links
     * @param  array<string, int|string>|null  $parcel
     */
    private function post(?User $to, string $text, array $links, ?Item $item = null, ?User $about = null, ?array $parcel = null, ?int $guildId = null): ChatMessage
    {
        // The older single item / player columns mirror the first of each as
        // the caller listed them (the subject), for older clients.
        $first = fn (string $type) => collect($links)->firstWhere('type', $type)['id'] ?? null;
        // Longest first, so "Sword +11" is linked before a plain "Sword" could match inside it.
        $sorted = collect($links)->sortByDesc(fn (array $l) => mb_strlen($l['text']))->values()->all();
        $msg = ChatMessage::create([
            'sender_id' => null, 'recipient_id' => $to?->id, 'guild_id' => $guildId, 'item_id' => $item?->id ?? $first('item'), 'about_user_id' => $about?->id ?? $first('player'),
            'links' => $sorted ?: null, 'body' => mb_substr(self::clean($text), 0, config('game.chat.max_length')),
        ]);
        if ($parcel) {
            $msg->setRelation('parcel', $msg->parcel()->create($parcel));
        }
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
        $q = ChatMessage::with('sender', 'recipient', 'item', 'about')->where('id', '>', $after)->whereNull('hidden_at');
        $guildId = $user->character?->guild_id;
        if ($only === 'whispers') {
            $q->whereNotNull('recipient_id')->where(fn ($w) => $w->where('recipient_id', $user->id)->orWhere('sender_id', $user->id));
        } elseif ($only === 'guild') {
            $q->where('guild_id', $guildId ?? 0);
        } else {
            $this->scopeVisible($q, $user);
        }

        return $q->latest('id')->limit(config('game.chat.history'))->get()->reverse()->values();
    }

    /** Ids of messages removed by moderators recently, so polling clients can drop them. */
    public function removedRecently(User $user): array
    {
        return ChatMessage::where('hidden_at', '>', now()->subMinutes(config('game.chat.removed_window')))
            ->tap(fn ($q) => $this->scopeVisible($q, $user))
            ->pluck('id')->all();
    }

    /** World chat, your guild's chat and your whispers. */
    private function scopeVisible($q, User $user): void
    {
        $guildId = $user->character?->guild_id;
        $q->where(fn ($w) => $w->where(fn ($world) => $world->whereNull('recipient_id')->whereNull('guild_id'))
            ->when($guildId, fn ($w) => $w->orWhere('guild_id', $guildId))
            ->orWhere('recipient_id', $user->id)
            ->orWhere(fn ($own) => $own->where('sender_id', $user->id)->whereNull('guild_id')));
    }

    /** Removes a message for everyone. */
    public function remove(User $admin, ChatMessage $message): void
    {
        if ($message->recipient_id !== null && ! in_array($admin->id, [$message->recipient_id, $message->sender_id], true)) {
            throw new GameException('Only world and guild messages and your own whispers can be removed.');
        }
        if ($message->hidden_at !== null) {
            return;
        }
        $message->update(['hidden_at' => now(), 'hidden_by' => $admin->id]);
        $this->record($admin, $message->sender_id, 'chat_delete', ['message_id' => $message->id, 'text' => mb_substr($message->body, 0, 200)]);
        $this->broadcastRemoved(collect([$message]));
    }

    /**
     * Stops $target sending messages for $minutes. With $purge, their world messages from
     * the last day are removed too.
     */
    public function mute(User $admin, User $target, int $minutes, ?string $reason = null, bool $purge = false): User
    {
        if ($target->id === $admin->id) {
            throw new GameException('You can\'t mute yourself.');
        }
        if ($target->is_admin) {
            throw new GameException('Admins can\'t be muted.');
        }
        $reason = $reason !== null && trim($reason) !== '' ? self::clean($reason) : null;
        $target->forceFill(['muted_until' => now()->addMinutes($minutes), 'mute_reason' => $reason])->save();

        $removed = collect();
        if ($purge) {
            $removed = ChatMessage::where('sender_id', $target->id)->whereNull('recipient_id')->whereNull('guild_id')->whereNull('hidden_at')
                ->where('created_at', '>', now()->subDay())->get();
            ChatMessage::whereIn('id', $removed->pluck('id'))->update(['hidden_at' => now(), 'hidden_by' => $admin->id]);
            $this->broadcastRemoved($removed);
        }
        $this->record($admin, $target->id, 'chat_mute', ['minutes' => $minutes, 'reason' => $reason, 'removed' => $removed->count()]);
        $this->tellSafely($target, 'You have been muted in chat until '.$target->muted_until->format('j M H:i').' UTC'.($reason ? ": {$reason}" : '.'));

        return $target;
    }

    public function unmute(User $admin, User $target): User
    {
        if (! $target->isMuted()) {
            throw new GameException("{$target->name} isn't muted.");
        }
        $target->forceFill(['muted_until' => null, 'mute_reason' => null])->save();
        $this->record($admin, $target->id, 'chat_unmute');
        $this->tellSafely($target, 'You can chat again.');

        return $target;
    }

    /** Players muted right now, soonest unmuted first. */
    public function muted(): Collection
    {
        return User::where('muted_until', '>', now())->orderBy('muted_until')->get(['id', 'name', 'muted_until', 'mute_reason']);
    }

    private function record(User $admin, ?int $targetId, string $action, ?array $details = null): void
    {
        AdminAction::create(['admin_id' => $admin->id, 'target_id' => $targetId, 'action' => $action, 'details' => $details]);
    }

    private function broadcastRemoved(Collection $messages): void
    {
        if ($messages->isEmpty()) {
            return;
        }
        // Already removed; a live-update hiccup must not make it look like it failed.
        try {
            foreach ($messages->groupBy(fn (ChatMessage $m) => $m->guild_id ? 'guild'.$m->guild_id : ($m->recipient_id === null ? 'world' : 'whisper')) as $group) {
                event(new ChatMessageRemoved($group->values()->all()));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function tellSafely(User $user, string $text): void
    {
        if ($user->is_bot) {
            return;
        }
        try {
            $this->notify($user, $text);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function prune(): int
    {
        return ChatMessage::where(fn ($w) => $w
            ->where(fn ($q) => $q->whereNull('recipient_id')->where('created_at', '<', now()->subDays(config('game.chat.keep_days_world'))))
            ->orWhere(fn ($q) => $q->whereNotNull('recipient_id')->where('created_at', '<', now()->subDays(config('game.chat.keep_days_whisper')))))
            // Notices with silver or items still to collect stay until they're collected.
            ->whereDoesntHave('parcel', fn ($q) => $q->waiting())
            ->delete();
    }
}
