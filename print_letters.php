<?php require 'db.php'; require_login();
// Print page: filter recipients, set letter details, select recipients, then POST to print.php

function pick($row, $keys){ foreach ($keys as $k) if (array_key_exists($k, $row)) return $row[$k]; return null; }
function tpl_label($t){ foreach (['name','title','template_name'] as $k) if (!empty($t[$k])) return $t[$k]; return 'Template #'.$t['id']; }
function addr_lines($txt){ $o=[]; foreach (preg_split('/[,\r\n]+/', (string)$txt) as $p){ $p=trim($p); if($p!=='') $o[]=$p; } return $o; }

$templates = $pdo->query("SELECT * FROM templates ORDER BY id")->fetchAll();
$all       = $pdo->query("SELECT * FROM recipients ORDER BY name")->fetchAll();

// Column names differ between installs, so look for the usual ones
$BATCH_KEYS   = ['batch','batch_name','import_batch','batch_label'];
$ARCHIVE_KEYS = ['archived','is_archived'];
$PRINTED_KEYS = ['last_printed','last_printed_at','printed_at'];

// Filters (GET)
$fb  = trim($_GET['b'] ?? '');
$fq  = trim($_GET['q'] ?? '');
// First visit (form not submitted yet): "Not printed yet" is ON by default
$fnp = isset($_GET['f']) ? !empty($_GET['np']) : true;
$far = !empty($_GET['ar']);

// Batch list with counts
$batches = [];
foreach ($all as $r) {
  if (!$far && pick($r,$ARCHIVE_KEYS)) continue;
  $b = (string)pick($r,$BATCH_KEYS);
  if ($b === '') continue;
  if (!isset($batches[$b])) $batches[$b] = ['n'=>0,'np'=>0];
  $batches[$b]['n']++;
  if (!pick($r,$PRINTED_KEYS)) $batches[$b]['np']++;
}

