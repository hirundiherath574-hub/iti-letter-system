<?php require 'db.php'; require_login();
if ($_SERVER['REQUEST_METHOD']!=='POST') { header('Location: print_letters.php'); exit; }
csrf_check();
$ids = array_map('intval', $_POST['ids'] ?? []);
$tid = (int)($_POST['template_id'] ?? 0);
$date = $_POST['date'] ?? date('Y-m-d');
if (!strtotime($date)) $date = date('Y-m-d');
$dateMonthOnly = (($_POST['date_mode'] ?? '') === 'month');   // month & year only
$start = max(1, (int)($_POST['start_no'] ?? 1));
$addrMode = $_POST['addr_mode'] ?? 'through';   // through = gap + "Through" + address, addr = address only, none = no address
if (!in_array($addrMode, ['through','addr','none'], true)) $addrMode = 'through';
$refSame = (($_POST['ref_mode'] ?? '') === 'same');   // true = same ref no. on every letter, false = 001, 002, 003 ...
// Roman numeral in brackets at the end of the ref no. (typed by hand on the Print page), e.g. XIX -> ITI/T/001/2026(XIX)
$series = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_POST['ref_series'] ?? '')));
if (!$ids || !$tid) { die('Select a template and at least one recipient. <a href="print_letters.php">Back</a>'); }
$s=$pdo->prepare("SELECT * FROM templates WHERE id=?"); $s->execute([$tid]); $tpl=$s->fetch();
if (!$tpl) die('Template not found.');
$in = implode(',', array_fill(0,count($ids),'?'));
$s=$pdo->prepare("SELECT * FROM recipients WHERE id IN ($in) ORDER BY name"); $s->execute($ids); $recs=$s->fetchAll();

// Address is optional now (it is no longer printed on the letter unless "Print the address" is ticked)

// Sinhala fix: repaya (ර් + consonant) needs a ZWJ in between, e.g. වාරිමාර්ග -> වාරිමාර්‍ග.
// Without it the letters get scrambled on screen/print ("වාරිමාගර්"). This adds the missing ZWJ automatically.
function sf($s){
  return preg_replace('/(\x{0DBB}\x{0DCA})(?!\x{200D})(?=[\x{0D9A}-\x{0DC6}])/u', "$1\u{200D}", (string)$s);
}

// "a, b\nc" -> ['a','b','c']  (commas removed, one item per line)
function lines($txt){
  $parts = preg_split('/[,\r\n]+/', (string)$txt);
  $out=[]; foreach ($parts as $p){ $p=trim($p); if ($p!=='') $out[]=sf($p); }
  return $out;
}
// Body: blank line = new paragraph; lines starting "1." / "2)" = numbered items (hanging indent)
function render_body($text){
  $html=''; $paras = preg_split('/\R\s*\R/', trim($text));
  foreach ($paras as $p) {
    $ls = preg_split('/\R/', trim($p)); $all = true;
    foreach ($ls as $l) if (!preg_match('/^\s*\d+[.)]\s+/', $l)) { $all=false; break; }
    if ($all) {
      $html.='<div class="lt-list">';
      foreach ($ls as $l) { preg_match('/^\s*(\d+[.)])\s+(.*)$/', $l, $m); $html.='<div class="li"><span class="n">'.$m[1].'</span><span class="t">'.$m[2].'</span></div>'; }
      $html.='</div>';
    } else $html.='<p>'.implode('<br>', $ls).'</p>';
  }
  return preg_replace('/(\d)(st|nd|rd|th)\b/', '$1<sup>$2</sup>', $html);   // 21st -> 21<sup>st</sup>
}

// One PDF per address: letters going to the same address are kept together (and numbered one after another)
function addr_key($a){ return trim(mb_strtolower(preg_replace('/[\s,.;]+/u', ' ', (string)$a))); }
usort($recs, function($x,$y){ $c = strcmp(addr_key($x['address']), addr_key($y['address'])); return $c !== 0 ? $c : strcmp((string)$x['name'], (string)$y['name']); });

