<?php
require_once __DIR__ . '/portal_session.php';
ini_set('display_errors','0');
date_default_timezone_set('Asia/Seoul');
header('Cache-Control: private, no-store');
if (empty($_SESSION['uid'])) { header('Location: login.php'); exit; }
require_once 'groupware_shell.php';
require_once __DIR__.'/weekly_report.php';
$user=smw_current_user($conn);
if (!$user) { http_response_code(403); exit('로그인 정보를 확인하세요.'); }
$admin=(bool)$user['is_admin'];
$default=smw_default_report_date($conn);
$date=smw_meeting_date($_GET['date']??null,$default);
$ref=new DateTimeImmutable($date);
$periods=smw_meeting_periods($conn,$date,$_GET['basis']??null);
$basis=$periods['basis'];
$start=$periods['actual_start'];
$end=$periods['plan_end'];
$scope=smw_report_scope($user);
$people=[];
$failed=false;
try {
    // Restrict both queries to the same reporting relationships and two calendar weeks.
    $from="FROM report_tasks r JOIN users u ON r.user_id=u.id WHERE $scope AND r.target_date BETWEEN ? AND ?";
    $stmt=$conn->prepare("SELECT r.id,r.user_id,r.company_name,r.plan_content,r.result_content,r.task_category,r.target_date,
        u.nickname AS user_name,u.position,(SELECT COUNT(*) FROM task_comments WHERE task_id=r.id) AS c_count
        $from ORDER BY COALESCE(NULLIF(FIELD(u.position,'회장','대표','사장','부회장','부사장','전무','상무','이사',
        '본부장','실장','부장','차장','과장','대리','주임','사원','인턴'),0),99),u.nickname,u.id,r.target_date,r.id");
    $stmt->bind_param('ss',$start,$end);
    $stmt->execute();
    $records=$stmt->get_result();
    $files=$conn->prepare("SELECT reference_id,file_path FROM attachments
        WHERE reference_type='task' AND reference_id IN (SELECT r.id $from) ORDER BY id");
    $files->bind_param('ss',$start,$end);
    $files->execute();
    $images=[];
    foreach ($files->get_result() as $row) {
        $path=$row['file_path'];
        if (preg_match('~^uploads/(?:tasks/)?[^/\\\\?#]+\.(?:jpe?g|png|webp|gif)$~iD',$path)) {
            $images[$row['reference_id']][]=$path;
        }
    }
    $people=smw_meeting_people($records,$images,$periods['actual_end']);
} catch (Throwable $error) {
    $failed=true;
    http_response_code(500);
    error_log('Weekly meeting: '.$error->getCode().' at line '.$error->getLine());
}
$periodInfo=[];
foreach (['actual','plan'] as $key) {
    $periodInfo[$key]=[
        'title'=>$key==='actual' ? ($basis==='current_next'?'이번 주 실적':'지난주 실적') : ($basis==='current_next'?'다음 주 계획':'이번 주 계획'),
        'range'=>date('m.d',strtotime($periods[$key.'_start'])).' – '.date('m.d',strtotime($periods[$key.'_end'])),
    ];
}
$meeting=$ref->format('Y년 n월 j일').' '.smw_weekday_label((int)$ref->format('N'));
$payload=['people'=>$people,'periods'=>$periodInfo,'date'=>$date,'meeting'=>$meeting];
?>
<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>주간 회의 · <?= smw_h($meeting) ?></title>
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/weekly.css?v=85">
<link rel="stylesheet" href="assets/weekly-comments.css?v=82">
<script defer src="assets/weekly.js?v=85"></script>
<script defer src="assets/weekly-comments.js?v=82"></script>
</head>
<body class="gw-body">
<a class="gw-skip-link" href="#week">회의 자료로 이동</a>
<?php smw_render_shell_header('weekly','주간 회의',$admin,$user['nickname']); ?>
<main class="wp" id="week" tabindex="-1">
    <header class="wp-toolbar">
        <h1>주간 회의</h1>
        <form method="get" class="wp-week">
            <a href="?date=<?= $ref->modify('-7 days')->format('Y-m-d') ?>&amp;basis=<?= $basis ?>" aria-label="지난주">‹</a>
            <input type="date" aria-label="회의 기준일" name="date" value="<?= $date ?>" required>
            <a href="?date=<?= $ref->modify('+7 days')->format('Y-m-d') ?>&amp;basis=<?= $basis ?>" aria-label="다음 주">›</a>
            <select name="basis" aria-label="보고 기간">
                <option value="current_next" <?= $basis==='current_next'?'selected':'' ?>>이번 주 → 다음 주</option>
                <option value="previous_current" <?= $basis==='previous_current'?'selected':'' ?>>지난주 → 이번 주</option>
            </select>
            <noscript><button>조회</button></noscript>
        </form>
        <div class="wp-tools">
            <details id="wpOptions">
                <summary>회의 도구 <span aria-hidden="true">▾</span></summary>
                <div>
                    <a href="weekly_presentation.php">정기 회의 기준으로 보기</a>
                    <?php if (smw_module_shown('daily')): ?><a href="daily.php">일일 업무 작성</a><?php endif; ?>
                    <?php if ($people): ?>
                    <a href="export_excel.php?date=<?= $date ?>&amp;basis=<?= $basis ?>">엑셀로 저장</a>
                    <button id="wpZip">슬라이드 이미지 ZIP</button>
                    <button id="wpPrint">인쇄 · PDF 저장</button>
                    <?php endif; ?>
                    <?php if ($admin): ?><a href="admin.php?section=portal#meeting">회의 요일·기간 설정</a><a href="organization_admin.php?tab=relations">보고 관계 관리</a><?php endif; ?>
                </div>
            </details>
            <?php if ($people): ?><button class="wp-primary" id="wpStart"><svg width="17" height="17" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M5 3v14l12-7z"/></svg>발표 시작</button><?php endif; ?>
        </div>
    </header>
    <?php if (!$people): ?>
    <section class="wp-empty">
        <h2><?= $failed?'회의 자료를 불러오지 못했습니다.':'이 기간에 볼 수 있는 보고가 없습니다.' ?></h2>
        <p><?= $start ?> ~ <?= $end ?> · <?= $failed?'잠시 후 다시 열어 주세요.':'날짜와 보고 관계를 확인하거나 일일 업무를 등록하세요.' ?></p>
        <a href="?date=<?= $ref->modify('-7 days')->format('Y-m-d') ?>&amp;basis=<?= $basis ?>">지난주 보기</a>
        <?php if (smw_module_shown('daily')): ?><a href="daily.php">일일 업무 작성</a><?php endif; ?>
        <?php if ($admin): ?><a href="organization_admin.php?tab=relations">보고 관계 관리</a><?php endif; ?>
    </section>
    <?php else: ?>
    <div class="wp-layout">
        <aside class="wp-agenda" aria-label="발표 순서">
            <h2>보고 순서 <span><?= count($people) ?>명</span></h2>
            <div id="wpList"></div>
            <div class="wp-help">
                <span><kbd>←</kbd> <kbd>→</kbd> 페이지 이동</span>
                <span><kbd>1</kbd> <kbd>2</kbd> 실적 · 계획</span>
                <span><kbd>−</kbd> <kbd>+</kbd> 글자 크기</span>
                <span><kbd>F</kbd> 발표 시작 · 종료</span>
            </div>
        </aside>
        <section class="wp-view" aria-label="주간 업무 보고">
            <div id="wpStage" tabindex="-1"></div>
            <footer class="wp-controls">
                <select id="wpSpeaker" aria-label="기간과 담당자 이동"></select>
                <div class="wp-pager">
                    <button id="wpPrev" aria-label="이전 슬라이드" title="이전 (←)">‹</button>
                    <span id="wpCounter" aria-live="polite" aria-atomic="true"></span>
                    <button id="wpNext" aria-label="다음 슬라이드" title="다음 (→)">›</button>
                </div>
                <div class="wp-display">
                    <button id="wpSmaller" aria-label="글자 작게" title="글자 작게 (−)">−</button>
                    <select id="wpDensity" aria-label="표시 크기" title="글자 크기와 한 화면에 표시할 업무량 (0으로 자동 맞춤)">
                        <option value="auto">화면 맞춤</option>
                        <option value="compact">모아 보기</option>
                        <option value="large">큰 글씨</option>
                    </select>
                    <button id="wpLarger" aria-label="글자 크게" title="글자 크게 (+)">+</button>
                    <button id="wpOutline" title="목차 (M)" aria-haspopup="dialog">목차</button>
                    <button id="wpEnd" hidden>발표 종료</button>
                </div>
            </footer>
        </section>
    </div>
    <script type="application/json" id="wpData"><?= json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript>발표하려면 자바스크립트를 켜세요. 회의 도구에서 엑셀로도 확인할 수 있습니다.</noscript>
    <?php endif; ?>
</main>
<dialog id="weekComments" data-csrf="<?= smw_h(smw_csrf_token()) ?>" aria-labelledby="weekCommentTitle"></dialog>
<dialog id="wpContents" aria-labelledby="wpContentsTitle"><header><h2 id="wpContentsTitle">회의 목차</h2><form method="dialog"><button>닫기</button></form></header><div></div></dialog>
<dialog id="wpSaving"><h2>슬라이드 저장</h2><p role="status"></p><button type="button">닫기</button></dialog>
</body></html>
