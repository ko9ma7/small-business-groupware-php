<?php
// Included only after the portal has checked the administrator's account.
if (!isset($admin_csrf) || ($is_admin ?? 0) !== 1 || ($section ?? '') !== 'portal') { http_response_code(404); exit; }
$shared = defined('SMW_SHARED');
$manifest = null;
$problems = [];
$verified = ($_GET['verify'] ?? '') === '1';
if (is_file(__DIR__.'/portal_manifest.php')) {
    try {
        $manifest = require __DIR__.'/portal_manifest.php';
    } catch (Throwable $error) {
        $manifest = null;
    }
}
if (!is_array($manifest) || !is_array($manifest['files'] ?? null) || !$manifest['files']) {
    $manifest = null;
} elseif ($verified) {
    foreach ($manifest['files'] as $file=>$expected) {
        // Never follow paths outside the deployment inventory or inspect live credentials.
        if (!is_string($file) || !is_string($expected) || !preg_match('~^(?:assets/[\w./-]+|[a-z_]+\.php)$~D',$file)
            || str_contains($file,'..') || in_array($file,['db_conn.php','spellcheck_config.php','lab_config.php'],true)) {
            $manifest = null;
            break;
        }
        $path = __DIR__.'/'.$file;
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            $problems[$file] = '누락 또는 읽기 불가';
            continue;
        }
        if (preg_match('/\.(css|js|php|svg)$/D',$file)) {
            $bytes = file_get_contents($path);
            $actual = $bytes === false ? false : hash('sha256',str_replace("\r\n","\n",$bytes));
            unset($bytes);
        } else {
            $actual = hash_file('sha256',$path);
        }
        if ($actual !== $expected) $problems[$file] = '배포본과 내용 다름';
    }
}
$folder = $shared ? 'smwww' : 'smw';
$packageMatches = $manifest && ($manifest['version'] ?? '') === '8.5' && ($manifest['folder'] ?? '') === $folder;
$uploadRoot = $shared ? dirname(__DIR__).'/smw' : __DIR__;
$notWritable = [];
foreach (['documents'=>'결재 증빙','tasks'=>'업무 첨부','boards'=>'본문 이미지'] as $subdir=>$label) {
    $target = $uploadRoot.'/uploads/'.$subdir;
    while (!file_exists($target) && $target !== $uploadRoot) $target = dirname($target);
    if (!is_dir($target) || !is_writable($target)) $notWritable[] = $label;
}
?>
<section class="adm-panel" id="installation" aria-labelledby="install-title">
    <div class="install-title">
        <h2 id="install-title">설치 상태</h2>
        <a class="adm-button" href="admin.php?section=portal&amp;verify=1#installation"><?= $verified ? '다시 검사' : '배포 파일 검사' ?></a>
    </div>
    <dl>
        <div><dt>설치본</dt><dd>v8.5 · <?= $shared ? '운영 DB 공유' : '일반 설치' ?></dd></div>
        <div><dt>로그인</dt><dd><?= isset($_COOKIE[session_name()]) ? '세션 쿠키 확인됨' : '쿠키 설정 확인 필요' ?></dd></div>
        <div><dt>서버 업로드 한도</dt><dd>파일당 <?= smw_h(ini_get('upload_max_filesize')) ?> · 요청당 <?= smw_h(ini_get('post_max_size')) ?> · 최대 <?= (int)ini_get('max_file_uploads') ?>개</dd></div>
        <div><dt>첨부 폴더</dt><dd><?= $notWritable ? '쓰기 권한 확인 · '.implode(', ',$notWritable) : '쓰기 권한 확인됨' ?></dd></div>
    </dl>
    <?php if (!$manifest): ?>
        <p class="install-warning">배포 목록을 확인할 수 없습니다. FTP 설치본이라면 portal_manifest.php를 다시 올려 주세요.</p>
    <?php elseif (!$packageMatches): ?>
        <p class="install-warning">파일 목록과 설치 버전이 다릅니다. 같은 ZIP의 PHP 파일과 assets 폴더를 함께 올려 주세요.</p>
    <?php elseif ($verified && $problems): ?>
        <p class="install-warning" role="alert">확인이 필요한 파일 <?= count($problems) ?>개가 있습니다. 직접 수정한 파일은 먼저 백업한 뒤 같은 설치본의 파일을 다시 올리세요.</p>
        <ul><?php foreach ($problems as $name=>$reason): ?><li><?= smw_h($name) ?> · <?= $reason ?></li><?php endforeach; ?></ul>
    <?php elseif ($verified): ?>
        <p role="status">배포 파일 <?= count($manifest['files']) ?>개가 모두 일치합니다.</p>
    <?php else: ?>
        <p>업로드한 PHP 파일과 화면 자료를 배포본과 대조합니다. DB 설정, API 키, 사용자 첨부는 검사하지 않습니다.</p>
    <?php endif; ?>
    <?php if (!$shared && basename(__DIR__)==='smwww'): ?>
        <p class="install-warning">smwww 폴더에 일반 설치본이 있습니다. 운영 DB를 공유하려면 smwww-shared 패키지를 사용하세요.</p>
    <?php endif; ?>
</section>