$year = date('Y', strtotime($date));
// Date shown on the letter, same as the Word format: month & year only -> "2026.09."
$dateText = $dateMonthOnly ? date('Y.m.', strtotime($date)) : date('Y.m.d', strtotime($date));
// Ref no. prefix without spaces or a trailing slash: "ITI / T /" -> "ITI/T"
$refPrefix = rtrim(preg_replace('/\s+/', '', (string)REF_PREFIX), '/');
$letters=[]; $groups=[]; $gmap=[]; $n=$start;
foreach ($recs as $r) {
  // ITI/T/001/2026(XIX)
  $ref = $refPrefix.'/'.str_pad($n,3,'0',STR_PAD_LEFT).'/'.$year.($series!=='' ? '('.$series.')' : ''); if (!$refSame) $n++;
  $map = ['title'=>$r['title'],'name'=>$r['name'],'organization'=>$r['organization'],'address'=>implode(' ', lines($r['address'])),
          'extra1'=>$r['extra1'],'extra2'=>$r['extra2'],'date'=>$dateText,'ref_no'=>$ref,
          'programme_date'=>trim($_POST['programme_date'] ?? '')];
  $body = $tpl['body']; $subj = (trim($_POST['subject'] ?? '') !== '') ? trim($_POST['subject']) : $tpl['subject'];   // Sub title typed on the Print page overrides the template's
  foreach ($map as $k=>$v) { $body = str_replace('{{'.$k.'}}', $v, $body); $subj = str_replace('{{'.$k.'}}', $v, $subj); }
  $body = sf($body); $subj = sf($subj);   // Sinhala repaya fix
  $k = addr_key($r['address']);
  if (!isset($gmap[$k])) { $gmap[$k] = count($gmap)+1; $groups[$gmap[$k]] = ['label'=>(implode(', ', lines($r['address'])) ?: '(no address)'), 'n'=>0]; }
  $groups[$gmap[$k]]['n']++;
  $letters[] = ['g'=>$gmap[$k],'r'=>$r,'ref'=>$ref,'date'=>$map['date'],'subj'=>$subj,'body'=>render_body(h($body)),
                'to'=>array_merge(array_map('sf', array_values(array_filter(array_map('trim', explode(',', trim($r['title'].' '.$r['name']))), 'strlen'))), lines($r['organization'])),   // "Mr A.A B.Pamoda, Technical Aide" -> name on line 1, "Technical Aide" on line 2
                'addr'=>lines($r['address'])];
}
// Signature image: first file found in assets/ (signature.png, signature.jpg, sign.png, sign.jpg ...)
$sigFile = '';
foreach (['signature.png','signature.jpg','signature.jpeg','sign.png','sign.jpg','sign.jpeg'] as $f) {
  if (is_file(__DIR__.'/assets/'.$f)) { $sigFile = 'assets/'.$f; break; }
}
// Optional rubber-stamp / seal image: if assets/stamp.png / stamp.jpg exists it is printed beside the signer's name
// (the typed signer lines are always printed).
$stampFile = '';
foreach (['stamp.png','stamp.jpg','stamp.jpeg','seal.png','seal.jpg','seal.jpeg'] as $f) {
  if (is_file(__DIR__.'/assets/'.$f)) { $stampFile = 'assets/'.$f; break; }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><title>Letters</title>
<link rel="stylesheet" href="assets/style.css">
<style>
/* Sinhala / Tamil fonts. Optional: put NotoSansSinhala-Regular.ttf in assets/fonts/ so printing works on any computer */
@font-face{font-family:'SinhalaFont';src:local('Iskoola Pota'),local('Noto Sans Sinhala'),url('assets/fonts/NotoSansSinhala-Regular.ttf') format('truetype');}
:lang(si){font-family:'Iskoola Pota','SinhalaFont','Noto Sans Sinhala','Nirmala UI',sans-serif;font-variant-ligatures:common-ligatures;text-rendering:optimizeLegibility;}
:lang(ta){font-family:'Latha','Nirmala UI','Noto Sans Tamil',sans-serif;}
/* Letter header fixes (kept here so only print.php needs to be replaced) */
.lt-title{position:absolute;left:141pt;top:36pt;width:309pt;height:26pt;background:#fff;display:flex;align-items:center;justify-content:center;z-index:1}
.lt-title span{font:bold 22pt/1 'Iskoola Pota','SinhalaFont','Noto Sans Sinhala','Nirmala UI',sans-serif;white-space:nowrap;color:#000}
/* White patch over the old printed "(XV)" under "My No" in header.png. The roman number now comes from the Series box
   on the Print page and is printed at the end of the ref no. Nudge left/top/width/height if the patch is a little off. */
.xv-cover{position:absolute;left:38pt;top:213.5pt;width:22pt;height:11pt;background:#fff;z-index:1}
/* Header address block + telephone block: positions measured from the Word format (pt from the top-left of the page).
   Nudge left/top here if something is a little off. */
.lt-sheet{--si:'Iskoola Pota','SinhalaFont','Noto Sans Sinhala','Nirmala UI',sans-serif;--ta:'Nirmala UI','Latha','Noto Sans Tamil',sans-serif;--en:Calibri,Carlito,'Segoe UI',Arial,sans-serif}
.ad-cover{position:absolute;left:30pt;top:109pt;width:175pt;height:72pt;background:#fff}
.ad{position:absolute;white-space:nowrap;color:#000;z-index:1}
.ad span{font:inherit}
.ad-l1{left:36pt;top:109.4pt;font:7.5pt/9pt var(--si)}
.ad-l2{left:36pt;top:118pt;font:600 6.8pt/9pt var(--ta)}
.ad-l3{left:36pt;top:128.1pt;font:8pt/9pt var(--en)}
.ad-br{left:72.5pt;top:110.8pt;width:5.5pt;height:25pt}
.ad-t1{left:91pt;top:110.2pt;width:86pt;text-align:center;font:8pt/8.7pt var(--si)}
.ad-t2{left:88.8pt;top:137.3pt;width:92pt;font:6.2pt/8pt var(--ta)}
.ad-t3{left:88.8pt;top:162pt;width:108pt;font:bold 6pt/9.4pt Arial,'Liberation Sans',sans-serif}
.lt-tel{position:absolute;left:233.8pt;top:107pt;width:106pt;height:32pt;background:#fff;z-index:1}
.lt-tel .r{position:absolute;left:12pt;height:9pt;line-height:9pt;white-space:nowrap;color:#000}
.lt-tel .r1{top:1.1pt;width:68pt;font:6.5pt/9pt var(--si)}
.lt-tel .r2{top:10.8pt;width:88pt;font:600 7pt/9pt var(--ta)}
.lt-tel .r3{top:20.5pt;font:8.2pt/9pt var(--en)}
.lt-tel .r span{font:inherit}
/* Footer (double grey rule + 3-line slogan), measured from the Word format */
.ft{position:absolute;left:24.7pt;width:551.7pt;bottom:12.6pt;color:#808080;z-index:1}
.ft .rl1{height:2.6pt;background:#808080}
.ft .rl2{height:1.3pt;background:#808080;margin-top:.65pt}
.ft .tx{margin-top:-.5pt}
.ft .fl{margin:0 auto;text-align:center;white-space:nowrap;line-height:13.3pt}
.ft .fl span{display:inline-block;font:inherit;line-height:13.3pt}
.ft .f1{width:189pt;font:10pt/13.3pt 'Iskoola Pota','SinhalaFont','Noto Sans Sinhala','Nirmala UI',sans-serif}
.ft .f2{width:327pt;font:10pt/13.3pt 'Latha','Nirmala UI','Noto Sans Tamil',sans-serif}
.ft .f3{width:240pt;font:10.5pt/13.3pt Calibri,Carlito,'Segoe UI',Arial,sans-serif}
.grp{display:flex;gap:14px;align-items:center;justify-content:space-between;max-width:595pt;margin:16px auto 8px;padding:10px 14px;background:#e8f5ee;border:1px solid #bcdcc9;border-radius:8px;font:14px/1.4 'Segoe UI',Arial,sans-serif;color:#1d2421}
.grp button{white-space:nowrap}
/* One-by-one: a small bar above every single letter + a step-through mode */
.one{display:flex;gap:14px;align-items:center;justify-content:space-between;max-width:595pt;margin:6px auto;padding:6px 14px;background:#f3f6fb;border:1px solid #cfd8e6;border-radius:8px;font:13px/1.4 'Segoe UI',Arial,sans-serif;color:#1d2421}
.one button{white-space:nowrap}
.obonav{display:none;gap:8px;align-items:center}
body.obo .obonav{display:inline-flex}
body.obo .grp, body.obo .one{display:none}
body.obo .lt-sheet{display:none}
body.obo .lt-sheet.cur{display:block}
@media print{.one,.grp,.obonav{display:none!important}}
/* Signature (above the name) + stamp (beside the name). The name lines are always normal typed black text.
   Signature: height = size, top = up/down (more negative = higher), left = sideways.
   Stamp: left = sideways, top = up/down, height = size. */
.lt-sign{position:relative;height:auto!important;overflow:visible}
.lt-body .ln,.lt-body .lt-content p,.lt-body .lt-content .li,.lt-body .lt-sub .lab,.lt-body .lt-sub .txt{line-height:var(--lh,20.7pt)!important}
.sigbox{position:relative;height:var(--sg,34pt);margin-bottom:-6pt;z-index:3}
.sigbox img{position:absolute;left:10pt;top:0;height:var(--sg,34pt);width:auto;max-width:190pt;mix-blend-mode:multiply;visibility:hidden}
/* Stamp: separate from the typed name block, to its right. left = sideways, top = up/down, height = size */
.stampbox{position:absolute;left:190pt;top:30pt;z-index:2}
.stampbox img{display:block;height:58pt;width:auto;max-width:200pt;mix-blend-mode:multiply;opacity:.92;visibility:hidden}
</style></head><body class="printpage">
<div class="noprint bar">
  <b><?=count($letters)?> letter(s)</b> to <b><?=count($groups)?> address(es)</b> ready.
  <button class="primary" onclick="doPrint()">Print all</button>
  <button class="primary" onclick="oboStart()" title="Shows one letter at a time. Click Save PDF, choose 'Save as PDF', then it moves to the next letter.">Save PDFs one by one</button>
  <span class="obonav">
    <button onclick="oboShow(oboIdx-1)">&laquo; Previous</button>
    <b id="oboinfo"></b>
    <button class="primary" onclick="oboSave()">Save PDF of this letter</button>
    <button onclick="oboShow(oboIdx+1)">Next &raquo;</button>
    <label style="display:inline-flex;gap:4px;align-items:center"><input type="checkbox" id="oboauto" checked> auto next</label>
    <button onclick="oboStop()">Exit</button>
  </span>
  <a href="print_letters.php">Back</a>
  <span class="hint">Each letter has its own "Save PDF" button, or use "Save PDFs one by one". In the print dialog choose Destination "Save as PDF", paper A4, Margins "None", turn off "Headers and footers", turn on "Background graphics".</span>
</div>
<?php $prevG=0; foreach ($letters as $i=>$L): if ($L['g'] !== $prevG): $prevG = $L['g']; $G = $groups[$L['g']];
  $gt = trim(preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $G['label'])); $gt = mb_substr($gt, 0, 80).' - '.$G['n'].' letter(s)'; ?>
<div class="noprint grp"><div><b>Address <?=$L['g']?> of <?=count($groups)?></b> &middot; <?=h($G['label'])?> &middot; <?=$G['n']?> letter(s)</div>
  <button class="primary" data-g="<?=$L['g']?>" data-t="<?=h($gt)?>" onclick="printGroup(this)">Print / Save PDF for this address</button></div>
<?php endif;
  $lname = trim($L['r']['title'].' '.$L['r']['name']);
  $lt = trim(preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $lname)); $lt = mb_substr($lt, 0, 60).' - '.trim(preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', $L['ref'])); ?>
<div class="noprint one"><div>Letter <?=$i+1?> of <?=count($letters)?> &middot; <b><?=h($lname)?></b></div>
  <button data-i="<?=$i?>" data-t="<?=h($lt)?>" onclick="printOne(this)">Save PDF (this letter only)</button></div>
<section class="lt-sheet" data-g="<?=$L['g']?>" data-i="<?=$i?>" data-n="<?=h($lname)?>" data-t="<?=h($lt)?>">
  <img class="lt-hdr" src="assets/header.png" alt="">
  <div class="lt-title lt-fit" lang="si" data-base="22" data-r="0.965"><span>වාරිමාර්&zwj;ග අභ්&zwj;යාස ආයතනය-ගල්ගමුව</span></div>
  <div class="lt-tel">
    <div class="r r1 lt-fit" lang="si" data-base="6.5" data-r="0.95"><span>දුරකථනය කාර්&zwj;යාලය</span></div>
    <div class="r r2 lt-fit" lang="ta" data-base="7" data-r="0.955"><span>தொலைபேசி அலுவலகம்</span></div>
    <div class="r r3">Telephone Office</div>
  </div>
  <span class="lt-ref"><?=h($L['ref'])?></span><span class="lt-date"><?=h($L['date'])?></span>
  <div class="xv-cover"></div>
  <div class="ad-cover"></div>
  <span class="ad ad-l1" lang="si">ලිපිනය</span>
  <span class="ad ad-l2" lang="ta">விலாசம்</span>
  <span class="ad ad-l3">Address</span>
  <svg class="ad ad-br" viewBox="0 0 7 39" preserveAspectRatio="none"><path d="M0.6,0.6 C3.6,0.6 3.6,2.4 3.6,6.4 L3.6,13 C3.6,16.4 5.2,19.5 6.6,19.5 C5.2,19.5 3.6,22.6 3.6,26 L3.6,32.6 C3.6,36.6 3.6,38.4 0.6,38.4" fill="none" stroke="#000" stroke-width="0.7"/></svg>
  <div class="ad ad-t1 lt-fit" lang="si" data-base="8" data-r="1"><span>වාරිමාර්&zwj;ග අභ්&zwj;යාස ආයතනය,<br>ගල්ගමුව.</span></div>
  <div class="ad ad-t2 lt-fit" lang="ta" data-base="6.2" data-r="1"><span>நீர்ப்பாசன பயிற்சி நிறுவனம்,<br>கல்கமுவ</span></div>
  <div class="ad ad-t3 lt-fit" data-base="6" data-r="1"><span>IRRIGATION TRAINING INSTITUTE,<br>GALGAMUWA</span></div>
  <div class="lt-body">
    <?php foreach ($L['to'] as $line): ?><div class="ln"><?=h($line)?></div><?php endforeach; ?>
    <?php if ($addrMode !== 'none' && $L['addr']): ?>
      <?php if ($addrMode === 'through'): ?><div class="gap"></div><div class="ln"><span class="thr">Through</span></div><?php endif; ?>
      <?php foreach ($L['addr'] as $line): ?><div class="ln"><?=h($line)?></div><?php endforeach; ?>
    <?php endif; ?>
    <div class="gap"></div>
    <?php if (trim($L['subj'])!==''): ?><div class="lt-sub"><div class="lab">Sub -</div><div class="txt"><?=h($L['subj'])?></div></div><?php endif; ?>
    <div class="lt-content"><?=$L['body']?></div>
    <div class="lt-sign"><?php if ($sigFile): ?><div class="sigbox"><img src="<?=h($sigFile)?>" alt=""></div><?php endif; ?><?php foreach (SIGNER_LINES as $sl) echo '<div class="ln">'.h(sf($sl)).'</div>'; ?><?php if ($stampFile): ?><div class="stampbox"><img src="<?=h($stampFile)?>" alt=""></div><?php endif; ?></div>
  </div>
  <div class="ft">
    <div class="rl1"></div><div class="rl2"></div>
    <div class="tx">
      <div class="fl f1 lt-fit" lang="si" data-base="10" data-r="1"><span>වැසිදිය හසුරුවා සිරිලක සසිරිමත් කරමු</span></div>
      <div class="fl f2 lt-fit" lang="ta" data-base="10" data-r="1"><span>மழை நீரை முகாமைப்படுத்தலும் இலங்கையை செழுமையூட்டலும்</span></div>
      <div class="fl f3 lt-fit" data-base="10.5" data-r="1"><span>Managing Rain Water - Make Sri Lanka Prosperous</span></div>
    </div>
  </div>
</section>
<?php endforeach; ?>
<form id="lf" method="post" action="log_print.php" style="display:none">
  <?=csrf_field()?>
  <input name="template_id" value="<?=$tid?>">
  <?php foreach($letters as $i=>$L): ?><input data-g="<?=$L['g']?>" data-i="<?=$i?>" name="rid[]" value="<?=$L['r']['id']?>"><input data-g="<?=$L['g']?>" data-i="<?=$i?>" name="ref[]" value="<?=h($L['ref'])?>"><?php endforeach; ?>
</form>
<script>
// Sinhala heading: the heading inside header.png is scrambled, so it is covered and drawn again as real text.
function fitTitles(){
  document.querySelectorAll('.lt-fit').forEach(function(b){
    var s=b.querySelector('span'), base=parseFloat(b.getAttribute('data-base'))||12, r=parseFloat(b.getAttribute('data-r'))||1;
    s.style.fontSize=base+'pt';
    var w=s.getBoundingClientRect().width, target=b.clientWidth*r;
    if(w>0){ s.style.fontSize=Math.max(base*0.5,Math.min(base*1.4,base*target/w))+'pt'; }
  });
}
// Long letters: shrink line spacing (then font size) a little until the signature block ends above the footer rule.
function fitBodies(){
  document.querySelectorAll('.lt-sheet').forEach(function(sh){
    if(!sh.offsetParent) return;   // hidden sheet (printing one address only)
    var body=sh.querySelector('.lt-body'), sign=sh.querySelector('.lt-sign'), ft=sh.querySelector('.ft'), content=sh.querySelector('.lt-content');
    if(!body||!sign||!ft) return;
    var lh=20.7, fs=12, sg=34, limit=ft.getBoundingClientRect().top-16;   // keep a clear gap above the footer rule
    sign.style.marginTop='';
    body.style.setProperty('--lh',lh+'pt'); body.style.setProperty('--fs',fs+'pt'); body.style.setProperty('--sg',sg+'pt');
    function signBottom(){   // real bottom of everything in the signature block (signature, typed lines)
      var b=sign.getBoundingClientRect().bottom;
      [].forEach.call(sign.querySelectorAll('.ln'),function(e){ b=Math.max(b,e.getBoundingClientRect().bottom); });
      return b;
    }
    // 1) use the empty gap between the letter text and the signature (move the block up, never onto the text)
    var over=signBottom()-limit;
    if(over>0 && content){
      var avail=sign.getBoundingClientRect().top-content.getBoundingClientRect().bottom-6;
      var shift=Math.min(over,Math.max(0,avail));
      if(shift>0) sign.style.marginTop=(parseFloat(getComputedStyle(sign).marginTop)||0)-shift+'px';
    }
    // 2) still too low: make the signature space a bit smaller
    while(signBottom()>limit && sg>22){ sg-=1; body.style.setProperty('--sg',sg+'pt'); }
    // 3) still too low: tighten line spacing of the whole letter, then the font size
    while(signBottom()>limit && lh>14.5){ lh-=0.5; body.style.setProperty('--lh',lh+'pt'); }
    while(signBottom()>limit && fs>10){ fs-=0.25; body.style.setProperty('--fs',fs+'pt'); }
  });
}
// Signature / stamp: removes the background (black, white or grey) and crops the empty space around the image,
// so any sign.jpg / signature.png / stamp.png works. Done in the browser; the file itself is not changed.
function cleanImg(sel, ink){
  var imgs=[].slice.call(document.querySelectorAll(sel)); if(!imgs.length) return;
  function show(){ imgs.forEach(function(i){ i.style.visibility='visible'; }); setTimeout(fitBodies,0); }
  var im=new Image();
  im.onload=function(){
    try{
      var sc=Math.min(1,1000/Math.max(im.naturalWidth,im.naturalHeight)), w=Math.round(im.naturalWidth*sc), h=Math.round(im.naturalHeight*sc);
      var c=document.createElement('canvas'); c.width=w; c.height=h;
      var x=c.getContext('2d'); x.drawImage(im,0,0,w,h);
      var d=x.getImageData(0,0,w,h), p=d.data, k=Math.max(2,Math.round(Math.min(w,h)/50)), bg=[0,0,0], cnt=0;
      [[0,0],[w-k,0],[0,h-k],[w-k,h-k]].forEach(function(o){
        for(var yy=0;yy<k;yy++) for(var xx=0;xx<k;xx++){ var i=((o[1]+yy)*w+o[0]+xx)*4; bg[0]+=p[i]; bg[1]+=p[i+1]; bg[2]+=p[i+2]; cnt++; }
      });
      bg=bg.map(function(v){ return v/cnt; });
      var rc=new Array(h).fill(0), cc=new Array(w).fill(0);
      for(var yy=0;yy<h;yy++) for(var xx=0;xx<w;xx++){
        var i=(yy*w+xx)*4, a;
        if(ink){   // stamp: ink is coloured (purple/blue), the paper and its shadow are grey, so keep only coloured pixels
          var mx=Math.max(p[i],p[i+1],p[i+2]), mn=Math.min(p[i],p[i+1],p[i+2]);
          a=Math.max(0,Math.min(1,(mx-mn-25)/40));
        } else {   // signature: anything different from the background colour
          var df=Math.max(Math.abs(p[i]-bg[0]),Math.abs(p[i+1]-bg[1]),Math.abs(p[i+2]-bg[2]));
          a=Math.max(0,Math.min(1,(df-35)/50));
        }
        p[i+3]=Math.round(a*p[i+3]);
        if(a>0.5){ rc[yy]++; cc[xx]++; }
      }
      // crop to the rows/columns that really contain ink (a few stray dots are ignored)
      var x0=0, x1=w-1, y0=0, y1=h-1, m=3;
      while(y0<h && rc[y0]<m) y0++;
      while(y1>=0 && rc[y1]<m) y1--;
      while(x0<w && cc[x0]<m) x0++;
      while(x1>=0 && cc[x1]<m) x1--;
      if(x1<=x0||y1<=y0) throw 0;
      x.putImageData(d,0,0);
      var pad=4; x0=Math.max(0,x0-pad); y0=Math.max(0,y0-pad); x1=Math.min(w-1,x1+pad); y1=Math.min(h-1,y1+pad);
      var o=document.createElement('canvas'); o.width=x1-x0+1; o.height=y1-y0+1;
      o.getContext('2d').drawImage(c,x0,y0,o.width,o.height,0,0,o.width,o.height);
      var url=o.toDataURL('image/png');
      imgs.forEach(function(i){ i.src=url; });
    }catch(e){}
    show();
  };
  im.onerror=show;
  im.src=imgs[0].getAttribute('src');
}
function cleanSign(){ cleanImg('.sigbox img'); cleanImg('.stampbox img', true); }
window.addEventListener('load',cleanSign);
function fitAll(){ fitTitles(); fitBodies(); }
window.addEventListener('load',fitAll);
if(document.fonts&&document.fonts.ready) document.fonts.ready.then(fitAll);
window.addEventListener('beforeprint',fitAll);

// attr = 'data-g' (one address), 'data-i' (one letter) or null (everything). Only the chosen letters are logged / marked printed.
function logAndPrint(attr, val, title, after){
  var f=document.getElementById('lf'), ins=[].slice.call(f.querySelectorAll('input[data-g]'));
  ins.forEach(function(i){ i.disabled = (attr!==null && i.getAttribute(attr)!==String(val)); });
  var fd1=new FormData(f), fd2=new FormData(f);
  ins.forEach(function(i){ i.disabled=false; });
  var secs=[].slice.call(document.querySelectorAll('.lt-sheet')), oldTitle=document.title;
  function restore(){
    secs.forEach(function(s){ s.style.display=''; });
    document.title=oldTitle;
    window.removeEventListener('afterprint',restore);
    if(after) after();
  }
  fetch('log_print.php',{method:'POST',body:fd1})
    .catch(function(){})
    .then(function(){ return fetch('mark_printed.php',{method:'POST',body:fd2}); })   // marks these people as printed
    .catch(function(){})
    .finally(function(){
      if (attr!==null) secs.forEach(function(s){ if (s.getAttribute(attr)!==String(val)) s.style.display='none'; });
      document.title = title || oldTitle;   // Chrome uses the page title as the default PDF file name
      window.addEventListener('afterprint',restore);
      window.print();
    });
}
function doPrint(){ logAndPrint(null, 0, 'Letters'); }
function printGroup(btn){ logAndPrint('data-g', btn.getAttribute('data-g'), btn.getAttribute('data-t')); }
function printOne(btn){ logAndPrint('data-i', btn.getAttribute('data-i'), btn.getAttribute('data-t')); }

// One-by-one mode: one letter on screen at a time. Save PDF -> pick "Save as PDF" -> moves on to the next letter.
var oboIdx=0;
function oboSheets(){ return [].slice.call(document.querySelectorAll('.lt-sheet')); }
function oboShow(i){
  var secs=oboSheets(); if(i<0||i>=secs.length) return;
  oboIdx=i;
  document.body.classList.add('obo');
  secs.forEach(function(s,k){ s.classList.toggle('cur',k===i); });
  document.getElementById('oboinfo').textContent=(i+1)+' / '+secs.length+' - '+secs[i].getAttribute('data-n');
  window.scrollTo(0,0);
  setTimeout(fitAll,0);
}
function oboStart(){ oboShow(0); }
function oboStop(){
  document.body.classList.remove('obo');
  oboSheets().forEach(function(s){ s.classList.remove('cur'); });
}
function oboSave(){
  var s=oboSheets()[oboIdx], last=oboSheets().length-1;
  logAndPrint('data-i', oboIdx, s.getAttribute('data-t'), function(){
    if(document.getElementById('oboauto').checked && oboIdx<last) oboShow(oboIdx+1);
  });
}
</script></body></html>