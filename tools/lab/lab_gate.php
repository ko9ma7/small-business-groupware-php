<?php
// 별도 테스트 배포본에만 포함된다.
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('Content-Type: text/html; charset=utf-8');

// 첫 설정 안내는 일반 HTML로 제공한다. API와 인증 실패는 오류 상태를 유지한다.
function smw_lab_notice(string $title, string $message): void
{
    $page = basename($_SERVER['SCRIPT_NAME']);
    if (!in_array($page, ['index.php', 'login.php'], true) || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(503);
        exit($message);
    }
    http_response_code(200);
    header('X-Robots-Tag: noindex, nofollow');
    ?>
    <!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>테스트 포털 설정</title>
    <style>body{background:#f3f5f8;color:#15283d;font:16px/1.7 sans-serif;word-break:keep-all;overflow-wrap:anywhere}main{max-width:520px;padding:24px;margin:8vh auto;background:white;border:1px solid #dbe2ea;border-radius:8px}h1{font-size:22px}small,a{color:#1556b3;font-weight:700}code{background:#edf3fa;padding:2px 4px}a{display:inline-block;padding:10px 0}</style></head>
    <body><main><small>업무 포털 · 테스트 전용</small>
    <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    <p>운영 DB와 기존 첨부파일은 사용하지 마세요. 설정 파일은 <code>login.php</code>와 같은 폴더에 둡니다.</p>
    <a href="login.php">설정 후 다시 확인</a></main></body></html>
    <?php
    exit;
}
try {
    $lab = require __DIR__ . '/lab_config.php';
} catch (Throwable $error) {
    smw_lab_notice('설정 파일을 읽을 수 없습니다', 'lab_config.php 파일이 있는지, 따옴표와 쉼표가 맞는지 확인하세요.');
}
if (!is_array($lab) || !isset($lab['host'], $lab['database'], $lab['user'], $lab['password'], $lab['access_code'])
    || trim((string)$lab['host']) === '' || trim((string)$lab['database']) === '' || trim((string)$lab['user']) === ''
    || !is_string($lab['access_code']) || strlen($lab['access_code']) < 16
    || $lab['password'] === $lab['access_code']) {
    smw_lab_notice('테스트 설정이 필요합니다', 'lab_config.php에 별도의 빈 DB 연결 정보(host, database, user, password)와 DB 비밀번호와 다른 입장 코드(access_code, 영문·숫자 조합 16자 이상)를 입력한 후 다시 올려 주세요.');
}
$labPath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
if ($labPath === '/' || !preg_match('~^/[a-zA-Z0-9_/-]+/$~D', $labPath)) {
    http_response_code(403);
    exit('영문, 숫자, 하이픈, 밑줄로 된 새 하위 폴더에만 설치하세요.');
}
$labId = hash('sha256', __DIR__ . '|' . $lab['database']);
session_name('SMWLAB' . substr($labId, 0, 16));
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['path'=>$labPath, 'httponly'=>true, 'samesite'=>'Lax',
    'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
$labTicket = hash_hmac('sha256', $labId, $lab['access_code']);
if (!hash_equals($labTicket, (string)($_SESSION['lab_ticket'] ?? ''))) {
    if (isset($_POST['lab_code']) && is_string($_POST['lab_code']) && hash_equals($lab['access_code'], $_POST['lab_code'])) {
        session_regenerate_id(true);
        $_SESSION = ['lab_ticket' => $labTicket];
        header('Location: login.php', true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !in_array(basename($_SERVER['SCRIPT_NAME']), ['login.php', 'index.php'], true)) {
        http_response_code(403);
    }
    ?>
    <!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>테스트 포털 입장</title>
    <style>body{background:#f3f5f8;color:#15283d;font:16px/1.6 sans-serif}main{max-width:400px;padding:24px;margin:12vh auto;background:white;border:1px solid #dbe2ea;border-radius:8px}h1{font-size:23px}input,button{box-sizing:border-box;display:block;width:100%;font:inherit;padding:10px;border-radius:6px;border:1px solid #94a3b8;margin:8px 0 16px}button{background:#1556b3;color:white;cursor:pointer}</style>
    <main><h1>테스트 포털</h1><p>테스트 전용 계정과 예시 자료만 사용하세요.</p>
    <form action="login.php" method="post"><label>테스트 입장 코드<input type="password" name="lab_code" required autocomplete="off"></label>
    <?php if (isset($_POST['lab_code'])): ?><p role="alert">입장 코드를 확인하세요.</p><?php endif; ?>
    <button>입장</button></form></main></html>
    <?php
    exit;
}
unset($labTicket, $lab);
