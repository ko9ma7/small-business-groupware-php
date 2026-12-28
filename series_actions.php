<?php
require_once __DIR__ . '/report_series.php';

function smw_manage_tasks(mysqli $conn, int $uid, string $action, array $post): array
{
    $anchor = (int)($post['task_id'] ?? 0);
    $paths = [];
    try {
        if ($action === 'series_preview') {
            $rows = smw_series_rows($conn, $uid, $anchor, false);
            if (!$rows) throw new DomainException('관리할 일일 업무를 찾을 수 없습니다.');
            return ['success' => true, 'rows' => $rows];
        }

        $conn->begin_transaction();
        if ($action === 'series_delete' || $action === 'series_update') {
            $versions = json_decode($post['versions'] ?? '', true);
            $ids = smw_series_selection(smw_series_rows($conn, $uid, $anchor, true), (array)$versions);
        } else {
            $raw = $action === 'bulk_delete' ? ($post['task_ids'] ?? []) : [$anchor];
            $ids = array_unique(array_filter(array_map('intval', (array)$raw)));
            if (!$ids) throw new DomainException('삭제할 업무를 선택해 주세요.');
            $csv = implode(',', $ids);
            $allowed = $conn->query("SELECT t.id FROM report_tasks t LEFT JOIN report_task_meta m ON m.task_id=t.id
                WHERE t.id IN ($csv) AND (t.user_id=$uid OR m.created_by=$uid) FOR UPDATE");
            if ($allowed->num_rows !== count($ids)) throw new DomainException('삭제 권한 또는 업무 변경 여부를 확인해 주세요.');
        }
        if ($action === 'series_update') {
            $field = $post['field'] ?? '';
            $value = trim($post['value'] ?? '');
            if (!in_array($field, ['company_name','plan_content'], true) || $value === ''
                || ($field === 'company_name' ? mb_strlen($value) > 100 : strlen($value) > 65535)) {
                throw new DomainException('변경할 항목과 입력 길이를 확인해 주세요.');
            }
            $csv = implode(',', $ids);
            $stmt = $conn->prepare("UPDATE report_tasks SET $field=? WHERE id IN ($csv) AND user_id=?");
            $stmt->bind_param('si', $value, $uid);
            $stmt->execute();
            $msg = $stmt->affected_rows . '건을 수정했습니다.';
        } else {
            $paths = smw_delete_tasks($conn, $ids);
            $msg = count($ids) . '건을 삭제했습니다.';
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        return ['success' => false, 'msg' => $error instanceof DomainException ? $error->getMessage() : '처리하지 못했습니다. 다시 시도해 주세요.'];
    }
    smw_cleanup_task_files($conn, $paths);
    return ['success' => true, 'msg' => $msg];
}
