<?php
// Each installation owns its cookie, even when two folders use the same database.
ini_set('display_errors', '0');
if (session_status() === PHP_SESSION_ACTIVE) {
    // Some shared hosts start PHPSESSID automatically. Never adopt that session.
    session_abort();
}
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    $cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    session_name(defined('SMW_SHARED') ? 'SMWSHARED' : 'SMWPORTAL');
    session_set_cookie_params([
        'lifetime'=>0, 'path'=>$cookiePath, 'httponly'=>true, 'samesite'=>'Lax',
        'secure'=>!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off',
    ]);
    session_start(['use_strict_mode'=>1, 'use_only_cookies'=>1]);
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    error_log('SMW: session initialization failed.');
    header('Content-Type: text/html; charset=utf-8');
    exit('<html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>로그인 연결 확인</title><h1>로그인 연결을 시작하지 못했습니다.</h1><p>관리자에게 호스팅의 PHP 세션 저장 공간과 쓰기 권한을 확인해 달라고 요청하세요.</p><a href="login.php">다시 시도</a></html>');
}
header('Cache-Control: private, no-store, max-age=0');
