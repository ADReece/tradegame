<?php
require __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) redirect('index.php');

$error = null;
if (is_post()) {
    csrf_check();
    $p = login_player((string)($_POST['name'] ?? ''), (string)($_POST['pass'] ?? ''));
    if ($p) {
        session_regenerate_id(true);
        $_SESSION['pid'] = (int)$p['pid'];
        flash('success', 'Welcome back, ' . $p['name'] . '.');
        redirect('index.php');
    }
    $error = 'Wrong name or password.';
}
page_start('Log in');
?>
<div class="card form-narrow">
  <h1>Log in</h1>
  <?php if ($error): ?><div class="flash flash-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="field"><label>Name</label><input type="text" name="name" required autofocus autocomplete="username"></div>
    <div class="field"><label>Password</label><input type="password" name="pass" required autocomplete="current-password"></div>
    <button class="btn btn-block">Log in</button>
  </form>
  <p class="muted small" style="margin-top:12px">No character yet? <a href="register.php">Create one</a>.</p>
</div>
<?php page_end();
