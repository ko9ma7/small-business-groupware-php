<?php
// 파일명: /smw/index.php
session_start();
error_reporting(0); ini_set('display_errors', 0);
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

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
$uid = (int)$_SESSION['uid'];

$u_res = $conn->query("SELECT * FROM users WHERE id = $uid");
if($u_res && $u_res->num_rows > 0) { $u_info = $u_res->fetch_assoc(); } else { header("Location: logout.php"); exit; }

require_once 'smw_extensions.php';
require_once 'groupware_shell.php';
$portal_identity = smw_portal_identity($conn);
$_SESSION['admin'] = $u_info['is_admin'];
$is_admin = (int)$u_info['is_admin']; 
$erp_queue = [];
try {
    require_once __DIR__.'/erp_core.php';
    if ($conn->query("SHOW TABLES LIKE 'erp_events'")->num_rows) {
        $erp_queue = array_filter(erp_overview($conn,$uid,(new DateTimeImmutable('now',new DateTimeZone('Asia/Seoul')))->format('Y-m-d')),
            fn($company)=>$company['pending'] || $company['ready']);
    }
} catch (Throwable $error) {
    // The portal remains available before ERP installation.
    error_log('ERP dashboard #'.$error->getCode());
}
$position = htmlspecialchars($u_info['position'] ?? '사원');

require_once __DIR__ . '/approval_workflow.php';
require_once __DIR__ . '/schedule_helpers.php';
$timeout = $conn->query("SELECT setting_value FROM site_settings WHERE setting_key='approval_timeout'")->fetch_assoc();
smw_expire_approvals($conn, (int)($timeout['setting_value'] ?? 0));
$pending_approvals = [];
$pending_query = "SELECT d.id, d.title, u.nickname as author_name, a.step_order, d.created_at FROM e_approvals a JOIN e_documents d ON a.document_id = d.id JOIN users u ON d.author_id = u.id WHERE a.approver_id = $uid AND a.status = 'pending' AND d.status = 'pending' AND " . smw_current_step_sql() . " ORDER BY a.id ASC";
$p_res = $conn->query($pending_query);
if ($p_res) $pending_approvals = $p_res->fetch_all(MYSQLI_ASSOC);

$recent_comments = [];
$comment_noti_query = "
    SELECT t.id as task_id, t.plan_content, t.company_name, MAX(c.created_at) as last_comment_time, COUNT(c.id) as unread_count
    FROM task_comments c
    JOIN report_tasks t ON c.task_id = t.id
    WHERE c.user_id != $uid 
      AND IFNULL(c.read_by,'') NOT LIKE '%,$uid,%'
      AND (
          t.user_id = $uid 
          OR t.id IN (SELECT DISTINCT task_id FROM task_comments WHERE user_id = $uid)
      )
    GROUP BY t.id, t.plan_content, t.company_name
    ORDER BY last_comment_time DESC
";
$c_res = $conn->query($comment_noti_query);
if ($c_res) $recent_comments = $c_res->fetch_all(MYSQLI_ASSOC);

$birthdays = [];
$schedules = [];
$current_month = date('m');
$month_start = date('Y-m-01');
$month_end = date('Y-m-t');

$b_res = $conn->query("SELECT nickname, position, birth_date, birth_type FROM users WHERE MONTH(birth_date) = '$current_month' ORDER BY DAY(birth_date) ASC");
if ($b_res) $birthdays = $b_res->fetch_all(MYSQLI_ASSOC);

