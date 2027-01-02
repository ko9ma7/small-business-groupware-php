<?php
// 파일명: /smw/task_history.php
require_once __DIR__ . '/portal_session.php';
include 'db_conn.php';
if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'smw_extensions.php';
require_once 'groupware_shell.php';

$uid = (int)$_SESSION['uid'];

// 검색 필터링 (기본값: 이번 달)
$search_month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', (string)($_GET['month'] ?? ''))
    ? (string)$_GET['month']
    : date('Y-m');
$keyword = trim((string)($_GET['keyword'] ?? ''));
$month = new DateTimeImmutable($search_month . '-01');
$month_start = $month->format('Y-m-d');
$month_end = $month->format('Y-m-t');
$with_files = isset($_GET['files']);
$month_link = static fn(string $value) => '?' . http_build_query([
    'month'=>$value,'keyword'=>$keyword,'files'=>$with_files ? 1 : null,
]);
$files_filter = $with_files
    ? " AND EXISTS (SELECT 1 FROM attachments a WHERE a.reference_type='task' AND a.reference_id=r.id)" : '';
$search = $keyword !== '' ? " AND (r.company_name LIKE ? ESCAPE '!' OR r.plan_content LIKE ? ESCAPE '!' OR r.result_content LIKE ? ESCAPE '!')" : '';
$stmt = $conn->prepare("SELECT r.*, m.input_mode, m.period_start, m.period_end
    FROM report_tasks r LEFT JOIN report_task_meta m ON m.task_id = r.id
    WHERE r.user_id=? AND (r.target_date BETWEEN ? AND ? OR (m.period_start <= ? AND m.period_end >= ?))
    $files_filter $search ORDER BY r.target_date DESC, r.id DESC");
if ($keyword !== '') {
    $term = '%' . strtr($keyword,['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
    $stmt->bind_param('isssssss',$uid,$month_start,$month_end,$month_end,$month_start,$term,$term,$term);
} else {
    $stmt->bind_param('issss',$uid,$month_start,$month_end,$month_end,$month_start);
}
$stmt->execute();
$history_data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$attachments_map = [];
if ($history_data) {
    $task_ids = implode(',', array_map('intval',array_column($history_data,'id')));
    $att_res = $conn->query("SELECT reference_id,original_name,file_path FROM attachments
        WHERE reference_type = 'task' AND reference_id IN ($task_ids) ORDER BY id");
    while ($att = $att_res->fetch_assoc()) $attachments_map[$att['reference_id']][] = $att;
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>업무 기록</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/history.css?v=85">
</head>
<body class="gw-body min-h-screen pb-10">

    <?php smw_render_shell_header('daily', '업무 기록'); ?>

    <main class="history max-w-6xl mx-auto mt-8 px-4">
        <header><h1>업무 기록 <span><?= count($history_data) ?>건</span></h1><a class="gw-btn" href="daily.php">일일 업무로 돌아가기</a></header>
        
        <div class="history-filters">
            <form method="get" role="search" aria-label="내 업무 기록 검색">
                <div>
                    <label for="history-month">조회 월</label>
                    <nav class="history-month" aria-label="조회 월 이동">
                        <a href="<?= smw_h($month_link($month->modify('-1 month')->format('Y-m'))) ?>" aria-label="이전 달" title="이전 달">‹</a>
                        <input id="history-month" type="month" required name="month" value="<?= smw_h($search_month) ?>">
                        <a href="<?= smw_h($month_link($month->modify('+1 month')->format('Y-m'))) ?>" aria-label="다음 달" title="다음 달">›</a>
                        <a href="<?= smw_h($month_link(date('Y-m'))) ?>">이번 달</a>
                    </nav>
                </div>
                <div class="history-query">
                    <label for="history-query">프로젝트 · 업체 · 업무 내용</label>
                    <input id="history-query" type="search" name="keyword" value="<?= smw_h($keyword) ?>" placeholder="검색어 입력">
                </div>
                <label class="history-files"><input type="checkbox" name="files" value="1" <?= $with_files?'checked':'' ?>> 첨부만</label>
                <button type="submit" class="gw-btn gw-primary">조회</button>
                <?php if ($keyword !== '' || $with_files): ?><a class="history-clear" href="?month=<?= smw_h($search_month) ?>">필터 해제</a><?php endif; ?>
            </form>
        </div>

        <div class="history-results">
            <table class="w-full text-sm text-left text-gray-600">
                <thead class="text-xs text-gray-700 uppercase bg-gray-100 border-b">
                    <tr><th class="px-4 py-3 w-28">일자</th><th class="px-4 py-3 w-20 text-center">구분</th><th class="px-4 py-3 w-40">프로젝트명</th><th class="px-4 py-3">업무 요약 및 상세 내용</th></tr>
                </thead>
                <tbody>
                    <?php if(empty($history_data)): ?>
                        <tr><td colspan="4">
                            <?php if ($keyword !== '' || $with_files): ?>검색 조건에 맞는 기록이 없습니다. <a href="?month=<?= smw_h($search_month) ?>">이달 전체 보기</a>
                            <?php else: ?><?= $month->format('Y년 n월') ?>에 등록한 업무가 없습니다. <a href="daily.php">업무 작성</a><?php endif; ?>
                        </td></tr>
                    <?php else: ?>
                        <?php foreach($history_data as $row): ?>
                        <tr class="border-b hover:bg-gray-50 transition">
                            <td class="px-4 py-3 font-bold text-gray-500">
                                <?php if(in_array($row['input_mode'] ?? '', ['weekly', 'monthly'], true)): ?>
                                    <?= htmlspecialchars($row['period_start']) ?><br>
                                    <span class="text-[11px] font-normal text-gray-400">~ <?= htmlspecialchars($row['period_end']) ?> · <?= $row['input_mode']==='weekly'?'주간':'월간' ?></span>
                                <?php else: ?>
                                    <?= htmlspecialchars($row['target_date']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="px-4 py-3 text-center">
                                <?= $row['task_type'] === 'plan' ? '<span class="text-amber-600 bg-amber-100 px-2 py-0.5 rounded text-[11px] font-bold">계획</span>' : '<span class="text-emerald-600 bg-emerald-100 px-2 py-0.5 rounded text-[11px] font-bold">실적</span>' ?>
                            </td>
                            <td class="px-4 py-3 font-bold text-blue-800"><?= smw_h($row['company_name']) ?></td>
                            <td class="px-4 py-4">
                                <div class="font-bold text-gray-800 text-base mb-1"><?= htmlspecialchars($row['plan_content']) ?></div>
                                <div class="history-actions">
                                    <a href="daily.php?date=<?= smw_h($row['target_date']) ?>&amp;edit=<?= (int)$row['id'] ?>#daily-entry" aria-label="<?= smw_h($row['plan_content']) ?> 수정">수정</a>
                                    <?php if (in_array($row['input_mode'] ?? 'classic', ['classic','daily'], true)): ?>
                                        <button type="button" class="series-open" data-series-id="<?= (int)$row['id'] ?>">기간 관리</button>
                                    <?php endif; ?>
                                </div>
                                <?php if(!empty($row['result_content'])): ?>
                                    <div class="history-detail">
                                        <?= $row['result_content'] ?> </div>
                                <?php endif; ?>
                                
                                <?php if(!empty($attachments_map[$row['id']])): ?>
                                    <div class="history-attachments">
                                        <?php foreach($attachments_map[$row['id']] as $att): ?>
                                            <a href="<?= smw_h($att['file_path']) ?>" target="_blank" rel="noopener" class="bg-indigo-50 text-indigo-600 px-2 py-1 rounded text-xs font-bold border border-indigo-200 hover:bg-indigo-100"><i class="fa-solid fa-download mr-1"></i> <?= htmlspecialchars($att['original_name']) ?></a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    </main>
<?php require __DIR__ . '/series_dialog.php'; ?>
</body>
</html>
