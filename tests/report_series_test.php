<?php
require_once __DIR__ . '/../report_series.php';

$rows = [
    ['id' => '12', 'version' => 'first'],
    ['id' => '18', 'version' => 'second'],
    ['id' => '22', 'version' => 'third'],
];
if (smw_series_selection($rows, [12 => 'first', 22 => 'third']) !== [12, 22]) {
    throw new RuntimeException('선택 해제한 날짜가 포함되었습니다.');
}
foreach ([[], [18 => 'old'], [12 => 'first', 19 => 'foreign'], [12 => 'first', 22 => null]] as $invalid) {
    try {
        smw_series_selection($rows, $invalid);
    } catch (DomainException $e) {
        continue;
    }
    throw new RuntimeException('비어 있거나 변경된 선택을 거부하지 않았습니다.');
}
echo "report series checks passed\n";
