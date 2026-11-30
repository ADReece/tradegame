<?php
/** @var string $GLOBALS['page_title'] */
$title = $GLOBALS['page_title'] ?? 'tradeGame';
if (is_logged_in()) {
    regen_tick(current_pid());
}
$me = is_logged_in() ? player_get(current_pid()) : null;
$current = basename($_SERVER['SCRIPT_NAME'] ?? '');
if ($me) {
    touch_player($me['pid']);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0f1115">
<title><?= e($title) ?> · tradeGame</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cinzel:wght@600;700&display=swap">
<link rel="stylesheet" href="includes/style.css?v=<?= e(asset_version('includes/style.css')) ?>">
</head>
<body>
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <defs>
    <symbol id="i-hp" viewBox="0 0 24 24"><path fill="currentColor" d="M12 21s-7.5-4.6-9.6-9.2C.9 8.4 3.2 4.5 7 4.5c2 0 3.4 1 5 2.8 1.6-1.8 3-2.8 5-2.8 3.8 0 6.1 3.9 4.6 7.3C19.5 16.4 12 21 12 21z"/></symbol>
    <symbol id="i-energy" viewBox="0 0 24 24"><path fill="currentColor" d="M13 2 4 14h6l-1 8 9-12h-6z"/></symbol>
    <symbol id="i-atk" viewBox="0 0 24 24"><path fill="currentColor" d="M3 20.5 4.5 22l3-3 2 2 1.5-1.5-2-2L19.5 7 21 3l-4 1.5L6.5 15l-2-2L3 14.5l2 2z"/></symbol>
    <symbol id="i-def" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 5v6c0 5.2 3.4 9.6 8 11 4.6-1.4 8-5.8 8-11V5z"/></symbol>
    <symbol id="i-silver" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="#b8c0cc"/><circle cx="12" cy="12" r="5.5" fill="none" stroke="#6f7a88" stroke-width="1.5"/></symbol>
    <symbol id="i-gold" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="#f4c542"/><circle cx="12" cy="12" r="5.5" fill="none" stroke="#b8860b" stroke-width="1.5"/></symbol>
    <symbol id="i-dust" viewBox="0 0 24 24"><path fill="currentColor" d="m12 2 2.2 6.3L21 10l-5.5 4.2L17.5 22 12 18.2 6.5 22l2-7.8L3 10l6.8-1.7z"/></symbol>
    <symbol id="i-xp" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 2 12l10 10 10-10zm0 5 5 5-5 5-5-5z"/></symbol>
    <symbol id="i-home" viewBox="0 0 24 24"><path fill="currentColor" d="M12 3 2 12h3v9h5v-6h4v6h5v-9h3z"/></symbol>
    <symbol id="i-sword" viewBox="0 0 24 24"><path fill="currentColor" d="M3 20.5 4.5 22l3-3 2 2 1.5-1.5-2-2L19.5 7 21 3l-4 1.5L6.5 15l-2-2L3 14.5l2 2z"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 5v6c0 5.2 3.4 9.6 8 11 4.6-1.4 8-5.8 8-11V5zm0 3.2 5.5 2v3.8c0 3.6-2.2 6.9-5.5 8.2-3.3-1.3-5.5-4.6-5.5-8.2V7.2z"/></symbol>
    <symbol id="i-armour" viewBox="0 0 24 24"><path fill="currentColor" d="M8 3h8l2 4v5l-2 2v7H8v-7l-2-2V7zm2 3-1 2 3 1 3-1-1-2z"/></symbol>
    <symbol id="i-pet" viewBox="0 0 24 24"><path fill="currentColor" d="M5 4c1.5 0 2.5 1.3 3 3l-.2 2C6.3 9 5 7 5 4zm14 0c0 3-1.3 5-2.8 5L16 7c.5-1.7 1.5-3 3-3zM12 8c3.3 0 6 2.7 6 6 0 2.7-1.4 5-3.5 6.1L12 18l-2.5 2.1C7.4 19 6 16.7 6 14c0-3.3 2.7-6 6-6z"/></symbol>
    <symbol id="i-potion" viewBox="0 0 24 24"><path fill="currentColor" d="M9 2h6v2h-1v4.3l4.5 7.5A3 3 0 0 1 16 20H8a3 3 0 0 1-2.5-4.2L10 8.3V4H9zm1.7 8L8 15h8l-2.7-5z"/></symbol>
    <symbol id="i-trinket" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 8l8 14 8-14zm0 3.5L16.8 9H7.2zM7.4 11h9.2L12 18.5z"/></symbol>
    <symbol id="i-crate" viewBox="0 0 24 24"><path fill="currentColor" d="M3 7l9-4 9 4v10l-9 4-9-4zm9 2.2L17.5 7 12 4.6 6.5 7zM5 9.2v6.5l6 2.7v-6.5zm14 0-6 2.7v6.5l6-2.7z"/></symbol>
    <symbol id="i-key" viewBox="0 0 24 24"><path fill="currentColor" d="M7 2a5 5 0 1 0 4.6 7L13 10.4V13h2v2h2v2h3v-3.6L12.6 7.4A5 5 0 0 0 7 2zm0 3a2 2 0 1 1 0 4 2 2 0 0 1 0-4z"/></symbol>
    <symbol id="i-user" viewBox="0 0 24 24"><path fill="currentColor" d="M12 12a5 5 0 1 0 0-10 5 5 0 0 0 0 10zm0 2c-5 0-9 2.5-9 5.5V22h18v-2.5c0-3-4-5.5-9-5.5z"/></symbol>
    <symbol id="i-bag" viewBox="0 0 24 24"><path fill="currentColor" d="M8 7V6a4 4 0 0 1 8 0v1h3l1 15H4L5 7zm2 0h4V6a2 2 0 0 0-4 0z"/></symbol>
    <symbol id="i-gavel" viewBox="0 0 24 24"><path fill="currentColor" d="m14 3 7 7-2 2-7-7zm-3 3 7 7-7 7-2-2 5-5-5-5zM2 20h10v2H2z"/></symbol>
    <symbol id="i-skull" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2a8 8 0 0 0-8 8c0 3 1.6 5.4 4 6.7V20h8v-3.3c2.4-1.3 4-3.7 4-6.7a8 8 0 0 0-8-8zM9 9a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm6 0a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm-3 5 1 2h-2z"/></symbol>
    <symbol id="i-boss" viewBox="0 0 24 24"><path fill="currentColor" d="M4 3 7 8l5-3 5 3 3-5v13a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4zm5 8a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm6 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></symbol>
    <symbol id="i-book" viewBox="0 0 24 24"><path fill="currentColor" d="M4 3h7a3 3 0 0 1 3 3v15a2 2 0 0 0-2-2H4zm16 0h-7a3 3 0 0 0-3 3v15a2 2 0 0 1 2-2h8z"/></symbol>
    <symbol id="i-menu" viewBox="0 0 24 24"><path fill="currentColor" d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z"/></symbol>
    <symbol id="i-chat" viewBox="0 0 24 24"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm3 6a1.3 1.3 0 1 0 0 2.6A1.3 1.3 0 0 0 7 10zm5 0a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zm5 0a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z"/></symbol>
    <symbol id="i-rating" viewBox="0 0 24 24"><path fill="currentColor" d="M5 20h14v2H5zm7-18 2.9 6.3L22 9l-5 4.6 1.4 6.9L12 17l-6.4 3.5L7 13.6 2 9l7.1-.7z"/></symbol>
  </defs>
</svg>
<div class="app<?= $me ? ' with-nav' : '' ?>">
<header class="topbar">
  <a class="brand" href="index.php">trade<span>Game</span></a>
  <?php if ($me): ?>
  <div class="me">
    <a class="me-name" href="player.php"><?= sigil($me['name'], 1) ?> <span><?= e($me['name']) ?></span> <span class="lvl">Lv <?= $me['level'] ?></span></a>
    <div class="me-bars">
      <?= stat_bar($me['hp'], $me['maxhp'], 'hp', 'Health') ?>
      <?= stat_bar($me['energy'], $me['maxenergy'], 'energy', 'Energy') ?>
      <?= stat_bar($me['exp'], max(1, $me['reqxp']), 'xp', 'Experience') ?>
    </div>
    <div class="wallet">
      <span title="Silver"><?= icon('silver') ?> <?= number_format($me['silver']) ?></span>
      <span title="Gold"><?= icon('gold') ?> <?= number_format($me['gold']) ?></span>
      <span title="Dust"><?= icon('dust') ?> <?= number_format($me['dust']) ?></span>
    </div>
  </div>
  <button class="nav-toggle" type="button" aria-label="Menu" data-toggle-nav><?= icon('menu') ?></button>
  <?php else: ?>
  <nav class="guest-links"><a href="login.php" class="btn btn-ghost">Log in</a> <a href="register.php" class="btn">Create account</a></nav>
  <?php endif; ?>
</header>
<?php if ($me): ?>
<nav class="sidenav" id="sidenav">
  <?php $raidLive = (bool)raid_events_active(); foreach (nav_items() as [$href, $label, $ico]): ?>
  <a href="<?= e($href) ?>" class="<?= $current === $href ? 'active' : '' ?>"><?= icon($ico) ?><span><?= e($label) ?></span><?php if ($href === 'raid.php' && $raidLive): ?><span class="live-pill">Live</span><?php endif; ?></a>
  <?php endforeach; ?>
  <a href="logout.php" class="logout">Log out</a>
</nav>
<?php endif; ?>
<main class="content">
<?= flash_html() ?>
