<?php require 'db.php'; require_admin();
// Sinhala fix: repaya (ර් + consonant) needs a ZWJ in between, e.g. වාරිමාර්ග -> වාරිමාර්‍ග.
// Applied when saving (so the database holds correct text) and when showing text on this page.
if (!function_exists('sf')) {
  function sf($s) {
    return preg_replace('/(\x{0DBB}\x{0DCA})(?!\x{200D})(?=[\x{0D9A}-\x{0DC6}])/u', "$1\u{200D}", (string)$s);
  }
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  if (($_POST['action'] ?? '')==='delete') $pdo->prepare("DELETE FROM templates WHERE id=?")->execute([(int)$_POST['id']]);
  else {
    $f=[sf(trim($_POST['name'])),sf(trim($_POST['subject'])),sf($_POST['body'])];
    if (!empty($_POST['id'])) { $f[]=(int)$_POST['id']; $pdo->prepare("UPDATE templates SET name=?,subject=?,body=? WHERE id=?")->execute($f); }
    else $pdo->prepare("INSERT INTO templates (name,subject,body) VALUES (?,?,?)")->execute($f);
  }
  header('Location: templates.php'); exit;
}
$edit=null;
if (!empty($_GET['edit'])) { $s=$pdo->prepare("SELECT * FROM templates WHERE id=?"); $s->execute([(int)$_GET['edit']]); $edit=$s->fetch(); }
$tpls=$pdo->query("SELECT * FROM templates ORDER BY name")->fetchAll();
header_html('Templates'); ?>
<h1>Letter templates</h1>
<form method="post" class="card"><?=csrf_field()?><input type="hidden" name="id" value="<?=h($edit['id'] ?? '')?>">
<h3><?= $edit ? 'Edit template' : 'New template' ?></h3>
<label>Template name*<input name="name" required value="<?=h(sf($edit['name'] ?? ''))?>"></label>
<label>Subject (printed after "Sub -")<input name="subject" value="<?=h(sf($edit['subject'] ?? ''))?>"></label>
<label>Body*<textarea name="body" rows="12" required><?=h(sf($edit['body'] ?? ''))?></textarea></label>
<p class="hint">Write numbered points as lines starting with 1. 2. 3. Leave a blank line between paragraphs.<br>Placeholders: <code>{{title}} {{name}} {{organization}} {{address}} {{extra1}} {{extra2}} {{date}} {{ref_no}} {{programme_date}}</code><br><code>{{programme_date}}</code> is typed once on the Print page and is the same on every letter.</p>
<button class="primary">Save</button> <?php if($edit) echo '<a href="templates.php" class="btnlink">Cancel</a>'; ?></form>
<div class="card flush"><table><tr><th>Name</th><th>Subject</th><th></th></tr>
<?php foreach($tpls as $t): ?><tr><td><?=h(sf($t['name']))?></td><td class="muted"><?=h(sf($t['subject']))?></td>
<td class="acts"><a class="btnlink" href="?edit=<?=$t['id']?>">Edit</a>
<form method="post" class="inline" onsubmit="return confirm('Delete this template?')"><?=csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$t['id']?>"><button class="sm danger">Delete</button></form></td></tr>
<?php endforeach; ?></table></div>
<?php footer_html();