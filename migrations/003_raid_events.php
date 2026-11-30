<?php
/**
 * Scheduled raid events (daily 12:00/20:00, weekly Saturday 21:00, UK time)
 * alongside the always-on world boss.
 *
 * raids.kind: 'world' (the rolling world boss), 'daily' or 'weekly'.
 * raids.scheduled_for: the slot start (UTC) for event raids. The unique key
 * makes spawning idempotent when cron and page loads race.
 */
add_column('raids', 'kind', "VARCHAR(10) NOT NULL DEFAULT 'world' AFTER id");
add_column('raids', 'scheduled_for', 'DATETIME NULL AFTER kind');
if (!index_exists('raids', 'kind_slot')) {
    db()->query('ALTER TABLE raids ADD UNIQUE KEY kind_slot (kind, scheduled_for)');
}
if (!index_exists('raids', 'kind_status')) {
    db()->query('ALTER TABLE raids ADD INDEX kind_status (kind, status)');
}
