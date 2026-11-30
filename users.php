<?php require 'db.php'; require_admin();
$me = current_user()['id']; $msg=''; $err='';
function active_admins($pdo){ return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn(); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check(); $a = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0);
  if ($a==='add') {
    $un = strtolower(trim($_POST['username'] ?? '')); $fn = trim($_POST['full_name'] ?? '');
    $role = ($_POST['role'] ?? '')==='admin' ? 'admin' : 'staff'; $pw = (string)($_POST['password'] ?? '');
    if (!preg_match('/^[a-z0-9_.-]{3,50}$/', $un)) $err='Username: 3-50 letters, numbers, . _ -';
    elseif (strlen($pw) < 8) $err='Password must be at least 8 characters.';
    else {
      $ex = $pdo->prepare("SELECT 1 FROM users WHERE username=?"); $ex->execute([$un]);
      if ($ex->fetch()) $err='That username already exists.';
      else { $pdo->prepare("INSERT INTO users (username,full_name,password_hash,role) VALUES (?,?,?,?)")->execute([$un,$fn,password_hash($pw,PASSWORD_DEFAULT),$role]); $msg='User added.'; }
    }
  } elseif ($a==='reset') {
    $pw = (string)($_POST['password'] ?? '');
    if (strlen($pw) < 8) $err='New password must be at least 8 characters.';
    else { $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($pw,PASSWORD_DEFAULT),$id]);
           $pdo->prepare("DELETE FROM login_attempts WHERE username=(SELECT username FROM users WHERE id=?)")->execute([$id]); $msg='Password reset.'; }
  } elseif ($a==='toggle' || $a==='delete') {
    $t = $pdo->prepare("SELECT * FROM users WHERE id=?"); $t->execute([$id]); $tu = $t->fetch();
    if (!$tu) $err='User not found.';
    elseif ($id === $me) $err='You cannot disable or delete your own account.';
    elseif ($tu['role']==='admin' && $tu['active'] && active_admins($pdo) <= 1) $err='There must be at least one active admin.';
    elseif ($a==='toggle') { $pdo->prepare("UPDATE users SET active=1-active WHERE id=?")->execute([$id]); $msg='User updated.'; }
    else { $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$id]); $msg='User deleted.'; }
  }
}
$users = $pdo->query("SELECT * FROM users ORDER BY username")->fetchAll();
header_html('Users'); ?>
<h1>Users</h1>
<?php if ($msg) echo '<p class="ok">'.h($msg).'</p>'; if ($err) echo '<p class="err">'.h($err).'</p>'; ?>
<form method="post" class="card"><?=csrf_field()?><input type="hidden" name="action" value="add">
<h3>Add user</h3>
<div class="grid">
<label>Full name<input name="full_name"></label>
<label>Username*<input name="username" required autocomplete="off"></label>
<label>Password* (min 8)<input type="password" name="password" required autocomplete="new-password"></label>
<label>Role<select name="role"><option value="staff">Staff (print, recipients)</option><option value="admin">Admin (everything)</option></select></label>
</div><button class="primary">Add user</button></form>
<div class="card flush"><table><tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($users as $u): ?>
<tr><td><?=h($u['full_name'])?></td><td><?=h($u['username'])?></td>
<td><span class="badge <?=$u['role']==='admin'?'b-blue':''?>"><?=h($u['role'])?></span></td>
<td><span class="badge <?=$u['active']?'b-green':'b-red'?>"><?=$u['active']?'Active':'Disabled'?></span></td>
<td class="acts">
 <form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?=$u['id']?>">
   <input type="password" name="password" placeholder="New password" minlength="8" required autocomplete="new-password" style="width:150px"> <button class="sm">Reset</button></form>
 <?php if ((int)$u['id'] !== (int)$me): ?>
 <form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$u['id']?>"><button class="sm"><?=$u['active']?'Disable':'Enable'?></button></form>
 <form method="post" class="inline" onsubmit="return confirm('Delete this user?')"><?=csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$u['id']?>"><button class="sm danger">Delete</button></form>
 <?php endif; ?></td></tr>
<?php endforeach; ?></table></div>
<?php footer_html();
