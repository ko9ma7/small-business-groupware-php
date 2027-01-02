<?php
require_once __DIR__ . '/groupware_shell.php';
require_once __DIR__ . '/form_helpers.php';

$user = smw_current_user($conn);
if (!$user) { header('Location: login.php'); exit; }
if (!(int)$user['is_admin']) { http_response_code(403); exit('관리자 권한이 필요합니다.'); }
$forms = smw_approval_forms($conn, null);
$edit = isset($_GET['new']) || isset($_GET['example']) || isset($_GET['id']) || isset($_GET['copy']);
$notice = $_SESSION['form_notice'] ?? '';
unset($_SESSION['form_notice']);
$status = $_GET['status'] ?? 'current';
$states = ['current'=>'전체 양식','active'=>'사용 중','hidden'=>'숨김','trash'=>'휴지통'];
if (!is_string($status) || !isset($states[$status])) $status='current';
$companies = $conn->query('SELECT id,name FROM companies WHERE is_active=1 ORDER BY sort_order,name')->fetch_all(MYSQLI_ASSOC);
$routes = $conn->query('SELECT id,name FROM approval_templates ORDER BY name')->fetch_all(MYSQLI_ASSOC);
$examples = smw_form_starters();
$id = (int)($_GET['id'] ?? 0);
$example = is_string($_GET['example'] ?? null) ? $_GET['example'] : '';
$form = $forms[$id] ?? $examples[$example] ?? [
    'name'=>'','doc_type'=>'draft','fields'=>[['label'=>'','type'=>'text','required'=>true]]
];
$copyId = (int)($_GET['copy'] ?? 0);
if (($id && (!isset($forms[$id]) || $forms[$id]['trashed'])) ||
    ($copyId && (!isset($forms[$copyId]) || $forms[$copyId]['trashed']))) {
    $edit = false;
    $notice = '해당 양식을 열 수 없습니다. 휴지통을 확인하세요.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($forms[$copyId])) {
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
    $action = $_POST['action'] ?? 'save';
    $company = (int)($_POST['company_id'] ?? 0) ?: null;
    $route = (int)($_POST['template_id'] ?? 0) ?: null;
    $name = trim((string)($_POST['name'] ?? ''));
    $type = (string)($_POST['doc_type'] ?? '');
    $active = (int)isset($_POST['is_active']);
    $policy = (string)($_POST['evidence_policy'] ?? $forms[$id]['evidence_policy'] ?? 'optional');
    $form = ['evidence_policy'=>$policy,'id'=>$id,'revision'=>$revision,'company_id'=>$company,'template_id'=>$route,'name'=>$name,
        'doc_type'=>$type,'is_active'=>$active,'fields'=>array_values((array)($_POST['fields'] ?? []))];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        if ($forms === null || ($id && !isset($forms[$id]))) throw new DomainException('양식을 찾을 수 없습니다.');
        if ($action !== 'save') {
            $labels = ['hide'=>'숨겼습니다', 'show'=>'다시 표시합니다', 'trash'=>'휴지통으로 옮겼습니다', 'restore'=>'숨김 상태로 복원했습니다'];
            if (!$id || !is_string($action) || !isset($labels[$action]) ||
                (bool)$forms[$id]['trashed'] !== ($action==='restore')) throw new DomainException('양식 상태를 확인해 주세요.');
            $saved = $forms[$id];
            $conn->begin_transaction();
            $active = (int)($action==='show');
            $route = $action==='trash' ? null : $saved['template_id'];
            $stmt = $conn->prepare('UPDATE approval_forms SET is_active=?,template_id=?,revision=revision+1 WHERE id=? AND revision=?');
            $stmt->bind_param('iiii',$active,$route,$id,$revision);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) throw new DomainException('다른 관리자가 수정했습니다. 목록을 새로고침해 주세요.');
            if ($action==='trash') {
                $conn->query("INSERT INTO site_settings (setting_key,setting_value) VALUES ('smw_form_trash_$id','1')");
            } elseif ($action==='restore') {
                $conn->query("DELETE FROM site_settings WHERE setting_key='smw_form_trash_$id'");
            }
            $message = $saved['name'].' 양식을 '.$labels[$action].'.';
            smw_audit_log($conn,'form.'.$action,'approval_form',$id,$message);
            $conn->commit();
            $_SESSION['form_notice']=$message;
            header('Location: form_admin.php'.($action==='restore'?'?status=hidden':''),true,303);
            exit;
        }
        $edit = true;
        if ($id && $forms[$id]['trashed']) throw new DomainException('휴지통의 양식은 복원한 뒤 수정할 수 있습니다.');
        if ($name === '' || mb_strlen($name) > 100 || !isset(SMW_DOC_TYPES[$type])) throw new DomainException('양식 이름과 문서 종류를 확인해 주세요.');
        if (($company && !in_array($company, array_map('intval', array_column($companies, 'id')), true))
            || ($route && !in_array($route, array_map('intval', array_column($routes, 'id')), true))) {
            throw new DomainException('회사 또는 결재선이 변경되었습니다. 다시 선택해 주세요.');
        }
        if (!isset(SMW_FORM_EVIDENCE[$policy])) throw new DomainException('증빙 첨부 방식을 선택해 주세요.');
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
        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key,setting_value) VALUES ('smw_evidence_$id',?)
                                ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        $stmt->bind_param('s',$policy);
        $stmt->execute();
        smw_audit_log($conn,'form.save','approval_form',$id,'결재 양식 저장 · '.$name.' · '.SMW_FORM_EVIDENCE[$policy]);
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
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/forms.css?v=84">
</head>
<body class="gw-body">
<?php smw_render_shell_header('forms','결재 양식 관리',true,$user['nickname']); ?>
<main class="forms-page">
    <header><h1>결재 양식 관리</h1>
        <?php if ($edit): ?><a href="form_admin.php">양식 목록</a><?php endif; ?>
        <?php if (smw_module_shown('approval')): ?><a href="approval_draft.php">기안서 작성</a><?php endif; ?>
        <a class="form-new" href="?new=1#builder">+ 새 양식</a>
    </header>
    <?php if ($forms === null): ?>
        <p role="alert">양식 테이블이 없습니다. 설치 SQL을 적용해 주세요.</p>
    <?php elseif (!$edit): ?>
        <?php if ($error): ?><p role="alert"><?= smw_h($error) ?></p>
        <?php elseif ($notice): ?><p role="status"><?= smw_h($notice) ?></p><?php endif; ?>
        <section id="formCatalog" class="forms-library">
            <div class="form-filters form-pair">
                <label>양식 찾기<input type="search" id="formSearch" placeholder="양식 이름, 회사, 입력 항목"></label>
                <label>분류<select id="formCategory"><option value="">전체 분류</option>
                    <?php foreach (array_unique(array_column($forms, 'category')) as $category): ?>
                        <option><?= smw_h($category) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>상태<select id="formStatus">
                    <?php foreach ($states as $value=>$text): ?><option value="<?= $value ?>" <?= $value===$status?'selected':'' ?>><?= $text ?></option><?php endforeach; ?>
                </select></label>
            </div>
            <div class="form-count">
                <strong id="formCount" aria-live="polite"></strong>
                <span>숨김·삭제한 양식은 새 기안에 표시되지 않습니다. 이미 상신한 문서는 유지됩니다.</span>
            </div>
            <div class="form-head"><span>양식 이름 · 사용 회사</span><span>분류</span><span>상태</span><span>양식 관리</span></div>
            <?php foreach ($forms as $saved):
                $formId = (int)$saved['id'];
                $state = $saved['trashed'] ? 'trash' : ($saved['is_active'] ? 'active' : 'hidden');
            ?>
                <div class="form-entry" data-id="<?= $formId ?>" data-state="<?= $state ?>" data-category="<?= smw_h($saved['category']) ?>" <?= ($status==='current'?$state==='trash':$state!==$status)?'hidden':'' ?>>
                    <div><strong><?= smw_h($saved['name']) ?></strong>
                        <small><?= smw_h($saved['company_name'] ?? '전체 회사') ?> · 입력 항목 <?= count($saved['fields']) ?>개 · <?= SMW_FORM_EVIDENCE[$saved['evidence_policy']] ?? '증빙 설정 확인' ?></small>
                    </div>
                    <span><?= smw_h($saved['category']) ?></span>
                    <span class="form-state"><?= $states[$state] ?></span>
                    <form method="post" class="form-actions">
                        <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                        <input type="hidden" name="id" value="<?= $formId ?>">
                        <input type="hidden" name="revision" value="<?= (int)$saved['revision'] ?>">
                        <button type="button" data-preview>미리보기</button>
                        <?php if ($state==='trash'): ?>
                            <button name="action" value="restore">복원</button>
                        <?php else: ?>
                            <a href="?id=<?= $formId ?>#builder">수정</a>
                            <a href="?copy=<?= $formId ?>#builder">복사</a>
                            <button name="action" value="<?= $saved['is_active']?'hide':'show' ?>"><?= $saved['is_active']?'숨기기':'다시 표시' ?></button>
                            <button name="action" value="trash">삭제</button>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
            <p id="formEmpty" hidden>해당하는 양식이 없습니다. 검색어나 상태를 변경해 주세요.</p>
        </section>
    <?php else: ?>
        <div class="form-edit">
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
                <label>견적서 · 증빙 첨부<select name="evidence_policy">
                    <?php foreach (SMW_FORM_EVIDENCE as $key=>$label): ?>
                        <option value="<?= $key ?>" <?= ($form['evidence_policy']??'optional')===$key?'selected':'' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select></label>
            </div>
            <p>회사를 지정하면 해당 소속 직원만 양식을 선택합니다. 기본 결재선은 작성자가 변경할 수 있습니다. <a href="organization_admin.php?tab=approvals">결재선 관리</a></p>
            <h2>입력 항목</h2>
            <p>제목과 본문은 기본 제공됩니다. 첨부 필수 양식은 증빙이 있어야 상신할 수 있습니다. 휴가 신청서는 시작일과 종료일도 포함됩니다.</p>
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
            <a class="forms-back" href="form_admin.php">양식 목록으로</a>
        </form>
    </div>
    <?php endif; ?>
    <?php if ($forms !== null): ?>
    <dialog id="formsPreview" aria-labelledby="previewTitle"><h2 id="previewTitle">입력 항목 미리보기</h2><div class="form-pair"></div><button type="button" autofocus>닫기</button></dialog>
    <script id="formsData" type="application/json"><?= smw_form_json($edit ? $form['fields'] : $forms) ?></script>
    <script src="assets/forms.js?v=84"></script>
    <?php endif; ?>
</main>
</body></html>
