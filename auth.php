<?php
require_once __DIR__ . '/config.php';
if (session_status() === PHP_SESSION_NONE) {
  $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
  session_set_cookie_params(['lifetime'=>0,'path'=>'/','httponly'=>true,'samesite'=>'Strict','secure'=>$https]);
  session_name('ITILSESS');
  session_start();
}
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

const IDLE_LIMIT = 1800;   // auto logout after 30 minutes of no activity

function csrf_token(){ if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function csrf_field(){ return '<input type="hidden" name="csrf" value="'.htmlspecialchars(csrf_token(), ENT_QUOTES).'">'; }
function csrf_check(){
  $t = $_POST['csrf'] ?? '';
  if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
    http_response_code(419);
    die('Session expired or invalid request. <a href="index.php">Go back</a>');
  }
}
function current_user(){ return $_SESSION['user'] ?? null; }
function is_admin(){ return (current_user()['role'] ?? '') === 'admin'; }
function require_login(){
  if (!current_user()) { header('Location: login.php'); exit; }
  if (time() - ($_SESSION['last'] ?? 0) > IDLE_LIMIT) {
    $_SESSION = []; session_destroy(); header('Location: login.php?timeout=1'); exit;
  }
  $_SESSION['last'] = time();
}
function require_admin(){
  require_login();
  if (!is_admin()) { http_response_code(403); die('Admins only. <a href="index.php">Back</a>'); }
}
