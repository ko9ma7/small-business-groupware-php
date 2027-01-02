<?php
// 파일명: /smw/logout.php
require_once __DIR__ . '/portal_session.php';
$_SESSION = [];
$params = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires'=>time()-3600, 'path'=>$params['path'], 'domain'=>$params['domain'],
    'secure'=>$params['secure'], 'httponly'=>true, 'samesite'=>'Lax',
]);
session_destroy();
header("Location: login.php"); // SMW 전용 로그인 페이지로 이동
exit;
?>