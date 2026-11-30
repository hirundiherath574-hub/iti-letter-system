<?php require 'db.php';
// Creates the security tables and the first admin. Locks itself once a user exists.
if (users_ready($pdo)) { header('Location: login.php'); exit; }
$pdo->exec("CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL DEFAULT '',
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50), ip VARCHAR(45),
  attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX(username), INDEX(ip)
)");
try {
  if (!$pdo->query("SHOW COLUMNS FROM print_log LIKE 'user_id'")->fetch())
    $pdo->exec("ALTER TABLE print_log ADD COLUMN user_id INT NULL");
} catch (PDOException $e) { /* print_log missing: import schema.sql first */ }

$err = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  $un = strtolower(trim($_POST['username'] ?? ''));
  $fn = trim($_POST['full_name'] ?? '');
  $p1 = $_POST[''] ?? ''; $p2 = $_POST['password2'] ?? '';
  if (!preg_match('/^[a-z0-9_.-]{3,50}$/', $un)) $err = 'Username: 3-50 letters, numbers, . _ -';
  elseif (strlen($p1) < 8) $err = 'Password must be at least 8 characters.';
  elseif ($p1 !== $p2) $err = 'Passwords do not match.';
  else {
    $pdo->prepare("INSERT INTO users (username,full_name,password_hash,role) VALUES (?,?,?, 'admin')")
        ->execute([$un, $fn, _hash($p1, PASSWORD_DEFAULT)]);
    header('Location: login.php?created=1'); exit;
  }
}
header_html('First-time setup', false); ?>
<style>
  .pw-wrap { position: relative; display: block; }
  .pw-wrap input { width: 100%; padding-right: 46px; box-sizing: border-box; }
  .pw-toggle {
    position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
    display: flex; align-items: center; justify-content: center;
    width: 36px; height: 36px; padding: 0; margin: 0;
    background: none; border: none; border-radius: 8px; cursor: pointer;
    color: #6b7280; transition: color .15s, background .15s;
  }
  .pw-toggle:hover { color: #166534; background: #f0fdf4; }
  .pw-toggle:focus-visible { outline: 2px solid #166534; outline-offset: 1px; }
  .pw-toggle svg { width: 20px; height: 20px; display: block; pointer-events: none; }
</style>
<div class="auth-box"><div class="auth-card">
  <h1>First-time setup</h1>
  <p class="hint">Create the administrator account. This page locks itself after that.</p>
  <?php if ($err) echo '<p class="err">'.h($err).'</p>'; ?>
  <form method="post"><?=csrf_field()?>
    <label>Full name<input name="full_name" value="<?=h($_POST['full_name'] ?? '')?>"></label>
    <label>Username<input name="username" required autocomplete="username" value="<?=h($_POST['username'] ?? '')?>"></label>
    <label>Password (min 8 characters)
      <span class="pw-wrap">
        <input type="password" name="password" required minlength="8" autocomplete="new-password">
        <button type="button" class="pw-toggle" aria-label="Show password" title="Show password"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></button>
      </span>
    </label>
    <label>Confirm password
      <span class="pw-wrap">
        <input type="password" name="password2" required autocomplete="new-password">
        <button type="button" class="pw-toggle" aria-label="Show password" title="Show password"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg></button>
      </span>
    </label>
    <button class="primary wide">Create admin</button>
  </form>
</div></div>
<script>
(function () {
  var EYE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
  var EYE_OFF = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
  document.querySelectorAll('.pw-toggle').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      var input = btn.parentElement.querySelector('input');
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? EYE_OFF : EYE;
      var t = show ? 'Hide password' : 'Show password';
      btn.setAttribute('aria-label', t);
      btn.title = t;
    });
  });
})();
</script>
<?php footer_html();