<?php require 'db.php'; require_login();
$u   = current_user();
$yr  = (int)date('Y');
$cRec  = (int)$pdo->query("SELECT COUNT(*) FROM recipients")->fetchColumn();
$cTpl  = (int)$pdo->query("SELECT COUNT(*) FROM templates")->fetchColumn();
$cMonth = (int)$pdo->query("SELECT COUNT(*) FROM print_log WHERE YEAR(printed_at)=$yr AND MONTH(printed_at)=".(int)date('n'))->fetchColumn();
$recent = [];
try {
  $recent = $pdo->query("SELECT p.printed_at, u.full_name, u.username
                         FROM print_log p LEFT JOIN users u ON u.id = p.user_id
                         ORDER BY p.printed_at DESC LIMIT 5")->fetchAll();
} catch (PDOException $e) { /* recent prints are optional */ }
header_html('Dashboard'); ?>
<style>
  .dash-actions { display:flex; flex-wrap:wrap; gap:12px; margin:8px 0 24px; }
  .dash-actions a { display:inline-block; padding:12px 20px; border-radius:10px; font-weight:600; text-decoration:none;
    border:1px solid #166534; color:#166534; background:#fff; }
  .dash-actions a.main { background:#14532d; color:#fff; border-color:#14532d; }
  .dash-actions a:hover { box-shadow:0 2px 8px rgba(0,0,0,.12); }
  .dash-start { background:#f0fdf4; border:1px solid #bbf7d0; border-radius:12px; padding:16px 20px; margin-bottom:24px; }
  .dash-recent { margin:0; padding:0; list-style:none; }
  .dash-recent li { padding:10px 0; border-bottom:1px solid #e5e7eb; display:flex; justify-content:space-between; gap:12px; }
  .dash-recent li:last-child { border-bottom:none; }
</style>
<h1>Dashboard</h1>
<p class="muted">Welcome, <?=h($u['full_name'] ?: $u['username'])?>.</p>

<div class="stats">
  <div class="stat"><b><?=$cRec?></b><span>Recipients</span></div>
  <div class="stat"><b><?=$cTpl?></b><span>Templates</span></div>
  <div class="stat"><b><?=$cMonth?></b><span>Letters printed this month</span></div>
</div>

<?php if ($cRec === 0): ?>
  <div class="dash-start"><b>Start here:</b> add your recipients one by one, or import many at once with a CSV file. Then print your letters.</div>
<?php endif; ?>

<h3>Quick actions</h3>
<div class="dash-actions">
  <a href="recipients.php#add">Add recipients</a>
  <a href="recipients.php#import">Import CSV</a>
  <?php if (is_admin()): ?><a href="templates.php">Letter templates</a><?php endif; ?>
  <a href="print_letters.php" class="main">Print letters</a>
</div>

<div class="card">
  <h3>Recent prints</h3>
  <?php if ($recent): ?>
    <ul class="dash-recent">
      <?php foreach ($recent as $r): ?>
        <li><span><?=h(date('d M Y, H:i', strtotime($r['printed_at'])))?></span>
            <span class="muted"><?=h($r['full_name'] ?: ($r['username'] ?: '-'))?></span></li>
      <?php endforeach; ?>
    </ul>
    <p><a href="log.php">View full history</a></p>
  <?php else: ?>
    <p class="muted">No letters printed yet.</p>
  <?php endif; ?>
</div>
<?php footer_html();