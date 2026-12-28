<?php
require_once __DIR__ . '/../approval_workflow.php';

$steps = [['id'=>10,'approver_id'=>2], ['id'=>11,'approver_id'=>3]];
smw_validate_decision($steps, 2, 10, 'approve', '확인');
smw_validate_decision(array_slice($steps, 1), 3, 11, 'reject', '금액 확인 필요');
foreach ([
    [$steps, 3, 11, 'approve', '순서 전'],
    [$steps, 2, 11, 'approve', '다른 단계'],
    [$steps, 4, 10, 'reject', '다른 사용자'],
    [[], 2, 10, 'approve', '처리 완료'],
    [$steps, 2, 10, 'other', '잘못된 요청'],
    [$steps, 2, 10, 'reject', '  '],
] as $args) {
    try {
        smw_validate_decision(...$args);
    } catch (DomainException $e) {
        continue;
    }
    throw new RuntimeException('허용할 수 없는 결재 처리입니다.');
}
echo "approval workflow checks passed\n";
