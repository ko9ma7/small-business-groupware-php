<?php
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=utf-8');

function preview_screen(string $title, string $message, string $form = ''): void
{
    if (!in_array(basename($_SERVER['SCRIPT_NAME']), ['login.php','index.php'], true)) {
        http_response_code(403);
        exit('테스트 포털의 login.php에서 다시 입장하세요.');
    }
    ?>
    <!doctype html><html lang="ko"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1"><title>업무 포털 테스트</title>
    <style>
    body{margin:0;background:#f3f5f8;color:#15283d;font:16px/1.65 "Malgun Gothic",sans-serif;word-break:keep-all}
    main{width:min(460px,90%);margin:10vh auto;padding:24px;box-sizing:border-box;background:white;border:1px solid #dbe2ea;border-radius:8px}
    h1{font-size:23px;margin:14px 0 8px}small{font-weight:bold;color:#1556b3}p{white-space:pre-line;overflow-wrap:anywhere;color:#41556c}
    button,input{font:inherit;width:100%;padding:10px 12px;box-sizing:border-box;border-radius:6px;border:1px solid #9dacbf;margin:8px 0}
    button{background:#1556b3;color:white;cursor:pointer;font-weight:bold}button:disabled{opacity:.65}
    </style></head><body><main><small>업무 포털　/　테스트 전용</small>
    <h1><?= htmlspecialchars($title,ENT_QUOTES,'UTF-8') ?></h1>
    <p><?= htmlspecialchars($message,ENT_QUOTES,'UTF-8') ?></p>
    <?php if ($form): ?>
    <form action="login.php" method="post" onsubmit="this.querySelector('button').disabled=true">
        <input type="hidden" name="preview_nonce" value="<?= $_SESSION['preview_nonce'] ?>">
        <?php if ($form === 'enter'): ?>
        <label>테스트 입장 코드<input type="password" name="preview_code" required autocomplete="off"></label>
        <button>입장하기</button>
        <?php else: ?>
        <input type="hidden" name="preview_install" value="1">
        <label><input type="checkbox" required name="backup" value="1" style="width:auto"> 운영 DB 백업과 여유 용량을 확인했습니다.</label>
        <button>테스트용 사본 만들기</button>
        <?php endif; ?>
    </form>
    <?php else: ?><a href="login.php">다시 확인</a><?php endif; ?>
    </main></body></html>
    <?php
    exit;
}

$previewPath = rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
if (basename(__DIR__) !== 'smwww' || basename($previewPath) !== 'smwww' || realpath(__DIR__) === realpath(dirname(__DIR__).'/smw')) {
    preview_screen('테스트 폴더를 확인하세요', '기존 smw와 나란히 smwww 폴더를 만들고 테스트 파일만 넣으세요.');
}
if (session_status() !== PHP_SESSION_NONE) preview_screen('세션 분리 실패', '호스팅의 session.auto_start를 꺼 주세요.');
ini_set('session.use_strict_mode','1');
session_name('SMWPREVIEW6');
session_set_cookie_params(['path'=>$previewPath,'httponly'=>true,'samesite'=>'Lax',
    'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
$_SESSION['preview_nonce'] ??= bin2hex(random_bytes(24));
$previewHash = '__ACCESS_DIGEST__';
if (!hash_equals($previewHash, (string)($_SESSION['preview_ticket'] ?? ''))) {
    $candidate = trim((string)($_POST['preview_code'] ?? ''));
    if ($candidate !== '' && hash_equals($_SESSION['preview_nonce'], (string)($_POST['preview_nonce'] ?? ''))
        && hash_equals($previewHash, hash('sha256', $candidate))) {
        session_regenerate_id(true);
        $_SESSION = ['preview_ticket'=>$previewHash];
        header('Location: login.php', true, 303);
        exit;
    }
    preview_screen('테스트 포털 입장', $candidate === '' ? '배포 파일과 함께 받은 입장 코드를 입력하세요. 이후에는 복제 시점의 직원 계정으로 로그인합니다.' : '입장 코드를 다시 확인해 주세요.', 'enter');
}
unset($candidate,$previewHash);
