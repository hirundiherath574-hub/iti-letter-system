<?php
// C:\xampp\htdocs\iti-letters\download.php
//
//  download.php?id=12                   -> download that recipient's letter as its own PDF
//  download.php?id=12&view=1            -> open that PDF in the browser (then Ctrl+P to print)
//  download.php?all=1                   -> every recipient, each as a separate PDF, in one ZIP
//  download.php?all=1&b=BATCH NAME      -> only that batch, each as a separate PDF, in one ZIP
//                                          (also accepts q=search and archived=1, same as the recipients list)
//  download.php?debug=1                 -> shows detected table/columns (use this if something is wrong)

ob_start(); // swallow stray output/whitespace from included files so the PDF never gets corrupted

require __DIR__ . '/vendor/autoload.php';

// ------------------------------------------------------------------
// 1. DATABASE: use the project's own connection if db.php gives a PDO, else connect directly
// ------------------------------------------------------------------
if (is_file(__DIR__ . '/db.php')) { include_once __DIR__ . '/db.php'; }
if (function_exists('require_login')) { require_login(); }   // same login as the rest of the system
if (!isset($pdo) || !($pdo instanceof PDO)) {
    $pdo = new PDO('mysql:host=localhost;dbname=iti_letters;charset=utf8mb4', 'root', '');
}
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// ------------------------------------------------------------------
// 2. SETTINGS (edit these)
// ------------------------------------------------------------------
$TABLE = 'recipients';
$LETTER_SUBJECT = 'Subject goes here';
$LETTER_BODY = 'Letter body goes here.';
$REF_PREFIX = 'ITI';

$IMG_HEADER = __DIR__ . '/assets/header.png';
$IMG_FOOTER = __DIR__ . '/assets/footer.png';
$IMG_SIGN = __DIR__ . '/assets/sign.png';
$IMG_STAMP = __DIR__ . '/assets/stamp.png';

// ------------------------------------------------------------------
// 3. Helpers
// ------------------------------------------------------------------
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function safeName($s) {
    $s = trim(preg_replace('/[^A-Za-z0-9]+/', '_', (string)$s), '_');
    return $s !== '' ? $s : 'letter';
}

function fail($msg, $code = 400) {
    while (ob_get_level()) { ob_end_clean(); }
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

function pick(array $cols, array $candidates) {
    $lower = array_change_key_case(array_combine($cols, $cols), CASE_LOWER);
    foreach ($candidates as $c) {
        if (isset($lower[strtolower($c)])) { return $lower[strtolower($c)]; }
    }
    return null;
}

function img($path, $style) {
    return is_file($path) ? '<img src="' . $path . '" style="' . $style . '">' : '';
}

// ------------------------------------------------------------------
// 4. Detect columns automatically
// ------------------------------------------------------------------
try {
    $cols = array_column($pdo->query("SHOW COLUMNS FROM `$TABLE`")->fetchAll(), 'Field');
} catch (Throwable $ex) {
    fail("Table '$TABLE' not found. Check \$TABLE at the top of download.php.\n" . $ex->getMessage(), 500);
}

$COL = [
    'id'    => pick($cols, ['id', 'recipient_id']),
    'title' => pick($cols, ['title', 'salutation', 'prefix']),
    'name'  => pick($cols, ['name', 'full_name', 'recipient_name']),
    'desig' => pick($cols, ['organization', 'designation', 'position', 'job_title', 'post']),
    'addr'  => pick($cols, ['address', 'address_lines', 'addr']),
    'batch' => pick($cols, ['batch', 'batch_name', 'import_batch', 'import_name']),
];

if (isset($_GET['debug'])) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: text/plain; charset=utf-8');
    echo "Table: $TABLE\nColumns in table: " . implode(', ', $cols) . "\n\nDetected:\n";
    foreach ($COL as $k => $v) { echo "  $k => " . ($v ?? '(NOT FOUND)') . "\n"; }
    echo "\nZipArchive: " . (class_exists('ZipArchive') ? 'OK' : 'MISSING (enable extension=zip in php.ini)') . "\n";
    echo "GD (images): " . (extension_loaded('gd') ? 'OK' : 'MISSING (enable extension=gd in php.ini)') . "\n";
    echo "mbstring: " . (extension_loaded('mbstring') ? 'OK' : 'MISSING (enable extension=mbstring in php.ini)') . "\n";
    exit;
}

foreach (['id', 'name'] as $need) {
    if (!$COL[$need]) {
        fail("Could not find the '$need' column in table '$TABLE'. Columns are: " . implode(', ', $cols)
           . "\nOpen download.php?debug=1 for details.", 500);
    }
}

// ------------------------------------------------------------------
// 5. Letter + PDF builders
// ------------------------------------------------------------------
function val($r, $col) { return ($col && isset($r[$col])) ? trim((string)$r[$col]) : ''; }

