<?php require 'db.php'; require_login();
if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit; }
csrf_check();
$rid = $_POST['rid'] ?? []; $ref = $_POST['ref'] ?? []; $tid=(int)($_POST['template_id'] ?? 0); $uid=(int)current_user()['id'];
$st = $pdo->prepare("INSERT INTO print_log (recipient_id,template_id,ref_no,user_id) VALUES (?,?,?,?)");
if (is_array($rid) && is_array($ref)) foreach ($rid as $i=>$r) if (isset($ref[$i])) $st->execute([(int)$r,$tid,substr((string)$ref[$i],0,50),$uid]);
echo 'ok';
