<?php require 'db.php';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  csrf_check();
  $_SESSION = [];
  if (ini_get('session.use_cookies')) { $p = session_get_cookie_params(); setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']); }
  session_destroy();
  header('Location: login.php?out=1'); exit;
}
header('Location: index.php');