$schedule_filter = smw_schedule_visibility($uid, (bool)$is_admin);
$s_res = $conn->query("SELECT title, start_date, end_date FROM schedules
    WHERE start_date <= '$month_end' AND end_date >= '$month_start' AND ($schedule_filter)
    ORDER BY start_date ASC, end_date ASC");
if ($s_res) $schedules = $s_res->fetch_all(MYSQLI_ASSOC);
if ($conn->query("SHOW COLUMNS FROM e_documents WHERE Field IN ('leave_start','leave_end')")->num_rows === 2) {
    $leaves = $conn->query("SELECT '내 휴가 · 승인' AS title, leave_start AS start_date, COALESCE(leave_end,leave_start) AS end_date
        FROM e_documents WHERE author_id=$uid AND doc_type='leave' AND status='approved'
        AND leave_start <= '$month_end' AND COALESCE(leave_end,leave_start) >= '$month_start'");
    $schedules = array_merge($schedules, $leaves->fetch_all(MYSQLI_ASSOC));
    usort($schedules, static fn($a, $b) => $a['start_date'] <=> $b['start_date']);
}

$dashboard_tasks = [];
$dashboard_task_query = "SELECT t.id, t.target_date, t.company_name, t.plan_content, t.task_category,
                                u.nickname AS target_name, m.created_by
                         FROM report_tasks t
                         JOIN users u ON u.id=t.user_id
                         LEFT JOIN report_task_meta m ON m.task_id=t.id
                         WHERE t.user_id=$uid
                         ORDER BY t.id DESC LIMIT 6";
$dashboard_task_res = $conn->query($dashboard_task_query);
if ($dashboard_task_res) $dashboard_tasks = $dashboard_task_res->fetch_all(MYSQLI_ASSOC);

$today_tasks = [];
$today_task_query = "SELECT t.id, t.target_date, t.company_name, t.plan_content, t.task_category,
                            u.nickname AS target_name, m.created_by
                     FROM report_tasks t
                     JOIN users u ON u.id=t.user_id
                     LEFT JOIN report_task_meta m ON m.task_id=t.id
                     WHERE t.user_id=$uid AND t.target_date=CURDATE()
                     ORDER BY t.id";
$today_task_res = $conn->query($today_task_query);
if ($today_task_res) $today_tasks = $today_task_res->fetch_all(MYSQLI_ASSOC);

$week_start = date('Y-m-d', strtotime('monday this week'));
$week_end = date('Y-m-d', strtotime($week_start . ' +6 days'));
$week_task_counts = [];
$week_count_res = $conn->query(
    "SELECT t.target_date, COUNT(DISTINCT t.id) AS total FROM report_tasks t
     LEFT JOIN report_task_meta m ON m.task_id=t.id
     WHERE t.user_id=$uid AND t.target_date BETWEEN '$week_start' AND '$week_end'
     GROUP BY t.target_date"
);
if ($week_count_res) while ($row = $week_count_res->fetch_assoc()) $week_task_counts[$row['target_date']] = (int)$row['total'];

$today_label = date('Y년 n월 j일');
$weekday_labels = ['일요일','월요일','화요일','수요일','목요일','금요일','토요일'];
$today_weekday = $weekday_labels[(int)date('w')];
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?= smw_h($portal_identity['name']) ?> 대시보드</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://uicdn.toast.com/editor/latest/toastui-editor.min.css" />
    <link rel="stylesheet" href="assets/dashboard.css?v=5">
    <link rel="stylesheet" href="assets/groupware-shell.css?v=4">
    <style>
        body { font-family: 'Malgun Gothic', sans-serif; }
        .toast-content p { display: inline; }
        .toast-content img { display: none; }
    </style>
</head>
<body class="gw-body dashboard-body">
    <a href="#main-content" class="gw-skip-link">본문으로 바로가기</a>
    <?php smw_render_shell_header('dashboard', $portal_identity['companies'], $is_admin === 1, (string)$u_info['nickname']); ?>

    <main id="main-content" class="dash" tabindex="-1">
        <header class="dash-heading">
            <div>
                <p><?= $today_label ?> <?= $today_weekday ?></p>
                <h1><?= smw_h($u_info['nickname']) ?>님의 업무 현황</h1>
            </div>
            <div class="dash-actions">
                <a href="messenger.php"><i class="fa-regular fa-comments" aria-hidden="true"></i>메신저</a>
                <a class="dash-primary" href="daily.php"><i class="fa-solid fa-pen" aria-hidden="true"></i>일일 업무 작성</a>
            </div>
        </header>

        <section class="dash-stats" aria-label="업무 현황 요약">
            <button type="button" id="todayToggle" aria-expanded="false" aria-controls="todayTrackerBody" onclick="toggleTodayTracker()">
                <span>오늘 업무 <i aria-hidden="true"></i></span>
                <strong><?= count($today_tasks) ?><small>건</small></strong>
            </button>
            <a href="approval_list.php"><span>결재 대기</span><strong><?= count($pending_approvals) ?><small>건</small></strong></a>
            <a href="#unreadCommentPanel"><span>안 읽은 코멘트</span><strong><?= array_sum(array_column($recent_comments, 'unread_count')) ?><small>건</small></strong></a>
            <a href="schedule.php"><span>이번 달 일정</span><strong><?= count($schedules) ?><small>건</small></strong></a>
        </section>

        <section class="dash-panel dash-tracker" id="todayTrackerBody" hidden>
            <header><h2>오늘 업무</h2><a href="daily.php">업무 작성</a></header>
            <?php if (!$today_tasks): ?><p>오늘 등록한 업무가 없습니다.</p><?php endif; ?>
            <?php foreach ($today_tasks as $task): ?>
                <a class="dash-row" href="daily.php?date=<?= smw_h($task['target_date']) ?>#daily-tasks"><span><b><?= smw_h($task['plan_content']) ?></b><small><?= smw_h($task['company_name']) ?> · <?= smw_h($task['task_category']) ?></small></span></a>
            <?php endforeach; ?>
        </section>

        <div class="dash-layout">
            <div class="dash-column">
                <?php if ($erp_queue): ?>
                <section class="dash-panel">
                    <header><h2>ERP 처리 대기</h2><a href="erp.php">사업 관리</a></header>
                    <?php foreach ($erp_queue as $org): ?>
                    <a class="dash-row" href="erp.php?company=<?= (int)$org['id'] ?>&amp;tab=docs&amp;status=<?= $org['pending']?'pending':'approved' ?>">
                        <span><b><?= smw_h($org['name']) ?></b><small>승인 대기 <?= (int)$org['pending'] ?>건 · 전환·입출고 대기 <?= (int)$org['ready'] ?>건</small></span>
                    </a>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>
                <?php if ($pending_approvals): ?>
                <section class="dash-panel">
                    <header><h2>결재 대기</h2><a href="approval_list.php">결재함</a></header>
                    <?php foreach ($pending_approvals as $doc): ?>
                        <a class="dash-row" href="approval_process.php?id=<?= (int)$doc['id'] ?>">
                            <span><b><?= smw_h($doc['title']) ?></b><small><?= smw_h($doc['author_name']) ?> 기안 · <?= substr($doc['created_at'], 0, 10) ?></small></span>
                            <em><?= (int)$doc['step_order'] ?>차 결재</em>
                        </a>
                    <?php endforeach; ?>
                </section>
                <?php endif; ?>

                <section class="dash-panel" id="unreadCommentPanel" tabindex="-1">
                    <header><h2>안 읽은 코멘트</h2></header>
                    <?php if (!$recent_comments): ?><p>새 코멘트가 없습니다.</p><?php endif; ?>
                    <?php foreach ($recent_comments as $c): ?>
                        <button type="button" class="dash-row" onclick="openDashboardComment(<?= (int)$c['task_id'] ?>, this.dataset.title)"
                                data-title="<?= smw_h('[' . $c['company_name'] . '] ' . $c['plan_content']) ?>">
                            <span><b><?= smw_h($c['plan_content']) ?></b><small><?= smw_h($c['company_name']) ?> · <?= date('m.d H:i', strtotime($c['last_comment_time'])) ?></small></span>
                            <em><?= (int)$c['unread_count'] ?>건 읽기</em>
                        </button>
                    <?php endforeach; ?>
                </section>

                <section class="dash-panel">
                    <header><h2>최근 작성 업무</h2><a href="task_history.php">전체 기록</a></header>
                    <?php if (!$dashboard_tasks): ?><p>최근 작성한 업무가 없습니다.</p><?php endif; ?>
                    <?php foreach ($dashboard_tasks as $task): ?>
                        <a href="daily.php?date=<?= smw_h($task['target_date']) ?>#daily-tasks" class="dash-row">
                            <time datetime="<?= smw_h($task['target_date']) ?>"><?= date('m.d', strtotime($task['target_date'])) ?></time>
                            <span><b><?= smw_h($task['plan_content']) ?></b><small><?= smw_h($task['target_name']) ?> · <?= smw_h($task['company_name']) ?> · <?= smw_h($task['task_category']) ?></small></span>
                            <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
                        </a>
                    <?php endforeach; ?>
                </section>
                <nav class="dash-panel" aria-label="업무 바로가기">
                    <header><h2>업무 바로가기</h2></header>
                    <div class="dash-links">
                        <?php
                        $links = [
                            ['daily.php', 'pen-to-square', '일일 업무'],
                            ['weekly_presentation.php', 'chart-column', '주간 보고'],
                            ['task_history.php', 'clock-rotate-left', '업무 기록'],
                            ['approval_draft.php', 'file-signature', '결재 작성'],
                            ['approval_list.php', 'box-archive', '결재함'],
                            ['erp.php', 'boxes-stacked', '사업 관리 ERP'],
                            ['board.php', 'clipboard-list', '사내 게시판'],
                            ['messenger.php', 'comments', '메신저'],
                            ['address_book.php', 'address-book', '주소록'],
                            ['schedule.php', 'calendar-days', '사내 일정'],
                        ];
                        if ($is_admin) $links[] = ['organization_admin.php', 'sitemap', '조직 관리'];
                        foreach ($links as [$url, $icon, $label]): ?>
                            <a href="<?= $url ?>"><i class="fa-solid fa-<?= $icon ?>" aria-hidden="true"></i><?= $label ?></a>
                        <?php endforeach; ?>
                    </div>
                </nav>
            </div>

            <div class="dash-column">
                <section class="dash-panel">
                    <header><h2>이번 주 업무</h2><span><?= array_sum($week_task_counts) ?>건</span></header>
                    <div class="dash-week">
                        <?php
                        $short_days = ['월','화','수','목','금','토','일'];
                        $peak = max(array_merge([1], $week_task_counts));
                        foreach ($short_days as $i => $label):
                            $day = date('Y-m-d', strtotime($week_start . " +$i days"));
                            $count = $week_task_counts[$day] ?? 0;
                        ?>
                            <a href="daily.php?date=<?= $day ?>#daily-tasks" <?= $day === date('Y-m-d') ? 'aria-current="date"' : '' ?>
                               aria-label="<?= $day ?> <?= $label ?>요일 업무 <?= $count ?>건">
                                <b><?= $count ?></b>
                                <span aria-hidden="true" style="--fill:<?= round(100 * $count / $peak) ?>%"></span>
                                <?= $label ?><small><?= date('n/j', strtotime($day)) ?></small>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <footer><a href="daily.php">업무 작성</a><a href="weekly_presentation.php">주간 보고</a></footer>
                </section>

                <section class="dash-panel">
                    <header><h2><?= (int)$current_month ?>월 사내 일정</h2><a href="schedule.php">일정 관리</a></header>
                    <?php if (!$schedules): ?><p>이번 달 등록된 일정이 없습니다.</p><?php endif; ?>
                    <?php foreach ($schedules as $s): ?>
                        <a class="dash-row" href="schedule.php">
                            <span>
                                <small><?= date('m.d', strtotime($s['start_date'])) ?><?= $s['start_date'] !== $s['end_date'] ? ' – ' . date('m.d', strtotime($s['end_date'])) : '' ?></small>
                                <b><?= smw_h($s['title']) ?></b>
                            </span>
                        </a>
                    <?php endforeach; ?>
                </section>

                <section class="dash-panel">
                    <header><h2><?= (int)$current_month ?>월 생일</h2></header>
                    <?php if (!$birthdays): ?><p>이번 달 생일인 직원이 없습니다.</p><?php endif; ?>
                    <?php foreach ($birthdays as $b): ?>
                        <div class="dash-row">
                            <time><?= date('j', strtotime($b['birth_date'])) ?>일</time>
                            <span><?= smw_h($b['nickname']) ?> <?= smw_h($b['position']) ?></span>
                            <small><?= $b['birth_type'] === 'lunar' ? '음력' : '양력' ?></small>
                        </div>
                    <?php endforeach; ?>
                </section>
            </div>
        </div>
    </main>

    <dialog id="commentModal" aria-labelledby="commentTaskTitle">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-3xl flex flex-col h-[85vh] overflow-hidden">
            <div class="p-4 border-b bg-blue-800 text-white flex justify-between items-center">
                <h3 class="font-bold text-lg"><i class="fa-solid fa-comments mr-2"></i>업무 코멘트: <span id="commentTaskTitle" class="text-blue-100 text-sm"></span></h3>
                <button onclick="closeCommentModal()" aria-label="코멘트 닫기" autofocus class="w-11 h-11 shrink-0 text-white hover:text-gray-200 text-xl"><i class="fa-solid fa-xmark"></i></button>
            </div>
            <div id="commentList" class="flex-grow overflow-y-auto p-6 bg-gray-50 space-y-4"></div>
            <div class="p-4 border-t bg-white">
                <input type="hidden" id="commentTaskId">
                <div id="commentEditor" class="mb-2" style="height:200px;"></div>
                <div class="flex justify-end"><button onclick="submitComment()" class="bg-blue-800 text-white px-6 py-2 rounded font-bold shadow-md hover:bg-blue-900">코멘트 남기기</button></div>
            </div>
        </div>
    </dialog>

    <script src="https://uicdn.toast.com/editor/latest/toastui-editor-all.min.js"></script>
    <script>
        function toggleTodayTracker() {
            const body = document.getElementById('todayTrackerBody');
            body.hidden = !body.hidden;
            document.getElementById('todayToggle').setAttribute('aria-expanded', String(!body.hidden));
        }

        function plainCommentEditor() {
            const input = document.createElement('textarea');
            input.setAttribute('aria-label','코멘트 내용');
            input.placeholder = '편집기를 불러오지 못했습니다. 텍스트로 작성할 수 있습니다.';
            input.rows = 6;
            input.style.width = '100%';
            document.querySelector('#commentEditor').replaceChildren(input);
            return {
                setHTML() { input.value = ''; },
                getHTML() {
                    const p = document.createElement('p');
                    p.textContent = input.value.trim();
                    return p.textContent ? '<p>' + p.innerHTML.replace(/\n/g,'<br>') + '</p>' : '';
                }
            };
        }
        const cEditor = window.toastui?.Editor ? new toastui.Editor({
            el: document.querySelector('#commentEditor'), height: '200px', initialEditType: 'wysiwyg', toolbarItems: [['bold', 'italic', 'strike'], ['image', 'link']],
            hooks: { addImageBlobHook: async (blob, callback) => { const fd = new FormData(); fd.append('file', blob); fd.append('smw_csrf', <?= json_encode(smw_csrf_token()) ?>); try { const res = await fetch('upload_image.php', {method:'POST', body:fd}).then(r=>r.json()); if(res.success) callback(res.url, 'Image'); } catch(e) {} } }
        }) : plainCommentEditor();

        let currentTaskId = 0;
        let needsRefresh = false;

        function openDashboardComment(taskId, title) { 
            currentTaskId = taskId; 
            needsRefresh = true; 
            document.getElementById('commentTaskId').value = taskId; 
            document.getElementById('commentTaskTitle').innerText = title; 
            document.getElementById('commentModal').showModal();
            loadComments(); 
        }

        function closeCommentModal() { 
            document.getElementById('commentModal').close();
        }

        document.getElementById('commentModal').addEventListener('close', () => {
            cEditor.setHTML('');
            if(needsRefresh) location.reload();
        });

        async function loadComments() {
            const fd = new FormData(); fd.append('action', 'load'); fd.append('task_id', currentTaskId);
            const res = await fetch('task_comment_api.php', { method: 'POST', body: fd }).then(r => r.json());
            const listDiv = document.getElementById('commentList'); listDiv.innerHTML = '';
            if (res.data.length === 0) { listDiv.innerHTML = '<div class="text-center text-gray-400 py-10">첫 번째 코멘트를 남겨보세요!</div>'; return; }
            res.data.forEach(c => {
                const isMe = (parseInt(c.user_id) === parseInt(res.current_uid));
                const alignClass = isMe ? 'justify-end' : 'justify-start';
                const bgClass = isMe ? 'bg-teal-50 border-teal-200' : 'bg-white border-gray-200';
                const delBtn = isMe ? `<button onclick="deleteComment(${c.id})" class="text-xs text-red-400 hover:text-red-600 ml-2">삭제</button>` : '';
                listDiv.innerHTML += `<div class="flex ${alignClass}"><div class="max-w-[80%]"><div class="text-xs text-gray-500 mb-1 px-1 ${isMe ? 'text-right' : ''}"><span class="font-bold text-gray-700">[${c.position}] ${c.nickname}</span><span class="ml-2">${c.created_at.substring(0,16)}</span>${delBtn}</div><div class="p-3 rounded-xl border shadow-sm ${bgClass} toastui-editor-contents text-sm text-left">${c.content}</div></div></div>`;
            });
            listDiv.scrollTop = listDiv.scrollHeight;
        }

        async function submitComment() {
            const content = cEditor.getHTML(); if(!content || content === '<p><br></p>') { alert('내용을 입력하세요.'); return; }
            const fd = new FormData(); fd.append('action', 'add'); fd.append('task_id', currentTaskId); fd.append('content', content);
            const res = await fetch('task_comment_api.php', { method: 'POST', body: fd }).then(r => r.json());
            if(res.success) { cEditor.setHTML(''); loadComments(); }
        }

        async function deleteComment(cid) { if(!confirm('삭제?')) return; const fd = new FormData(); fd.append('action', 'delete'); fd.append('comment_id', cid); await fetch('task_comment_api.php', { method: 'POST', body: fd }); loadComments(); }
    </script>
</body>
</html>
