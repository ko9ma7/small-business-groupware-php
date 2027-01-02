<?php
// 파일명: /smw/approval_draft.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';
if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'groupware_shell.php';

require_once __DIR__ . '/form_helpers.php';
require_once __DIR__ . '/approval_files.php';
$limits = smw_approval_limits();
$author_id = (int)$_SESSION['uid'];
$author = smw_current_user($conn);
if (!$author) { header('Location: logout.php'); exit; }
$forms = smw_approval_forms($conn, $author_id);
$groups = [];
foreach ($forms ?? [] as $item) $groups[$item['category']][] = $item;
$error = '';
$form_id = (int)($_POST['form_id'] ?? 0);
$template_id = (int)($_POST['template_id'] ?? 0);
$values = (array)($_POST['values'] ?? []);

$templates = $conn->query("SELECT t.*, a.nickname AS first_name,b.nickname AS second_name,c.nickname AS third_name
    FROM approval_templates t
    LEFT JOIN users a ON a.id=t.step1_id LEFT JOIN users b ON b.id=t.step2_id LEFT JOIN users c ON c.id=t.step3_id
    ORDER BY t.name,t.id")->fetch_all(MYSQLI_ASSOC);

// ★ [신규 기능] 반려 문서 재기안 처리
$redraft_id = isset($_GET['redraft_id']) ? (int)$_GET['redraft_id'] : 0;
$edit_data = ['doc_type'=>'draft', 'title'=>'', 'content'=>''];

if ($redraft_id > 0) {
    // 내가 작성한 문서 중에 해당 문서 정보 불러오기
    $rd_res = $conn->query("SELECT * FROM e_documents WHERE id = $redraft_id AND author_id = $author_id");
    if ($rd_res && $rd_res->num_rows > 0) {
        $edit_data = $rd_res->fetch_assoc();
        // 제목 앞에 [재기안] 말머리 붙여주기
        $edit_data['title'] = "[재기안] " . $edit_data['title'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limits['post']) {
    $error = '상신 용량을 초과했습니다. 파일 수를 줄여 주세요.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    $edit_data = array_merge($edit_data, $_POST);
    $doc_type = (string)($_POST['doc_type'] ?? '');
    $title = trim((string)($_POST['title'] ?? ''));
    $content = (string)($_POST['content'] ?? '');
    $start = $end = null;
    $moved = [];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        if ($form_id) {
            $form = $forms[$form_id] ?? null;
            if (!$form || (int)$form['revision'] !== (int)($_POST['revision'] ?? 0)) {
                $form_id = 0;
                $values = [];
                throw new DomainException('양식이 변경되었습니다. 최신 양식을 다시 선택해 주세요.');
            }
            $doc_type = $form['doc_type'];
            $content = smw_form_snapshot($form, $values) . $content;
        }
        if (!isset(SMW_DOC_TYPES[$doc_type]) || $title === '' || mb_strlen($title) > 255) {
            throw new DomainException('문서 종류와 제목을 확인해 주세요.');
        }
        if ($doc_type === 'leave') {
            $start = (string)($_POST['leave_start'] ?? '');
            $end = (string)($_POST['leave_end'] ?? '');
            if (!smw_form_date($start) || !smw_form_date($end) || $start > $end) {
                throw new DomainException('휴가 시작일과 종료일을 확인해 주세요.');
            }
        }

        $files = smw_approval_uploads($_FILES['attachments'] ?? [], $_POST['expected_files'] ?? 0, $limits);
        smw_form_check_evidence($form['evidence_policy'] ?? 'optional', count($files));
        $conn->begin_transaction();
        if ($form_id) {
            $current = $conn->query("SELECT revision FROM approval_forms WHERE id=$form_id AND is_active=1 FOR UPDATE")->fetch_assoc();
            if (!$current || (int)$current['revision'] !== (int)$form['revision']) {
                throw new DomainException('작성 중 양식이 변경되었습니다. 작성 내용을 복사한 뒤 양식을 다시 열어 주세요.');
            }
        }
        $tpl = $conn->query("SELECT * FROM approval_templates WHERE id=$template_id FOR UPDATE")->fetch_assoc();
        $steps = $tpl ? array_values(array_filter(array_map('intval', [$tpl['step1_id'],$tpl['step2_id'],$tpl['step3_id']]))) : [];
        if (!$steps || count($steps) !== count(array_unique($steps)) || $conn->query('SELECT id FROM users WHERE id IN (' . implode(',', $steps) . ')')->num_rows !== count(array_unique($steps))) {
            throw new DomainException('결재자가 등록된 유효한 결재선을 선택해 주세요.');
        }
        $stmt = $conn->prepare("INSERT INTO e_documents (author_id,doc_type,title,content,leave_start,leave_end,status) VALUES (?,?,?,?,?,?,'pending')");
        $stmt->bind_param('isssss', $author_id,$doc_type,$title,$content,$start,$end);
        $stmt->execute();
        $doc_id = $stmt->insert_id;
        foreach ($steps as $index=>$approver) {
            $step = $index + 1;
            $assigned = $step === 1 ? 'NOW()' : 'NULL';
            $conn->query("INSERT INTO e_approvals (document_id,approver_id,step_order,assigned_at) VALUES ($doc_id,$approver,$step,$assigned)");
        }

        smw_store_approval_files($conn, $doc_id, $files, $moved);
        $conn->commit();
        $_SESSION['approval_notice'] = '결재 문서를 상신했습니다.' . ($files ? ' 첨부 ' . count($files) . '개를 저장했습니다.' : '');
        header('Location: approval_list.php?tab=my_drafts', true, 303);
        exit;
    } catch (Throwable $e) {
        $conn->rollback();
        foreach ($moved as $path) @unlink($path);
        $error = $e instanceof DomainException ? $e->getMessage() : '문서를 저장하지 못했습니다. 결재선과 입력 내용을 확인해 주세요.';
    }
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>전자결재 상신</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"><link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="https://uicdn.toast.com/editor/latest/toastui-editor.min.css" />
<link rel="stylesheet" href="assets/forms.css?v=84">
<link rel="stylesheet" href="assets/approval-files.css?v=84">
</head>
<body class="gw-body min-h-screen pb-10">
    <?php smw_render_shell_header('approval', '결재 기안서 작성'); ?>

    <main class="forms-page draft-page">
        <header><h1>결재 작성</h1>
            <?php if ($author['is_admin']): ?><a href="form_admin.php">양식 관리</a><?php endif; ?>
            <a class="gw-btn" href="approval_list.php">결재함</a>
        </header>
        <?php if ($error): ?><p role="alert"><?= smw_h($error) ?> 첨부파일은 다시 선택해 주세요.</p><?php endif; ?>
        <?php if (!$templates): ?><p role="alert">결재선이 없습니다. <?php if ($author['is_admin']): ?><a href="organization_admin.php?tab=approvals">결재선 등록</a><?php else: ?>관리자에게 등록을 요청하세요.<?php endif; ?></p><?php endif; ?>
        <div class="gw-surface gw-accent-border bg-white p-8 rounded-xl border-t-4">
            <?php if($redraft_id > 0): ?>
                <div class="mb-4 bg-red-50 text-red-700 border border-red-200 p-3 rounded font-bold text-sm"><i class="fa-solid fa-rotate-left mr-1"></i> 반려된 문서의 본문을 불러왔습니다. 필요한 증빙은 다시 첨부하세요.</div>
            <?php endif; ?>

            <form method="POST" id="draftForm" data-ready="<?= $templates ? 1 : 0 ?>" enctype="multipart/form-data" class="space-y-5">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <input type="hidden" name="content" id="real_content">
                <input type="hidden" name="revision">
                <div class="form-selection">
                    <label>작성 양식
                        <select name="form_id"><option value="">자유 작성</option>
                        <?php foreach ($groups as $category=>$items): ?>
                            <optgroup label="<?= smw_h($category) ?>">
                            <?php foreach ($items as $f): ?>
                                <option data-evidence="<?= smw_h($f['evidence_policy']) ?>" value="<?= (int)$f['id'] ?>" <?= $form_id===(int)$f['id']?'selected':'' ?>><?= smw_h($f['name'].' · '.($f['company_name'] ?? '공통')) ?></option>
                            <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if ($forms): ?><button id="draftChoose" type="button" aria-haspopup="dialog">양식 찾기</button><?php endif; ?>
                </div>
                <?php if (!$forms): ?><p>사용 가능한 양식이 없습니다. 자유 작성으로 진행할 수 있습니다.</p><?php endif; ?>
                <div class="form-pair">
                    <label>문서 종류<select name="doc_type" required>
                        <?php foreach (SMW_DOC_TYPES as $key=>$label): ?><option value="<?= $key ?>" <?= $edit_data['doc_type']===$key?'selected':'' ?>><?= $label ?></option><?php endforeach; ?>
                    </select></label>
                    <label>결재선<select name="template_id" required>
                        <option value="">결재선을 선택하세요</option>
                        <?php foreach($templates as $tpl): ?><option value="<?= (int)$tpl['id'] ?>" <?= (int)$tpl['id']===$template_id?'selected':'' ?>><?= smw_h($tpl['name'] . ' · ' . implode(' → ', array_filter([$tpl['first_name'],$tpl['second_name'],$tpl['third_name']]))) ?></option><?php endforeach; ?>
                    </select></label>
                </div>
                <div id="leavePeriod" hidden>
                    <div class="form-pair">
                        <label>휴가 시작일<input type="date" name="leave_start" value="<?= smw_h($edit_data['leave_start']??'') ?>"></label>
                        <label>휴가 종료일<input type="date" name="leave_end" value="<?= smw_h($edit_data['leave_end']??'') ?>"></label>
                    </div>
                    <p>최종 승인 시 내 일정에만 표시됩니다.</p>
                </div>
                <div class="form-pair" id="draftFields"></div>
                <section id="evidence" aria-labelledby="evidenceHeading" data-limits="<?= smw_h(json_encode($limits)) ?>">
                    <div class="evidence-heading">
                        <h2 id="evidenceHeading">견적서 · 증빙 첨부</h2>
                        <button type="button" class="gw-btn" id="chooseEvidence" aria-controls="draftFiles">파일 추가</button>
                    </div>
                    <input id="draftFiles" type="file" multiple hidden accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.csv,.txt,.zip" aria-label="증빙 파일 선택">
                    <input type="hidden" name="expected_files" value="0">
                    <p>여러 파일을 선택하거나 여기로 끌어 놓으세요. PDF는 각 페이지를, 사진은 한 장씩 WebP로 저장합니다. 원본은 별도로 보관하세요.</p>
                    <p>Office 문서·CSV·TXT·ZIP은 원본으로 저장합니다.</p>
                    <ul id="evidenceList"></ul>
                    <div id="evidenceStatus" role="status" aria-live="polite"></div>
                </section>
                <div>
                    <label for="draftTitle" class="block font-bold text-gray-700 mb-1">문서 제목</label>
                    <input id="draftTitle" type="text" maxlength="255" name="title" value="<?= htmlspecialchars($edit_data['title']) ?>" required placeholder="예: [품의] OOO 구매 건" class="w-full p-3 border border-gray-300 rounded focus:ring-2 focus:ring-blue-500 text-lg font-bold">
                </div>
                
                <div>
                    <label class="block font-bold text-blue-700 mb-1">상세 내용 및 사유 (표/이미지 삽입 가능)</label>
                    <div id="editor"></div>
                    <textarea id="hidden_init_val" style="display:none;"><?= htmlspecialchars($edit_data['content']) ?></textarea>
                </div>
                
                <button type="submit" disabled class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3 rounded-lg shadow-md text-lg mt-4">문서 상신하기</button>
            </form>
        </div>
        <?php if ($forms): ?>
            <dialog id="draftPicker" aria-labelledby="pickerHeading">
                <header><h2 id="pickerHeading">작성 양식 찾기</h2><button type="button" data-close>닫기</button></header>
                <input type="search" aria-label="양식 검색" placeholder="양식 이름, 회사, 입력 항목 검색" autofocus>
                <div class="picker-list">
                    <?php foreach ($forms as $item): ?>
                    <button type="button" data-form-id="<?= (int)$item['id'] ?>">
                        <strong><?= smw_h($item['name']) ?></strong>
                        <span><?= smw_h($item['category'].' · '.($item['company_name'] ?? '전체 회사')) ?></span>
                        <small><?= smw_h(implode(' · ', array_column($item['fields'], 'label'))) ?></small>
                    </button>
                    <?php endforeach; ?>
                    <p hidden>검색 결과가 없습니다. 다른 단어를 입력해 주세요.</p>
                </div>
            </dialog>
        <?php endif; ?>
    </main>
    <script id="formsData" type="application/json"><?= smw_form_json(['forms'=>$forms ?? [],'values'=>$values]) ?></script>
    <script src="assets/forms.js?v=84"></script>
    <script src="https://uicdn.toast.com/editor/latest/toastui-editor-all.min.js"></script>
    <script>
        const initVal = document.getElementById('hidden_init_val').value;
        function textOnlyEditor(html) {
            const area = document.getElementById('editor');
            const note = document.createElement('p');
            const input = document.createElement('textarea');
            input.rows = 7;
            input.setAttribute('aria-label','상세 내용 및 사유');
            const temp = document.createElement('template');
            temp.innerHTML = html.replace(/<br\s*\/?>|<\/(p|div)>/gi,'\n');
            const original = temp.content.textContent.trim();
            input.value = original;
            input.readOnly = !!temp.content.querySelector(':not(p,div,br)') || /<(p|div)\s/i.test(html);
            note.textContent = input.readOnly
                ? '서식이 있는 원문을 보호하기 위해 본문을 읽기 전용으로 열었습니다. 편집하려면 새로고침하세요.'
                : '서식 편집기를 불러오지 못했습니다. 일반 텍스트로 작성할 수 있습니다.';
            area.append(note,input);
            return {
                getHTML() {
                    if (input.value === original) return html;
                    const text = document.createElement('p');
                    text.textContent = input.value;
                    return '<p>'+text.innerHTML.replace(/\n/g,'<br>')+'</p>';
                }
            };
        }
        const editor = window.toastui?.Editor ? new toastui.Editor({
            el: document.querySelector('#editor'), height: '400px', initialEditType: 'wysiwyg', previewStyle: 'vertical',
            hooks: { addImageBlobHook: (blob,callback) => window.smwInsertApprovalImage(blob,callback) }
        }) : textOnlyEditor(initVal);

        if(initVal && editor.setHTML) editor.setHTML(initVal);

    </script>
    <script src="assets/approval-files.js?v=84"></script>
</body>
</html>
