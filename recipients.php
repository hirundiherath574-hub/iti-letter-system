<?php require 'db.php'; require_login(); require 'lib_batch.php'; ensure_batch_cols($pdo);
// "a, b\nc" -> "a\nb\nc"  (commas and blank lines removed, one item per line)
function clean_addr($a){
  $out = [];
  foreach (preg_split('/[,\r\n]+/', (string)$a) as $p) { $p = trim($p); if ($p !== '') $out[] = $p; }
  return implode("\n", $out);
}
// Same person = same title + name + address (ignoring case / spacing)
function dup_key($title,$name,$addr){ return mb_strtolower(trim((string)$title).'|'.trim((string)$name).'|'.str_replace("\n",'/',clean_addr($addr))); }
// Filters (kept in the URL so you land back on the same list after an action)
function back_url(){
  $q = array_filter(['b'=>$_POST['back_b'] ?? '', 'q'=>$_POST['back_q'] ?? '', 'archived'=>$_POST['back_a'] ?? ''], 'strlen');
  return 'recipients.php'.($q ? '?'.http_build_query($q) : '');
}
$fb = $_GET['b'] ?? 'all';                       // 'all' | '__none' | batch name
$fq = trim($_GET['q'] ?? '');
$fa = !empty($_GET['archived']);
$msg=''; $err=''; $now = date('Y-m-d H:i:s');
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  $a = $_POST['action'] ?? '';
  if ($a==='save') {
    if (trim($_POST['name'] ?? '')==='') $err='Name is required.';
    else {
      $f = array_map(fn($k)=>trim((string)($_POST[$k] ?? '')), ['title','name','organization','address','extra1','extra2','batch']);
      $f[3] = clean_addr($f[3]);   // save the address clean: one item per line, no commas
      if (!empty($_POST['id'])) { $f[]=(int)$_POST['id'];
        $pdo->prepare("UPDATE recipients SET title=?,name=?,organization=?,address=?,extra1=?,extra2=?,batch=? WHERE id=?")->execute($f);
      } else { $f[]=$now;
        $pdo->prepare("INSERT INTO recipients (title,name,organization,address,extra1,extra2,batch,imported_at) VALUES (?,?,?,?,?,?,?,?)")->execute($f);
      }
      header('Location: recipients.php?saved=1'); exit;
    }
  } elseif ($a==='delete') {
    if (!is_admin()) { http_response_code(403); die('Only an admin can delete recipients.'); }
    $pdo->prepare("DELETE FROM recipients WHERE id=?")->execute([(int)$_POST['id']]);
    header('Location: '.back_url()); exit;
  } elseif ($a==='toggle') {
    $pdo->prepare("UPDATE recipients SET archived=1-archived WHERE id=?")->execute([(int)$_POST['id']]);
    header('Location: '.back_url()); exit;
  } elseif ($a==='batch_archive' || $a==='batch_restore') {
    $bn = (string)($_POST['batch'] ?? '');
    if ($bn !== '') $pdo->prepare("UPDATE recipients SET archived=? WHERE batch=?")->execute([$a==='batch_archive'?1:0, $bn]);
    header('Location: '.($a==='batch_archive' ? 'recipients.php' : back_url())); exit;
  } elseif ($a==='batch_delete') {
    if (!is_admin()) { http_response_code(403); die('Only an admin can delete a batch.'); }
    $bn = (string)($_POST['batch'] ?? '');
    if ($bn !== '') $pdo->prepare("DELETE FROM recipients WHERE batch=?")->execute([$bn]);
    header('Location: recipients.php'); exit;
  } elseif ($a==='dedupe') {
    if (!is_admin()) { http_response_code(403); die('Only an admin can merge duplicates.'); }
    $rows = $pdo->query("SELECT id,title,name,address,last_printed FROM recipients ORDER BY id")->fetchAll();
    $groups = []; foreach ($rows as $r) $groups[dup_key($r['title'],$r['name'],$r['address'])][] = $r;
    $merged = 0;
    foreach ($groups as $g) { if (count($g) < 2) continue;
      $keep = end($g); $lp = null; $others = [];                      // keep the newest entry
      foreach ($g as $r) { if (!empty($r['last_printed']) && ($lp===null || $r['last_printed']>$lp)) $lp=$r['last_printed']; if ($r['id']!=$keep['id']) $others[]=(int)$r['id']; }
      foreach ($others as $oid) {
        try { $pdo->prepare("UPDATE print_log SET recipient_id=? WHERE recipient_id=?")->execute([(int)$keep['id'],$oid]); } catch (Throwable $e) {}   // keep print history
        $pdo->prepare("DELETE FROM recipients WHERE id=?")->execute([$oid]); $merged++;
      }
      if ($lp !== null) $pdo->prepare("UPDATE recipients SET last_printed=? WHERE id=?")->execute([$lp,(int)$keep['id']]);
    }
    header('Location: recipients.php?merged='.$merged); exit;
  } elseif ($a==='csv') {
    if (is_uploaded_file($_FILES['csv']['tmp_name'] ?? '') && ($_FILES['csv']['size'] ?? 0) < 2*1024*1024) {
      $batch = trim((string)($_POST['batch'] ?? '')); if ($batch==='') $batch = 'Import '.date('Y-m-d H:i');
      $mode = in_array($_POST['dup'] ?? '', ['update','skip','new'], true) ? $_POST['dup'] : 'update';
      $existing = []; foreach ($pdo->query("SELECT id,title,name,address FROM recipients ORDER BY id")->fetchAll() as $r) $existing[dup_key($r['title'],$r['name'],$r['address'])] = (int)$r['id'];
      $fh = fopen($_FILES['csv']['tmp_name'],'r'); $rowNo=0; $n=0; $upd=0; $dups=0; $skipped=0;
      // Header names (lower case, letters/digits only) -> field. Columns are found by their header name,
      // so an empty first column or a different column order in the file does not matter.
      $alias = ['title'=>'title','mrsormr'=>'title','mrormrs'=>'title','salutation'=>'title',
                'name'=>'name','fullname'=>'name',
                'designation'=>'designation','organization'=>'designation','organisation'=>'designation',
                'address'=>'address','officeaddress'=>'address','officialaddress'=>'address',
                'extra1'=>'extra1','extra2'=>'extra2'];
      $layout = null;   // 'map' = columns found by header names; 'pos' = by position (file without a usable header)
      $map = []; $three = false; $off = 0;
      $st  = $pdo->prepare("INSERT INTO recipients (title,name,organization,address,extra1,extra2,batch,imported_at) VALUES (?,?,?,?,?,?,?,?)");
      $stu = $pdo->prepare("UPDATE recipients SET organization=?,extra1=?,extra2=?,batch=?,imported_at=?,archived=0 WHERE id=?");
      while (($row=fgetcsv($fh))!==false) {
        $rowNo++;
        if ($rowNo===1) $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)($row[0] ?? ''));   // strip Excel's BOM
        $row = array_map(fn($v)=>trim((string)$v), $row);
        if (!array_filter($row, 'strlen')) continue;                      // completely blank row
        if ($layout === null) {   // work out the file layout from the header row (or, with no header, from the first data row)
          $found = [];
          foreach ($row as $i=>$cell) {
            $c = strtolower(preg_replace('/[^a-z0-9]/i','',$cell));
            // any header that contains the word "address" (Official Address, Postal Address ...) is the address column
            if (!isset($alias[$c]) && $c !== '' && strpos($c,'address') !== false) $alias[$c] = 'address';
            if (isset($alias[$c]) && !isset($found[$alias[$c]])) $found[$alias[$c]] = $i;
          }
          if (isset($found['name'])) { $map = $found; $layout = 'map'; continue; }   // header names recognised
          $ai = null; foreach ($row as $i=>$cell) if (preg_match('/^(office\s*|official\s*)?address$/i', $cell)) $ai = $i;
          if ($ai !== null) {                                              // header with an address column but no "name" header: go by position
            $off = 0; while ($off < count($row) && $row[$off]==='') $off++;
            $three = (($ai - $off) <= 2); $layout = 'pos'; continue;
          }
          if (count(array_filter($row, 'strlen')) < 2) continue;           // title row / stray text
          $off = 0; while ($off < count($row) && $row[$off]==='') $off++;  // no header: first data row decides
          $t = array_slice($row, $off); while ($t && end($t)==='') array_pop($t);
          $three = (count($t) <= 3); $layout = 'pos';
        }
        if ($layout === 'map') {
          $g = fn($k) => isset($map[$k]) ? ($row[$map[$k]] ?? '') : '';
          $row = [$g('title'), $g('name'), $g('designation'), $g('address'), $g('extra1'), $g('extra2')];
          $split = !isset($map['designation']);
        } else {
          if ($off) $row = array_slice($row, $off);                        // ignore empty leading column(s)
          if ($three) { $row = [$row[0] ?? '', $row[1] ?? '', '', $row[2] ?? '', '', '']; $split = true; }   // title, name, (no designation), address
          else $split = false;
        }
        // No designation column: "B. Mohammed Fiham, Technical Aide" -> name + designation (text after the last comma)
        if ($split && $row[2]==='' && ($p = strrpos($row[1], ',')) !== false && trim(substr($row[1], $p+1)) !== '') {
          $row[2] = trim(substr($row[1], $p+1));
          $row[1] = trim(substr($row[1], 0, $p));
        }
        $row = array_pad($row,6,''); if (trim($row[1])==='' || strcasecmp(trim($row[1]),'name')===0) continue;
        $row = array_slice($row,0,6);
        $row[3] = clean_addr($row[3]);
        // address is optional (rows without an address are imported too)
        $k = dup_key($row[0],$row[1],$row[3]);
        if ($mode!=='new' && isset($existing[$k])) {
          if ($mode==='update') { $stu->execute([$row[2],$row[4],$row[5],$batch,$now,$existing[$k]]); $upd++; } else $dups++;
          continue;
        }
        $st->execute(array_merge($row, [$batch, $now])); $n++;
        $existing[$k] = (int)$pdo->lastInsertId();
      }
      fclose($fh);
      header('Location: recipients.php?b='.urlencode($batch).'&imported='.$n.'&updated='.$upd.'&dups='.$dups.'&skipped='.$skipped); exit;
    } else $err='Please choose a CSV file (max 2 MB).';
  }
}
if (!empty($_GET['saved'])) $msg='Recipient saved.';
if (isset($_GET['imported'])) {
  $msg = (int)$_GET['imported'].' new recipient(s) imported into batch "'.$fb.'".';
  if ((int)($_GET['updated'] ?? 0)) $msg .= ' '.(int)$_GET['updated'].' already existed and were moved into this batch (details updated).';
  if ((int)($_GET['dups'] ?? 0))    $msg .= ' '.(int)$_GET['dups'].' already existed and were skipped.';
  if ((int)($_GET['skipped'] ?? 0)) $msg .= ' '.(int)$_GET['skipped'].' row(s) skipped (no address).';
}
if (isset($_GET['merged'])) $msg = (int)$_GET['merged'].' duplicate entr'.((int)$_GET['merged']===1?'y':'ies').' merged.';
$edit = null;
if (!empty($_GET['edit'])) { $s=$pdo->prepare("SELECT * FROM recipients WHERE id=?"); $s->execute([(int)$_GET['edit']]); $edit=$s->fetch(); }

