<?php
// Visibility only narrows access. The destination still checks login, roles and record ownership.
const SMW_MODULE_LABELS = [
    'daily'=>'일일 업무', 'weekly'=>'주간 회의', 'approval'=>'전자결재', 'erp'=>'사업 관리 ERP',
    'messenger'=>'사내 메신저', 'board'=>'사내 게시판', 'people'=>'임직원 주소록', 'schedule'=>'사내 일정',
];
const SMW_MODULE_CHOICES = ['on'=>'표시·사용', 'hidden'=>'메뉴 숨김', 'off'=>'사용 중지'];

function smw_module_parse($values, bool $saving = false): array
{
    if (!is_array($values) || ($saving && (array_diff_key(SMW_MODULE_LABELS, $values) || array_diff_key($values, SMW_MODULE_LABELS)))) {
        throw new InvalidArgumentException('전체 기능의 사용 상태를 확인해 주세요.');
    }
    $modes = [];
    foreach (SMW_MODULE_LABELS as $key => $label) {
        $mode = array_key_exists($key, $values) ? $values[$key] : 'on';
        if (!is_string($mode) || !isset(SMW_MODULE_CHOICES[$mode])) {
            throw new InvalidArgumentException($label.' 설정을 확인해 주세요.');
        }
        $modes[$key] = $mode;
    }
    return $modes;
}

function smw_module_from_storage(?array $row): array
{
    try {
        return smw_module_parse($row ? json_decode($row['setting_value'], true) : []);
    } catch (InvalidArgumentException $error) {
        // Keep access closed until the administrator saves a valid selection.
        error_log('SMW: portal_modules 설정 형식이 올바르지 않습니다.');
        return array_fill_keys(array_keys(SMW_MODULE_LABELS), 'off');
    }
}

function smw_module_modes(mysqli $conn): array
{
    static $cache = [];
    $id = spl_object_id($conn);
    if (isset($cache[$id])) return $cache[$id];
    try {
        $result = $conn->query("SELECT setting_value FROM site_settings WHERE setting_key='portal_modules'");
        if (!$result && $conn->errno !== 1146) throw new RuntimeException('포털 설정 조회 실패');
        return $cache[$id] = smw_module_from_storage($result ? $result->fetch_assoc() : null);
    } catch (mysqli_sql_exception $error) {
        // Older installations create site_settings on first opening the dashboard.
        if ($error->getCode() === 1146) return $cache[$id] = smw_module_parse([]);
    } catch (RuntimeException $error) {
        // Failed queries must not reactivate disabled tools.
    }
    error_log('SMW: portal_modules 설정을 읽을 수 없습니다.');
    return $cache[$id] = array_fill_keys(array_keys(SMW_MODULE_LABELS), 'off');
}

function smw_module_shown(string $key): bool
{
    global $conn;
    return (smw_module_modes($conn)[$key] ?? null) === 'on';
}

function smw_module_enabled(string $key): bool
{
    global $conn;
    return (smw_module_modes($conn)[$key] ?? 'off') !== 'off';
}

function smw_module_routes(string $page): array
{
    return match ($page) {
        'daily.php', 'task_history.php', 'report_preset_api.php', 'report_series.php', 'series_actions.php',
        'quick_report.php', 'task_json_manager.php', 'spellcheck_api.php' => ['daily'],
        'weekly_presentation.php', 'weekly_report.php', 'export_excel.php' => ['weekly'],
        'approval_draft.php', 'approval_files.php', 'approval_list.php', 'approval_process.php', 'approval_workflow.php' => ['approval'],
        'erp.php' => ['erp'],
        'messenger.php', 'messenger_api.php' => ['messenger'],
        'board.php' => ['board'],
        'address_book.php' => ['people'],
        'schedule.php' => ['schedule'],
        // Comments and inline images are shared by several editors.
        'task_comment_api.php' => ['daily', 'weekly'],
        'upload_image.php' => ['daily', 'weekly', 'approval', 'board'],
        default => [],
    };
}

function smw_module_erp_settings(string $method, array $get, array $post): bool
{
    if (($get['tab'] ?? '') !== 'access' || isset($get['csv'])) return false;
    return $method === 'GET' || ($method === 'POST' && in_array($post['action'] ?? '', ['role','policy'], true));
}

function smw_module_guard(mysqli $conn): void
{
    $uid = (int)($_SESSION['uid'] ?? 0);
    if (!$uid) return; // Let the existing page handle unauthenticated requests.
    $page = strtolower(basename($_SERVER['SCRIPT_NAME'] ?? ''));
    $keys = smw_module_routes($page);
    if (!$keys) return;
    $modes = smw_module_modes($conn);
    foreach ($keys as $key) {
        if ($modes[$key] !== 'off') return;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($page === 'erp.php' && smw_module_erp_settings($method, $_GET, $_POST)) {
        $admin = $conn->query("SELECT is_admin FROM users WHERE id=$uid");
        if ($admin && (int)($admin->fetch_assoc()['is_admin'] ?? 0) === 1) return;
    }
    $name = count($keys) === 1 ? SMW_MODULE_LABELS[$keys[0]] : '요청하신 기능';
    $message = $name.' 사용이 중지되었습니다. 포털 관리자에게 문의해 주세요.';
    header('Cache-Control: no-store, private');
    if ($method === 'GET' && !str_ends_with($page, '_api.php') &&
        !in_array($page, ['export_excel.php','upload_image.php'], true) &&
        !isset($_GET['csv']) && !isset($_GET['file']) && !isset($_GET['download']) && ($_GET['action'] ?? '') !== 'export') {
        $_SESSION['module_disabled'] = $message;
        header('Location: index.php', true, 303);
        exit;
    }
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success'=>false, 'error'=>$message, 'message'=>$message, 'msg'=>$message], JSON_UNESCAPED_UNICODE);
    exit;
}
