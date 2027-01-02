<?php
// 파일명: /smw/approval_process.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'groupware_shell.php';
$current_user_id = (int)$_SESSION['uid'];
$doc_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($doc_id === 0) die("<script>alert('잘못된 접근입니다.'); location.href='index.php';</script>");

require_once __DIR__ . '/approval_workflow.php';
$doc_stmt = $conn->prepare("SELECT d.*, u.nickname AS author_name, u.position AS author_pos
    FROM e_documents d JOIN users u ON d.author_id=u.id
    WHERE d.id=? AND (d.author_id=? OR EXISTS (
        SELECT 1 FROM e_approvals a WHERE a.document_id=d.id AND a.approver_id=?
    ))");
$doc_stmt->bind_param('iii', $doc_id, $current_user_id, $current_user_id);
$doc_stmt->execute();
$document = $doc_stmt->get_result()->fetch_assoc();
if (!$document) {
    http_response_code(404);
    exit('열람 가능한 문서를 찾지 못했습니다.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    try {
        $message = smw_decide_document($conn, $doc_id, $current_user_id, (int)($_POST['approval_id'] ?? 0),
            (string)($_POST['action'] ?? ''), trim((string)($_POST['comment'] ?? '')));
    } catch (Throwable $error) {
        $message = $error instanceof DomainException ? $error->getMessage() : '처리하지 못했습니다. 결재함을 확인해 주세요.';
    }
    $_SESSION['approval_notice'] = $message;
    header('Location: approval_list.php', true, 303);
    exit;
}

$file_stmt = $conn->prepare("SELECT * FROM attachments WHERE reference_type = 'document' AND reference_id = ? ORDER BY id");
$file_stmt->bind_param("i", $doc_id); $file_stmt->execute();
$attachments = $file_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Only resolve files belonging to the document authorized above.
if (isset($_GET['file'])) {
    $id = filter_input(INPUT_GET, 'file', FILTER_VALIDATE_INT);
    $file = array_column($attachments, null, 'id')[$id] ?? null;
    $relative = $file['file_path'] ?? '';
    $base = __DIR__ . '/uploads/documents/';
    $leaf = basename($relative);
    $root = realpath($base);
    $valid = $file && $relative === 'uploads/documents/' . $leaf
        && !str_contains($leaf, "\0") && !str_contains($leaf, '\\');
    $path = $valid ? realpath($base . $leaf) : false;
    if (!$path || !$root ||
        dirname($path) !== $root || !is_file($path) || !is_readable($path) || is_link($base . $leaf)) {
        http_response_code(404);
        exit('첨부파일을 찾지 못했습니다.');
    }
    $preview = !isset($_GET['download']) && preg_match('/\.(webp|png|jpe?g|gif)$/iD', $leaf);
    $mime = $preview ? (getimagesize($path)['mime'] ?? '') : '';
    $inline = in_array($mime, ['image/webp', 'image/png', 'image/jpeg', 'image/gif'], true);
    $name = rawurlencode(basename($file['original_name']));
    session_write_close();
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . $name);
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

$line_stmt = $conn->prepare("SELECT a.*, u.nickname as approver_name, u.position FROM e_approvals a JOIN users u ON a.approver_id = u.id WHERE a.document_id = ? ORDER BY a.step_order ASC, a.id ASC");
$line_stmt->bind_param("i", $doc_id); $line_stmt->execute();
$approvals = $line_stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$my_turn = false; $my_approval_id = 0; $deadline_str = "";
$timeout_val = $conn->query("SELECT setting_value FROM site_settings WHERE setting_key='approval_timeout'")->fetch_assoc()['setting_value'] ?? 0;
$timeout_days = (int)$timeout_val;

foreach ($approvals as $app) {
    if ($document['status'] === 'pending' && $app['status'] === 'pending') {
        if ($app['approver_id'] == $current_user_id) {
            $my_turn = true; $my_approval_id = $app['id'];
            if ($timeout_days > 0 && !empty($app['assigned_at'])) {
                $deadline_time = strtotime($app['assigned_at'] . " + $timeout_days days");
                $deadline_str = '결재 기한 ' . date('Y-m-d H:i', $deadline_time);
            }
        }
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= smw_h($document['title']) ?> · 전자결재</title>
    <link rel="stylesheet" href="assets/groupware-shell.css?v=85">
    <link rel="stylesheet" href="assets/approval-evidence.css?v=84">
    <script defer src="assets/approval-evidence.js?v=84"></script>
</head>
<body class="gw-body">
<div class="no-print"><?php smw_render_shell_header('approval', '결재 문서 열람'); ?></div>
<main class="gw-page ae-page">
    <header class="gw-page-head no-print">
        <h1>결재 문서</h1>
        <div class="ae-actions">
            <a class="gw-btn" href="approval_list.php">결재함으로</a>
            <button type="button" class="gw-btn" id="saveImgBtn">이미지 저장</button>
            <button type="button" class="gw-btn" id="aePrint">인쇄</button>
            <?php if ($document['status'] === 'rejected' && $document['author_id'] == $current_user_id): ?>
            <a class="gw-btn gw-primary" href="approval_draft.php?redraft_id=<?= $doc_id ?>">수정 후 재기안</a>
            <?php endif; ?>
        </div>
    </header>
    <article id="captureArea" class="ae-sheet">
        <h2><?= smw_h($document['title']) ?></h2>
        <ol class="ae-line" aria-label="결재 순서">
            <li><span>기안자</span><strong><?= smw_h($document['author_name']) ?></strong><?= smw_h($document['author_pos'] ?? '') ?></li>
            <?php foreach ($approvals as $app): ?>
            <li><span><?= (int)$app['step_order'] ?>차 결재</span><strong><?= smw_h($app['approver_name']) ?></strong>
                <b data-state="<?= smw_h($app['status']) ?>"><?= ['approved'=>'승인','rejected'=>'반려'][$app['status']] ?? '대기' ?></b>
            </li>
            <?php endforeach; ?>
        </ol>
        <dl class="ae-meta">
            <dt>문서 번호</dt><dd>DOC-<?= $doc_id ?></dd>
            <dt>문서 종류</dt><dd><?= ['proposal'=>'품의서','draft'=>'기안서','leave'=>'휴가 신청서'][$document['doc_type']] ?? '문서' ?></dd>
            <dt>기안 일시</dt><dd><?= smw_h($document['created_at']) ?></dd>
            <dt>결재 상태</dt><dd><b data-state="<?= smw_h($document['status']) ?>"><?= ['approved'=>'승인 완료','rejected'=>'반려','pending'=>'진행 중'][$document['status']] ?? '작성 중' ?></b></dd>
        </dl>
        <?php if ($document['doc_type'] === 'leave' && !empty($document['leave_start'])): ?>
        <p><strong>휴가 기간</strong>　<?= smw_h($document['leave_start']) ?> ~ <?= smw_h($document['leave_end']) ?></p>
        <?php endif; ?>
        <div class="toastui-editor-contents"><?= $document['content'] ?></div>

        <?php if ($attachments): ?>
        <section class="ae-section">
            <h3>첨부파일 <span><?= count($attachments) ?>개</span></h3>
            <ul class="ae-files">
                <?php foreach ($attachments as $file):
                    $url = 'approval_process.php?id=' . $doc_id . '&file=' . (int)$file['id'];
                    $name = $file['original_name'];
                    $ext = strtoupper(pathinfo($file['file_path'], PATHINFO_EXTENSION));
                    $isImage = in_array($ext, ['WEBP','PNG','JPG','JPEG','GIF'], true);
                    $bytes = (int)$file['file_size'];
                ?>
                <li>
                    <a class="<?= $isImage ? 'ae-preview' : 'ae-legacy' ?>" href="<?= smw_h($url) ?>" target="_blank" rel="noopener" data-name="<?= smw_h($name) ?>">
                        <?php if ($isImage): ?>
                        <img src="<?= smw_h($url) ?>" alt="미리보기" loading="lazy" width="68" height="80">
                        <?php else: ?>
                        <span class="ae-ext"><?= smw_h($ext) ?></span>
                        <?php endif; ?>
                        <span><?= smw_h($name) ?><small><?= $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : ceil($bytes / 1024) . ' KB' ?><?= $isImage ? ' · 크게 보기' : '' ?></small></span>
                    </a>
                    <a class="gw-btn ae-save no-print" href="<?= smw_h($url) ?>&amp;download=1" download="<?= smw_h($name) ?>" aria-label="<?= smw_h($name) ?> 저장">저장</a>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>

        <?php $comments = array_filter($approvals, static fn($app) => (string)($app['comment'] ?? '') !== ''); ?>
        <?php if ($comments): ?>
        <section class="ae-section">
            <h3>결재 의견</h3>
            <?php foreach ($comments as $app): ?>
            <p><strong><?= smw_h($app['approver_name']) ?></strong>
                <b data-state="<?= smw_h($app['status']) ?>"><?= $app['status'] === 'rejected' ? '반려' : '승인' ?></b>
                <br><?= nl2br(smw_h($app['comment'])) ?></p>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
    </article>

    <?php if ($my_turn): ?>
    <form class="ae-decide no-print" method="POST">
        <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
        <input type="hidden" name="approval_id" value="<?= (int)$my_approval_id ?>">
        <label for="aeComment">결재 의견 <small>필수</small></label>
        <textarea id="aeComment" name="comment" rows="3" placeholder="승인 의견이나 반려 사유를 입력해 주세요." required></textarea>
        <div class="ae-actions">
            <strong><?= smw_h($deadline_str) ?></strong>
            <button class="gw-btn gw-danger" type="submit" name="action" value="reject">반려</button>
            <button class="gw-btn gw-primary" type="submit" name="action" value="approve">승인</button>
        </div>
    </form>
    <?php endif; ?>
</main>
<?php if ($attachments): ?>
<dialog id="aeViewer" aria-labelledby="aeName" class="no-print">
    <div class="ae-actions">
        <strong id="aeName" aria-live="polite"></strong>
        <a class="gw-btn" id="aeDownload" download>저장</a>
        <button type="button" class="gw-btn" id="aeClose" autofocus>닫기</button>
    </div>
    <div id="aeStage" tabindex="0" role="region" aria-label="첨부 이미지">
        <img id="aeImage" alt="">
        <p id="aeError" role="alert" hidden>이미지를 열 수 없습니다. 파일을 저장한 뒤 확인해 주세요.</p>
    </div>
    <div class="ae-actions">
        <button type="button" class="gw-btn" id="aePrev" aria-label="이전 이미지">이전</button>
        <span id="aePage" aria-live="polite"></span>
        <button type="button" class="gw-btn" id="aeNext" aria-label="다음 이미지">다음</button>
        <button type="button" class="gw-btn" id="aeZoomOut" aria-label="축소">−</button>
        <button type="button" class="gw-btn" id="aeFit" aria-label="화면에 맞추기">맞춤</button>
        <button type="button" class="gw-btn" id="aeZoomIn" aria-label="확대">＋</button>
    </div>
</dialog>
<?php endif; ?>
</body>
</html>
