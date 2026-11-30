<?php
// Marks the recipients of the printed letters as "printed" (recipients.last_printed),
// so the "Not printed yet" filter on the Print page hides them.
require 'db.php'; require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$ids = array_values(array_unique(array_filter(array_map('intval', $_POST['rid'] ?? []))));
if ($ids) {
  $in = implode(',', array_fill(0, count($ids), '?'));
  $pdo->prepare("UPDATE recipients SET last_printed=NOW() WHERE id IN ($in)")->execute($ids);
}
echo 'ok';