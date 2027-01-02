<?php
// 파일명: /smw/task_json_manager.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';
require_once 'smw_extensions.php';

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
$my_uid = (int)$_SESSION['uid'];
require_once 'groupware_shell.php';
$viewer = smw_current_user($conn);
if (!$viewer) { http_response_code(403); exit; }
$is_admin = (int)$viewer['is_admin'];

// --- [ACTION 1] JSON 내보내기 (Export) ---
if (isset($_GET['action']) && $_GET['action'] === 'export') {
    $target_user = isset($_GET['user_id']) ? (int)$_GET['user_id'] : $my_uid;
    $s_date = $_GET['s_date'];
    $e_date = $_GET['e_date'];

    if ($is_admin !== 1) $target_user = $my_uid;

    $query = "SELECT id, target_date, company_name, task_category, plan_content, result_content, task_type 
              FROM report_tasks 
              WHERE user_id=? AND target_date BETWEEN ? AND ?
              ORDER BY target_date ASC";
    $stmt = $conn->prepare($query);
    $stmt->bind_param('iss',$target_user,$s_date,$e_date);
    $stmt->execute();
    $res = $stmt->get_result();
    $data = $res->fetch_all(MYSQLI_ASSOC);

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="tasks_export_'.date('Ymd').'.json"');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// --- [ACTION 2] JSON 불러오기 및 반영 (Import) ---
$import_msg = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'import') {
    smw_verify_csrf();
    if (!empty($_FILES['json_file']['tmp_name'])) {
        [$validJsonUpload, $jsonUploadMessage] = smw_validate_upload($_FILES['json_file'], 'json');
        if (!$validJsonUpload) {
            $import_msg = $jsonUploadMessage;
        } else {
        $json_data = file_get_contents($_FILES['json_file']['tmp_name']);
        $tasks = json_decode($json_data, true);
        $target_user = (int)$_POST['target_user_id'];

        if ($is_admin !== 1) $target_user = $my_uid;

        if (is_array($tasks)) {
            $success_count = 0;
            foreach ($tasks as $task) {
                $t_id = isset($task['id']) ? (int)$task['id'] : 0;
                $t_date = $task['target_date'];
                $c_name = $task['company_name'];
                $cat = $task['task_category'] ?? '일반업무';
                $plan = $task['plan_content'];
                $result = $task['result_content'];
                $type = $task['task_type'] ?? 'actual';

                // [핵심 로직 개선] 
                // 해당 ID가 실제로 이 사용자(target_user)의 것인지 먼저 확인합니다.
                $check = $conn->query("SELECT id FROM report_tasks WHERE id = $t_id AND user_id = $target_user");
                
                if ($t_id > 0 && $check && $check->num_rows > 0) {
                    // 내 데이터가 맞으면 -> 업데이트(수정)
                    $stmt = $conn->prepare("UPDATE report_tasks SET target_date=?, company_name=?, task_category=?, plan_content=?, result_content=?, task_type=? WHERE id=? AND user_id=?");
                    $stmt->bind_param("ssssssii", $t_date, $c_name, $cat, $plan, $result, $type, $t_id, $target_user);
                } else {
                    // ID가 없거나, 다른 사람의 ID라면 -> 신규 등록(복사)
                    $stmt = $conn->prepare("INSERT INTO report_tasks (user_id, target_date, company_name, task_category, plan_content, result_content, task_type) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param("issssss", $target_user, $t_date, $c_name, $cat, $plan, $result, $type);
                }
                
                if ($stmt->execute()) $success_count++;
            }
            $import_msg = "✅ 총 {$success_count}건의 업무 데이터가 반영되었습니다. (기존 데이터 수정 및 신규 복사 포함)";
        }
        }
    }
}

$user_list = [];
if($is_admin == 1) {
    $u_res = $conn->query("SELECT id, nickname, position FROM users ORDER BY nickname ASC");
    $user_list = $u_res->fetch_all(MYSQLI_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8"><title>업무 데이터 일괄 관리 (JSON)</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/groupware-shell.css?v=85">
    <link rel="stylesheet" href="assets/legacy-pages.css?v=84">
</head>
<body class="gw-body">
    <?php smw_render_shell_header('data', '업무 데이터 관리', (bool)$is_admin, $viewer['nickname']); ?>
    <main class="gw-page legacy-page">
        <header class="gw-page-head">
            <h1>업무 데이터 관리</h1>
            <a class="gw-btn" href="task_history.php">업무 기록 보기</a>
        </header>
        <?php if($import_msg): ?>
            <p class="legacy-status" role="status"><?= smw_h($import_msg) ?></p>
        <?php endif; ?>

        <section class="legacy-panel legacy-pad">
            <h2>업무 내보내기</h2>
            <p class="legacy-note">선택한 기간의 업무를 JSON 파일로 내려받습니다.</p>
            <form action="task_json_manager.php" method="GET" class="legacy-fields transfer-fields">
                <input type="hidden" name="action" value="export">
                <?php if($is_admin == 1): ?>
                <div>
                    <label for="user_id">직원</label>
                    <select id="user_id" name="user_id">
                        <?php foreach($user_list as $u): ?>
                        <option value="<?= $u['id'] ?>" <?= $u['id'] == $my_uid ? 'selected' : '' ?>><?= smw_h($u['nickname']) ?> (<?= smw_h($u['position']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div>
                    <label for="s_date">시작일</label>
                    <input type="date" id="s_date" name="s_date" value="<?= date('Y-m-d', strtotime('-7 days')) ?>" required>
                </div>
                <div>
                    <label for="e_date">종료일</label>
                    <input type="date" id="e_date" name="e_date" value="<?= date('Y-m-d') ?>" required>
                </div>
                <button type="submit" class="gw-btn"><i class="fa-solid fa-download" aria-hidden="true"></i> JSON 다운로드</button>
            </form>
        </section>

        <section class="legacy-panel legacy-pad">
            <h2>업무 가져오기</h2>
            <p class="legacy-note">선택한 직원의 기존 업무와 ID가 같으면 내용을 수정합니다. 다른 직원의 업무이거나 ID가 없으면 새로 등록합니다.</p>
            <form action="task_json_manager.php" method="POST" enctype="multipart/form-data" class="legacy-fields transfer-fields">
                <input type="hidden" name="action" value="import">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <div>
                    <label for="target_user_id">반영 대상</label>
                    <select id="target_user_id" name="target_user_id">
                        <?php if ($is_admin !== 1): ?>
                            <option value="<?= $my_uid ?>"><?= smw_h($viewer['nickname']) ?> (나)</option>
                        <?php endif; ?>
                        <?php foreach($user_list as $u): ?>
                        <option value="<?= $u['id'] ?>" <?= $u['id'] == $my_uid ? 'selected' : '' ?>><?= smw_h($u['nickname']) ?> (<?= smw_h($u['position']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="transfer-file">
                    <label for="json_file">JSON 파일</label>
                    <input type="file" name="json_file" id="json_file" accept=".json" required>
                </div>
                <button type="submit" class="gw-btn gw-primary"><i class="fa-solid fa-upload" aria-hidden="true"></i> 업무 일괄 반영</button>
            </form>
        </section>
    </main>
</body>
</html>
