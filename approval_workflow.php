<?php
// 대시보드와 결재함 모두 같은 순서로 현재 차례를 판정한다.
function smw_current_step_sql(): string
{
    return "a.id=(SELECT p.id FROM e_approvals p WHERE p.document_id=d.id AND p.status='pending'
                   ORDER BY p.step_order,p.id LIMIT 1)";
}

function smw_validate_decision(array $steps, int $uid, int $id, string $action, string $comment): void
{
    if (!in_array($action, ['approve','reject'], true) || trim($comment) === '' || strlen($comment) > 65535) {
        throw new DomainException('처리 방법과 결재 의견을 확인해 주세요.');
    }
    if (!$steps || (int)$steps[0]['approver_id'] !== $uid || (int)$steps[0]['id'] !== $id) {
        throw new DomainException('현재 내 결재 차례가 아닙니다. 결재함을 다시 확인해 주세요.');
    }
}

// 문서를 먼저 잠가 중복 제출과 만료 처리의 충돌을 방지한다.
function smw_decide_document(mysqli $conn, int $doc, int $uid, int $id, string $action, string $comment): string
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->begin_transaction();
    try {
        $row = $conn->query("SELECT status FROM e_documents WHERE id=$doc FOR UPDATE")->fetch_assoc();
        if (($row['status'] ?? '') !== 'pending') throw new DomainException('진행 중인 문서가 아닙니다.');
        $steps = $conn->query("SELECT id,approver_id FROM e_approvals WHERE document_id=$doc
            AND status='pending' ORDER BY step_order,id FOR UPDATE")->fetch_all(MYSQLI_ASSOC);
        smw_validate_decision($steps, $uid, $id, $action, $comment);
        $status = $action === 'approve' ? 'approved' : 'rejected';
        $stmt = $conn->prepare("UPDATE e_approvals SET status=?,comment=?,processed_at=NOW()
            WHERE id=? AND document_id=? AND approver_id=? AND status='pending'");
        $stmt->bind_param('ssiii', $status, $comment, $id, $doc, $uid);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) throw new RuntimeException();
        if ($action === 'approve' && isset($steps[1])) {
            $next = (int)$steps[1]['id'];
            $conn->query("UPDATE e_approvals SET assigned_at=NOW() WHERE id=$next");
            $message = '다음 결재자에게 전달했습니다.';
        } else {
            $conn->query("UPDATE e_documents SET status='$status' WHERE id=$doc");
            $message = $action === 'approve' ? '최종 승인했습니다.' : '반려했습니다.';
        }
        smw_audit_log($conn, 'document.' . $action, 'document', $doc, $message, $uid);
        $conn->commit();
        return $message;
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

function smw_expire_approvals(mysqli $conn, int $days): void
{
    if ($days < 1) return;
    $expired = $conn->query("SELECT a.id,a.document_id FROM e_approvals a JOIN e_documents d ON d.id=a.document_id
        WHERE d.status='pending' AND a.status='pending' AND a.assigned_at < DATE_SUB(NOW(), INTERVAL $days DAY)
        AND " . smw_current_step_sql());
    while ($item = $expired->fetch_assoc()) {
        $id = (int)$item['id'];
        $doc = (int)$item['document_id'];
        // 두 상태를 한 문장으로 갱신하고 이미 처리된 문서는 건너뛴다.
        $conn->query("UPDATE e_documents d JOIN e_approvals a ON a.document_id=d.id
            SET d.status='rejected',a.status='rejected',a.processed_at=NOW(),a.comment='결재 기한 초과로 자동 반려'
            WHERE d.id=$doc AND d.status='pending' AND a.id=$id AND a.status='pending'
            AND a.assigned_at < DATE_SUB(NOW(), INTERVAL $days DAY)");
    }
}