function letterHtml($r, $COL, $o) {
    $id = $r[$COL['id']];

    $addr = preg_split('/\r\n|\r|\n/', val($r, $COL['addr']));
    if (count($addr) === 1) { $addr = explode(',', $addr[0]); }   // single line -> split by comma

    $h = is_file($o['header'])
        ? img($o['header'], 'width:100%')
        : '<div style="text-align:center;font-size:16pt;font-weight:bold;border-bottom:2px solid #000;padding-bottom:6px">Irrigation Training Institute, Galgamuwa</div>';

    $h .= '<table width="100%" style="margin-top:18px"><tr>'
        . '<td>Ref No: ' . e($o['ref']) . '/' . date('Y') . '/' . str_pad((string)$id, 4, '0', STR_PAD_LEFT) . '</td>'
        . '<td style="text-align:right">Date: ' . date('Y-m-d') . '</td></tr></table>';

    $h .= '<div style="margin-top:18px;line-height:1.5">';
    $h .= e(trim(val($r, $COL['title']) . ' ' . val($r, $COL['name']))) . '<br>';
    if (val($r, $COL['desig']) !== '') { $h .= e(val($r, $COL['desig'])) . '<br>'; }
    foreach ($addr as $line) {
        $line = trim($line);
        if ($line !== '') { $h .= e($line) . '<br>'; }       // line by line, no commas
    }
    $h .= '</div>';

    $h .= '<p style="margin-top:22px"><b>' . e($o['subject']) . '</b></p>';
    $h .= '<p style="text-align:justify">' . nl2br(e($o['body'])) . '</p>';

    $h .= '<table style="margin-top:30px"><tr>'
        . '<td>' . img($o['sign'], 'height:60px') . '</td>'
        . '<td style="padding-left:20px">' . img($o['stamp'], 'height:90px') . '</td>'
        . '</tr></table>';
    return $h;
}

function makePdf($html, $footerImg) {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf';
    if (!is_dir($tmp)) { @mkdir($tmp, 0777, true); }

    $mpdf = new \Mpdf\Mpdf([
        'format' => 'A4',
        'margin_left' => 20, 'margin_right' => 20,
        'margin_top' => 15, 'margin_bottom' => is_file($footerImg) ? 35 : 15,
        'tempDir' => $tmp,
    ]);
    if (is_file($footerImg)) {
        $mpdf->SetHTMLFooter('<img src="' . $footerImg . '" style="width:100%">');
    }
    $mpdf->WriteHTML($html);
    return $mpdf->Output('', 'S');
}

$opts = [
    'header' => $IMG_HEADER, 'sign' => $IMG_SIGN, 'stamp' => $IMG_STAMP,
    'subject' => $LETTER_SUBJECT, 'body' => $LETTER_BODY, 'ref' => $REF_PREFIX,
];

function fileNameFor($r, $COL) {
    return $r[$COL['id']] . '_' . safeName($r[$COL['name']]) . '.pdf';
}

// ------------------------------------------------------------------
// 6. Single letter -> its own PDF (download, or view=1 to open and print)
// ------------------------------------------------------------------
if (isset($_GET['id'])) {
    $st = $pdo->prepare("SELECT * FROM `$TABLE` WHERE `{$COL['id']}` = ?");
    $st->execute([(int)$_GET['id']]);
    $r = $st->fetch();
    if (!$r) { fail('Recipient not found', 404); }

    try {
        $pdf = makePdf(letterHtml($r, $COL, $opts), $IMG_FOOTER);
    } catch (Throwable $ex) {
        fail("PDF error: " . $ex->getMessage(), 500);
    }

    while (ob_get_level()) { ob_end_clean(); }
    $mode = isset($_GET['view']) ? 'inline' : 'attachment';
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $mode . '; filename="' . fileNameFor($r, $COL) . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

// ------------------------------------------------------------------
// 7. All (or one batch) -> each its own PDF, packed in one ZIP
// ------------------------------------------------------------------
if (isset($_GET['all'])) {
    if (!class_exists('ZipArchive')) {
        fail("ZipArchive is missing. In php.ini enable 'extension=zip' and restart Apache.", 500);
    }
    set_time_limit(0);
    ini_set('memory_limit', '1024M');

    $b = $_GET['b'] ?? '';
    $q = trim($_GET['q'] ?? '');
    $w = []; $p = [];
    if ($COL['batch']) {
        if ($b === '__none') { $w[] = "`{$COL['batch']}` = ''"; }
        elseif ($b !== '' && $b !== 'all') { $w[] = "`{$COL['batch']}` = ?"; $p[] = $b; }
    }
    if ($q !== '') {
        $w[] = "(`{$COL['name']}` LIKE ?" . ($COL['desig'] ? " OR `{$COL['desig']}` LIKE ?" : '') . ")";
        $p[] = '%' . $q . '%';
        if ($COL['desig']) { $p[] = '%' . $q . '%'; }
    }
    if (in_array('archived', $cols, true) && empty($_GET['archived'])) { $w[] = "archived = 0"; }
    $st = $pdo->prepare("SELECT * FROM `$TABLE`" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY `{$COL['name']}`");
    $st->execute($p);
    $rows = $st->fetchAll();
    if (!$rows) { fail('No recipients found for this selection', 404); }

    $zipPath = tempnam(sys_get_temp_dir(), 'letters');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        fail('Could not create ZIP file', 500);
    }
    try {
        foreach ($rows as $r) {
            $zip->addFromString(fileNameFor($r, $COL), makePdf(letterHtml($r, $COL, $opts), $IMG_FOOTER));
        }
    } catch (Throwable $ex) {
        $zip->close();
        @unlink($zipPath);
        fail("PDF error on '" . ($r[$COL['name']] ?? '?') . "': " . $ex->getMessage(), 500);
    }
    $zip->close();

    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="letters_' . date('Ymd_His') . '.zip"');
    header('Content-Length: ' . filesize($zipPath));
    readfile($zipPath);
    @unlink($zipPath);
    exit;
}

fail('Use ?id=NUMBER (one PDF) or ?all=1 (ZIP of separate PDFs).');