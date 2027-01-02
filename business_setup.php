<?php
require_once __DIR__ . '/groupware_shell.php';
require_once __DIR__ . '/form_helpers.php';
$user = smw_current_user($conn);
if (!$user || !(int)$user['is_admin']) {
    http_response_code(403);
    exit('관리자만 설정할 수 있습니다.');
}
$uid = (int)$user['id'];
$people = $conn->query('SELECT id,nickname,position,username FROM users ORDER BY nickname,id')->fetch_all(MYSQLI_ASSOC);
$routes = $conn->query('SELECT id,name FROM approval_templates ORDER BY name,id')->fetch_all(MYSQLI_ASSOC);
$examples = smw_form_starters();
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$name = trim((string)($_POST['company'] ?? ''));
$members = $post ? array_unique(array_map('intval', (array)($_POST['members'] ?? []))) : [$uid];
$selected = $post ? (array)($_POST['forms'] ?? []) : array_keys($examples);
$route = (string)($_POST['route'] ?? '');
$error = '';
if ($post) {
    smw_verify_csrf();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        if ($name === '' || mb_strlen($name) > 90) throw new DomainException('사업자 이름을 90자 이내로 입력하세요.');
        if (!$members) throw new DomainException('새 회사에 소속될 직원을 한 명 이상 선택하세요.');
        if (!preg_match('/^(route|user)-([1-9][0-9]*)$/D', $route, $matches)) throw new DomainException('결재자 또는 기존 결재선을 선택하세요.');
        $target = (int)$matches[2];
        $conn->begin_transaction();
        // 다른 관리자가 동시에 같은 회사를 추가하는 경우도 확인한다.
        $check = $conn->prepare('SELECT id FROM companies WHERE name=? FOR UPDATE');
        $check->bind_param('s', $name);
        $check->execute();
        if ($check->get_result()->num_rows) throw new DomainException('이미 등록된 이름입니다. 조직 관리에서 기존 회사의 소속을 편집하세요.');
        $required = $members;
        if ($matches[1] === 'user') $required[] = $target;
        $required = array_unique($required);
        $csv = implode(',', $required);
        if ($conn->query("SELECT id FROM users WHERE id IN ($csv) FOR UPDATE")->num_rows !== count($required)) {
            throw new DomainException('직원 정보가 변경되었습니다. 목록을 새로고침하세요.');
        }
        $code = 'C-' . strtoupper(bin2hex(random_bytes(4)));
        $stmt = $conn->prepare('INSERT INTO companies (code,name) VALUES (?,?)');
        $stmt->bind_param('ss', $code, $name);
        $stmt->execute();
        $company = (int)$stmt->insert_id;
        $assign = $conn->prepare('INSERT INTO user_org_assignments (user_id,company_id,is_primary) VALUES (?,?,?)');
        foreach ($members as $id) {
            $primary = (int)!$conn->query("SELECT company_id FROM user_org_assignments WHERE user_id=$id AND is_primary=1 FOR UPDATE")->num_rows;
            $assign->bind_param('iii', $id, $company, $primary);
            $assign->execute();
        }
        if ($matches[1] === 'user') {
            $routeName = $name . ' 기본 결재';
            $stmt = $conn->prepare('INSERT INTO approval_templates (name,step1_id) VALUES (?,?)');
            $stmt->bind_param('si', $routeName, $target);
            $stmt->execute();
            $routeId = (int)$stmt->insert_id;
        } else {
            $routeId = $target;
            if (!$conn->query("SELECT id FROM approval_templates WHERE id=$routeId AND step1_id IS NOT NULL FOR UPDATE")->num_rows) {
                throw new DomainException('사용할 수 없는 결재선입니다. 결재자를 다시 선택하세요.');
            }
        }
        $create = $conn->prepare('INSERT INTO approval_forms (name,company_id,doc_type,template_id,fields_json) VALUES (?,?,?,?,?)');
        $created = 0;
        foreach ($examples as $key=>$form) {
            if (!in_array($key, $selected, true)) continue;
            $json = smw_form_json(smw_form_fields($form['fields']));
            $create->bind_param('sisis', $form['name'], $company, $form['doc_type'], $routeId, $json);
            $create->execute();
            $created++;
        }
        $notice = $name . ' 등록 완료 · 직원 ' . count($members) . '명 · 결재선 1개 연결 · 전용 양식 ' . $created . '개';
        smw_audit_log($conn, 'company.setup', 'company', $company, $notice, $uid);
        $conn->commit();
        $_SESSION['org_message'] = ['success', $notice];
        header("Location: organization_admin.php?tab=people&company_id=$company", true, 303);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        $error = $e instanceof DomainException ? $e->getMessage() : '설정을 저장하지 못했습니다. 입력한 회사와 직원을 확인하세요.';
    }
}
?>
<!doctype html>
<html lang="ko"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>사업자 빠른 등록</title>
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/admin-setup.css?v=85">
</head><body class="gw-body">
<?php smw_render_shell_header('organization', '사업자 빠른 등록', true, $user['nickname']); ?>
<main class="business-start">
    <header><h1>사업자 빠른 등록</h1><a href="organization_admin.php">기존 회사 관리</a></header>
    <p>직원과 결재선을 연결하고 필요한 회사 전용 양식을 함께 만듭니다. 사업부는 나중에 추가할 수 있습니다.</p>
    <?php if ($error): ?><p role="alert"><?= smw_h($error) ?></p><?php endif; ?>
    <form method="post">
        <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
        <section>
            <label for="company">1. 새 회사 이름</label>
            <input id="company" name="company" required maxlength="90" placeholder="사업자명 입력" value="<?= smw_h($name) ?>">
            <h2>2. 함께 일하는 직원</h2>
            <p>현재 주 소속은 유지됩니다. 첫 소속인 직원만 이 회사가 주 소속이 됩니다.</p>
            <div class="member-options">
            <?php foreach ($people as $person): ?>
                <label><input type="checkbox" name="members[]" value="<?= (int)$person['id'] ?>" <?= in_array((int)$person['id'], $members, true)?'checked':'' ?>>
                    <?= smw_h($person['nickname'].' · '.$person['position'].' ('.$person['username'].')') ?></label>
            <?php endforeach; ?>
            </div>
        </section>
        <section>
            <label for="route">3. 기본 결재선</label>
            <select name="route" id="route" required>
                <option value="">결재선 또는 결재자 선택</option>
                <?php foreach (['route'=>['기존 결재선 사용', $routes], 'user'=>['한 명에게 결재 요청', $people]] as $kind=>[$title,$options]): ?>
                    <optgroup label="<?= $title ?>">
                    <?php foreach ($options as $item): $value = $kind.'-'.$item['id']; ?>
                        <option value="<?= $value ?>" <?= $route===$value?'selected':'' ?>><?= smw_h($item['name'] ?? $item['nickname'].' · '.$item['position'].' ('.$item['username'].')') ?></option>
                    <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <p>다른 회사의 결재자도 지정할 수 있습니다. 한 명을 선택하면 새 1단계 결재선이 생성됩니다.</p>
            <h2>4. 사용할 양식</h2>
            <?php foreach ($examples as $key=>$form): ?>
                <label><input type="checkbox" name="forms[]" value="<?= $key ?>" <?= in_array($key,$selected,true)?'checked':'' ?>><span><strong><?= smw_h($form['name']) ?></strong>
                    <small><?= smw_h(implode(' · ',array_column($form['fields'],'label'))) ?></small></span></label>
            <?php endforeach; ?>
            <p>해당 회사 직원에게만 보입니다. 항목과 기본 결재선은 양식 관리에서 바꿀 수 있습니다.</p>
            <button type="submit">사업자와 선택한 설정 저장</button>
        </section>
    </form>
</main></body></html>
