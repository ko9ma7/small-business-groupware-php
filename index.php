<?php
// 파일명: /smw/index.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
include 'db_conn.php';

// ★ [500 에러 원천 차단] DB 패치 중 오류가 나더라도 서버가 뻗지 않게 try-catch로 방어합니다.
try {
    $chk1 = $conn->query("SHOW COLUMNS FROM users LIKE 'birth_type'");
    if ($chk1 && $chk1->num_rows == 0) $conn->query("ALTER TABLE users ADD COLUMN birth_type VARCHAR(10) DEFAULT 'solar'");

    $chk2 = $conn->query("SHOW COLUMNS FROM e_approvals LIKE 'assigned_at'");
    if ($chk2 && $chk2->num_rows == 0) $conn->query("ALTER TABLE e_approvals ADD COLUMN assigned_at TIMESTAMP NULL DEFAULT NULL");

    $conn->query("CREATE TABLE IF NOT EXISTS site_settings (setting_key VARCHAR(50) PRIMARY KEY, setting_value VARCHAR(255) NOT NULL)");
    $conn->query("INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES ('approval_timeout', '0')");

    // ★ 500 에러의 주범이었던 TEXT DEFAULT '' 문법을 호환성 높은 VARCHAR(500)으로 변경
    $conn->query("CREATE TABLE IF NOT EXISTS task_comments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        task_id INT NOT NULL,
        user_id INT NOT NULL,
        content LONGTEXT NOT NULL,
        read_by VARCHAR(500) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $chk3 = $conn->query("SHOW COLUMNS FROM task_comments LIKE 'read_by'");
    if ($chk3 && $chk3->num_rows == 0) $conn->query("ALTER TABLE task_comments ADD COLUMN read_by VARCHAR(500) DEFAULT ''");
} catch (Throwable $e) {
    // DB 세팅 중 충돌이 나도 무시하고 페이지를 정상 출력시킵니다.
}

$uid = (int)$_SESSION['uid'];

$u_res = $conn->query("SELECT * FROM users WHERE id = $uid");
if($u_res && $u_res->num_rows > 0) { $u_info = $u_res->fetch_assoc(); } else { header("Location: logout.php"); exit; }

require_once 'smw_extensions.php';
require_once 'groupware_shell.php';
$portal_identity = smw_portal_identity($conn);
$_SESSION['admin'] = $u_info['is_admin'];
$is_admin = (int)$u_info['is_admin']; 
$erp_queue = [];
$showComments = smw_module_shown('daily') || smw_module_shown('weekly');
$erpVisible = smw_module_shown('erp') && $is_admin === 1;
$today = new DateTimeImmutable('today',new DateTimeZone('Asia/Seoul'));
$todayKst = $today->format('Y-m-d');
$erpDenied = !empty($_SESSION['erp_denied']);
unset($_SESSION['erp_denied']);
try {
    if (smw_module_shown('erp') && $conn->query("SHOW TABLES LIKE 'erp_events'")->num_rows) {
        $overview = erp_overview($conn,$uid,$todayKst);
        $erpVisible = $erpVisible || (bool)$overview;
        $erp_queue = array_filter($overview,
            fn($company)=>$company['pending'] || $company['ready']);
    }
} catch (Throwable $error) {
    // The portal remains available before ERP installation.
    error_log('ERP dashboard #'.$error->getCode());
}

require_once __DIR__ . '/approval_workflow.php';
require_once __DIR__ . '/schedule_helpers.php';
$timeout = $conn->query("SELECT setting_value FROM site_settings WHERE setting_key='approval_timeout'")->fetch_assoc();
if (smw_module_enabled('approval')) smw_expire_approvals($conn, (int)($timeout['setting_value'] ?? 0));
$pending_approvals = [];
$pending_query = "SELECT d.id, d.title, u.nickname as author_name, a.step_order, d.created_at FROM e_approvals a JOIN e_documents d ON a.document_id = d.id JOIN users u ON d.author_id = u.id WHERE a.approver_id = $uid AND a.status = 'pending' AND d.status = 'pending' AND " . smw_current_step_sql() . " ORDER BY a.id ASC";
$p_res = smw_module_shown('approval') ? $conn->query($pending_query) : null;
if ($p_res) $pending_approvals = $p_res->fetch_all(MYSQLI_ASSOC);

require_once __DIR__.'/weekly_report.php';
$commentScope=smw_report_scope($u_info);
$recent_comments = [];
$comment_noti_query = "
    SELECT r.id as task_id, r.plan_content, r.company_name, MAX(c.created_at) as last_comment_time, COUNT(c.id) as unread_count
    FROM task_comments c
    JOIN report_tasks r ON c.task_id = r.id
    WHERE $commentScope AND c.user_id != $uid
      AND IFNULL(c.read_by,'') NOT LIKE '%,$uid,%'
      AND (
          r.user_id = $uid
          OR r.id IN (SELECT DISTINCT task_id FROM task_comments WHERE user_id = $uid)
      )
    GROUP BY r.id, r.plan_content, r.company_name
    ORDER BY last_comment_time DESC
";
$c_res = $showComments ? $conn->query($comment_noti_query) : null;
if ($c_res) $recent_comments = $c_res->fetch_all(MYSQLI_ASSOC);

$birthdays = [];
$schedules = [];
$current_month = $today->format('m');
$month_start = $today->format('Y-m-01');
$month_end = $today->format('Y-m-t');

$b_res = smw_module_shown('people') ? $conn->query("SELECT nickname, position, birth_date, birth_type FROM users WHERE MONTH(birth_date) = '$current_month' ORDER BY DAY(birth_date) ASC") : null;
if ($b_res) $birthdays = $b_res->fetch_all(MYSQLI_ASSOC);

$schedule_filter = smw_schedule_visibility($uid, (bool)$is_admin);
$s_res = smw_module_shown('schedule') ? $conn->query("SELECT title, start_date, end_date FROM schedules
    WHERE start_date <= '$month_end' AND end_date >= '$month_start' AND ($schedule_filter)
    ORDER BY start_date ASC, end_date ASC") : null;
if ($s_res) $schedules = $s_res->fetch_all(MYSQLI_ASSOC);
if (smw_module_shown('schedule') && smw_module_enabled('approval') && $conn->query("SHOW COLUMNS FROM e_documents WHERE Field IN ('leave_start','leave_end')")->num_rows === 2) {
    $leaves = $conn->query("SELECT '내 휴가 · 승인' AS title, leave_start AS start_date, COALESCE(leave_end,leave_start) AS end_date
        FROM e_documents WHERE author_id=$uid AND doc_type='leave' AND status='approved'
        AND leave_start <= '$month_end' AND COALESCE(leave_end,leave_start) >= '$month_start'");
    $schedules = array_merge($schedules, $leaves->fetch_all(MYSQLI_ASSOC));
    usort($schedules, static fn($a, $b) => $a['start_date'] <=> $b['start_date']);
}

$remaining = $past = [];
foreach ($schedules as $event) {
    if ($event['end_date'] < $todayKst) $past[] = $event;
    else $remaining[] = $event;
}
usort($past, static fn($a,$b) => $b['end_date'] <=> $a['end_date']);
$tomorrow = $today->modify('+1 day')->format('Y-m-d');

$dashboard_tasks = [];
$dashboard_task_query = "SELECT target_date, company_name, plan_content, task_category
                         FROM report_tasks WHERE user_id=$uid AND target_date<>'$todayKst' ORDER BY id DESC LIMIT 6";
$dashboard_task_res = smw_module_shown('daily') ? $conn->query($dashboard_task_query) : null;
if ($dashboard_task_res) $dashboard_tasks = $dashboard_task_res->fetch_all(MYSQLI_ASSOC);

$today_tasks = [];
$today_task_query = "SELECT target_date, company_name, plan_content, task_category
                     FROM report_tasks WHERE user_id=$uid AND target_date='$todayKst'
                     ORDER BY id";
$today_task_res = smw_module_shown('daily') ? $conn->query($today_task_query) : null;
if ($today_task_res) $today_tasks = $today_task_res->fetch_all(MYSQLI_ASSOC);

$monday = $today->modify('monday this week');
$week_start = $monday->format('Y-m-d');
$week_end = $monday->modify('+6 days')->format('Y-m-d');
$week_task_counts = [];
$week_count_res = smw_module_shown('daily') ? $conn->query(
    "SELECT t.target_date, COUNT(*) AS total FROM report_tasks t
     WHERE t.user_id=$uid AND t.target_date BETWEEN '$week_start' AND '$week_end'
     GROUP BY t.target_date"
) : null;
if ($week_count_res) while ($row = $week_count_res->fetch_assoc()) $week_task_counts[$row['target_date']] = (int)$row['total'];

$today_label = $today->format('Y년 n월 j일');
$weekday_labels = ['일요일','월요일','화요일','수요일','목요일','금요일','토요일'];
$today_weekday = $weekday_labels[(int)$today->format('w')];
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?= smw_h($portal_identity['name']) ?> 대시보드</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/dashboard.css?v=85">
    <link rel="stylesheet" href="assets/groupware-shell.css?v=85">
    <link rel="stylesheet" href="assets/weekly-comments.css?v=82">
    <script src="assets/weekly-comments.js?v=82" defer></script>
</head>
<body class="gw-body dashboard-body">
    <a href="#main-content" class="gw-skip-link">본문으로 바로가기</a>
    <?php smw_render_shell_header('dashboard', $portal_identity['companies'], $is_admin === 1, (string)$u_info['nickname']); ?>

    <main id="main-content" class="dash" tabindex="-1">
        <?php if (isset($_SESSION['request_expired'])): ?>
            <p class="dash-panel dash-notice" role="alert"><?= smw_h($_SESSION['request_expired']) ?></p>
            <?php unset($_SESSION['request_expired']); ?>
        <?php endif; ?>
        <?php if (isset($_SESSION['module_disabled'])): ?>
            <p class="dash-panel dash-notice" role="status"><?= smw_h($_SESSION['module_disabled']) ?></p>
            <?php unset($_SESSION['module_disabled']); ?>
        <?php endif; ?>
        <?php if ($erpDenied && !$erpVisible): ?>
        <section class="dash-panel dash-notice" role="status"><strong>ERP를 사용할 수 있는 사업자가 없습니다.</strong>
        소속 사업자와 ERP 권한을 포털 관리자에게 확인해 주세요.</section>
        <?php endif; ?>
        <header class="dash-heading">
            <div>
                <p><?= $today_label ?> <?= $today_weekday ?></p>
                <h1><?= smw_h($u_info['nickname']) ?>님의 업무 현황</h1>
            </div>
            <div class="dash-actions">
                <?php if (smw_module_shown('weekly')): ?>
                <a href="weekly_presentation.php?present=1&amp;basis=current_next&amp;date=<?= $todayKst ?>" title="이번 주 실적과 다음 주 계획">이번 주 회의 발표</a>
                <?php endif; ?>
                <?php if (smw_module_shown('messenger')): ?>
                <a href="messenger.php"><i class="fa-regular fa-comments" aria-hidden="true"></i>메신저</a>
                <?php endif; ?>
                <?php if (smw_module_shown('daily')): ?>
                <a class="dash-primary" href="daily.php"><i class="fa-solid fa-pen" aria-hidden="true"></i>일일 업무 작성</a>
                <?php endif; ?>
            </div>
        </header>

        <section class="dash-stats" aria-label="업무 현황 요약">
            <?php if (smw_module_shown('daily')): ?>
            <button type="button" id="todayToggle" aria-expanded="<?= $today_tasks?'true':'false' ?>" aria-controls="todayTrackerBody" onclick="toggleTodayTracker()">
                <span>오늘 업무 <i aria-hidden="true"></i></span>
                <strong><?= count($today_tasks) ?><small>건</small></strong>
            </button>
            <?php endif; ?>
            <?php if (smw_module_shown('approval')): ?>
            <a href="approval_list.php"><span>결재 대기</span><strong><?= count($pending_approvals) ?><small>건</small></strong></a>
            <?php endif; ?>
            <?php if ($showComments): ?>
            <a href="#unreadCommentPanel"><span>안 읽은 코멘트</span><strong><?= array_sum(array_column($recent_comments, 'unread_count')) ?><small>건</small></strong></a>
            <?php endif; ?>
            <?php if (smw_module_shown('schedule')): ?>
            <a href="#dashAgenda"><span>이번 달 일정</span><strong><?= count($schedules) ?><small>건</small></strong></a>
            <?php endif; ?>
        </section>

        <div class="dash-layout">
            <div class="dash-column">
                <?php if (smw_module_shown('daily')): ?>
                <section class="dash-panel dash-batch" id="todayTrackerBody"<?= $today_tasks?'':' hidden' ?>>
                    <header><h2>오늘 업무</h2><a href="daily.php?date=<?= $todayKst ?>#daily-tasks">오늘 기록 보기</a></header>
                    <?php if (!$today_tasks): ?><p>오늘 등록한 업무가 없습니다. <a href="daily.php">업무 작성</a></p><?php endif; ?>
                    <?php foreach ($today_tasks as $task): ?>
                        <a class="dash-row" href="daily.php?date=<?= $todayKst ?>#daily-tasks">
                            <span><b><?= smw_h($task['plan_content']) ?></b><small><?= smw_h($task['company_name']) ?> · <?= smw_h($task['task_category']) ?></small></span>
                        </a>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>
                <?php if ($pending_approvals): ?>
                <section class="dash-panel dash-batch">
                    <header><h2>결재 대기</h2><a href="approval_list.php">결재함</a></header>
                    <?php foreach ($pending_approvals as $doc): ?>
                        <a class="dash-row" href="approval_process.php?id=<?= (int)$doc['id'] ?>">
                            <span><b><?= smw_h($doc['title']) ?></b><small><?= smw_h($doc['author_name']) ?> 기안 · <?= substr($doc['created_at'], 0, 10) ?></small></span>
                            <em><?= (int)$doc['step_order'] ?>차 결재</em>
                        </a>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>

                <?php if ($erp_queue): ?>
                <section class="dash-panel dash-batch">
                    <header><h2>ERP 처리 대기</h2><a href="erp.php">사업 관리</a></header>
                    <?php foreach ($erp_queue as $org): ?>
                    <div class="dash-erp">
                        <a href="erp.php?company=<?= (int)$org['id'] ?>"><?= smw_h($org['name']) ?></a>
                        <div>
                            <?php if ($org['pending']): ?><a href="erp.php?company=<?= (int)$org['id'] ?>&amp;tab=docs&amp;status=pending">승인 대기 <b><?= (int)$org['pending'] ?>건</b></a><?php endif; ?>
                            <?php if ($org['ready']): ?><a href="erp.php?company=<?= (int)$org['id'] ?>&amp;tab=docs&amp;status=approved">전환·입출고 대기 <b><?= (int)$org['ready'] ?>건</b></a><?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>
                <?php if ($showComments): ?>
                <section class="dash-panel dash-batch<?= $recent_comments?'':' dash-clear' ?>" id="unreadCommentPanel" tabindex="-1">
                    <header><h2>안 읽은 코멘트</h2></header>
                    <?php if (!$recent_comments): ?><p>새 코멘트가 없습니다.</p><?php endif; ?>
                    <?php foreach ($recent_comments as $c): ?>
                        <button type="button" class="dash-row" data-week-comment="<?= (int)$c['task_id'] ?>"
                                data-title="<?= smw_h('[' . $c['company_name'] . '] ' . $c['plan_content']) ?>">
                            <span><b><?= smw_h($c['plan_content']) ?></b><small><?= smw_h($c['company_name']) ?> · <?= date('m.d H:i', strtotime($c['last_comment_time'])) ?></small></span>
                            <em><?= (int)$c['unread_count'] ?>건 읽기</em>
                        </button>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>

                <?php if (smw_module_shown('daily') && ($dashboard_tasks || !$today_tasks)): ?>
                <section class="dash-panel dash-batch">
                    <header><h2><?= $today_tasks?'다른 날짜의 최근 업무':'최근 작성 업무' ?></h2><a href="task_history.php">전체 기록</a></header>
                    <?php if (!$dashboard_tasks): ?><p>아직 등록한 업무가 없습니다. <a href="daily.php">첫 업무 작성</a></p><?php endif; ?>
                    <?php foreach ($dashboard_tasks as $task): ?>
                        <a href="daily.php?date=<?= smw_h($task['target_date']) ?>#daily-tasks" class="dash-row">
                            <time datetime="<?= smw_h($task['target_date']) ?>"><?= date('m.d', strtotime($task['target_date'])) ?></time>
                            <span><b><?= smw_h($task['plan_content']) ?></b><small><?= smw_h($task['company_name']) ?> · <?= smw_h($task['task_category']) ?></small></span>
                            <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>
                <nav class="dash-panel" aria-label="업무 바로가기">
                    <header><h2>업무 바로가기</h2></header>
                    <div class="dash-links">
                        <?php
                        $links = [
                            ['daily.php', 'pen-to-square', '일일 업무'],
                            ['weekly_presentation.php', 'chart-column', '주간 회의'],
                            ['task_history.php', 'clock-rotate-left', '업무 기록'],
                            ['approval_draft.php', 'file-signature', '결재 작성'],
                            ['approval_list.php', 'box-archive', '결재함'],
                            ...($erpVisible ? [['erp.php', 'boxes-stacked', '사업 관리 ERP'],
                                ['erp.php?tab=monitor','chart-column','ERP 경영 현황']] : []),
                            ['board.php', 'clipboard-list', '사내 게시판'],
                            ['messenger.php', 'comments', '메신저'],
                            ['address_book.php', 'address-book', '주소록'],
                            ['schedule.php', 'calendar-days', '사내 일정'],
                        ];
                        if ($is_admin) $links[] = ['organization_admin.php', 'sitemap', '조직 관리'];
                        $links = array_filter($links, static function ($link) {
                            $keys = smw_module_routes(explode('?', $link[0])[0]);
                            return !$keys || smw_module_shown($keys[0]);
                        });
                        if (!$links) $links[] = ['profile.php', 'user-gear', '내 정보'];
                        foreach ($links as [$url, $icon, $label]): ?>
                            <a href="<?= $url ?>"><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i><?= $label ?></a>
                        <?php endforeach; ?>
                    </div>
                </nav>
            </div>

            <div class="dash-column">
                <?php if (smw_module_shown('schedule')): ?>
                <section class="dash-panel dash-batch" id="dashAgenda" tabindex="-1">
                    <header><h2><?= (int)$current_month ?>월 사내 일정</h2><a href="schedule.php?month=<?= $today->format('Y-m') ?>">일정 관리</a></header>
                    <?php if (!$remaining): ?><p><?= $past?'이번 달 남은 일정이 없습니다.':'이번 달 등록된 일정이 없습니다.' ?></p><?php endif; ?>
                    <?php foreach ($remaining as $event):
                        $day = max($todayKst, $event['start_date']);
                        $when = $day === $todayKst ? '오늘' : ($day === $tomorrow ? '내일' : date('n/j', strtotime($day)));
                    ?>
                        <a class="dash-row" href="schedule.php?month=<?= $today->format('Y-m') ?>#day-<?= smw_h($day) ?>">
                            <time datetime="<?= smw_h($day) ?>"<?= $day===$todayKst?' aria-current="date"':'' ?>><?= $when ?></time>
                            <span><b><?= smw_h($event['title']) ?></b>
                                <small><?= date('m.d', strtotime($event['start_date'])) ?><?= $event['start_date'] !== $event['end_date'] ? ' – ' . date('m.d', strtotime($event['end_date'])) : '' ?></small>
                            </span>
                        </a>
                    <?php endforeach; ?>
                    <?php if ($past): ?>
                    <details class="dash-past">
                        <summary>지난 일정 <?= count($past) ?>건</summary>
                        <?php foreach ($past as $event): ?>
                            <a class="dash-row" href="schedule.php?month=<?= $today->format('Y-m') ?>#day-<?= smw_h($event['end_date']) ?>">
                                <time datetime="<?= smw_h($event['end_date']) ?>"><?= date('n/j', strtotime($event['end_date'])) ?></time>
                                <span><?= smw_h($event['title']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </details>
                    <?php endif; ?>
                </section>
                <?php endif; ?>
                <?php if (smw_module_shown('daily')): ?>
                <section class="dash-panel">
                    <header><h2>이번 주 업무</h2><span><?= array_sum($week_task_counts) ?>건</span></header>
                    <div class="dash-week">
                        <?php
                        $short_days = ['월','화','수','목','금','토','일'];
                        $peak = max(array_merge([1], $week_task_counts));
                        foreach ($short_days as $i => $label):
                            $day = $monday->modify("+$i days")->format('Y-m-d');
                            $count = $week_task_counts[$day] ?? 0;
                        ?>
                            <a href="daily.php?date=<?= $day ?>#daily-tasks" <?= $day === $todayKst ? 'aria-current="date"' : '' ?>
                               aria-label="<?= $day ?> <?= $label ?>요일 업무 <?= $count ?>건">
                                <b><?= $count ?></b>
                                <span aria-hidden="true" style="--fill:<?= round(100 * $count / $peak) ?>%"></span>
                                <?= $label ?><small><?= date('n/j', strtotime($day)) ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <footer><a href="daily.php">업무 작성</a><?php if (smw_module_shown('weekly')): ?><a href="weekly_presentation.php">주간 회의</a><?php endif; ?></footer>
                </section>
                <?php endif; ?>

                <?php if (smw_module_shown('people') && $birthdays): ?>
                <section class="dash-panel dash-batch">
                    <header><h2><?= (int)$current_month ?>월 생일</h2></header>
                    <?php foreach ($birthdays as $b): ?>
                        <div class="dash-row">
                            <time><?= date('j', strtotime($b['birth_date'])) ?>일</time>
                            <span><?= smw_h($b['nickname']) ?> <?= smw_h($b['position']) ?></span>
                            <small><?= $b['birth_type'] === 'lunar' ? '음력' : '양력' ?></small>
                        </div>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <dialog id="weekComments" data-csrf="<?= smw_h(smw_csrf_token()) ?>" aria-labelledby="weekCommentTitle"></dialog>
    <script>
        document.getElementById('weekComments').addEventListener('close',()=>location.reload());
        // Long queues remain accessible without taking over the initial screen.
        document.querySelectorAll('.dash-batch').forEach((panel, index) => {
            const rows = Array.from(panel.querySelectorAll(':scope > .dash-row, :scope > .dash-erp'));
            if (rows.length <= 4) return;
            const toggle = document.createElement('button');
            const rest = document.createElement('div');
            rest.id = 'dash-extra-' + index;
            rest.hidden = true;
            rows[4].before(rest, toggle);
            rest.append(...rows.slice(4));
            toggle.type = 'button';
            toggle.className = 'dash-more';
            toggle.setAttribute('aria-controls', rest.id);
            const title = panel.querySelector('h2').textContent;
            const update = () => {
                toggle.setAttribute('aria-expanded', String(!rest.hidden));
                toggle.textContent = rest.hidden ? (rows.length - 4) + '건 더 보기' : '접기';
                toggle.setAttribute('aria-label', title + ' ' + toggle.textContent);
            };
            update();
            toggle.onclick = () => {
                rest.hidden = !rest.hidden;
                update();
                if (!rest.hidden) {
                    const first = rest.querySelector('a,button') || rest;
                    if (first === rest) first.tabIndex = -1;
                    first.focus({preventScroll:true});
                    first.scrollIntoView({block:'nearest'});
                }
            };
        });
        function toggleTodayTracker() {
            const body = document.getElementById('todayTrackerBody');
            body.hidden = !body.hidden;
            document.getElementById('todayToggle').setAttribute('aria-expanded', String(!body.hidden));
        }

    </script>
</body>
</html>
