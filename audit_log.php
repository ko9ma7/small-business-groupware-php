<?php
require_once __DIR__ . '/portal_session.php';
error_reporting(0);
ini_set('display_errors', 0);
include 'db_conn.php';
require_once 'groupware_shell.php';

$user = smw_current_user($conn);
if (!$user) {
    header('Location: login.php');
    exit;
}
if ((int)$user['is_admin'] !== 1) {
    http_response_code(403);
    exit('시스템 관리자 권한이 필요합니다.');
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;
$totalResult = $conn->query('SELECT COUNT(*) AS total FROM audit_logs');
$total = $totalResult ? (int)$totalResult->fetch_assoc()['total'] : 0;
$logs = [];
$result = $conn->query(
    "SELECT l.*, u.nickname AS actor_name, u.username AS actor_username
     FROM audit_logs l
     LEFT JOIN users u ON u.id=l.actor_user_id
     ORDER BY l.created_at DESC, l.id DESC
     LIMIT {$perPage} OFFSET {$offset}"
);
if ($result) {
    $logs = $result->fetch_all(MYSQLI_ASSOC);
}
$totalPages = max(1, (int)ceil($total / $perPage));
$portalIdentity = smw_portal_identity($conn);

$actionLabels = [
    'login.success' => '로그인',
    'profile.update' => '내 정보 변경',
    'user.register' => '계정 생성',
    'user.update' => '계정 변경',
    'user.delete' => '계정 삭제',
    'settings.update' => '설정 변경',
    'api_settings.update' => 'API 설정',
    'company.save' => '회사 변경',
    'department.save' => '사업부 변경',
    'organization.assign' => '소속 지정',
    'organization.unassign' => '소속 해제',
    'relation.create' => '업무 관계 연결',
    'relation.delete' => '업무 관계 해제',
    'approval_template.create' => '결재선 생성',
    'approval_template.delete' => '결재선 삭제',
];
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>감사 로그 - <?= smw_h($portalIdentity['name']) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/groupware-shell.css?v=85">
    <link rel="stylesheet" href="assets/legacy-pages.css?v=84">
</head>
<body class="gw-body">
    <?php smw_render_shell_header('audit', '관리 변경 이력', true, (string)$user['nickname']); ?>
    <main class="gw-page legacy-page">
        <header class="gw-page-head">
            <div>
                <h1>감사 로그</h1>
                <p class="legacy-note">로그인과 관리 설정 변경을 최신순으로 표시합니다. 비밀번호와 API 키는 기록하지 않습니다.</p>
            </div>
            <strong class="legacy-count">총 <?= number_format($total) ?>건</strong>
        </header>
        <section class="legacy-panel" aria-label="관리 변경 이력">
            <?php if (!$logs): ?>
                <div class="legacy-empty">
                    <h2>아직 기록된 변경이 없습니다</h2>
                    <p class="legacy-note">관리 설정을 변경하거나 사용자가 로그인하면 여기에 기록됩니다.</p>
                </div>
            <?php else: ?>
                <table class="legacy-table audit-table">
                    <thead>
                        <tr><th scope="col">시각</th><th scope="col">작업</th><th scope="col">실행자</th><th scope="col">내용</th><th scope="col">대상</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td data-label="시각"><?= smw_h(date('Y-m-d H:i', strtotime($log['created_at']))) ?></td>
                                <td data-label="작업"><span class="legacy-tag"><?= smw_h($actionLabels[$log['action']] ?? $log['action']) ?></span></td>
                                <td data-label="실행자"><span><strong><?= smw_h($log['actor_name'] ?: '시스템') ?></strong><small><?= smw_h($log['actor_username'] ?: '-') ?></small></span></td>
                                <td data-label="내용"><?= smw_h($log['summary']) ?></td>
                                <td data-label="대상"><?= smw_h($log['target_type']) ?><?= $log['target_id'] !== null ? ' #' . (int)$log['target_id'] : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
        <?php if ($totalPages > 1): ?>
            <nav class="legacy-pager" aria-label="감사 로그 페이지">
                <?php if ($page > 1): ?><a class="gw-btn" href="?page=<?= $page - 1 ?>">이전</a><?php endif; ?>
                <span><?= $page ?> / <?= $totalPages ?></span>
                <?php if ($page < $totalPages): ?><a class="gw-btn" href="?page=<?= $page + 1 ?>">다음</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </main>
</body>
</html>
