</main>
<?php if (is_logged_in()): ?>
<nav class="tabbar">
  <a href="hunt.php"><?= icon('sword') ?><span>Hunt</span></a>
  <a href="inventory.php"><?= icon('bag') ?><span>Items</span></a>
  <a href="crates.php"><?= icon('crate') ?><span>Crates</span></a>
  <a href="rankings.php"><?= icon('skull') ?><span>PvP</span></a>
  <button type="button" data-toggle-nav><?= icon('menu') ?><span>More</span></button>
</nav>
<?php endif; ?>
<footer class="foot">tradeGame v<?= e(APP_VERSION) ?></footer>
</div>
<script src="includes/app.js?v=<?= e(asset_version('includes/app.js')) ?>"></script>
</body>
</html>
