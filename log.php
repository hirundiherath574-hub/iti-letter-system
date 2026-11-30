<?php require 'db.php'; require_login(); require 'lib_batch.php'; ensure_batch_cols($pdo);

// ---- Filters (all optional, kept in the URL) ----
$fb = isset($_GET['b']) ? (string)$_GET['b'] : 'all';          // 'all' | '__none' | batch name
$q  = trim($_GET['q'] ?? '');
$df = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '';
$dt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']   ?? '') ? $_GET['to']   : '';

$w = []; $p = [];
if ($fb === '__none')    $w[] = "(r.batch IS NULL OR r.batch='')";
elseif ($fb !== 'all')   { $w[] = "r.batch=?"; $p[] = $fb; }
if ($q !== '')  { $w[] = "(r.name LIKE ? OR l.ref_no LIKE ?)"; $p[] = '%'.$q.'%'; $p[] = '%'.$q.'%'; }
if ($df !== '') { $w[] = "l.printed_at >= ?"; $p[] = $df.' 00:00:00'; }
if ($dt !== '') { $w[] = "l.printed_at <= ?"; $p[] = $dt.' 23:59:59'; }

$s = $pdo->prepare("SELECT l.*, r.name, r.title, r.batch, r.archived, t.name AS tname, u.username
  FROM print_log l
  LEFT JOIN recipients r ON r.id=l.recipient_id
  LEFT JOIN templates t ON t.id=l.template_id
  LEFT JOIN users u ON u.id=l.user_id".($w ? ' WHERE '.implode(' AND ', $w) : '')."
  ORDER BY l.id DESC LIMIT 2000");
$s->execute($p);
$rows = $s->fetchAll();

// Batches that have print history (for the dropdown)
$bl = $pdo->query("SELECT r.batch, COUNT(*) AS c, MAX(l.printed_at) AS last
                   FROM print_log l JOIN recipients r ON r.id=l.recipient_id
                   WHERE r.batch<>'' GROUP BY r.batch ORDER BY last DESC")->fetchAll();
$noBatch = (int)$pdo->query("SELECT COUNT(*) FROM print_log l JOIN recipients r ON r.id=l.recipient_id WHERE r.batch IS NULL OR r.batch=''")->fetchColumn();

// ---- Group rows by batch (newest print first) ----
$groups = [];
foreach ($rows as $r) {
  if ($r['name'] === null && $r['batch'] === null) { $key = "\0deleted"; $label = '(deleted recipients)'; }
  elseif (trim((string)$r['batch']) === '')         { $key = "\0none";    $label = '(no batch)'; }
  else                                              { $key = $r['batch'];  $label = $r['batch']; }
  if (!isset($groups[$key])) $groups[$key] = ['label'=>$label, 'raw'=>$key[0]==="\0" ? null : $key, 'rows'=>[], 'people'=>[], 'days'=>[]];
  $groups[$key]['rows'][] = $r;
  $groups[$key]['people'][$r['recipient_id']] = 1;
  $day = substr((string)$r['printed_at'], 0, 10);
  $groups[$key]['days'][$day] = ($groups[$key]['days'][$day] ?? 0) + 1;
}
header_html('History'); ?>
<style>
  details.bg{border-bottom:1px solid var(--line)}
  details.bg:last-child{border-bottom:0}
  details.bg>summary{cursor:pointer;padding:14px 18px;display:flex;gap:10px 16px;align-items:center;flex-wrap:wrap;list-style:none}
  details.bg>summary::-webkit-details-marker{display:none}
  details.bg>summary:before{content:"\25B8";color:#14532d;font-size:16px}
  details.bg[open]>summary:before{content:"\25BE"}
  details.bg>summary:hover{background:#f6fbf8}
  .bg-name{font-weight:700;font-size:16px}
  .bg-meta{color:var(--mut);font-size:13px}
  .bg-body{padding:0 0 6px}
  tr.dayrow td{background:#f1f5f9;font-size:12px;font-weight:600;color:#475569;text-transform:uppercase;letter-spacing:.03em;padding:6px 14px}
</style>
<h1>Print history</h1>
<form method="get" class="card searchbar" style="flex-wrap:wrap;align-items:flex-end">
  <label style="margin:0">Batch
    <select name="b" onchange="this.form.submit()" style="min-width:260px">
      <option value="all"<?=$fb==='all'?' selected':''?>>All batches</option>
      <?php foreach ($bl as $b): ?><option value="<?=h($b['batch'])?>"<?=$fb===$b['batch']?' selected':''?>><?=h($b['batch'])?> (<?=(int)$b['c']?> letters)</option><?php endforeach; ?>
      <?php if ($noBatch): ?><option value="__none"<?=$fb==='__none'?' selected':''?>>No batch (<?=$noBatch?>)</option><?php endif; ?>
    </select></label>
  <label style="margin:0">Search <input name="q" placeholder="Name or ref no" value="<?=h($q)?>"></label>
  <label style="margin:0">From <input type="date" name="from" value="<?=h($df)?>"></label>
  <label style="margin:0">To <input type="date" name="to" value="<?=h($dt)?>"></label>
  <button>Apply</button>
  <?php if ($fb!=='all' || $q!=='' || $df!=='' || $dt!=='') echo '<a href="log.php">Reset</a>'; ?>
</form>

<div class="card flush">
<?php if (!$groups): ?>
  <p class="empty" style="padding:26px;text-align:center;color:var(--mut)"><?= ($fb!=='all'||$q!==''||$df!==''||$dt!=='') ? 'No printed letters match these filters.' : 'Nothing printed yet.' ?></p>
<?php endif; ?>
<?php $i = 0; foreach ($groups as $g): $i++;
  $n = count($g['rows']); $first = $g['rows'][$n-1]; $last = $g['rows'][0];
  $open = ($fb !== 'all') || $i === 1;
  $reprint = $g['raw'] !== null ? 'print_letters.php?'.http_build_query(['b'=>$g['raw'], 'archived'=>1]) : null; ?>
<details class="bg"<?=$open?' open':''?>>
  <summary>
    <span class="bg-name"><?=h($g['label'])?></span>
    <span class="badge b-green"><?=$n?> letter<?=$n===1?'':'s'?></span>
    <span class="bg-meta"><?=count($g['people'])?> people &middot; last printed <?=h(substr((string)$last['printed_at'],0,10))?> &middot; ref <?=h($first['ref_no'])?><?=$n>1 ? ' &rarr; '.h($last['ref_no']) : ''?></span>
    <?php if ($reprint): ?><a class="btnlink" href="<?=h($reprint)?>" onclick="event.stopPropagation()" style="margin-left:auto">Open in Print page</a><?php endif; ?>
  </summary>
  <div class="bg-body"><table>
    <tr><th>Ref no</th><th>Recipient</th><th>Template</th><th>Printed by</th><th>Printed at</th></tr>
    <?php $curDay = null; foreach ($g['rows'] as $r):
      $day = substr((string)$r['printed_at'], 0, 10);
      if ($day !== $curDay): $curDay = $day; ?>
      <tr class="dayrow"><td colspan="5"><?=h($day)?> &middot; <?=(int)$g['days'][$day]?> letter<?=$g['days'][$day]==1?'':'s'?></td></tr>
    <?php endif; ?>
    <tr>
      <td><?=h($r['ref_no'])?></td>
      <td><?= $r['name'] !== null ? h(trim($r['title'].' '.$r['name'])).(!empty($r['archived']) ? ' <span class="badge">archived</span>' : '') : '<span class="muted">(deleted recipient)</span>' ?></td>
      <td><?=h($r['tname'])?></td>
      <td><?=h($r['username'])?></td>
      <td class="muted"><?=h(substr((string)$r['printed_at'], 11, 5))?></td>
    </tr>
    <?php endforeach; ?>
  </table></div>
</details>
<?php endforeach; ?>
</div>
<?php if (count($rows) >= 2000) echo '<p class="hint">Showing the latest 2000 letters. Use the filters to narrow down.</p>'; ?>
<?php footer_html();