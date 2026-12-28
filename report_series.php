<?php
// 신규 등록은 등록 키로만, 키가 없는 기존 일일 업무는 동일한 항목만 후보로 제시한다.
function smw_series_rows(mysqli $conn, int $uid, int $anchor, bool $lock): array
{
    $sql = "SELECT t.id,t.target_date,t.company_name,t.task_category,t.plan_content,t.result_content,
                   t.task_type,b.batch_key,
                   (SELECT COUNT(*) FROM task_comments c WHERE c.task_id=t.id) AS comments,
                   (SELECT COUNT(*) FROM attachments f WHERE f.reference_type='task' AND f.reference_id=t.id) AS files
            FROM report_tasks a
            LEFT JOIN report_task_batches ab ON ab.task_id=a.id
            LEFT JOIN report_task_meta am ON am.task_id=a.id
            JOIN report_tasks t ON t.user_id=a.user_id
            LEFT JOIN report_task_batches b ON b.task_id=t.id
            LEFT JOIN report_task_meta m ON m.task_id=t.id
            WHERE a.id=? AND a.user_id=?
              AND COALESCE(am.input_mode,'classic') IN ('classic','daily')
              AND COALESCE(m.input_mode,'classic') IN ('classic','daily')
              AND (b.batch_key=ab.batch_key OR
                   (ab.batch_key IS NULL AND b.batch_key IS NULL AND t.task_type=a.task_type
                    AND BINARY t.company_name=BINARY a.company_name
                    AND BINARY t.task_category=BINARY a.task_category
                    AND BINARY t.plan_content=BINARY a.plan_content))
            ORDER BY t.target_date,t.id";
    $stmt = $conn->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('ii', $anchor, $uid);
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $row['version'] = hash('sha256', serialize($row));
        $row['detail'] = mb_substr(trim(strip_tags($row['result_content'] ?? '')), 0, 100);
        $row['legacy'] = $row['batch_key'] === null;
        unset($row['result_content'], $row['batch_key']);
        $rows[] = $row;
    }
    return $rows;
}

function smw_series_selection(array $rows, array $versions): array
{
    $ids = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (isset($versions[$id]) && $versions[$id] === $row['version']) $ids[] = $id;
    }
    if (!$ids || count($ids) !== count($versions)) {
        throw new DomainException('선택한 업무가 변경되었습니다. 창을 닫고 다시 확인해 주세요.');
    }
    return $ids;
}

function smw_delete_tasks(mysqli $conn, array $ids): array
{
    $csv = implode(',', array_map('intval', $ids));
    $files = $conn->query("SELECT file_path FROM attachments WHERE reference_type='task' AND reference_id IN ($csv) FOR UPDATE");
    $paths = array_unique(array_column($files->fetch_all(MYSQLI_ASSOC), 'file_path'));
    $conn->query("DELETE FROM attachments WHERE reference_type='task' AND reference_id IN ($csv)");
    foreach (['task_comments', 'report_task_meta', 'report_task_batches'] as $table) {
        $conn->query("DELETE FROM $table WHERE task_id IN ($csv)");
    }
    $conn->query("DELETE FROM report_tasks WHERE id IN ($csv)");
    if ($conn->affected_rows !== count($ids)) throw new RuntimeException();
    return $paths;
}

function smw_cleanup_task_files(mysqli $conn, array $paths): void
{
    foreach ($paths as $path) {
        if (!preg_match('~^uploads/tasks/[^/\\\\]+$~D', $path)) continue;
        try {
            $stmt = $conn->prepare('SELECT id FROM attachments WHERE file_path=? LIMIT 1');
            $stmt->bind_param('s', $path);
            $stmt->execute();
            if (!$stmt->get_result()->num_rows) @unlink(__DIR__ . '/' . $path);
        } catch (Throwable $e) {
            error_log('SMW: task attachment cleanup failed');
        }
    }
}
