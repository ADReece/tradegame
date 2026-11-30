<?php
/**
 * In-game chat: one world channel plus private whispers.
 *   recipient_pid NULL  -> world chat (everyone sees it)
 *   recipient_pid set   -> whisper (only sender and recipient see it)
 *   sender_pid 0        -> system announcement (raids etc.)
 */
db()->query('CREATE TABLE IF NOT EXISTS chat_messages (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  sender_pid INT NOT NULL,
  recipient_pid INT NULL,
  body VARCHAR(300) NOT NULL,
  created_at INT NOT NULL,
  INDEX recipient_id (recipient_pid, id),
  INDEX sender_id (sender_pid, id),
  INDEX created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
