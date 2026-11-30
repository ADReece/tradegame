<?php
/**
 * In-game chat: world channel, whispers (/w name text, /r text) and system
 * announcements. The browser polls api/chat.php; see includes/app.js.
 */

const CHAT_MAX_LEN = 300;
const CHAT_HISTORY = 60;          // messages loaded when the panel opens
const CHAT_RATE_MAX = 5;          // at most this many messages...
const CHAT_RATE_WINDOW = 10;      // ...per this many seconds
const CHAT_KEEP_DAYS_WORLD = 7;
const CHAT_KEEP_DAYS_WHISPER = 30;

/** Strips control characters and collapses runs of whitespace. */
function chat_clean(string $text): string
{
    $text = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $text) ?? '';
    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    return trim($text);
}

/**
 * Sends a chat line from $pid. Understands:
 *   /w name text, /whisper name text, /msg name text  -> whisper
 *   /r text, /reply text                              -> whisper the last person who whispered you
 * Returns ['ok' => true, 'id' => int] or ['error' => string].
 */
function chat_send(int $pid, string $raw): array
{
    $text = chat_clean($raw);
    $to = null;

    if (preg_match('~^/(w|whisper|msg|tell)\s+(\S+)\s*(.*)$~iu', $text, $m)) {
        $target = player_by_name($m[2]);
        if (!$target) return ['error' => 'There is nobody called “' . $m[2] . '”.'];
        $to = (int)$target['pid'];
        $text = trim($m[3]);
    } elseif (preg_match('~^/(r|reply)\s*(.*)$~iu', $text, $m)) {
        $to = (int)db_val('SELECT sender_pid FROM chat_messages WHERE recipient_pid = ? AND sender_pid > 0 ORDER BY id DESC LIMIT 1', [$pid]);
        if (!$to) return ['error' => 'Nobody has whispered you yet.'];
        $text = trim($m[2]);
    } elseif (str_starts_with($text, '/')) {
        return ['error' => 'Unknown command. Use /w name message to whisper, or /r message to reply.'];
    }

    if ($to === $pid) return ['error' => 'Whispering to yourself? Try a diary.'];
    if ($text === '') return ['error' => $to ? 'Type a message after the name.' : 'Type a message first.'];
    if (mb_strlen($text) > CHAT_MAX_LEN) return ['error' => 'Keep it under ' . CHAT_MAX_LEN . ' characters.'];

    $recent = (int)db_val('SELECT COUNT(*) FROM chat_messages WHERE sender_pid = ? AND created_at > ?', [$pid, time() - CHAT_RATE_WINDOW]);
    if ($recent >= CHAT_RATE_MAX) return ['error' => 'Slow down a little.'];

    db_exec('INSERT INTO chat_messages (sender_pid, recipient_pid, body, created_at) VALUES (?, ?, ?, ?)', [$pid, $to, $text, time()]);
    touch_player($pid);
    return ['ok' => true, 'id' => db_insert_id()];
}

/** Posts an announcement from the game itself to world chat. */
function chat_system(string $text): void
{
    db_exec('INSERT INTO chat_messages (sender_pid, recipient_pid, body, created_at) VALUES (0, NULL, ?, ?)', [mb_substr(chat_clean($text), 0, CHAT_MAX_LEN), time()]);
}

/**
 * Messages $pid can see with id > $after (oldest first). With $after = 0,
 * the latest CHAT_HISTORY messages.
 */
function chat_fetch(int $pid, int $after = 0): array
{
    $rows = db_all(
        'SELECT m.id, m.sender_pid, m.recipient_pid, m.body, m.created_at, s.name AS sender, r.name AS recipient
           FROM chat_messages m
           LEFT JOIN players s ON s.pid = m.sender_pid
           LEFT JOIN players r ON r.pid = m.recipient_pid
          WHERE m.id > ? AND (m.recipient_pid IS NULL OR m.recipient_pid = ? OR m.sender_pid = ?)
          ORDER BY m.id DESC LIMIT ?',
        [$after, $pid, $pid, CHAT_HISTORY]
    );
    $out = [];
    foreach (array_reverse($rows) as $r) {
        $out[] = [
            'id' => (int)$r['id'],
            't' => (int)$r['created_at'],
            'from' => (int)$r['sender_pid'] === 0 ? null : (string)$r['sender'],
            'to' => $r['recipient_pid'] === null ? null : (string)$r['recipient'],
            'mine' => (int)$r['sender_pid'] === $pid,
            'system' => (int)$r['sender_pid'] === 0,
            'text' => (string)$r['body'],
        ];
    }
    return $out;
}

/** Deletes old messages. Called hourly from cron. */
function chat_prune(): int
{
    return db_exec('DELETE FROM chat_messages WHERE (recipient_pid IS NULL AND created_at < ?) OR (recipient_pid IS NOT NULL AND created_at < ?)', [
        time() - 86400 * CHAT_KEEP_DAYS_WORLD,
        time() - 86400 * CHAT_KEEP_DAYS_WHISPER,
    ]);
}