// batches for the dropdown (newest first)
$batches = $pdo->query("SELECT batch, COUNT(*) AS c, SUM(CASE WHEN archived=0 THEN 1 ELSE 0 END) AS active, MAX(imported_at) AS latest
                        FROM recipients WHERE batch<>'' GROUP BY batch ORDER BY latest DESC, batch")->fetchAll();
$noBatchCount = (int)$pdo->query("SELECT COUNT(*) FROM recipients WHERE batch=''")->fetchColumn();

$w=[]; $p=[];
if ($fb==='__none') $w[]="batch=''"; elseif ($fb!=='all') { $w[]="batch=?"; $p[]=$fb; }
if ($fq!=='') { $w[]="(name LIKE ? OR organization LIKE ?)"; $p[]='%'.$fq.'%'; $p[]='%'.$fq.'%'; }
if (!$fa) $w[]="archived=0";
$s=$pdo->prepare("SELECT * FROM recipients".($w?' WHERE '.implode(' AND ',$w):'')." ORDER BY name"); $s->execute($p);
$recs=$s->fetchAll();
$batchNames = array_column($batches,'batch');
$dupCount = 0; { $seen = []; foreach ($pdo->query("SELECT title,name,address FROM recipients")->fetchAll() as $r) { $k = dup_key($r['title'],$r['name'],$r['address']); if (isset($seen[$k])) $dupCount++; else $seen[$k]=1; } }

// link that downloads every person in the current list as their OWN PDF (one ZIP), using the same filters
$zipQuery = ['all'=>1];
if ($fb!=='all') $zipQuery['b'] = $fb;
if ($fq!=='')    $zipQuery['q'] = $fq;
if ($fa)         $zipQuery['archived'] = 1;
$zipUrl = 'download.php?'.http_build_query($zipQuery);

header_html('Recipients'); ?>
<h1>Recipients</h1>
<?php if($msg) echo '<p class="ok">'.h($msg).'</p>'; if($err) echo '<p class="err">'.h($err).'</p>'; ?>
<?php if ($dupCount > 0 && is_admin()): ?>
<div class="warn" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
  <span><b><?=$dupCount?></b> duplicate entr<?=$dupCount===1?'y':'ies'?> found (same title, name and address).</span>
  <form method="post" class="inline" onsubmit="return confirm('Merge duplicates? One entry per person is kept (the newest); print history is kept.')"><?=csrf_field()?><input type="hidden" name="action" value="dedupe"><button class="sm">Merge duplicates</button></form>
</div>
<?php endif; ?>
<form method="post" class="card" id="add"><?=csrf_field()?><input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?=h($edit['id'] ?? '')?>">
<h3><?= $edit ? 'Edit recipient' : 'Add recipient' ?></h3>
<div class="grid">
<label>Title*<input name="title" list="titles" required value="<?=h($edit['title'] ?? '')?>">
<datalist id="titles"><option>Mr.</option><option>Mrs.</option><option>Miss</option><option>Ms.</option><option>Dr.</option><option>Eng.</option><option>Rev.</option><option>Prof.</option></datalist></label>
<label>Name*<input name="name" required value="<?=h($edit['name'] ?? '')?>"></label>
<label>Designation<input name="organization" placeholder="e.g. Store Assistant" value="<?=h($edit['organization'] ?? '')?>"></label>
<label>Batch / group <span class="hint">(optional)</span><input name="batch" list="batchlist" placeholder="e.g. Store Mgmt Training - Sept 2026" value="<?=h($edit['batch'] ?? ($fb!=='all'&&$fb!=='__none' ? $fb : ''))?>"></label>
<label>Extra 1 (e.g. programme date)<input name="extra1" value="<?=h($edit['extra1'] ?? '')?>"></label>
<label>Extra 2 (e.g. details)<input name="extra2" value="<?=h($edit['extra2'] ?? '')?>"></label>
</div>
<datalist id="batchlist"><?php foreach($batchNames as $bn) echo '<option value="'.h($bn).'">'; ?></datalist>
<label>Address <span class="hint">(optional; one item per line, or separate with commas; printed line by line without commas)</span><textarea name="address" rows="4"><?=h(clean_addr($edit['address'] ?? ''))?></textarea></label>
<button class="primary">Save</button> <?php if($edit) echo '<a href="recipients.php" class="btnlink">Cancel</a>'; ?>
</form>
<form method="post" enctype="multipart/form-data" class="card" id="import"><?=csrf_field()?><input type="hidden" name="action" value="csv">
<h3>Bulk import (CSV)</h3>
<p class="hint">Put a header row in the file and the columns are found by their names (any order; empty columns are ignored):
<code>title</code> (or <code>Mrs or Mr</code>), <code>name</code>, <code>designation</code>, <code>address</code> (or <code>Office Address</code> / <code>Official Address</code>), <code>extra1</code>, <code>extra2</code>. Name is required; address is optional.<br>
If there is no designation column, a name written as <code>Name, Designation</code> is split automatically.<br>
Without a header row the order is <code>title, name, designation, address, extra1, extra2</code>, or only 3 columns: <code>title, name, address</code>.</p>
<label>Batch name <span class="hint">(every person in this file is tagged with it, so you can find them later; leave blank to use the date and time)</span>
<input name="batch" placeholder="e.g. Store Mgmt Training - Sept 2026"></label>
<label>If a person is already in the system
<select name="dup">
  <option value="update">Update them and move them into this batch (recommended)</option>
  <option value="skip">Skip them (leave as they are)</option>
  <option value="new">Add them again as a new entry</option>
</select></label>
<input type="file" name="csv" accept=".csv" required> <button>Import</button></form>

<form method="get" class="card searchbar" style="flex-wrap:wrap">
  <label style="margin:0">Batch
    <select name="b" onchange="this.form.submit()" style="min-width:260px">
      <option value="all"<?=$fb==='all'?' selected':''?>>All batches</option>
      <?php foreach($batches as $b): ?><option value="<?=h($b['batch'])?>"<?=$fb===$b['batch']?' selected':''?>><?=h($b['batch'])?> (<?=(int)$b['active']?>)</option><?php endforeach; ?>
      <?php if($noBatchCount): ?><option value="__none"<?=$fb==='__none'?' selected':''?>>No batch (<?=$noBatchCount?>)</option><?php endif; ?>
    </select></label>
  <label style="margin:0">Search <input name="q" placeholder="Name or designation" value="<?=h($fq)?>"></label>
  <label class="chk" style="margin:0"><input type="checkbox" name="archived" value="1" <?=$fa?'checked':''?> onchange="this.form.submit()"> Show archived</label>
  <button>Apply</button>
  <?php if($fb!=='all' || $fq!=='' || $fa) echo '<a href="recipients.php">Clear</a>'; ?>
  <?php if ($recs): ?><a class="btnlink" href="<?=h($zipUrl)?>" title="Each person gets their own PDF, all packed in one ZIP">Download these <?=count($recs)?> as separate PDFs (ZIP)</a><?php endif; ?>
</form>
<?php if ($fb!=='all' && $fb!=='__none'): ?>
<div class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
  <b>Batch: <?=h($fb)?></b> <span class="muted"><?=count($recs)?> shown</span>
  <form method="post" class="inline" onsubmit="return confirm('Archive the whole batch? It will be hidden from the lists (not deleted).')"><?=csrf_field()?><input type="hidden" name="action" value="batch_archive"><input type="hidden" name="batch" value="<?=h($fb)?>"><button class="sm">Archive this batch</button></form>
  <form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="batch_restore"><input type="hidden" name="batch" value="<?=h($fb)?>"><input type="hidden" name="back_b" value="<?=h($fb)?>"><button class="sm">Restore this batch</button></form>
  <?php if (is_admin()): ?><form method="post" class="inline" onsubmit="return confirm('DELETE every person in this batch? This cannot be undone.')"><?=csrf_field()?><input type="hidden" name="action" value="batch_delete"><input type="hidden" name="batch" value="<?=h($fb)?>"><button class="sm danger">Delete this batch</button></form><?php endif; ?>
</div>
<?php endif; ?>

<div class="card flush"><table><tr><th>Name</th><th>Designation</th><th>Address</th><th>Batch</th><th>Last printed</th><th></th></tr>
<?php foreach($recs as $r): $arch=!empty($r['archived']); ?>
<tr<?=$arch?' style="opacity:.55"':''?>><td><?=h(trim($r['title'].' '.$r['name']))?><?=$arch?' <span class="badge">archived</span>':''?></td><td><?=h($r['organization'])?></td><td class="muted"><?=nl2br(h(clean_addr($r['address'])))?></td>
<td class="muted"><?=h($r['batch'] ?? '')?></td><td class="muted"><?=!empty($r['last_printed']) ? h(substr($r['last_printed'],0,10)) : '&ndash;'?></td>
<td class="acts">
<a class="btnlink" href="download.php?id=<?=$r['id']?>&amp;view=1" target="_blank" title="Open this person's letter as a PDF, then print it">Print</a>
<a class="btnlink" href="download.php?id=<?=$r['id']?>" title="Download this person's letter as its own PDF">PDF</a>
<a class="btnlink" href="?edit=<?=$r['id']?>#add">Edit</a>
<form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="back_b" value="<?=h($fb)?>"><input type="hidden" name="back_q" value="<?=h($fq)?>"><input type="hidden" name="back_a" value="<?=$fa?1:''?>"><button class="sm"><?=$arch?'Restore':'Archive'?></button></form>
<?php if (is_admin()): ?><form method="post" class="inline" onsubmit="return confirm('Delete this recipient?')"><?=csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="back_b" value="<?=h($fb)?>"><input type="hidden" name="back_q" value="<?=h($fq)?>"><input type="hidden" name="back_a" value="<?=$fa?1:''?>"><button class="sm danger">Delete</button></form><?php endif; ?></td></tr>
<?php endforeach; if(!$recs) echo '<tr><td colspan="6" class="empty">No recipients here.</td></tr>'; ?></table></div>
<?php footer_html();