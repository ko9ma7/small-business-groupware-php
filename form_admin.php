<?php
require_once __DIR__ . '/groupware_shell.php';
require_once __DIR__ . '/form_helpers.php';

$user = smw_current_user($conn);
if (!$user) { header('Location: login.php'); exit; }
if (!(int)$user['is_admin']) { http_response_code(403); exit('관리자 권한이 필요합니다.'); }
$forms = smw_approval_forms($conn, null);
$companies = $conn->query('SELECT id,name FROM companies WHERE is_active=1 ORDER BY sort_order,name')->fetch_all(MYSQLI_ASSOC);
$routes = $conn->query('SELECT id,name FROM approval_templates ORDER BY name')->fetch_all(MYSQLI_ASSOC);
$examples = smw_form_starters();
$id = (int)($_GET['id'] ?? 0);
$form = $forms[$id] ?? $examples[$_GET['example'] ?? ''] ?? [
    'name'=>'','doc_type'=>'draft','fields'=>[['label'=>'','type'=>'text','required'=>true]]
];
$copyId = (int)($_GET['copy'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($forms[$copyId])) {
    $form = $forms[$copyId];
    $form['name'] = mb_substr($form['name'], 0, 95) . ' 복사본';
    unset($form['id'], $form['revision']);
    $id = 0;
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $revision = (int)($_POST['revision'] ?? 0);
    $company = (int)($_POST['company_id'] ?? 0) ?: null;
    $route = (int)($_POST['template_id'] ?? 0) ?: null;
    $name = trim((string)($_POST['name'] ?? ''));
    $type = (string)($_POST['doc_type'] ?? '');
    $active = (int)isset($_POST['is_active']);
    $form = ['id'=>$id,'revision'=>$revision,'company_id'=>$company,'template_id'=>$route,'name'=>$name,
        'doc_type'=>$type,'is_active'=>$active,'fields'=>array_values((array)($_POST['fields'] ?? []))];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        if ($forms === null || ($id && !isset($forms[$id]))) throw new DomainException('양식을 찾을 수 없습니다.');
        if ($name === '' || mb_strlen($name) > 100 || !isset(SMW_DOC_TYPES[$type])) throw new DomainException('양식 이름과 문서 종류를 확인해 주세요.');
        if (($company && !in_array($company, array_map('intval', array_column($companies, 'id')), true))
            || ($route && !in_array($route, array_map('intval', array_column($routes, 'id')), true))) {
            throw new DomainException('회사 또는 결재선이 변경되었습니다. 다시 선택해 주세요.');
        }
        $json = smw_form_json(smw_form_fields($form['fields']));
        if (strlen($json) > 65535) throw new DomainException('양식 크기를 초과했습니다. 항목 또는 선택지를 줄여 주세요.');
        $conn->begin_transaction();
        if ($id) {
            $stmt = $conn->prepare('UPDATE approval_forms SET name=?,company_id=?,doc_type=?,template_id=?,fields_json=?,is_active=?,revision=revision+1 WHERE id=? AND revision=?');
            $stmt->bind_param('sisisiii', $name,$company,$type,$route,$json,$active,$id,$revision);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) throw new DomainException('다른 관리자가 수정했습니다. 목록에서 최신 양식을 다시 열어 주세요.');
        } else {
            $stmt = $conn->prepare('INSERT INTO approval_forms (name,company_id,doc_type,template_id,fields_json,is_active) VALUES (?,?,?,?,?,?)');
            $stmt->bind_param('sisisi', $name,$company,$type,$route,$json,$active);
            $stmt->execute();
            $id = $stmt->insert_id;
        }
        smw_audit_log($conn,'form.save','approval_form',$id,'결재 양식 저장 · '.$name);
        $conn->commit();
        header('Location: form_admin.php?id='.$id.'&saved=1');
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        $error = $e instanceof DomainException ? $e->getMessage() : '저장에 실패했습니다. 잠시 후 다시 시도해 주세요.';
    }
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>결재 양식 관리</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=82">
<link rel="stylesheet" href="assets/forms.css?v=2">
</head>
<body class="gw-body">
<?php smw_render_shell_header('forms','결재 양식 관리',true,$user['nickname']); ?>
<main class="forms-page">
    <header><h1>결재 양식 관리</h1><a href="approval_draft.php">기안서 작성</a></header>
    <?php if ($forms === null): ?>
        <p role="alert">양식 테이블이 없습니다. 설치 SQL을 적용해 주세요.</p>
    <?php else: ?>
    <div class="forms-grid">
        <aside>
            <h2>새 양식</h2>
            <a href="form_admin.php#builder">빈 양식으로 시작</a>
            <?php foreach ($examples as $key=>$example): ?>
                <a href="?example=<?= $key ?>#builder"><?= smw_h($example['name']) ?> 예시</a>
            <?php endforeach; ?>
            <h2>저장한 양식 · <?= count($forms) ?></h2>
            <?php if (!$forms): ?><p>저장한 양식이 없습니다.</p><?php endif; ?>
            <?php foreach ($forms as $saved): ?>
                <a href="?id=<?= (int)$saved['id'] ?>#builder" <?= $id===(int)$saved['id'] ? 'aria-current="page"' : '' ?>>
                    <?= smw_h($saved['name']) ?><small><?= smw_h($saved['company_name'] ?? '전체 회사') ?><?= $saved['is_active']?'':' · 사용 중지' ?></small>
                </a>
            <?php endforeach; ?>
        </aside>
        <form id="builder" method="post">
            <?php if ($error): ?><p role="alert"><?= smw_h($error) ?></p>
            <?php elseif (isset($_GET['saved'])): ?><p role="status">저장했습니다. 기존 결재 문서는 변경되지 않습니다.</p><?php endif; ?>
            <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= (int)($form['id'] ?? 0) ?>">
            <input type="hidden" name="revision" value="<?= (int)($form['revision'] ?? 0) ?>">
            <h2><?= empty($form['id'])?'새 양식 만들기':'양식 수정' ?></h2>
            <?php if (!empty($form['id'])): ?>
                <p><a href="?copy=<?= (int)$form['id'] ?>#builder">저장된 양식을 다른 회사용으로 복사</a></p>
            <?php elseif ($copyId): ?>
                <p>복사본입니다. 이름과 사용 회사를 확인하세요. 저장해도 원본은 바뀌지 않습니다.</p>
            <?php endif; ?>
            <div class="form-pair">
                <label>양식 이름<input required name="name" maxlength="100" value="<?= smw_h($form['name']) ?>" placeholder="예시) 소모품 구매"></label>
                <label>문서 종류<select name="doc_type">
                    <?php foreach (SMW_DOC_TYPES as $key=>$label): ?><option value="<?= $key ?>" <?= $form['doc_type']===$key?'selected':'' ?>><?= $label ?></option><?php endforeach; ?>
                </select></label>
                <label>사용 회사<select name="company_id"><option value="">전체 회사</option>
                    <?php if (!empty($form['company_id']) && !in_array((int)$form['company_id'],array_map('intval',array_column($companies,'id')),true)): ?>
                        <option value="<?= (int)$form['company_id'] ?>" selected>기존 회사 사용 불가 · 다시 선택</option>
                    <?php endif; ?>
                    <?php foreach ($companies as $c): ?><option value="<?= (int)$c['id'] ?>" <?= ($form['company_id']??null)==$c['id']?'selected':'' ?>><?= smw_h($c['name']) ?></option><?php endforeach; ?>
                </select></label>
                <label>기본 결재선<select name="template_id"><option value="">기안자가 선택</option>
                    <?php if (!empty($form['template_id']) && !in_array((int)$form['template_id'],array_map('intval',array_column($routes,'id')),true)): ?>
                        <option value="<?= (int)$form['template_id'] ?>" selected>기존 결재선 사용 불가 · 다시 선택</option>
                    <?php endif; ?>
                    <?php foreach ($routes as $r): ?><option value="<?= (int)$r['id'] ?>" <?= ($form['template_id']??null)==$r['id']?'selected':'' ?>><?= smw_h($r['name']) ?></option><?php endforeach; ?>
                </select></label>
            </div>
            <p>회사를 지정하면 해당 소속 직원만 양식을 선택합니다. 기본 결재선은 작성자가 변경할 수 있습니다. <a href="organization_admin.php?tab=approvals">결재선 관리</a></p>
            <h2>입력 항목</h2>
            <p>제목과 본문, 첨부는 기본 제공됩니다. 휴가 신청서는 시작일과 종료일도 포함됩니다.</p>
            <div id="fieldRows"></div>
            <template id="fieldRow">
                <div class="form-row">
                    <label>항목 이름<input data-key="label" maxlength="50" required></label>
                    <label>형식<select data-key="type"><?php foreach (SMW_FIELD_TYPES as $key=>$label): ?><option value="<?= $key ?>"><?= $label ?></option><?php endforeach; ?></select></label>
                    <label class="forms-check"><input data-key="required" type="checkbox" value="1">필수</label>
                    <div class="forms-tools"><button type="button" data-action="up" aria-label="위로 이동">↑</button><button type="button" data-action="down" aria-label="아래로 이동">↓</button><button type="button" data-action="remove">삭제</button></div>
                    <label class="forms-wide" hidden>선택지 · 쉼표로 구분<input data-key="options" placeholder="예: 일반, 긴급, 협의 필요"></label>
                </div>
            </template>
            <button type="button" id="addField">항목 추가</button>
            <button type="button" id="previewFields">입력 화면 미리보기</button>
            <label class="forms-check"><input type="checkbox" name="is_active" <?= ($form['is_active'] ?? 1)?'checked':'' ?>>새 기안에 이 양식 사용</label>
            <button class="forms-primary" type="submit" disabled>양식 저장</button>
        </form>
    </div>
    <dialog id="formsPreview" aria-labelledby="previewTitle"><h2 id="previewTitle">입력 항목 미리보기</h2><div class="form-pair"></div><button type="button" autofocus>닫기</button></dialog>
    <script id="formsData" type="application/json"><?= smw_form_json($form['fields']) ?></script>
    <script src="assets/forms.js?v=2"></script>
    <?php endif; ?>
</main>
</body></html>