// Apply filters
$rows = [];
foreach ($all as $r) {
  if (!$far && pick($r,$ARCHIVE_KEYS)) continue;
  if ($fb !== '' && (string)pick($r,$BATCH_KEYS) !== $fb) continue;
  if ($fnp && pick($r,$PRINTED_KEYS)) continue;
  if ($fq !== '') {
    $hay = mb_strtolower(($r['title'] ?? '').' '.($r['name'] ?? '').' '.($r['organization'] ?? ''));
    if (mb_strpos($hay, mb_strtolower($fq)) === false) continue;
  }
  $rows[] = $r;
}
$defaultTpl = $templates[0] ?? null;
header_html('Print letters');
?>
<style>
.pl{--g:#0f5c3a;--g2:#e8f5ee;--line:#e3e8e5;--mut:#6b7570;--ink:#1d2421;padding-bottom:20px}
.pl *{box-sizing:border-box}
.pl .top{margin:4px 0 22px}
.pl .top h1{margin:0 0 4px}
.pl .top p{margin:0;color:var(--mut);font-size:15px}

.pl .card{background:#fff;border:1px solid var(--line);border-radius:14px;margin-bottom:22px;box-shadow:0 1px 2px rgba(0,0,0,.04);overflow:hidden}
.pl .ch{display:flex;align-items:center;gap:12px;padding:18px 24px;border-bottom:1px solid var(--line);background:#fbfcfb}
.pl .ch h2{margin:0;font-size:19px}
.pl .ch .sub{color:var(--mut);font-size:14px;font-weight:400}
.pl .ch .right{margin-left:auto;display:flex;align-items:center;gap:10px}
.pl .num{display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--g);color:#fff;align-items:center;justify-content:center;font-weight:700;font-size:15px;flex:none}
.pl .cb{padding:22px 24px}

.pl .sec{margin-bottom:26px}
.pl .sec:last-child{margin-bottom:0}
.pl .st{font-size:12.5px;letter-spacing:.07em;text-transform:uppercase;color:var(--g);font-weight:700;margin:0 0 12px;display:flex;align-items:center;gap:10px}
.pl .st:after{content:"";flex:1;height:1px;background:var(--line)}

.pl .row{display:grid;gap:18px}
.pl .c2{grid-template-columns:1fr 1fr}
.pl .c3{grid-template-columns:1.4fr 1fr 1fr}
.pl label.l{display:block;font-size:14px;font-weight:600;margin:0 0 6px;color:var(--ink)}
.pl label.l em{font-weight:400;font-style:normal;color:var(--mut)}
.pl input[type=text],.pl input[type=date],.pl input[type=month],.pl input[type=number],.pl select,.pl textarea{width:100%;padding:10px 12px;border:1px solid #cdd5d1;border-radius:9px;font:inherit;background:#fff;color:var(--ink);transition:border-color .15s,box-shadow .15s}
.pl input:focus,.pl select:focus,.pl textarea:focus{outline:0;border-color:var(--g);box-shadow:0 0 0 3px rgba(15,92,58,.15)}
.pl textarea{resize:vertical;min-height:70px;line-height:1.45}
.pl .hint{font-size:13px;color:var(--mut);margin:6px 0 0}

/* segmented control for ref mode */
.pl .seg{display:inline-flex;border:1px solid #cdd5d1;border-radius:9px;overflow:hidden}
.pl .seg label{margin:0;cursor:pointer}
.pl .seg input{position:absolute;opacity:0;pointer-events:none}
.pl .seg span{display:block;padding:10px 16px;font-size:14.5px;background:#fff;border-right:1px solid #cdd5d1}
.pl .seg label:last-child span{border-right:0}
.pl .seg input:checked+span{background:var(--g);color:#fff}
.pl .chip{display:inline-block;background:var(--g2);color:var(--g);padding:7px 12px;border-radius:8px;font-size:14px;font-weight:600;margin-top:10px}

.pl .tog{display:flex;align-items:center;gap:10px;font-size:15px;cursor:pointer}
.pl input[type=checkbox]{width:18px;height:18px;accent-color:var(--g);cursor:pointer}

/* filter card */
.pl .filters{display:grid;grid-template-columns:minmax(240px,1.5fr) minmax(200px,1fr) auto auto;gap:16px 20px;align-items:end;padding:20px 24px}
.pl .filters .opts{display:flex;gap:22px;align-items:center;height:42px}
.pl .filters .opts .tog{font-weight:400;white-space:nowrap;margin:0}
.pl .filters .acts{display:flex;gap:16px;align-items:center;height:42px}
.pl .filters .acts .btn{height:42px;padding:0 24px;background:var(--g);border-color:var(--g);color:#fff;font-weight:600}
.pl .filters .acts .btn:hover{background:#0b4a2f}
.pl .filters input[type=text],.pl .filters select{height:42px}
@media(max-width:1100px){.pl .filters{grid-template-columns:1fr 1fr}.pl .filters .opts,.pl .filters .acts{grid-column:1/-1;height:auto}}
@media(max-width:600px){.pl .filters{grid-template-columns:1fr}.pl .filters .opts{flex-wrap:wrap}}
.pl .btn{border:1px solid #cdd5d1;background:#fff;padding:10px 20px;border-radius:9px;font:inherit;cursor:pointer;color:var(--ink)}
.pl .btn:hover{background:#f3f6f4}
.pl .btn.go{background:var(--g);border-color:var(--g);color:#fff;font-size:16px;font-weight:600;padding:12px 30px}
.pl .btn.go:hover{background:#0b4a2f}
.pl .reset{color:var(--mut)}

/* table */
.pl .tw{overflow-x:auto}
.pl table{width:100%;border-collapse:collapse;min-width:820px}
.pl th{background:#f3f8f5;text-align:left;font-size:12.5px;letter-spacing:.06em;text-transform:uppercase;color:#3d4a43;padding:13px 14px;white-space:nowrap}
.pl td{padding:14px;border-top:1px solid #edf0ee;vertical-align:top;font-size:15px}
.pl tbody tr{cursor:pointer;transition:background .1s}
.pl tbody tr:hover{background:#f8fbf9}
.pl tbody tr.sel{background:#f0f9f4}
.pl td.nm{font-weight:600}
.pl td .ds{color:#3d4a43}
.pl td.ad div{line-height:1.5;color:#3d4a43}
.pl .bd{display:inline-block;font-size:12.5px;color:var(--mut);background:#f1f3f2;padding:3px 9px;border-radius:6px;white-space:nowrap}
.pl .pill{display:inline-block;font-size:12.5px;font-weight:600;padding:3px 10px;border-radius:99px;white-space:nowrap}
.pl .pill.no{background:#fff4e0;color:#9a5b00}
.pl .pill.yes{background:var(--g2);color:var(--g)}
.pl .empty{padding:40px;text-align:center;color:var(--mut)}

/* sticky action bar */
.pl .bar{position:sticky;bottom:12px;z-index:5;background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 20px;display:flex;align-items:center;gap:16px;box-shadow:0 6px 24px rgba(0,0,0,.12)}
.pl .bar .sum{font-size:15px}
.pl .bar .sum b{font-size:20px;color:var(--g)}
.pl .bar .sp{margin-left:auto}

@media(max-width:800px){
  .pl .c2,.pl .c3{grid-template-columns:1fr}
  .pl .cb,.pl .ch,.pl .filters{padding-left:16px;padding-right:16px}
}
</style>

<div class="pl">
<div class="top">
  <h1>Print letters</h1>
  <p>Set up the letter, choose who it goes to, then preview and print.</p>
</div>

<!-- Filters -->
<form method="get" class="card filters" id="ff" autocomplete="off">
  <input type="hidden" name="f" value="1">
  <div><label class="l">Batch</label>
    <select name="b">
      <option value="">All batches</option>
      <?php foreach ($batches as $b=>$c): ?>
        <option value="<?=h($b)?>" <?= $b===$fb ? 'selected' : '' ?>><?=h($b)?> &mdash; <?=$c['n']?> people, <?=$c['np']?> not printed</option>
      <?php endforeach; ?>
    </select></div>
  <div><label class="l">Search</label><input type="text" name="q" value="<?=h($fq)?>" placeholder="Name or designation"></div>
  <div class="opts">
    <label class="tog"><input type="checkbox" name="np" value="1" <?= $fnp?'checked':'' ?>> Not printed yet</label>
    <label class="tog"><input type="checkbox" name="ar" value="1" <?= $far?'checked':'' ?>> Include archived</label>
  </div>
  <div class="acts">
    <button class="btn" type="submit">Apply</button>
    <a class="reset" href="print_letters.php">Reset</a>
  </div>
</form>

<form method="post" action="print.php" id="pf">
  <?=csrf_field()?>
  <input type="hidden" name="date_mode" value="full">

  <!-- 1. Letter details -->
  <div class="card">
    <div class="ch"><span class="num">1</span><h2>Letter details</h2></div>
    <div class="cb">

      <div class="sec">
        <div class="st">Letter</div>
        <div class="row c2" style="margin-bottom:18px">
          <div><label class="l">Letter template</label>
            <select name="template_id" id="tpl" required>
              <?php foreach ($templates as $t): ?>
                <option value="<?=(int)$t['id']?>" data-subject="<?=h($t['subject'] ?? '')?>"><?=h(tpl_label($t))?></option>
              <?php endforeach; ?>
            </select></div>
          <div><label class="l">Date <em>(top right of the letter)</em></label>
            <input type="date" name="date" id="month" value="<?=date('Y-m-d')?>" required></div>
        </div>
        <label class="l">Programme title <em>(printed after "Sub -")</em></label>
        <textarea name="subject" id="subj"><?=h($defaultTpl['subject'] ?? '')?></textarea>
        <div class="hint">Filled from the template. Change it here for each training programme; the template itself is not changed.</div>
      </div>

      <div class="sec">
        <div class="st">Reference number</div>
        <div class="row" style="grid-template-columns:200px 200px 1fr;align-items:start">
          <div><label class="l">First ref no.</label>
            <input type="number" name="start_no" id="startno" min="1" value="1"></div>
          <div><label class="l">Series <em>(roman)</em></label>
            <input type="text" name="ref_series" id="refseries" value="" placeholder="e.g. XIX" required maxlength="12" style="text-transform:uppercase"></div>
          <div><label class="l">How should it be used?</label>
            <div class="seg">
              <label><input type="radio" name="ref_mode" value="seq" checked><span>Different on each letter</span></label>
              <label><input type="radio" name="ref_mode" value="same"><span>Same on all letters</span></label>
            </div>
            <div><span class="chip" id="refprev"></span></div>
          </div>
        </div>
      </div>

      <div class="sec">
        <div class="st">Programme dates</div>
        <div class="row c2" style="margin-bottom:18px">
          <div><label class="l">Start date</label><input type="date" id="d1"></div>
          <div><label class="l">End date <em>(optional)</em></label><input type="date" id="d2"></div>
        </div>
        <label class="l">Date(s) as printed in the letter body</label>
        <input type="text" name="programme_date" id="pdate" placeholder="e.g. 21st &amp; 22nd of September 2026">
        <div class="hint">Pick the dates above and this is filled in automatically. You can also type it yourself.</div>
      </div>

      <div class="sec">
        <div class="st">Options</div>
        <label class="l">Address on the letter</label>
        <div class="seg">
          <label><input type="radio" name="addr_mode" value="through" checked><span>Through + address</span></label>
          <label><input type="radio" name="addr_mode" value="addr"><span>Address only</span></label>
          <label><input type="radio" name="addr_mode" value="none"><span>Without address</span></label>
        </div>
        <div class="hint">"Through + address": a gap, the underlined word Through, then the address lines. "Address only": the address lines directly under the designation. "Without address": nothing. Recipients that have no address saved print without one in every mode.</div>
      </div>
    </div>
  </div>

  <!-- 2. Recipients -->
  <div class="card">
    <div class="ch">
      <span class="num">2</span>
      <h2>Select recipients <span class="sub">&middot; <?=count($rows)?> shown</span></h2>
      <div class="right">
        <button type="button" class="btn" id="selAll">Select all</button>
        <button type="button" class="btn" id="selNone">Clear</button>
      </div>
    </div>
    <div class="tw">
    <table>
      <thead><tr>
        <th style="width:44px"><input type="checkbox" id="all" checked></th>
        <th>Name</th><th>Designation</th><th>Address</th><th>Batch</th><th>Last printed</th>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $lp = pick($r,$PRINTED_KEYS); $bt=(string)pick($r,$BATCH_KEYS); ?>
        <tr class="sel">
          <td><input type="checkbox" class="ck" name="ids[]" value="<?=(int)$r['id']?>" checked></td>
          <td class="nm"><?=h(trim(($r['title'] ?? '').' '.($r['name'] ?? '')))?></td>
          <td class="ds"><?=h($r['organization'] ?? '')?></td>
          <td class="ad"><?php foreach (addr_lines($r['address'] ?? '') as $l) echo '<div>'.h($l).'</div>'; ?></td>
          <td><?= $bt!=='' ? '<span class="bd">'.h($bt).'</span>' : '&ndash;' ?></td>
          <td><?= $lp ? '<span class="pill yes">'.h(date('Y-m-d', strtotime($lp))).'</span>' : '<span class="pill no">Not printed</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if (!$rows): ?><div class="empty">No recipients match. <a href="recipients.php">Go to Recipients</a></div><?php endif; ?>
    </div>
  </div>

  <!-- Action bar -->
  <div class="bar">
    <div class="sum"><b id="cnt"><?=count($rows)?></b> of <?=count($rows)?> selected</div>
    <button class="btn go sp" type="submit">Preview &amp; print</button>
  </div>
</form>
</div>

<script>
(function(){
  // Filters apply immediately when changed
  var ff=document.getElementById('ff');
  [].forEach.call(ff.querySelectorAll('select,input[type=checkbox]'),function(el){
    el.addEventListener('change',function(){ ff.submit(); });
  });
  var q=ff.querySelector('input[name=q]');
  q.addEventListener('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); ff.submit(); } });

  var cks=[].slice.call(document.querySelectorAll('.ck')), cnt=document.getElementById('cnt'), all=document.getElementById('all');
  function upd(){
    var n=0; cks.forEach(function(c){ if(c.checked) n++; c.closest('tr').classList.toggle('sel',c.checked); });
    cnt.textContent=n; all.checked = n===cks.length && n>0;
  }
  function setAll(v){ cks.forEach(function(c){c.checked=v}); upd(); }
  cks.forEach(function(c){ c.addEventListener('change',upd); });
  all.addEventListener('change',function(){ setAll(all.checked); });
  document.getElementById('selAll').addEventListener('click',function(){ setAll(true); });
  document.getElementById('selNone').addEventListener('click',function(){ setAll(false); });
  // click anywhere on a row to tick it
  [].forEach.call(document.querySelectorAll('tbody tr'),function(tr){
    tr.addEventListener('click',function(e){
      if(e.target.tagName==='INPUT'||e.target.tagName==='A') return;
      var c=tr.querySelector('.ck'); c.checked=!c.checked; upd();
    });
  });
  upd();

  // Template change -> fill programme title from the template's subject
  var tpl=document.getElementById('tpl'), subj=document.getElementById('subj');
  function loadSubject(){ var o=tpl.options[tpl.selectedIndex]; if(o) subj.value=o.getAttribute('data-subject')||''; }
  tpl.addEventListener('change',loadSubject); loadSubject();

  // Letter date (full date: year, month, day)
  var mon=document.getElementById('month');

  // Programme dates -> "21st & 22nd of September 2026"
  var M=['January','February','March','April','May','June','July','August','September','October','November','December'];
  function ord(n){ var s=['th','st','nd','rd'], v=n%100; return n+(s[(v-20)%10]||s[v]||s[0]); }
  function parse(v){ if(!v) return null; var p=v.split('-'); return {y:+p[0],m:+p[1]-1,d:+p[2]}; }
  var d1=document.getElementById('d1'), d2=document.getElementById('d2'), pd=document.getElementById('pdate');
  function fill(){
    var a=parse(d1.value), b=parse(d2.value), t='';
    if(a && (!b || (b.y===a.y && b.m===a.m && b.d===a.d))) t=ord(a.d)+' of '+M[a.m]+' '+a.y;
    else if(a && b){
      if(a.y===b.y && a.m===b.m) t=ord(a.d)+' & '+ord(b.d)+' of '+M[a.m]+' '+a.y;
      else if(a.y===b.y) t=ord(a.d)+' of '+M[a.m]+' & '+ord(b.d)+' of '+M[b.m]+' '+a.y;
      else t=ord(a.d)+' of '+M[a.m]+' '+a.y+' & '+ord(b.d)+' of '+M[b.m]+' '+b.y;
    }
    if(t) pd.value=t;
  }
  d1.addEventListener('change',fill); d2.addEventListener('change',fill);

  // Reference number preview
  // Format: ITI/T/001//2026(xix)
  var PFX=<?=json_encode((string)REF_PREFIX)?>.replace(/\s+/g,'').replace(/\/+$/,'')+'/';
  var sn=document.getElementById('startno'), rp=document.getElementById('refprev'), rs=document.getElementById('refseries');
  function pad(n){ n=String(n); while(n.length<3) n='0'+n; return n; }
  function refPrev(){
    var n=Math.max(1,parseInt(sn.value,10)||1), y=(mon.value||'').slice(0,4)||new Date().getFullYear();
    var s=(rs.value||'').trim().toUpperCase(), tail='//'+y+(s?'('+s+')':'');
    var same=document.querySelector('input[name=ref_mode]:checked').value==='same';
    var f=PFX+pad(n)+tail;
    rp.textContent = same ? f+'  (every letter)' : f+',  '+PFX+pad(n+1)+tail+',  '+PFX+pad(n+2)+tail+' ...';
  }
  sn.addEventListener('input',refPrev); rs.addEventListener('input',refPrev); mon.addEventListener('change',refPrev);
  [].forEach.call(document.querySelectorAll('input[name=ref_mode]'),function(r){ r.addEventListener('change',refPrev); });
  refPrev();

  document.getElementById('pf').addEventListener('submit',function(e){
    if(!cks.some(function(c){return c.checked})){ e.preventDefault(); alert('Select at least one recipient.'); }
  });
})();
</script>
<?php footer_html(); ?>