<?php
require __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) redirect('index.php');

$error = null;
if (is_post()) {
    csrf_check();
    $error = register_player((string)($_POST['name'] ?? ''), (string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''));
    if ($error === null) {
        $p = player_by_name(trim((string)$_POST['name']));
        session_regenerate_id(true);
        $_SESSION['pid'] = (int)$p['pid'];
        flash('success', 'Welcome to tradeGame. A Bronze Sword and some potions are waiting in your inventory.');
        redirect('index.php');
    }
}
page_start('Create account');
?>
<div class="card form-narrow">
  <h1>Create a character</h1>
  <?php if ($error): ?><div class="flash flash-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="field"><label>Name (3–16 letters, numbers or _)</label><input type="text" name="name" required minlength="3" maxlength="16" pattern="[A-Za-z0-9_]{3,16}" value="<?= e($_POST['name'] ?? '') ?>" autocomplete="username"></div>
    <div class="field"><label>Email</label><input type="email" name="email" required value="<?= e($_POST['email'] ?? '') ?>" autocomplete="email"></div>
    <div class="field"><label>Password (8+ characters)</label><input type="password" name="password" required minlength="8" autocomplete="new-password"></div>
    <button class="btn btn-block">Create character</button>
  </form>
</div>
<?php page_end();
