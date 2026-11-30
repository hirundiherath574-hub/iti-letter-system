<?php require 'db.php'; require_login();
$msg=''; $err='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  $s = $pdo->prepare("SELECT password_hash FROM users WHERE id=?"); $s->execute([current_user()['id']]); $row = $s->fetch();
  $cur = (string)($_POST['current'] ?? ''); $n1 = (string)($_POST['new'] ?? ''); $n2 = (string)($_POST['new2'] ?? '');
  if (!$row || !password_verify($cur, $row['password_hash'])) $err = 'Current password is incorrect.';
  elseif (strlen($n1) < 8) $err = 'New password must be at least 8 characters.';
  elseif ($n1 !== $n2) $err = 'New passwords do not match.';
  else {
    $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($n1, PASSWORD_DEFAULT), current_user()['id']]);
    session_regenerate_id(true); $msg = 'Password changed.';
  }
}
header_html('Change password'); ?>
<h1>Change password</h1>
<div class="card narrow">
<?php if ($msg) echo '<p class="ok">'.h($msg).'</p>'; if ($err) echo '<p class="err">'.h($err).'</p>'; ?>
<form method="post"><?=csrf_field()?>
  <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
  <label>New password (min 8 characters)<input type="password" name="new" required autocomplete="new-password"></label>
  <label>Confirm new password<input type="password" name="new2" required autocomplete="new-password"></label>
  <button class="primary">Change password</button>
</form></div>
<?php footer_html();
