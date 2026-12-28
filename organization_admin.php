<?php
require_once 'smw_extensions.php';

$user = smw_current_user($conn);
if (!$user) {
    header('Location: login.php');
    exit;
}
if ((int)$user['is_admin'] !== 1) {
    http_response_code(403);
    exit('시스템 관리자 권한이 필요합니다.');
}
require_once 'groupware_shell.php';
$portal_identity = smw_portal_identity($conn);

$uid = (int)$user['id'];
$allowed_tabs = ['companies', 'departments', 'people', 'relations', 'approvals'];
$tab = in_array($_GET['tab'] ?? '', $allowed_tabs, true) ? (string)$_GET['tab'] : 'companies';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if (in_array($action, ['save_company', 'save_department', 'assign_user', 'remove_assignment'], true)) {
        $company_id = (int)($_POST['company_id'] ?? 0);
        $destination = $action === 'save_company' ? 'companies' : ($action === 'save_department' ? 'departments' : 'people');
        $edit_id = (int)($_POST['edit_id'] ?? 0);
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $conn->begin_transaction();
            if ($company_id || $action !== 'save_company') {
                if (!$conn->query("SELECT id FROM companies WHERE id=$company_id AND is_active=1 FOR UPDATE")->num_rows) {
                    throw new DomainException('등록된 회사를 선택해 주세요.');
                }
            }
            $name = trim((string)($_POST['name'] ?? ''));
            if (($action === 'save_company' || $action === 'save_department') && ($name === '' || mb_strlen($name) > 100)) {
                throw new DomainException('이름을 1~100자로 입력해 주세요.');
            }
            if ($action === 'save_company') {
                $color = preg_match('/^#[0-9a-fA-F]{6}$/D', (string)($_POST['color'] ?? '')) ? $_POST['color'] : '#1556b3';
                if ($company_id) {
                    $stmt = $conn->prepare("UPDATE companies SET name=?, color=? WHERE id=?");
                    $stmt->bind_param('ssi', $name, $color, $company_id);
                    $stmt->execute();
                    $notice = "{$name}의 회사 정보를 수정했습니다.";
                } else {
                    $code = strtoupper(trim((string)($_POST['code'] ?? '')));
                    if ($code === '') $code = 'C-' . strtoupper(bin2hex(random_bytes(4)));
                    if (mb_strlen($code) > 20) throw new DomainException('회사 코드는 20자 안으로 입력해 주세요.');
                    $stmt = $conn->prepare("INSERT INTO companies (code, name, color, sort_order) VALUES (?, ?, ?, 99)");
                    $stmt->bind_param('sss', $code, $name, $color);
                    $stmt->execute();
                    $company_id = (int)$stmt->insert_id;
                    $notice = "{$name}을 등록했습니다. 사업부를 추가하거나 직원을 바로 연결하세요.";
                }
                smw_audit_log($conn, 'company.save', 'company', $company_id, $notice);
            } elseif ($action === 'save_department') {
                $parent_id = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
                $parents = [];
                $res = $conn->query("SELECT id, parent_id FROM departments WHERE company_id=$company_id AND is_active=1 FOR UPDATE");
                while ($row = $res->fetch_assoc()) $parents[$row['id']] = $row['parent_id'];
                if ($edit_id && !array_key_exists($edit_id, $parents)) throw new DomainException('수정할 사업부를 확인해 주세요.');
                $seen = [$edit_id => true];
                for ($id = $parent_id; $id !== null; $id = $parents[$id]) {
                    if (isset($seen[$id]) || !array_key_exists($id, $parents)) {
                        throw new DomainException('같은 회사의 다른 사업부를 선택하세요. 자기 자신과 하위 부서는 상위 부서가 될 수 없습니다.');
                    }
                    $seen[$id] = true;
                }
                if ($edit_id) {
                    $stmt = $conn->prepare("UPDATE departments SET name=?, parent_id=? WHERE id=? AND company_id=?");
                    $stmt->bind_param('siii', $name, $parent_id, $edit_id, $company_id);
                } else {
                    $stmt = $conn->prepare("INSERT INTO departments (company_id, name, parent_id, sort_order) VALUES (?, ?, ?, 99)");
                    $stmt->bind_param('isi', $company_id, $name, $parent_id);
                }
                $stmt->execute();
                $notice = "{$name} 사업부를 저장했습니다.";
                smw_audit_log($conn, 'department.save', 'department', $edit_id ?: (int)$stmt->insert_id, $notice);
            } else {
                $remove = $action === 'remove_assignment';
                $target_ids = $remove ? [(int)($_POST['user_id'] ?? 0)] : array_unique(array_map('intval', (array)($_POST['user_ids'] ?? [])));
                if (!$target_ids || min($target_ids) < 1) throw new DomainException('직원을 한 명 이상 선택해 주세요.');
                sort($target_ids, SORT_NUMERIC);
                $ids = implode(',', $target_ids);
                if ($conn->query("SELECT id FROM users WHERE id IN ($ids) ORDER BY id FOR UPDATE")->num_rows !== count($target_ids)) {
                    throw new DomainException('선택한 직원 중 가입 정보를 찾을 수 없는 직원이 있습니다.');
                }
                $department = $_POST['department_id'] ?? 'keep';
                $department_id = $department === 'keep' || $department === '' ? null : (int)$department;
                if ($department_id !== null && !$conn->query("SELECT id FROM departments WHERE id=$department_id AND company_id=$company_id AND is_active=1 FOR UPDATE")->num_rows) {
                    throw new DomainException('선택한 회사의 사업부를 확인해 주세요.');
                }
                $make_primary = !empty($_POST['is_primary']);
                foreach ($target_ids as $target) {
                    $existing = $conn->query("SELECT company_id, department_id, is_primary FROM user_org_assignments WHERE user_id=$target ORDER BY is_primary DESC, created_at, company_id FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
                    $by_company = array_column($existing, null, 'company_id');
                    if ($remove) {
                        if (!isset($by_company[$company_id])) throw new DomainException('이미 해제된 소속입니다.');
                        $conn->query("DELETE FROM user_org_assignments WHERE user_id=$target AND company_id=$company_id");
                        unset($by_company[$company_id]);
                    } else {
                        $dept = $department === 'keep' ? ($by_company[$company_id]['department_id'] ?? null) : $department_id;
                        $stmt = $conn->prepare("INSERT INTO user_org_assignments (user_id,company_id,department_id,is_primary) VALUES (?,?,?,0)
                            ON DUPLICATE KEY UPDATE department_id=VALUES(department_id)");
                        $stmt->bind_param('iii', $target, $company_id, $dept);
                        $stmt->execute();
                    }
                    // 주 소속이 없으면 첫 소속을, 해제 시에는 남은 소속 중 가장 오래된 곳을 지정한다.
                    $primary = (!$remove && $make_primary) ? $company_id : (int)(array_key_first($by_company) ?? $company_id);
                    $conn->query("UPDATE user_org_assignments SET is_primary=(company_id=$primary) WHERE user_id=$target");
                    smw_audit_log($conn, $remove ? 'organization.unassign' : 'organization.assign', 'user', $target,
                        $remove ? "회사 #{$company_id} 소속 해제" : "회사 #{$company_id} 소속 저장, 주 소속 #{$primary}");
                }
                $notice = $remove ? '소속을 해제했습니다. 계정과 기존 보고서는 유지됩니다.' : count($target_ids) . '명의 소속을 저장했습니다.';
            }
            $conn->commit();
            $_SESSION['org_message'] = ['success', $notice];
        } catch (Throwable $error) {
            $conn->rollback();
            $notice = $error instanceof DomainException ? $error->getMessage() : '저장하지 못했습니다. 입력한 내용을 확인하고 다시 시도해 주세요.';
            if ($error->getCode() === 1062) $notice = $action === 'save_company' ? '이미 사용 중인 회사 코드입니다. 코드 칸을 비우면 자동 생성됩니다.' : '이 회사에 같은 이름의 사업부가 있습니다.';
            $_SESSION['org_message'] = ['error', $notice];
        }
        header("Location: organization_admin.php?tab={$destination}&company_id={$company_id}");
        exit;
    }

    if ($action === 'add_relation') {
        $manager_id = (int)($_POST['manager_id'] ?? 0);
        $target_id = (int)($_POST['target_id'] ?? 0);
        if ($manager_id < 1 || $target_id < 1 || $manager_id === $target_id) {
            $_SESSION['org_message'] = ['error', '작성자와 작업자를 다르게 선택해 주세요.'];
        } else {
            $stmt = $conn->prepare("INSERT IGNORE INTO user_relations (viewer_id, target_id) VALUES (?, ?)");
            $stmt->bind_param('ii', $manager_id, $target_id);
            $stmt->execute();
            smw_audit_log($conn, 'relation.create', 'user', $manager_id, '작업자 선택 관계를 연결했습니다.');
            $_SESSION['org_message'] = ['success', '작성자가 본문에서 선택할 작업자를 연결했습니다.'];
        }
        header('Location: organization_admin.php?tab=relations');
        exit;
    }

    if ($action === 'remove_relation') {
        $manager_id = (int)($_POST['manager_id'] ?? 0);
        $target_id = (int)($_POST['target_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM user_relations WHERE viewer_id=? AND target_id=?");
        $stmt->bind_param('ii', $manager_id, $target_id);
        $stmt->execute();
        smw_audit_log($conn, 'relation.delete', 'user', $manager_id, '작업자 선택 관계를 해제했습니다.');
        $_SESSION['org_message'] = ['success', '작업자 선택 연결을 해제했습니다. 기존 보고 데이터는 유지됩니다.'];
        header('Location: organization_admin.php?tab=relations');
        exit;
    }

    if ($action === 'save_approval') {
        $name = trim((string)($_POST['name'] ?? ''));
        $step1 = (int)($_POST['step1'] ?? 0);
        $step2 = !empty($_POST['step2']) ? (int)$_POST['step2'] : null;
        $step3 = !empty($_POST['step3']) ? (int)$_POST['step3'] : null;
        $steps = array_filter([$step1, $step2, $step3]);
        if ($name === '' || mb_strlen($name) > 100 || $step1 < 1) {
            $_SESSION['org_message'] = ['error', '결재선 이름과 1차 결재자를 선택해 주세요.'];
        } elseif (($step3 && !$step2) || count(array_unique($steps)) !== count($steps)) {
            $_SESSION['org_message'] = ['error', '1차부터 순서대로 서로 다른 결재자를 선택하세요.'];
        } elseif ($conn->query('SELECT id FROM users WHERE id IN (' . implode(',', $steps) . ')')->num_rows !== count($steps)) {
            $_SESSION['org_message'] = ['error', '등록된 직원만 결재자로 지정할 수 있습니다.'];
        } else {
            $stmt = $conn->prepare("INSERT INTO approval_templates (name, step1_id, step2_id, step3_id) VALUES (?, ?, ?, ?)");
            $stmt->bind_param('siii', $name, $step1, $step2, $step3);
            $stmt->execute();
            smw_audit_log($conn, 'approval_template.create', 'approval_template', (int)$stmt->insert_id, "결재선을 저장했습니다: {$name}");
            $_SESSION['org_message'] = ['success', '교차 회사 결재선을 저장했습니다.'];
        }
        header('Location: organization_admin.php?tab=approvals');
        exit;
    }
}

$message = $_SESSION['org_message'] ?? null;
unset($_SESSION['org_message']);
$companies = [];
$company_res = $conn->query("SELECT * FROM companies WHERE is_active=1 ORDER BY sort_order, name");
if ($company_res) $companies = $company_res->fetch_all(MYSQLI_ASSOC);
$departments = [];
$department_res = $conn->query(
    "SELECT d.*, c.name AS company_name, p.name AS parent_name
     FROM departments d
     JOIN companies c ON c.id=d.company_id
     LEFT JOIN departments p ON p.id=d.parent_id
     WHERE d.is_active=1
     ORDER BY c.sort_order, d.sort_order, d.name"
);
if ($department_res) $departments = $department_res->fetch_all(MYSQLI_ASSOC);
$users = [];
$user_res = $conn->query(
    "SELECT u.id, u.username, u.nickname, u.position,
            GROUP_CONCAT(DISTINCT CONCAT(c.name, IF(d.name IS NULL,'',CONCAT(' / ',d.name))) ORDER BY oa.is_primary DESC, c.sort_order SEPARATOR ', ') AS org_label
     FROM users u
     LEFT JOIN user_org_assignments oa ON oa.user_id=u.id
     LEFT JOIN companies c ON c.id=oa.company_id
     LEFT JOIN departments d ON d.id=oa.department_id
     GROUP BY u.id
     ORDER BY CASE u.position
         WHEN '회장' THEN 1 WHEN '대표' THEN 2 WHEN '사장' THEN 3
         WHEN '부회장' THEN 4 WHEN '부사장' THEN 5 WHEN '전무' THEN 6
         WHEN '상무' THEN 7 WHEN '이사' THEN 8 WHEN '본부장' THEN 9
         WHEN '실장' THEN 10 WHEN '부장' THEN 11 WHEN '차장' THEN 12
         WHEN '과장' THEN 13 WHEN '대리' THEN 14 WHEN '주임' THEN 15
         WHEN '사원' THEN 16 WHEN '인턴' THEN 17 ELSE 99 END,
         u.nickname"
);
if ($user_res) $users = $user_res->fetch_all(MYSQLI_ASSOC);
$assignments = [];
$assignment_res = $conn->query(
    "SELECT oa.*, u.nickname, u.position, u.username, c.name AS company_name, d.name AS department_name
     FROM user_org_assignments oa
     JOIN users u ON u.id=oa.user_id
     JOIN companies c ON c.id=oa.company_id
     LEFT JOIN departments d ON d.id=oa.department_id
     ORDER BY c.sort_order, d.sort_order, u.nickname"
);
if ($assignment_res) $assignments = $assignment_res->fetch_all(MYSQLI_ASSOC);
$relations = [];
$relation_res = $conn->query(
    "SELECT r.viewer_id, r.target_id,
            v.nickname AS manager_name, v.position AS manager_position,
            t.nickname AS target_name, t.position AS target_position
     FROM user_relations r
     JOIN users v ON v.id=r.viewer_id
     JOIN users t ON t.id=r.target_id
     ORDER BY v.nickname, t.nickname"
);
if ($relation_res) $relations = $relation_res->fetch_all(MYSQLI_ASSOC);
$approvals = [];
$approval_res = $conn->query(
    "SELECT a.*, u1.nickname AS step1_name, u2.nickname AS step2_name, u3.nickname AS step3_name
     FROM approval_templates a
     LEFT JOIN users u1 ON u1.id=a.step1_id
     LEFT JOIN users u2 ON u2.id=a.step2_id
     LEFT JOIN users u3 ON u3.id=a.step3_id
     ORDER BY a.id DESC"
);
if ($approval_res) $approvals = $approval_res->fetch_all(MYSQLI_ASSOC);
$company_map = array_column($companies, null, 'id');
$selected = (int)($_GET['company_id'] ?? 0);
if (!isset($company_map[$selected])) $selected = (int)array_key_first($company_map);
$selected_name = $company_map[$selected]['name'] ?? '';
$staff_counts = array_count_values(array_column($assignments, 'company_id'));
$dept_counts = array_count_values(array_column($departments, 'company_id'));
$local_staff = array_filter($assignments, static fn($row) => (int)$row['company_id'] === $selected);
$local_depts = array_filter($departments, static fn($row) => (int)$row['company_id'] === $selected);
$edit = (int)($_GET['edit'] ?? 0);
$editing = $tab === 'companies' ? ($company_map[$edit] ?? null) : (array_column($local_depts, null, 'id')[$edit] ?? null);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>회사·사업부·결재선 관리 - <?= smw_h($portal_identity['name']) ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/smw-extension.css?v=1">
    <link rel="stylesheet" href="assets/groupware-shell.css?v=4">
    <link rel="stylesheet" href="assets/organization-admin.css">
    <script src="assets/organization-admin.js?v=2" defer></script>
</head>
<body class="gw-body">
<?php smw_render_shell_header('organization', '회사·사업부 관리', true, (string)$user['nickname']); ?>

<main class="ex-shell ex-page">
    <section class="ex-heading">
        <div><h1>조직 관리</h1><p>사업자별로 회사를 등록하고 직원을 연결하세요. 한 직원이 여러 회사에서 일할 수 있습니다.</p></div>
        <div><a class="ex-button primary" href="business_setup.php">사업자 빠른 등록</a>
        <a class="ex-button" href="form_admin.php">결재 양식 관리</a></div>
    </section>
    <?php if($message): ?><div class="ex-message <?= smw_h($message[0]) ?>" role="status"><?= smw_h($message[1]) ?></div><?php endif; ?>
    <nav class="ex-tabs" aria-label="조직 관리 탭">
        <?php foreach (['companies'=>'회사', 'departments'=>'사업부', 'people'=>'직원 소속', 'relations'=>'보고 관계', 'approvals'=>'결재선'] as $key => $title): ?>
            <a <?= $tab === $key ? 'class="active" aria-current="page"' : '' ?> href="?tab=<?= $key ?>&amp;company_id=<?= $selected ?>"><?= $title ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($tab === 'companies'): ?>
    <div class="ex-admin-grid">
        <section class="ex-card">
            <div class="ex-card-head"><h2>등록 회사 <?= count($companies) ?>곳</h2><a class="org-link" href="?tab=companies#org-edit">+ 회사 추가</a></div>
            <?php if (!$companies): ?><p class="ex-empty">먼저 회사명을 입력해 첫 회사를 등록하세요.</p><?php endif; ?>
            <?php foreach ($companies as $company): $id = (int)$company['id']; ?>
                <div class="org-row <?= $selected === $id ? 'current' : '' ?>">
                    <div><strong><i class="org-dot" style="background:<?= preg_match('/^#[0-9a-f]{6}$/iD',$company['color']) ? $company['color'] : '#1556b3' ?>"></i><?= smw_h($company['name']) ?></strong><small><?= smw_h($company['code']) ?></small></div>
                    <div class="org-buttons">
                        <a href="?tab=departments&amp;company_id=<?= $id ?>">사업부 <?= $dept_counts[$id] ?? 0 ?></a>
                        <a href="?tab=people&amp;company_id=<?= $id ?>">직원 <?= $staff_counts[$id] ?? 0 ?>명</a>
                        <a href="?tab=companies&amp;company_id=<?= $id ?>&amp;edit=<?= $id ?>#org-edit">수정</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="ex-card" id="org-edit" tabindex="-1">
            <div class="ex-card-head"><div><h2><?= $editing ? '회사 수정' : '회사 추가' ?></h2><p><?= $editing ? '소속과 기존 기록이 유지됩니다.' : '회사명만 입력해도 등록할 수 있습니다.' ?></p></div></div>
            <form class="ex-card-body ex-stack" method="post">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <input type="hidden" name="action" value="save_company">
                <input type="hidden" name="company_id" value="<?= (int)($editing['id'] ?? 0) ?>">
                <div class="ex-field"><label for="name">회사명</label><input id="name" name="name" maxlength="100" required placeholder="예: 한빛산업" value="<?= smw_h($editing['name'] ?? '') ?>"></div>
                <div class="ex-field"><label for="code">회사 코드 <?= $editing ? '(고정)' : '(선택)' ?></label><input id="code" name="code" maxlength="20" <?= $editing ? 'readonly' : '' ?> value="<?= smw_h($editing['code'] ?? '') ?>" placeholder="비워 두면 자동 생성"></div>
                <div class="ex-field"><label for="color">구분 색상</label><input id="color" type="color" name="color" value="<?= smw_h($editing['color'] ?? '#1556b3') ?>"></div>
                <button class="ex-button primary" type="submit"><?= $editing ? '수정 사항 저장' : '회사 등록' ?></button>
                <?php if ($editing): ?><a class="org-link" href="?tab=companies">수정 취소</a><?php endif; ?>
            </form>
        </section>
    </div>
    <?php elseif (in_array($tab, ['people','departments'], true)): ?>
    <?php if (!$companies): ?>
        <div class="ex-card ex-empty"><a class="org-link" href="?tab=companies#org-edit">먼저 회사를 추가하세요</a></div>
    <?php else: ?>
    <form method="get" class="org-switch">
        <input type="hidden" name="tab" value="<?= $tab ?>">
        <label for="org_company">관리할 회사</label>
        <select id="org_company" name="company_id" required>
            <?php foreach ($companies as $company): ?><option value="<?= (int)$company['id'] ?>" <?= $selected === (int)$company['id'] ? 'selected' : '' ?>><?= smw_h($company['name']) ?> · <?= smw_h($company['code']) ?></option><?php endforeach; ?>
        </select>
        <button type="submit" class="ex-button">회사 전환</button>
        <a class="org-link" href="#org-edit"><?= $tab==='people' ? '직원 연결·변경' : '사업부 입력' ?></a>
    </form>
    <?php if ($tab === 'departments'): ?>
    <div class="ex-admin-grid">
        <section class="ex-card">
            <div class="ex-card-head"><h2><?= smw_h($selected_name) ?> 사업부</h2><a class="org-link" href="?tab=people&amp;company_id=<?= $selected ?>">직원 연결</a></div>
            <?php if (!$local_depts): ?><div class="ex-empty">사업부 없이 회사에 직원을 바로 연결할 수도 있습니다.</div><?php endif; ?>
            <?php foreach ($local_depts as $department): ?>
                <div class="org-row">
                    <div><strong><?= smw_h($department['name']) ?></strong><small><?= smw_h($department['parent_name'] ?: '회사 직속') ?></small></div>
                    <a class="org-link" href="?tab=departments&amp;company_id=<?= $selected ?>&amp;edit=<?= (int)$department['id'] ?>#org-edit">수정</a>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="ex-card" id="org-edit" tabindex="-1">
            <div class="ex-card-head"><h2><?= $editing ? '사업부 수정' : '사업부 추가' ?></h2></div>
            <form class="ex-card-body ex-stack" method="post">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <input type="hidden" name="action" value="save_department">
                <input type="hidden" name="company_id" value="<?= $selected ?>">
                <input type="hidden" name="edit_id" value="<?= (int)($editing['id'] ?? 0) ?>">
                <div class="ex-field"><label for="department_name">사업부·부서명</label><input id="department_name" name="name" value="<?= smw_h($editing['name'] ?? '') ?>" maxlength="100" required placeholder="예: 관리부"></div>
                <div class="ex-field"><label for="parent_id">상위 부서 (선택)</label>
                    <select id="parent_id" name="parent_id"><option value="">회사 직속</option>
                    <?php foreach ($local_depts as $dept): if ((int)$dept['id'] === (int)($editing['id'] ?? 0)) continue; ?>
                        <option value="<?= (int)$dept['id'] ?>" <?= (int)($editing['parent_id'] ?? 0) === (int)$dept['id'] ? 'selected' : '' ?>><?= smw_h($dept['name']) ?></option>
                    <?php endforeach; ?></select>
                </div>
                <button class="ex-button primary" type="submit"><?= smw_h($selected_name) ?>에 저장</button>
                <?php if ($editing): ?><a class="org-link" href="?tab=departments&amp;company_id=<?= $selected ?>">수정 취소</a><?php endif; ?>
            </form>
        </section>
    </div>
    <?php else: ?>
    <div class="ex-admin-grid">
        <section class="ex-card">
            <div class="ex-card-head"><div><h2><?= smw_h($selected_name) ?> 직원 <?= count($local_staff) ?>명</h2><p>주 소속을 해제하면 남은 회사 중 가장 먼저 연결한 곳이 주 소속이 됩니다.</p></div></div>
            <?php if (!$local_staff): ?><div class="ex-empty">아직 연결한 직원이 없습니다.</div><?php endif; ?>
            <?php foreach ($local_staff as $assignment): ?>
                <div class="org-row">
                    <div><strong><?= smw_h($assignment['nickname']) ?></strong> <?= smw_h($assignment['position']) ?> · <?= smw_h($assignment['username']) ?><small><?= smw_h($assignment['department_name'] ?: '사업부 미지정') ?> · <?= $assignment['is_primary'] ? '주 소속' : '추가 소속' ?></small></div>
                    <form method="post" onsubmit="return confirm('이 회사 소속만 해제합니다. 계정과 기존 보고서는 유지됩니다. 계속할까요?')">
                        <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                        <input type="hidden" name="action" value="remove_assignment">
                        <input type="hidden" name="user_id" value="<?= (int)$assignment['user_id'] ?>">
                        <input type="hidden" name="company_id" value="<?= $selected ?>">
                        <button class="ex-button danger" type="submit">해제</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="ex-card" id="org-edit" tabindex="-1">
            <div class="ex-card-head"><div><h2>직원 연결·변경</h2><p>등록된 직원의 부서나 주 소속을 바꿀 때도 여기에서 선택하세요.</p></div></div>
            <form class="ex-card-body ex-stack" method="post" id="org-staff">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <input type="hidden" name="action" value="assign_user">
                <input type="hidden" name="company_id" value="<?= $selected ?>">
                <div class="ex-field"><label for="org-search">직원 검색</label><input id="org-search" type="search" placeholder="이름, 아이디, 소속"></div>
                <div class="org-staff-list">
                    <?php foreach ($users as $person): ?>
                        <label><input type="checkbox" name="user_ids[]" value="<?= (int)$person['id'] ?>"><span><?= smw_h($person['nickname']) ?> · <?= smw_h($person['position']) ?> · <?= smw_h($person['username']) ?><small><?= smw_h($person['org_label'] ?: '소속 없음') ?></small></span></label>
                    <?php endforeach; ?>
                    <p id="org-empty" hidden>검색 결과가 없습니다.</p>
                </div>
                <output id="org-selected" aria-live="polite">선택한 직원이 없습니다.</output>
                <div class="ex-field"><label for="org_department">사업부</label>
                    <select id="org_department" name="department_id">
                        <option value="keep">기존 부서 유지 · 새 직원은 미지정</option><option value="">사업부 미지정으로 변경</option>
                        <?php foreach ($local_depts as $dept): ?><option value="<?= (int)$dept['id'] ?>"><?= smw_h($dept['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <label class="org-primary"><input type="checkbox" name="is_primary" value="1">이 회사를 주 소속으로 변경</label>
                <small>첫 소속은 자동으로 주 소속이 됩니다. 다른 회사와의 연결은 유지됩니다.</small>
                <button class="ex-button primary" type="submit"><?= smw_h($selected_name) ?>에 소속 저장</button>
            </form>
        </section>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php elseif($tab==='relations'): ?>
    <div class="ex-admin-grid">
        <section class="ex-card">
            <div class="ex-card-head"><div><h2>작성자 → 선택 가능 작업자</h2><p>본인 일일보고 본문에 작업자별 기록 줄을 넣기 위한 관계</p></div></div>
            <?php if(empty($relations)): ?><div class="ex-empty">연결된 작업자 선택 관계가 없습니다.</div><?php else: ?><div class="ex-table-wrap"><table class="ex-table"><thead><tr><th>보고서 작성자</th><th>선택 가능 작업자</th><th>관리</th></tr></thead><tbody><?php foreach($relations as $relation): ?><tr><td data-label="보고서 작성자"><strong><?= smw_h($relation['manager_name']) ?></strong> · <?= smw_h($relation['manager_position']) ?></td><td data-label="선택 가능 작업자"><strong><?= smw_h($relation['target_name']) ?></strong> · <?= smw_h($relation['target_position']) ?></td><td data-label="관리"><form method="post" onsubmit="return confirm('작업자 선택 관계만 해제합니다. 계속할까요?')"><input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>"><input type="hidden" name="action" value="remove_relation"><input type="hidden" name="manager_id" value="<?= (int)$relation['viewer_id'] ?>"><input type="hidden" name="target_id" value="<?= (int)$relation['target_id'] ?>"><button class="ex-button danger" type="submit">해제</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
        <section class="ex-card">
            <div class="ex-card-head"><div><h2>작업자 선택 관계 연결</h2><p>작성자가 본인 보고서에 넣을 작업자 이름을 선택할 수 있게 합니다.</p></div></div>
            <form class="ex-card-body ex-stack" method="post"><input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>"><input type="hidden" name="action" value="add_relation"><div class="ex-field"><label for="manager_id">보고서 작성자</label><select id="manager_id" name="manager_id" required><?php foreach($users as $person): ?><option value="<?= (int)$person['id'] ?>"><?= smw_h($person['nickname']) ?> · <?= smw_h($person['position']) ?><?= $person['org_label']?' · '.smw_h($person['org_label']):'' ?></option><?php endforeach; ?></select></div><div class="ex-field"><label for="target_id">선택 가능 작업자</label><select id="target_id" name="target_id" required><?php foreach($users as $person): ?><option value="<?= (int)$person['id'] ?>"><?= smw_h($person['nickname']) ?> · <?= smw_h($person['position']) ?><?= $person['org_label']?' · '.smw_h($person['org_label']):'' ?></option><?php endforeach; ?></select></div><button class="ex-button primary" type="submit">작업자 선택 관계 연결</button></form>
        </section>
    </div>

    <?php else: ?>
    <div class="ex-admin-grid">
        <section class="ex-card">
            <div class="ex-card-head"><div><h2>등록 결재선</h2><p>결재 양식에서 사용할 순서를 확인하세요.</p></div></div>
            <?php if(empty($approvals)): ?><div class="ex-empty">등록된 결재선이 없습니다.</div><?php else: ?><div class="ex-table-wrap"><table class="ex-table"><thead><tr><th>결재선</th><th>1차</th><th>2차</th><th>3차</th></tr></thead><tbody><?php foreach($approvals as $approval): ?><tr><td data-label="결재선"><strong><?= smw_h($approval['name']) ?></strong></td><td data-label="1차"><?= smw_h($approval['step1_name'] ?: '-') ?></td><td data-label="2차"><?= smw_h($approval['step2_name'] ?: '-') ?></td><td data-label="3차"><?= smw_h($approval['step3_name'] ?: '-') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
        <section class="ex-card">
            <div class="ex-card-head"><div><h2>교차 회사 결재선</h2><p>회사·사업부와 무관하게 결재자를 선택할 수 있습니다.</p></div></div>
            <form class="ex-card-body ex-stack" method="post"><input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>"><input type="hidden" name="action" value="save_approval"><div class="ex-field"><label for="approval_name">결재선 이름</label><input id="approval_name" maxlength="100" name="name" required placeholder="예: 현장 구매 결재"></div><?php foreach([1,2,3] as $step): ?><div class="ex-field"><label for="step<?= $step ?>"><?= $step ?>차 결재자<?= $step>1?' (선택)':'' ?></label><select id="step<?= $step ?>" name="step<?= $step ?>" <?= $step===1?'required':'' ?>><option value="">선택 안 함</option><?php foreach($users as $person): ?><option value="<?= (int)$person['id'] ?>"><?= smw_h($person['nickname']) ?> · <?= smw_h($person['position']) ?><?= $person['org_label']?' · '.smw_h($person['org_label']):'' ?></option><?php endforeach; ?></select></div><?php endforeach; ?><button class="ex-button primary" type="submit">결재선 저장</button></form>
        </section>
    </div>
    <?php endif; ?>
</main>
</body>
</html>
