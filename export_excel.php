<?php
// 파일명: /smw/export_excel.php
require_once __DIR__ . '/portal_session.php';
include 'db_conn.php';
if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'smw_extensions.php';

require_once __DIR__.'/weekly_report.php';
date_default_timezone_set('Asia/Seoul');
$user=smw_current_user($conn);
if (!$user) { http_response_code(403); exit; }
$scope=smw_report_scope($user);
$ref_date_str=smw_meeting_date($_GET['date']??null,smw_default_report_date($conn));
$weekly_periods = smw_meeting_periods($conn,$ref_date_str,$_GET['basis']??null);
$tw_start = $weekly_periods['actual_start'];
$tw_end = $weekly_periods['actual_end'];
$nw_start = $weekly_periods['plan_start'];
$nw_end = $weekly_periods['plan_end'];

$query = "SELECT r.*, u.nickname as user_name, u.position 
          FROM report_tasks r 
          JOIN users u ON r.user_id = u.id 
          WHERE $scope
          AND r.target_date BETWEEN '$tw_start' AND '$nw_end'
          ORDER BY r.user_id ASC, r.target_date ASC";
$result = $conn->query($query);

$report_data = [$weekly_periods['actual_short']=>[], $weekly_periods['plan_short']=>[]];
if($result) {
    while($row = $result->fetch_assoc()) {
        $u_name = "[{$row['position']}] " . $row['user_name'];
        $period = ($row['target_date'] <= $tw_end) ? $weekly_periods['actual_short'] : $weekly_periods['plan_short'];
        $company = trim($row['company_name']);
        
        $plan_text = trim($row['plan_content']);
        $result_text = strip_tags(str_replace(['<br>', '<p>'], ["\n", "\n"], trim($row['result_content']))); // 에디터 태그 엑셀 맞춤 치환
        
        $day=smw_weekday_task_info($row);
        $company=$day['group_label'] ?? $company;
        $plan_text=$day['summary'] ?? $plan_text;

        $report_data[$period][$row['user_id']]['name']=$u_name;
        $report_data[$period][$row['user_id']]['tasks'][] = [
            'period' => $period,
            'date' => $row['target_date'],
            'company' => $company,
            'plan' => $plan_text,
            'result' => $result_text
        ];
    }
}

// 엑셀 다운로드 헤더 설정
$filename = "주간업무보고_" . $tw_start . "_to_" . $nw_end . ".xls";
header("Content-Type: application/vnd.ms-excel; charset=utf-8");
header("Content-Disposition: attachment; filename=$filename");
header("Expires: 0");
header("Cache-Control: must-revalidate, post-check=0, pre-check=0");

echo "\xEF\xBB\xBF"; // UTF-8 BOM
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    table { border-collapse: collapse; width: 100%; font-family: "Malgun Gothic", sans-serif; font-size: 10pt; }
    th { background-color: #dbeafe; color: #1e3a8a; border: 1px solid #94a3b8; padding: 5px; text-align: center; }
    td { border: 1px solid #94a3b8; padding: 5px; vertical-align: top; mso-number-format:"\@"; }
    .title { font-size: 16pt; font-weight: bold; text-align: center; padding: 15px; }
    .user-header { background-color: #f1f5f9; font-weight: bold; color: #0f172a; }
</style>
</head>
<body>
    <table>
        <tr>
            <td colspan="5" class="title">주간 업무 보고서 (<?= smw_h($weekly_periods['actual_label']) ?> <?= $tw_start ?>~<?= $tw_end ?> / <?= smw_h($weekly_periods['plan_label']) ?> <?= $nw_start ?>~<?= $nw_end ?>)</td>
        </tr>
        <tr>
            <th>구분</th>
            <th>일자</th>
            <th>프로젝트명</th>
            <th>업무 요약 (계획/진행)</th>
            <th>상세 결과</th>
        </tr>
        
        <?php foreach($report_data as $period=>$entries): foreach($entries as $entry): ?>
            <tr>
                <td colspan="5" class="user-header"><?= smw_h($period.' · '.$entry['name']) ?></td>
            </tr>
            <?php foreach($entry['tasks'] as $t): ?>
            <tr>
                <td style="text-align:center;"><?= $t['period'] ?></td>
                <td style="text-align:center;"><?= $t['date'] ?></td>
                <td><?= htmlspecialchars($t['company']) ?></td>
                <td><?= htmlspecialchars($t['plan']) ?></td>
                <td><?= nl2br(htmlspecialchars($t['result'])) ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endforeach; endforeach; ?>

        <?php if(!array_filter($report_data)): ?>
            <tr>
                <td colspan="5" style="text-align:center; padding: 20px;">표시할 데이터가 없습니다.</td>
            </tr>
        <?php endif; ?>
    </table>
</body>
</html>
