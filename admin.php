<?php
// 파일명: /smw/admin.php
require_once __DIR__ . '/portal_session.php';
date_default_timezone_set('Asia/Seoul');
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
$uid = (int)$_SESSION['uid'];
$is_admin = (int)($conn->query("SELECT is_admin FROM users WHERE id=$uid")->fetch_assoc()['is_admin'] ?? 0);
$_SESSION['admin'] = $is_admin;
if ($is_admin !== 1) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('<p>포털 관리자만 열 수 있습니다. <a href="index.php">대시보드로 돌아가기</a></p>');
}
header('Cache-Control: no-store, private');
require_once 'groupware_shell.php';
require_once 'smw_extensions.php';
require_once __DIR__.'/module_options.php';

$conn->query("CREATE TABLE IF NOT EXISTS site_settings (setting_key VARCHAR(50) PRIMARY KEY, setting_value VARCHAR(255) NOT NULL)");
$conn->query("INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
    ('portal_name', 'GROUPWARE'), ('portal_company_label', ''),
    ('weekly_meeting_weekday', '1'), ('weekly_period_basis', 'previous_current'),
    ('registration_enabled', '1'),
    ('approval_timeout', '0'), ('bareun_api_key', ''), ('gemini_api_key', ''), ('gemini_model', 'gemini-2.5-flash')");
$admin_csrf = smw_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];
    smw_verify_csrf();

    if ($action === 'delete_user') {
        $tid = (int)$_POST['target_uid'];
        if($tid === $uid) die(json_encode(['success'=>false, 'msg'=>'본인은 삭제 불가']));
        $assigned = $conn->query("SELECT 1 FROM approval_templates WHERE $tid IN (step1_id,step2_id,step3_id)
            UNION ALL SELECT 1 FROM e_approvals WHERE approver_id=$tid
            UNION ALL SELECT 1 FROM e_documents WHERE author_id=$tid LIMIT 1");
        if ($assigned->num_rows) die(json_encode(['success'=>false,'msg'=>'결재선 또는 결재 문서에 연결된 계정입니다. 기록 보존을 위해 삭제할 수 없습니다.']));
        $conn->query("DELETE FROM users WHERE id = $tid");
        smw_audit_log($conn, 'user.delete', 'user', $tid, '관리자가 사용자 계정을 삭제했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'삭제되었습니다.']); exit;
    }
    if ($action === 'update_user') {
        $tid = (int)$_POST['target_uid'];
        $set_admin = filter_var($_POST['is_admin'] ?? '', FILTER_VALIDATE_INT);
        if (!in_array($set_admin,[0,1],true) || $tid<=0) {
            echo json_encode(['success'=>false,'msg'=>'수정할 계정과 권한을 확인하세요.']); exit;
        }
        if ($tid===$uid && !$set_admin) {
            echo json_encode(['success'=>false,'msg'=>'자신의 시스템 관리자 권한은 다른 관리자가 변경해야 합니다.']); exit;
        }
        $hashed = null;
        if (!empty($_POST['new_password'])) {
            $password_error = smw_password_error((string)$_POST['new_password']);
            if ($password_error !== '') {
                echo json_encode(['success'=>false, 'msg'=>$password_error]); exit;
            }
            $hashed = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn->begin_transaction();
        try {
            $admins = $conn->query("SELECT id,is_admin FROM users WHERE id IN ($uid,$tid) ORDER BY id FOR UPDATE");
            $rights = array_column($admins->fetch_all(MYSQLI_ASSOC),'is_admin','id');
            if (empty($rights[$uid]) || !isset($rights[$tid])) throw new DomainException();
            $changed = (int)$rights[$tid] !== $set_admin;
            if ($changed && $conn->query("SHOW TABLES LIKE 'erp_roles'")->num_rows) {
                // Previous grants must not become active again after a demotion.
                $conn->query("DELETE FROM erp_roles WHERE user_id=$tid");
            }
            $stmt = $conn->prepare("UPDATE users SET is_admin=?,nickname=?,position=?,phone=?,email=?,birth_type=?,
                birth_date=NULLIF(?,''),password=COALESCE(?,password) WHERE id=?");
            $stmt->bind_param('isssssssi',$set_admin,$_POST['nickname'],$_POST['position'],$_POST['phone'],$_POST['email'],
                $_POST['birth_type'],$_POST['birth_date'],$hashed,$tid);
            $stmt->execute();
            $summary = $changed ? ($set_admin ? '시스템 관리자로 지정했습니다.' : '시스템 관리자 해제 및 기존 ERP 권한 회수') : '사용자 정보를 변경했습니다.';
            smw_audit_log($conn,'user.update','user',$tid,$summary);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            echo json_encode(['success'=>false,'msg'=>'권한 또는 사용자 정보를 저장하지 못했습니다. 새로고침 후 확인하세요.']); exit;
        }
        echo json_encode(['success'=>true, 'msg'=>'직원 계정을 저장했습니다.']); exit;
    }
    if ($action === 'add_relation') {
        $viewer = filter_var($_POST['viewer_id'] ?? '', FILTER_VALIDATE_INT);
        $targets = [];
        foreach (is_array($_POST['target_ids'] ?? null) ? $_POST['target_ids'] : [] as $value) {
            $id = filter_var($value,FILTER_VALIDATE_INT);
            if ($id>0 && $id!==$viewer) $targets[$id]=$id;
        }
        if (!$viewer || !$targets) {
            die(json_encode(['success'=>false,'msg'=>'작성자와 다른 작업자를 한 명 이상 선택하세요.']));
        }
        $ids = implode(',', $targets);
        $valid = $conn->query("SELECT COUNT(*) FROM users WHERE id=$viewer OR id IN ($ids)")->fetch_row()[0];
        if ((int)$valid!==count($targets)+1) {
            die(json_encode(['success'=>false,'msg'=>'등록되지 않은 직원이 포함되어 있습니다. 직원 목록을 새로고침해 주세요.']));
        }
        $conn->query("INSERT IGNORE INTO user_relations (viewer_id,target_id)
            SELECT v.id,t.id FROM users v JOIN users t ON t.id IN ($ids) WHERE v.id=$viewer");
        $added = $conn->affected_rows;
        if ($added<=0) die(json_encode(['success'=>false,'msg'=>'선택한 작업자가 이미 연결되어 있습니다.']));
        smw_audit_log($conn, 'relation.create', 'user', $viewer, "작업자 {$added}명을 연결했습니다.");
        echo json_encode(['success'=>true, 'msg'=>"작업자 {$added}명을 연결했습니다."]); exit;
    }
    if ($action === 'del_relation') {
        $v = (int)$_POST['viewer_id']; $t = (int)$_POST['target_id'];
        $conn->query("DELETE FROM user_relations WHERE viewer_id=$v AND target_id=$t");
        smw_audit_log($conn, 'relation.delete', 'user', $v, '관리자가 작업자 선택 관계를 해제했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'해제 완료']); exit;
    }
    if ($action === 'add_template') {
        $steps = array_map('intval', [$_POST['step1'] ?? 0, $_POST['step2'] ?? 0, $_POST['step3'] ?? 0]);
        $ids = array_filter($steps);
        if (trim($_POST['name'] ?? '') === '' || !$steps[0] || (!$steps[1] && $steps[2]) ||
            count($ids) !== count(array_unique($ids)) ||
            $conn->query("SELECT id FROM users WHERE id IN (" . implode(',', $ids) . ")")->num_rows !== count($ids)) {
            die(json_encode(['success'=>false,'msg'=>'결재선 이름과 서로 다른 결재자를 1차부터 순서대로 선택하세요.']));
        }
        $name = $conn->real_escape_string(trim($_POST['name']));
        $s1 = !empty($_POST['step1']) ? (int)$_POST['step1'] : "NULL";
        $s2 = !empty($_POST['step2']) ? (int)$_POST['step2'] : "NULL";
        $s3 = !empty($_POST['step3']) ? (int)$_POST['step3'] : "NULL";
        $conn->query("INSERT INTO approval_templates (name, step1_id, step2_id, step3_id) VALUES ('$name', $s1, $s2, $s3)");
        smw_audit_log($conn, 'approval_template.create', 'approval_template', (int)$conn->insert_id, '관리자가 결재선 템플릿을 추가했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'템플릿 추가 완료']); exit;
    }
    if ($action === 'del_template') {
        $tid = (int)$_POST['template_id'];
        $conn->query("DELETE FROM approval_templates WHERE id=$tid
            AND NOT EXISTS (SELECT 1 FROM approval_forms WHERE template_id=$tid)");
        if ($conn->affected_rows !== 1) die(json_encode(['success'=>false,'msg'=>'연결된 결재 양식의 기본 결재선을 먼저 변경하거나 삭제 여부를 확인하세요.']));
        smw_audit_log($conn, 'approval_template.delete', 'approval_template', $tid, '관리자가 결재선 템플릿을 삭제했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'삭제 완료']); exit;
    }
    if ($action === 'save_global_settings') {
        $timeout = (int)$_POST['approval_timeout'];
        $conn->query("UPDATE site_settings SET setting_value='$timeout' WHERE setting_key='approval_timeout'");
        smw_audit_log($conn, 'settings.update', 'site_settings', null, '관리자가 결재 기한 초과 시 자동 반려 설정을 변경했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'설정이 저장되었습니다.']); exit;
    }
    if ($action === 'save_modules') {
        try {
            $next = smw_module_parse($_POST['modes'] ?? null, true);
        } catch (InvalidArgumentException $error) {
            echo json_encode(['success'=>false, 'msg'=>$error->getMessage()]); exit;
        }
        $conn->begin_transaction();
        try {
            $admin = $conn->query("SELECT is_admin FROM users WHERE id=$uid FOR UPDATE");
            if (!$admin || (int)($admin->fetch_assoc()['is_admin'] ?? 0) !== 1) {
                $conn->rollback();
                http_response_code(403);
                echo json_encode(['success'=>false, 'msg'=>'포털 관리자 권한을 확인해 주세요.']); exit;
            }
            $row = $conn->query("SELECT setting_value FROM site_settings WHERE setting_key='portal_modules' FOR UPDATE");
            if (!$row) throw new RuntimeException();
            $before = smw_module_from_storage($row->fetch_assoc());
            if (isset($_POST['original_modes']) && $_POST['original_modes'] !== json_encode($before)) {
                $conn->rollback();
                echo json_encode(['success'=>false, 'msg'=>'다른 관리자가 설정을 바꿨습니다. 새로고침 후 다시 확인해 주세요.']); exit;
            }
            $changes = [];
            foreach (array_diff_assoc($next, $before) as $key=>$mode) {
                $changes[] = SMW_MODULE_LABELS[$key].' '.SMW_MODULE_CHOICES[$before[$key]].' → '.SMW_MODULE_CHOICES[$mode];
            }
            if ($changes) {
                $value = json_encode($next);
                $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES ('portal_modules', ?)
                    ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
                if (!$stmt || !$stmt->bind_param('s', $value) || !$stmt->execute()) throw new RuntimeException();
                $stmt->close();
                smw_audit_log($conn, 'settings.modules', 'site_settings', null, implode(' · ', $changes));
            }
            if (!$conn->commit()) throw new RuntimeException();
            echo json_encode(['success'=>true, 'modes'=>$next, 'msg'=>$changes ? '기능 설정을 저장했습니다. 다음 화면부터 메뉴에 반영됩니다.' : '변경한 설정이 없습니다.']);
        } catch (Throwable $error) {
            $conn->rollback();
            echo json_encode(['success'=>false, 'msg'=>'기능 설정을 저장하지 못했습니다. 새로고침 후 다시 시도해 주세요.']);
        }
        exit;
    }
    if ($action === 'save_portal_settings') {
        $portalName = mb_substr(trim((string)($_POST['portal_name'] ?? '')), 0, 80, 'UTF-8');
        $companyLabel = mb_substr(trim((string)($_POST['portal_company_label'] ?? '')), 0, 160, 'UTF-8');
        $meetingWeekday = max(1, min(7, (int)($_POST['weekly_meeting_weekday'] ?? 1)));
        $periodBasis = (string)($_POST['weekly_period_basis'] ?? 'previous_current');
        $registrationEnabled = !empty($_POST['registration_enabled']) ? '1' : '0';
        if (!in_array($periodBasis, ['previous_current', 'current_next'], true)) {
            $periodBasis = 'previous_current';
        }
        if ($portalName === '') {
            echo json_encode(['success'=>false, 'msg'=>'포털 이름을 입력해 주세요.']); exit;
        }

        $updates = [
            'portal_name' => $portalName,
            'portal_company_label' => $companyLabel,
            'weekly_meeting_weekday' => (string)$meetingWeekday,
            'weekly_period_basis' => $periodBasis,
            'registration_enabled' => $registrationEnabled,
        ];
        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        if (!$stmt) {
            echo json_encode(['success'=>false, 'msg'=>'포털 설정 저장 준비에 실패했습니다.']); exit;
        }
        foreach ($updates as $settingKey => $settingValue) {
            $stmt->bind_param('ss', $settingKey, $settingValue);
            if (!$stmt->execute()) {
                $stmt->close();
                echo json_encode(['success'=>false, 'msg'=>'포털 설정 저장 중 오류가 발생했습니다.']); exit;
            }
        }
        $stmt->close();
        smw_audit_log($conn, 'settings.update', 'site_settings', null, '관리자가 그룹웨어 표시와 회의 기준을 변경했습니다.');
        echo json_encode(['success'=>true, 'msg'=>'포털과 주간 회의 설정을 저장했습니다.','portal_name'=>$portalName]); exit;
    }
    if ($action === 'save_api_settings') {
        $updates = [];
        foreach (['bareun_api_key', 'gemini_api_key'] as $keyName) {
            if (!empty($_POST['clear_' . $keyName])) {
                $updates[$keyName] = '';
                continue;
            }
            $entered = trim((string)($_POST[$keyName] ?? ''));
            if ($entered !== '') $updates[$keyName] = $entered;
        }
        $model = trim((string)($_POST['gemini_model'] ?? 'gemini-2.5-flash'));
        $updates['gemini_model'] = $model !== '' ? mb_substr($model, 0, 100, 'UTF-8') : 'gemini-2.5-flash';

        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        if (!$stmt) {
            echo json_encode(['success'=>false, 'msg'=>'API 설정 저장 준비에 실패했습니다.']); exit;
        }
        foreach ($updates as $settingKey => $settingValue) {
            $stmt->bind_param('ss', $settingKey, $settingValue);
            if (!$stmt->execute()) {
                $stmt->close();
                echo json_encode(['success'=>false, 'msg'=>'API 설정 저장 중 오류가 발생했습니다.']); exit;
            }
        }
        $stmt->close();
        smw_audit_log($conn, 'api_settings.update', 'site_settings', null, '관리자가 외부 API 연결 설정을 변경했습니다.');
        $keyChanges = [];
        foreach (['bareun_api_key','gemini_api_key'] as $key) {
            if (isset($updates[$key])) $keyChanges[$key] = $updates[$key] !== '';
        }
        echo json_encode(['success'=>true,'msg'=>'API 설정을 저장했습니다.','keys'=>$keyChanges,'model'=>$updates['gemini_model']]); exit;
    }
}

$sections = ['home'=>'관리 홈','accounts'=>'직원 계정','portal'=>'포털 설정'];
$section = is_string($_GET['section'] ?? null) && isset($sections[$_GET['section']]) ? $_GET['section'] : 'home';
$portal_settings = smw_site_settings($conn);
$moduleModes = smw_module_modes($conn);
$portal_identity = smw_portal_identity($conn);
$weekdays = max(1, min(7, (int)$portal_settings['weekly_meeting_weekday']));
$allow_join = $portal_settings['registration_enabled']==='1';
if ($section === 'accounts') {
    // Never send the password column or other private authentication data to the browser.
    $users = $conn->query("SELECT u.id,u.nickname,u.username,u.is_admin,u.phone,u.email,u.position,u.birth_date,u.birth_type,
        (SELECT GROUP_CONCAT(c.name ORDER BY a.is_primary DESC,c.sort_order,c.name SEPARATOR ', ')
         FROM user_org_assignments a JOIN companies c ON c.id=a.company_id AND c.is_active=1
         WHERE a.user_id=u.id) AS companies
        FROM users u ORDER BY CASE u.position
        WHEN '회장' THEN 1 WHEN '대표' THEN 2 WHEN '사장' THEN 3
        WHEN '부회장' THEN 4 WHEN '부사장' THEN 5 WHEN '전무' THEN 6
        WHEN '상무' THEN 7 WHEN '이사' THEN 8 WHEN '본부장' THEN 9
        WHEN '실장' THEN 10 WHEN '부장' THEN 11 WHEN '차장' THEN 12
        WHEN '과장' THEN 13 WHEN '대리' THEN 14 WHEN '주임' THEN 15
        WHEN '사원' THEN 16 WHEN '인턴' THEN 17 ELSE 99 END, u.nickname")->fetch_all(MYSQLI_ASSOC);
    $positions = ['회장','대표','사장','부회장','부사장','전무','상무','이사','본부장','실장','부장','차장','과장','대리','주임','사원','인턴'];
    $positions = array_unique(array_merge($positions, array_column($users, 'position')));
} elseif ($section === 'home') {
    require_once __DIR__.'/form_helpers.php';
    smw_seed_approval_forms($conn);
    $counts = $conn->query("SELECT
        (SELECT COUNT(*) FROM companies WHERE is_active=1) AS companies,
        (SELECT COUNT(*) FROM departments d JOIN companies c ON c.id=d.company_id WHERE d.is_active=1 AND c.is_active=1) AS departments,
        (SELECT COUNT(*) FROM users) AS accounts,
        (SELECT COUNT(*) FROM users WHERE is_admin=1) AS admins,
        (SELECT COUNT(*) FROM users u WHERE NOT EXISTS (
            SELECT 1 FROM user_org_assignments a JOIN companies c ON c.id=a.company_id AND c.is_active=1 WHERE a.user_id=u.id
        )) AS missing,
        (SELECT COUNT(*) FROM approval_templates) AS templates,
        (SELECT COUNT(*) FROM approval_forms WHERE is_active=1) AS forms")->fetch_assoc();
} else {
    $settings = $conn->query("SELECT setting_key, CASE WHEN setting_key IN ('bareun_api_key','gemini_api_key')
        THEN IF(setting_value='',0,1) ELSE setting_value END AS value_text
        FROM site_settings WHERE setting_key IN ('approval_timeout','bareun_api_key','gemini_api_key','gemini_model')");
    $options = array_column($settings->fetch_all(MYSQLI_ASSOC),'value_text','setting_key');
    $timeout_val = (int)($options['approval_timeout'] ?? 0);
    $periods = [];
    for ($day=1; $day<=7; $day++) {
        $date = smw_next_weekday_date(date('Y-m-d'),$day);
        foreach (['previous_current','current_next'] as $basis) {
            $range = smw_calculate_weekly_periods($date,$basis);
            $periods[$day][$basis] = [$date, $range['actual_start'].' ~ '.$range['actual_end'], $range['plan_start'].' ~ '.$range['plan_end']];
        }
    }
    $initial = $periods[$weekdays][$portal_settings['weekly_period_basis']] ?? $periods[$weekdays]['previous_current'];
}
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= $sections[$section] ?> · <?= smw_h($portal_identity['name']) ?></title>
    <link rel="stylesheet" href="assets/groupware-shell.css?v=85">
    <link rel="stylesheet" href="assets/admin-setup.css?v=85">
    <script defer src="assets/admin-setup.js?v=84"></script>
</head>
<body class="gw-body">
<a class="gw-skip-link" href="#admin-main">본문으로 이동</a>
<?php smw_render_shell_header('admin', $sections[$section], true); ?>
<main class="admin-main" id="admin-main" data-section="<?= $section ?>">
    <header class="adm-head">
        <h1><?= $sections[$section] ?></h1>
        <?php if ($section==='home'): ?>
            <a class="adm-button primary" href="business_setup.php">새 사업자 빠른 등록</a>
        <?php elseif ($section==='accounts'): ?>
            <a class="adm-button" href="organization_admin.php?tab=people">직원 소속 관리</a>
        <?php else: ?>
            <div class="adm-head-links">
                <a class="adm-button" href="#modules">기능별 사용 설정</a>
                <a class="adm-button" href="#installation">설치 상태</a>
                <?php if (smw_module_shown('weekly')): ?><a class="adm-button" href="weekly_presentation.php">주간 회의 열기</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </header>
    <noscript><p>직원 정보와 포털 설정을 저장하려면 브라우저에서 자바스크립트를 켜세요.</p></noscript>
    <?php if ($section==='home'): ?>
        <div class="adm-metrics adm-panel">
            <?php foreach ([
                ['organization_admin.php?tab=companies','사용 중인 사업자','companies','곳'],
                ['admin.php?section=accounts','직원 계정','accounts','명'],
                ['admin.php?section=accounts&filter=missing','소속 미지정','missing','명'],
                ['admin.php?section=accounts&filter=admin','포털 관리자','admins','명'],
            ] as [$url,$label,$key,$unit]): ?>
                <a href="<?= smw_h($url) ?>"><span><?= $label ?></span><strong <?= $key==='missing' && $counts[$key]?'class="adm-attention"':'' ?>><?= number_format($counts[$key]) ?><small><?= $unit ?></small></strong></a>
            <?php endforeach; ?>
        </div>
        <?php
        $groups = [
            '조직과 직원'=>[
                ['organization_admin.php?tab=companies','사업자 관리','사업자 추가·수정과 사용 여부 설정'],
                ['organization_admin.php?tab=departments','사업부 관리','사용 중인 사업부 '.$counts['departments'].'개'],
                ['organization_admin.php?tab=people','직원 소속 배정','사업자·사업부 연결과 주 소속 지정'],
                ['admin.php?section=accounts','직원 계정 수정','이름, 직급, 연락처, 비밀번호와 포털 관리자 지정'],
                ['organization_admin.php?tab=relations','보고 관계','작업자 연결과 주간 회의 조회 범위 지정'],
                ['erp.php?tab=access','ERP 권한과 마감','사업자별 사용 권한, 승인 정책과 마감일'],
            ],
            '결재와 포털 운영'=>[
                ['admin.php?section=portal&verify=1#installation','설치 상태 점검','배포 파일·로그인 쿠키·첨부 폴더 확인'],
                ['admin.php?section=portal#modules','기능별 사용 설정','메뉴 표시 '.count(array_keys($moduleModes,'on')).'개 · 숨김 '.count(array_keys($moduleModes,'hidden')).'개 · 사용 중지 '.count(array_keys($moduleModes,'off')).'개'],
                ['organization_admin.php?tab=approvals','결재선 관리','등록된 결재선 '.$counts['templates'].'개'],
                ['form_admin.php','결재 양식 편집','사용 중인 양식 '.$counts['forms'].'개'],
                ['admin.php?section=portal#approval','결재 자동 반려','결재 단계별 대기 기한 설정'],
                ['admin.php?section=portal#registration','포털 이름과 회원가입','로그인 화면에서 회원가입 '.($allow_join?'허용 중':'차단 중')],
                ['admin.php?section=portal#meeting','주간 회의 기준','매주 '.smw_weekday_label($weekdays).' · '.($portal_settings['weekly_period_basis']==='current_next'?'이번 주 실적과 다음 주 계획':'지난주 실적과 이번 주 계획')],
                ['admin.php?section=portal#api','외부 API 설정','맞춤법 검사와 Gemini 키 관리'],
            ],
        ];
        ?>
        <div class="adm-columns">
        <?php foreach ($groups as $title=>$links): ?>
            <section class="adm-panel adm-menu">
                <h2><?= $title ?></h2>
                <?php foreach ($links as [$url,$name,$detail]): ?>
                    <a href="<?= smw_h($url) ?>"><strong><?= $name ?></strong><span><?= smw_h($detail) ?></span></a>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
        </div>
        <div class="adm-foot"><?php if (smw_module_shown('schedule')): ?><a href="schedule.php">사내 일정 관리</a><?php endif; ?><a href="audit_log.php">관리 변경 이력 확인</a></div>
    <?php elseif ($section==='accounts'): ?>
        <section class="adm-panel">
            <div class="adm-toolbar">
                <label>직원 찾기<input type="search" id="account-search" placeholder="이름, 아이디, 소속, 직급, 전화번호"></label>
                <label>표시 범위<select id="account-filter" autocomplete="off">
                    <?php foreach (['all'=>'전체 직원','admin'=>'포털 관리자','missing'=>'소속 미지정'] as $value=>$label): ?>
                        <option value="<?= $value ?>" <?= ($_GET['filter']??'')===$value?'selected':'' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select></label>
                <output id="account-count"><?= count($users) ?>명</output>
            </div>
            <table class="adm-accounts" aria-label="직원 계정">
                <thead><tr><th>이름 · 아이디</th><th>소속 사업자</th><th>직급</th><th>연락처</th><th>생일</th><th>포털 권한</th><th>관리</th></tr></thead>
                <tbody>
                <?php foreach ($users as $u):
                    $account = $u;
                    unset($account['username'],$account['companies']);
                ?>
                    <tr data-admin="<?= (int)$u['is_admin'] ?>" data-missing="<?= $u['companies']?'0':'1' ?>">
                        <th scope="row"><?= smw_h($u['nickname']) ?><small><?= smw_h($u['username']) ?></small></th>
                        <td data-label="소속 사업자"><?= $u['companies'] ? smw_h($u['companies']) : '<a href="organization_admin.php?tab=people">소속 배정</a>' ?></td>
                        <td data-label="직급"><?= smw_h($u['position']) ?></td>
                        <td data-label="연락처"><?= smw_h($u['phone'] ?: '—') ?></td>
                        <td data-label="생일"><?= $u['birth_date'] ? smw_h(substr($u['birth_date'],5)).($u['birth_type']==='lunar'?' (음)':' (양)') : '—' ?></td>
                        <td data-label="포털 권한"><?= $u['is_admin'] ? '<strong>관리자</strong>' : '일반' ?></td>
                        <td><button type="button" aria-haspopup="dialog" aria-label="<?= smw_h($u['nickname']) ?> 계정 수정" data-edit="<?= smw_h(json_encode($account,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)) ?>">수정</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="adm-empty" hidden>일치하는 직원이 없습니다. 이름이나 표시 범위를 바꿔 보세요.</p>
        </section>
        <p class="adm-foot"><a href="admin.php?section=portal#registration">회원가입 설정</a><a href="erp.php?tab=access">사업자별 ERP 권한 관리</a></p>
        <dialog id="editModal" aria-labelledby="account-heading">
            <form id="editForm" method="post">
                <div class="adm-head"><h2 id="account-heading">직원 계정 수정</h2><button type="button" data-dismiss>닫기</button></div>
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" name="smw_csrf" value="<?= smw_h($admin_csrf) ?>">
                <input type="hidden" name="target_uid">
                <div class="adm-fields">
                    <label>이름<input name="nickname" required maxlength="100" autofocus></label>
                    <label>직급<select name="position">
                        <?php foreach ($positions as $position): ?><option value="<?= smw_h($position) ?>"><?= smw_h($position ?: '미지정') ?></option><?php endforeach; ?>
                    </select></label>
                    <label>휴대전화<input type="tel" name="phone" maxlength="30"></label>
                    <label>이메일<input type="email" name="email" maxlength="190"></label>
                    <label>생년월일<input type="date" name="birth_date"></label>
                    <label>생일 기준<select name="birth_type"><option value="solar">양력</option><option value="lunar">음력</option></select></label>
                </div>
                <label>포털 권한<select name="is_admin" aria-describedby="power-note"><option value="0">일반 직원</option><option value="1">포털 관리자</option></select></label>
                <small id="power-note">포털 관리자는 모든 사업자의 ERP를 열 수 있습니다. 포털 권한을 바꾸면 기존 사업자별 ERP 권한은 회수됩니다.</small>
                <label>새 비밀번호 (변경할 때만 입력)<input type="password" name="new_password" autocomplete="new-password" placeholder="영문과 숫자를 포함해 8자 이상"></label>
                <div class="adm-actions"><button type="button" data-dismiss>취소</button><button class="primary" type="submit">계정 저장</button></div>
            </form>
        </dialog>
    <?php else: ?>
        <div class="adm-columns adm-settings">
            <form class="adm-panel" method="post" id="registration" data-name="<?= smw_h($portal_identity['name']) ?>">
                <input type="hidden" name="action" value="save_portal_settings">
                <input type="hidden" name="smw_csrf" value="<?= smw_h($admin_csrf) ?>">
                <h2>포털 이름과 회원가입</h2>
                <label>포털 이름<input name="portal_name" maxlength="80" value="<?= smw_h($portal_settings['portal_name']) ?>" required></label>
                <label>보조 문구 (선택)<input name="portal_company_label" maxlength="160" value="<?= smw_h($portal_settings['portal_company_label']) ?>" placeholder="업무 포털"></label>
                <label class="adm-check"><input type="checkbox" name="registration_enabled" value="1" <?= $allow_join?'checked':'' ?>>로그인 화면에서 회원가입 허용</label>
                <small>가입 기간이 끝나면 선택을 해제하세요. 기존 직원은 계속 로그인할 수 있습니다.</small>
                <section id="meeting">
                    <h2>주간 회의 기준</h2>
                    <div class="adm-fields">
                        <label>정기 회의 요일<select name="weekly_meeting_weekday" id="weekly_meeting_weekday">
                            <?php for ($day=1; $day<=7; $day++): ?><option value="<?= $day ?>" <?= $weekdays===$day?'selected':'' ?>><?= smw_weekday_label($day) ?></option><?php endfor; ?>
                        </select></label>
                        <label>보고 기간<select name="weekly_period_basis" id="weekly_period_basis">
                            <option value="previous_current" <?= $portal_settings['weekly_period_basis']==='previous_current'?'selected':'' ?>>지난주 실적 · 이번 주 계획</option>
                            <option value="current_next" <?= $portal_settings['weekly_period_basis']==='current_next'?'selected':'' ?>>이번 주 실적 · 다음 주 계획</option>
                        </select></label>
                    </div>
                    <dl class="adm-preview" data-periods="<?= smw_h(json_encode($periods)) ?>" aria-live="polite">
                    <?php foreach (['다음 회의','실적','계획'] as $i=>$label): ?>
                        <dt><?= $label ?></dt><dd><?= smw_h($initial[$i]) ?></dd>
                    <?php endforeach; ?>
                    </dl>
                    <small>저장하면 주간 회의 화면과 엑셀에 적용됩니다. 기존 업무의 날짜는 유지됩니다.</small>
                </section>
                <div class="adm-actions"><button class="primary" type="submit">포털·회의 설정 저장</button></div>
            </form>
            <div class="adm-stack">
                <form class="adm-panel" method="post" id="approval">
                    <input type="hidden" name="action" value="save_global_settings">
                    <input type="hidden" name="smw_csrf" value="<?= smw_h($admin_csrf) ?>">
                    <h2>결재 자동 반려</h2>
                    <small>현재 결재자에게 배정된 뒤 기한을 넘긴 문서는 자동으로 반려됩니다. 대기 중인 문서에도 적용됩니다.</small>
                    <div class="adm-actions">
                        <select name="approval_timeout" aria-label="결재 자동 반려 기한" data-original="<?= $timeout_val ?>">
                        <?php foreach (array_unique([0,1,2,7,$timeout_val]) as $limit): ?>
                            <option value="<?= $limit ?>" <?= $timeout_val===$limit?'selected':'' ?>><?= $limit ? $limit.'일 경과 후' : '사용 안 함' ?></option>
                        <?php endforeach; ?>
                        </select>
                        <button type="submit">기한 저장</button>
                    </div>
                </form>
                <form class="adm-panel" method="post" id="api" autocomplete="off">
                    <input type="hidden" name="action" value="save_api_settings">
                    <input type="hidden" name="smw_csrf" value="<?= smw_h($admin_csrf) ?>">
                    <h2>외부 API 설정</h2>
                    <small>새 키를 입력하지 않으면 기존 키가 유지됩니다. 저장된 키는 화면에 표시되지 않습니다.</small>
                    <?php foreach (['bareun_api_key'=>'바른AI 맞춤법 검사','gemini_api_key'=>'Gemini'] as $name=>$service):
                        $configured = !empty($options[$name]);
                    ?>
                        <label for="<?= $name ?>"><?= $service ?> <span><?= $configured?'키 저장됨':'저장된 키 없음' ?></span></label>
                        <div class="adm-secret">
                            <input type="password" id="<?= $name ?>" name="<?= $name ?>" maxlength="255" autocomplete="new-password" placeholder="새 API 키">
                            <button type="button" aria-controls="<?= $name ?>" data-secret>보기</button>
                        </div>
                        <label class="adm-check" <?= $configured?'':'hidden' ?>><input type="checkbox" name="clear_<?= $name ?>" value="1">저장된 <?= $service ?> 키 삭제</label>
                    <?php endforeach; ?>
                    <label>Gemini 모델명<input name="gemini_model" value="<?= smw_h($options['gemini_model'] ?? 'gemini-2.5-flash') ?>" maxlength="100"></label>
                    <div class="adm-actions"><button type="submit">API 설정 저장</button></div>
                </form>
            </div>
            <form class="adm-panel" method="post" id="modules" aria-labelledby="modules-heading">
                <input type="hidden" name="action" value="save_modules">
                <input type="hidden" name="smw_csrf" value="<?= smw_h($admin_csrf) ?>">
                <input type="hidden" name="original_modes" value="<?= smw_h(json_encode($moduleModes)) ?>">
                <h2 id="modules-heading">기능별 사용 설정</h2>
                <small>모든 사업자에 적용됩니다. 직원별 권한과 저장된 자료는 유지됩니다.</small>
                <div class="adm-mode-guide" id="mode-guide">
                    <p><strong>표시·사용</strong> 권한이 있는 직원에게 메뉴를 표시합니다.</p>
                    <p><strong>메뉴 숨김</strong> 메뉴에서만 숨깁니다. 기존 링크는 열립니다.</p>
                    <p><strong>사용 중지</strong> 관리자도 해당 화면과 API를 사용할 수 없습니다. 관리 설정은 계속 열 수 있습니다.</p>
                </div>
                <div class="adm-module-list">
                    <?php foreach (SMW_MODULE_LABELS as $key=>$label): ?>
                        <label><?= smw_h($label) ?>
                            <select name="modes[<?= $key ?>]" data-label="<?= smw_h($label) ?>" data-original="<?= $moduleModes[$key] ?>" aria-describedby="mode-guide">
                                <?php foreach (SMW_MODULE_CHOICES as $mode=>$name): ?>
                                    <option value="<?= $mode ?>" <?= $mode===$moduleModes[$key] ? 'selected' : '' ?>><?= smw_h($name) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="adm-actions">
                    <a href="index.php">대시보드 확인</a>
                    <button type="reset">변경 취소</button>
                    <button type="submit" class="primary">기능 설정 저장</button>
                </div>
            </form>
            <?php require __DIR__.'/admin_installation.php'; ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
