</main>
<?php if (is_logged_in()): ?>
<nav class="tabbar">
  <a href="hunt.php"><?= icon('sword') ?><span>Hunt</span></a>
  <a href="inventory.php"><?= icon('bag') ?><span>Items</span></a>
  <a href="crates.php"><?= icon('crate') ?><span>Crates</span></a>
  <a href="rankings.php"><?= icon('skull') ?><span>PvP</span></a>
  <button type="button" data-toggle-nav><?= icon('menu') ?><span>More</span></button>
</nav>
<div class="chat" id="chat" data-csrf="<?= e(csrf_token()) ?>" data-me="<?= e(player_get(current_pid(), false)['name'] ?? '') ?>">
  <button type="button" class="chat-toggle" aria-expanded="false" aria-controls="chat-panel"><?= icon('chat') ?><span>Chat</span><span class="chat-unread" hidden>0</span></button>
  <section class="chat-panel" id="chat-panel" aria-label="Chat" hidden>
    <header class="chat-head">
      <div class="chat-filter" role="tablist">
        <button type="button" role="tab" data-filter="all" aria-selected="true">World</button>
        <button type="button" role="tab" data-filter="whisper" aria-selected="false">Whispers <span class="chat-wcount" hidden></span></button>
      </div>
      <button type="button" class="chat-close" aria-label="Close chat">×</button>
    </header>
    <ol class="chat-log" aria-live="polite"></ol>
    <form class="chat-form" autocomplete="off">
      <input type="text" name="text" maxlength="<?= CHAT_MAX_LEN + 40 ?>" placeholder="Say something…" aria-label="Chat message" enterkeyhint="send">
      <button class="btn btn-sm">Send</button>
    </form>
    <div class="chat-hint"><code>/w name msg</code> to whisper · <code>/r msg</code> to reply · click a name to whisper</div>
  </section>
</div>
<?php endif; ?>
<footer class="foot">tradeGame v<?= e(APP_VERSION) ?></footer>
</div>
<script src="includes/app.js?v=<?= e(asset_version('includes/app.js')) ?>"></script>
</body>
</html>
