<?php
require_once __DIR__ . '/portal_session.php';
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/security.php';

function messenger_reply(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$uid = (int)($_SESSION['uid'] ?? 0);
if (!$uid) messenger_reply(['error' => '다시 로그인해 주세요.'], 401);
$download = $_SERVER['REQUEST_METHOD'] === 'GET';
if (!$download) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') messenger_reply(['error' => '잘못된 요청입니다.'], 405);
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        messenger_reply(['error' => '서버 업로드 한도를 초과했습니다. OneDrive 링크를 이용하세요.'], 413);
    }
    smw_verify_csrf();
}
session_write_close();

$peer = filter_input(INPUT_POST, 'peer', FILTER_VALIDATE_INT);
$action = $_POST['action'] ?? '';
if (!$download && ($peer === false || $peer === null || $peer < 0 || $peer === $uid ||
    !in_array($action, ['sync', 'send', 'older', 'search'], true) || (!$peer && $action !== 'sync'))) {
    messenger_reply(['error' => '대화 상대를 확인해 주세요.'], 400);
}

try {
    require __DIR__ . '/db_conn.php';
    require_once __DIR__ . '/module_options.php';
    smw_module_guard($conn);
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    if ($download) {
        $id = filter_input(INPUT_GET, 'file', FILTER_VALIDATE_INT);
        if (!$id || $id < 1) messenger_reply(['error' => '파일을 찾을 수 없습니다.'], 404);
        $file = $conn->query("SELECT f.filename, f.mime_type, f.payload FROM direct_message_files f
            JOIN direct_messages m ON m.id=f.message_id JOIN users u ON u.id=$uid
            WHERE f.message_id=$id AND (m.sender_id=$uid OR m.recipient_id=$uid)")->fetch_assoc();
        if (!$file) messenger_reply(['error' => '파일을 찾을 수 없습니다.'], 404);
        $inline = isset($_GET['preview']) && in_array($file['mime_type'], ['image/jpeg','image/png','image/webp'], true);
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Type: ' . ($inline ? $file['mime_type'] : 'application/octet-stream'));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($file['filename']));
        echo $file['payload'];
        exit;
    }
    $members = $conn->query("SELECT id FROM users WHERE id IN ($uid, $peer)");
    if ($members->num_rows !== ($peer ? 2 : 1)) {
        messenger_reply(['error' => '사용자 정보를 찾을 수 없습니다. 목록을 새로고침해 주세요.'], 403);
    }

    if ($action === 'send') {
        $body = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';
        $key = $_POST['key'] ?? '';
        $upload = $_FILES['attachment'] ?? null;
        if ($upload) {
            if (!is_string($upload['name']) || !class_exists('finfo')) {
                messenger_reply(['error' => '파일 검사를 할 수 없습니다. OneDrive 링크를 이용하세요.'], 422);
            }
            if ($upload['size'] > 2097152 || in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                messenger_reply(['error' => '2MB 또는 서버 한도를 넘는 파일은 OneDrive 링크로 공유하세요.'], 413);
            }
            [$ok, $reason, $extension, $mime] = smw_validate_upload($upload);
            if (!$ok) messenger_reply(['error' => $reason], 422);
            $name = preg_replace('/[[:cntrl:]\/\\\\]/u', '', $upload['name']);
            if (!$name || mb_strlen($name, 'UTF-8') > 255) messenger_reply(['error' => '파일 이름을 확인해 주세요.'], 422);
            $bytes = file_get_contents($upload['tmp_name']);
            if ($bytes === false || strlen($bytes) !== $upload['size']) messenger_reply(['error' => '파일을 읽지 못했습니다.'], 422);
        }
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key) ||
            (!$upload && !preg_match('/\S/u', $body)) || mb_strlen($body, 'UTF-8') > 2000) {
            messenger_reply(['error' => '첨부파일을 선택하거나 2,000자 이내로 메시지를 입력해 주세요.'], 422);
        }
        // Repeating a timed-out request must not send the same message twice.
        if ($upload) $conn->begin_transaction();
        $stmt = $conn->prepare('INSERT INTO direct_messages (sender_id, recipient_id, body, request_id)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id=id');
        $stmt->bind_param('iiss', $uid, $peer, $body, $key);
        $stmt->execute();
        if ($upload) {
            if ($stmt->affected_rows === 1) {
                $id = $stmt->insert_id;
                $insert = $conn->prepare('INSERT INTO direct_message_files (message_id,filename,mime_type,file_size,payload) VALUES (?,?,?,?,?)');
                $insert->bind_param('issis', $id, $name, $mime, $upload['size'], $bytes);
                $insert->execute();
            }
            $conn->commit();
        }
        messenger_reply(['sent' => true]);
    }

    $rows = [];
    $more = false;
    if ($peer) {
        $seen = $_POST['seen'] ?? '';
        if ($action !== 'search' && is_string($seen) && preg_match('/^[1-9][0-9]{0,18}(,[1-9][0-9]{0,18}){0,99}$/D', $seen)) {
            $conn->query("UPDATE direct_messages SET read_at=NOW()
                WHERE recipient_id=$uid AND sender_id=$peer AND read_at IS NULL AND id IN ($seen)");
        }
        $cursor = filter_input(INPUT_POST, 'cursor', FILTER_VALIDATE_INT);
        $older = $action === 'older';
        if ($cursor === false || $cursor < 0 || ($older && !$cursor)) {
            messenger_reply(['error' => '대화 위치를 확인해 주세요.'], 400);
        }
        $search = $action === 'search';
        $ascending = $cursor && !$older && !$search;
        $condition = !$cursor ? '' : ($ascending ? "AND m.id > $cursor" : "AND m.id < $cursor");
        $direction = $ascending ? 'ASC' : 'DESC';
        $limit = $search ? 30 : 50;
        $join = '';
        $term = '';
        if ($search) {
            $kind = $_POST['kind'] ?? 'all';
            $term = $_POST['term'] ?? '';
            $withFiles = !empty($_POST['files']);
            if (!is_string($term) || mb_strlen($term, 'UTF-8') > 100 ||
                !in_array($kind, ['all','links','files'], true) || ($kind === 'files' && !$withFiles)) {
                messenger_reply(['error'=>'검색 조건을 확인해 주세요.'], 400);
            }
            if ($withFiles) $join = 'LEFT JOIN direct_message_files f ON f.message_id=m.id';
            if ($kind === 'links') $condition .= " AND (LOWER(m.body) LIKE '%https://%' OR LOWER(m.body) LIKE '%http://%')";
            if ($kind === 'files') $condition .= ' AND f.message_id IS NOT NULL';
            if ($term !== '') {
                $condition .= $withFiles ? ' AND (LOCATE(?,m.body)>0 OR LOCATE(?,f.filename)>0)' : ' AND LOCATE(?,m.body)>0';
            }
        }
        $stmt = $conn->prepare("SELECT m.id, m.sender_id=$uid AS mine, m.body, m.sent_at, m.read_at
            FROM direct_messages m $join WHERE ((m.sender_id=$uid AND m.recipient_id=$peer)
                OR (m.sender_id=$peer AND m.recipient_id=$uid)) $condition
            ORDER BY m.id $direction LIMIT ".($limit + 1));
        if ($term !== '') {
            if ($withFiles) $stmt->bind_param('ss', $term, $term);
            else $stmt->bind_param('s', $term);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $more = count($rows) > $limit;
        if ($more) array_pop($rows);
        if (!$ascending && !$search) $rows = array_reverse($rows);
        if ($rows && !empty($_POST['files'])) {
            // Fetch metadata only for the already-authorized page, never poll binary content.
            $ids = implode(',', array_map('intval', array_column($rows, 'id')));
            $files = $conn->query("SELECT message_id,filename,mime_type,file_size FROM direct_message_files WHERE message_id IN ($ids)");
            $metadata = array_column($files->fetch_all(MYSQLI_ASSOC), null, 'message_id');
            foreach ($rows as $i => $row) $rows[$i]['file'] = $metadata[$row['id']] ?? null;
        }
    }

    if ($action === 'search') messenger_reply(['messages'=>$rows,'more'=>$more]);

    $unread = [];
    $counts = $conn->query("SELECT m.sender_id, COUNT(*) AS n FROM direct_messages m
        JOIN users u ON u.id=m.sender_id WHERE recipient_id=$uid AND read_at IS NULL GROUP BY sender_id");
    while ($row = $counts->fetch_assoc()) $unread[$row['sender_id']] = (int)$row['n'];
    messenger_reply(['messages' => $rows, 'more' => $more, 'unread' => (object)$unread]);
} catch (mysqli_sql_exception $e) {
    if (!empty($upload)) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        messenger_reply(['error' => '첨부 전송에 실패했습니다. 파일 크기와 DB 용량을 확인하거나 OneDrive 링크를 이용하세요.'], 503);
    }
    messenger_reply(['error' => '대화에 연결할 수 없습니다. 잠시 후 다시 시도해 주세요.'], 503);
}
