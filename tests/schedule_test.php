<?php
require_once __DIR__ . '/../schedule_helpers.php';

$companies = [4 => ['name' => '사업자 A']];
$post = ['title' => ' 회의 ', 'start_date' => '2028-02-29', 'company_id' => '4'];
if (smw_schedule_fields($post, $companies) !== ['회의', '2028-02-29', '2028-02-29', 4]) {
    throw new RuntimeException('하루 일정 처리 실패');
}
if (smw_schedule_fields(['company_id' => '0'] + $post, [])[3] !== 0) {
    throw new RuntimeException('공통 일정 처리 실패');
}
foreach ([['company_id'=>'5'], ['company_id'=>'bad'], ['company_id'=>''], ['title'=>' '],
          ['start_date'=>'2027-02-29'], ['end_date'=>'2028-02-28'], ['end_date'=>'2028-03-01x']] as $invalid) {
    try {
        smw_schedule_fields($invalid + $post, $companies);
    } catch (DomainException $e) {
        continue;
    }
    throw new RuntimeException('일정 유효성 검사 실패');
}
$row = $post + ['id' => 1, 'end_date' => '2028-03-01'];
if (smw_schedule_version($row) === smw_schedule_version(['company_id'=>0] + $row)) {
    throw new RuntimeException('일정 공개 범위 변경 확인 실패');
}
echo "schedule checks passed\n";
