<?php
require_once __DIR__ . '/portal_session.php';
if (!isset($_SESSION['uid'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/groupware_shell.php';
require_once __DIR__ . '/schedule_helpers.php';
$user = smw_current_user($conn);
if (!$user) { header('Location: logout.php'); exit; }
$uid = (int)$user['id'];
$is_admin = (int)$user['is_admin'] === 1;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$companies = array_column($conn->query("SELECT c.id,c.name,oa.is_primary FROM companies c
    LEFT JOIN user_org_assignments oa ON oa.company_id=c.id AND oa.user_id=$uid
    WHERE c.is_active=1 " . ($is_admin ? '' : 'AND oa.user_id IS NOT NULL') . "
    ORDER BY oa.is_primary DESC,c.sort_order,c.name")->fetch_all(MYSQLI_ASSOC), null, 'id');

$message = $_SESSION['schedule_notice'] ?? '';
unset($_SESSION['schedule_notice']);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    try {
        [$month, $_SESSION['schedule_notice']] = smw_schedule_save($conn, $uid, $is_admin, $companies, $_POST);
        header("Location: schedule.php?month=$month", true, 303);
        exit;
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = '일정을 저장할 수 없습니다. 데이터베이스 설정을 확인해 주세요.';
    }
}

$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Seoul')))->format('Y-m-d');
$month = (string)($_GET['month'] ?? '');
if (!smw_schedule_date($month . '-01')) $month = substr($today, 0, 7);
$first = new DateTimeImmutable($month . '-01');
$start = $first->format('Y-m-d');
$end = $first->format('Y-m-t');
$defaultDate = substr($today, 0, 7) === $month ? $today : $start;
$visibility = smw_schedule_visibility($uid, $is_admin);
$events = $conn->query("SELECT schedules.*,u.nickname,scope.company_id,c.name AS company_name
    FROM schedules
    LEFT JOIN users u ON u.id=schedules.author_id
    LEFT JOIN schedule_scopes scope ON scope.schedule_id=schedules.id
    LEFT JOIN companies c ON c.id=scope.company_id
    WHERE start_date<='$end' AND end_date>='$start' AND ($visibility)")->fetch_all(MYSQLI_ASSOC);
if (smw_module_enabled('approval')) {
    try {
        $leaveRows = $conn->query("SELECT leave_start AS start_date,COALESCE(leave_end,leave_start) AS end_date
        FROM e_documents WHERE author_id=$uid AND doc_type='leave' AND status='approved'
        AND leave_start<='$end' AND COALESCE(leave_end,leave_start)>='$start'");
        while ($leave = $leaveRows->fetch_assoc()) {
            $events[] = $leave + ['title' => '내 휴가 · 승인', 'private' => true];
        }
    } catch (mysqli_sql_exception $e) {
        if (!in_array($e->getCode(), [1054, 1146], true)) throw $e;
    }
}
usort($events, static function ($a, $b) {
    return [$a['start_date'], $a['id'] ?? 0] <=> [$b['start_date'], $b['id'] ?? 0];
});
$defaultCompany = $companies ? array_key_first($companies) : 0;
?>
<!doctype html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>사내 일정</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/schedule.css">
</head>
<body class="gw-body">
<?php smw_render_shell_header('schedule', '사내 일정', $is_admin, $user['nickname'] ?? ''); ?>
<main class="schedule">
    <header><h1>사내 일정</h1><button id="new-event" class="primary gw-btn gw-primary" type="button">일정 추가</button></header>
    <?php if ($error): ?><p role="alert"><?= smw_h($error) ?></p>
    <?php elseif ($message): ?><p role="status"><?= smw_h($message) ?></p><?php endif; ?>
    <div class="schedule-grid">
        <section aria-label="월별 달력">
            <header>
                <a href="?month=<?= $first->modify('-1 month')->format('Y-m') ?>" aria-label="이전 달">‹</a>
                <h2><?= $first->format('Y년 n월') ?></h2>
                <a href="?month=<?= $first->modify('+1 month')->format('Y-m') ?>" aria-label="다음 달">›</a>
                <a href="schedule.php">이번 달</a>
            </header>
            <div class="calendar">
                <?php foreach (['일','월','화','수','목','금','토'] as $day): ?><span><?= $day ?></span><?php endforeach; ?>
                <?php for ($i = 1; $i <= (int)$first->format('t'); $i++):
                    $date = sprintf('%s-%02d', $month, $i); ?>
                    <button type="button" data-day="<?= $date ?>" aria-label="<?= $date ?>" aria-pressed="false"
                        <?= $date === $today ? 'aria-current="date"' : '' ?>
                        <?= $i === 1 ? 'style="grid-column:' . ((int)$first->format('w') + 1) . '"' : '' ?>><?= $i ?></button>
                <?php endfor; ?>
            </div>
            <p>점이 있는 날에 일정이 있습니다. 날짜를 선택하면 해당 일정을 모아 봅니다.</p>
        </section>
        <section aria-label="일정 목록">
            <header>
                <h2 id="event-count" tabindex="-1" aria-live="polite">월 전체 <?= count($events) ?>건</h2>
                <button id="clear-day" type="button" hidden>날짜 해제</button>
                <select id="scope-filter" aria-label="공개 범위로 일정 찾기">
                    <option value="">모든 일정</option><option value="0">전사 공통</option>
                    <?php foreach ($companies as $id => $company): ?>
                        <option value="<?= (int)$id ?>"><?= smw_h($company['name']) ?></option>
                    <?php endforeach; ?>
                    <?php if (smw_module_enabled('approval')): ?><option value="private">내 승인 휴가</option><?php endif; ?>
                </select>
            </header>
            <?php foreach ($events as $event):
                $private = !empty($event['private']);
                $scope = (int)($event['company_id'] ?? 0);
                $canEdit = !$private && ($is_admin || (int)$event['author_id'] === $uid);
                $dateText = $event['start_date'] === $event['end_date'] ? $event['start_date'] : $event['start_date'] . ' ~ ' . $event['end_date'];
            ?>
                <article data-start="<?= smw_h($event['start_date']) ?>" data-end="<?= smw_h($event['end_date']) ?>" data-scope="<?= $private ? 'private' : $scope ?>">
                    <div>
                        <time><?= smw_h($dateText) ?></time>
                        <h3><?= smw_h($event['title']) ?></h3>
                        <small><?= $private ? '나만 보기' : smw_h(($scope ? ($event['company_name'] ?? '이전 사업자') : '전사 공통') . ' · ' . ($event['nickname'] ?? '이전 직원')) ?></small>
                    </div>
                    <?php if ($canEdit): ?>
                        <div class="event-actions">
                            <?php if (!$scope || isset($companies[$scope])): ?>
                                <button type="button" data-edit="<?= (int)$event['id'] ?>">수정</button>
                            <?php endif; ?>
                            <form method="post" class="remove-event">
                                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="schedule_id" value="<?= (int)$event['id'] ?>">
                                <input type="hidden" name="version" value="<?= smw_schedule_version($event) ?>">
                                <button type="submit">삭제</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
            <p id="empty-events" <?= $events ? 'hidden' : '' ?>>등록된 일정이 없습니다.</p>
        </section>
    </div>
    <dialog id="event-editor" aria-labelledby="event-heading">
        <form method="post" id="event-form">
            <header><h2 id="event-heading">일정 추가</h2><button type="button" id="close-event">닫기</button></header>
            <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="schedule_id">
            <input type="hidden" name="version">
            <label>일정 내용<input name="title" maxlength="255" required autofocus></label>
            <label>공개 범위
                <select name="company_id" required aria-describedby="scope-help">
                    <?php foreach ($companies as $id => $company): ?>
                        <option value="<?= (int)$id ?>" <?= $defaultCompany == $id ? 'selected' : '' ?>><?= smw_h($company['name']) ?></option>
                    <?php endforeach; ?>
                    <option value="0">전사 공통</option>
                </select>
            </label>
            <p id="scope-help"></p>
            <label>시작일<input name="start_date" type="date" required value="<?= $defaultDate ?>"></label>
            <label>종료일 <small>하루 일정은 비워 두세요.</small><input name="end_date" type="date"></label>
            <button class="primary" type="submit">저장</button>
        </form>
    </dialog>
</main>
<script src="assets/schedule.js?v=85"></script>
</body>
</html>
