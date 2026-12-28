<?php
// Use with FROM schedules (no alias). Existing rows without a scope remain shared.
function smw_schedule_visibility(int $uid, bool $admin): string
{
    if ($admin) return '1=1';
    return "NOT EXISTS (SELECT 1 FROM schedule_scopes sc WHERE sc.schedule_id=schedules.id)
        OR EXISTS (SELECT 1 FROM schedule_scopes sc
                   JOIN user_org_assignments oa ON oa.company_id=sc.company_id
                   JOIN companies c ON c.id=sc.company_id AND c.is_active=1
                   WHERE sc.schedule_id=schedules.id AND oa.user_id=$uid)";
}

function smw_schedule_date(string $value): bool
{
    return preg_match('/^([1-9][0-9]{3})-(\d{2})-(\d{2})$/D', $value, $parts)
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
}

function smw_schedule_fields(array $post, array $companies): array
{
    $title = trim((string)($post['title'] ?? ''));
    $start = (string)($post['start_date'] ?? '');
    $end = (string)($post['end_date'] ?? '');
    if ($end === '') $end = $start;
    $company = filter_var($post['company_id'] ?? null, FILTER_VALIDATE_INT);
    if ($title === '' || mb_strlen($title, 'UTF-8') > 255) throw new DomainException('일정 내용을 1~255자로 입력해 주세요.');
    if (!smw_schedule_date($start) || !smw_schedule_date($end) || $end < $start) {
        throw new DomainException('시작일과 종료일을 확인해 주세요. 종료일은 시작일보다 빠를 수 없습니다.');
    }
    if ($company !== 0 && !isset($companies[$company])) throw new DomainException('공개할 사업자를 다시 선택해 주세요.');
    return [$title, $start, $end, $company];
}

function smw_schedule_version(array $row): string
{
    return hash('sha256', serialize([(int)$row['id'], $row['title'], $row['start_date'], $row['end_date'], (int)$row['company_id']]));
}

function smw_schedule_save(mysqli $conn, int $uid, bool $admin, array $companies, array $post): array
{
    $action = $post['action'] ?? '';
    if (!in_array($action, ['create', 'update', 'delete'], true)) throw new DomainException('요청을 확인해 주세요.');
    $id = (int)($post['schedule_id'] ?? 0);
    $visibility = smw_schedule_visibility($uid, $admin);
    if ($action !== 'delete') [$title, $start, $end, $company] = smw_schedule_fields($post, $companies);
    $conn->begin_transaction();
    try {
        if ($action !== 'create') {
            $row = $conn->query("SELECT schedules.*, scope.company_id FROM schedules
                LEFT JOIN schedule_scopes scope ON scope.schedule_id=schedules.id
                WHERE schedules.id=$id AND ($visibility) FOR UPDATE")->fetch_assoc();
            if (!$row || (!$admin && (int)$row['author_id'] !== $uid)) {
                throw new DomainException('수정 권한이 없거나 삭제된 일정입니다.');
            }
            if (smw_schedule_version($row) !== ($post['version'] ?? '')) {
                throw new DomainException('다른 사람이 일정을 변경했습니다. 다시 확인해 주세요.');
            }
            $conn->query("DELETE FROM schedule_scopes WHERE schedule_id=$id");
        }
        if ($action === 'delete') {
            $conn->query("DELETE FROM schedules WHERE id=$id");
            $start = $row['start_date'];
        } else {
            if ($action === 'create') {
                $stmt = $conn->prepare('INSERT INTO schedules (title,start_date,end_date,author_id) VALUES (?,?,?,?)');
                $stmt->bind_param('sssi', $title, $start, $end, $uid);
            } else {
                $stmt = $conn->prepare('UPDATE schedules SET title=?,start_date=?,end_date=? WHERE id=?');
                $stmt->bind_param('sssi', $title, $start, $end, $id);
            }
            $stmt->execute();
            if ($action === 'create') $id = (int)$stmt->insert_id;
            if ($company) $conn->query("INSERT INTO schedule_scopes (schedule_id,company_id) VALUES ($id,$company)");
        }
        $conn->commit();
        return [substr($start, 0, 7), $action === 'delete' ? '일정을 삭제했습니다.' : '일정을 저장했습니다.'];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}
