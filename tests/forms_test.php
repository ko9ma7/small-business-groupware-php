<?php
require_once __DIR__.'/../form_helpers.php';
function smw_h($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }

$form = smw_form_starters()['purchase'];
$form['fields'] = smw_form_fields($form['fields']);
$form['company_name'] = 'A&B';
$valid = ['<img>', '125.50', "one\ntwo", '2028-02-29'];
$html = smw_form_snapshot($form,$valid);
foreach (['A&amp;B','&lt;img&gt;', 'one<br />', '2028-02-29'] as $expected) {
    if (strpos($html, $expected) === false) throw new RuntimeException($expected);
}
foreach (['', '12abc', "   ", '2027-02-29'] as $i=>$bad) {
    $invalid = $valid;
    $invalid[$i] = $bad;
    try { smw_form_snapshot($form,$invalid); }
    catch (DomainException $e) { continue; }
    throw new RuntimeException('잘못된 항목이 허용됨');
}
foreach ([[], [$form['fields'][0],$form['fields'][0]], [['label'=>'비용','type'=>'html']]] as $fields) {
    try { smw_form_fields($fields); }
    catch (DomainException $e) { continue; }
    throw new RuntimeException('잘못된 양식이 허용됨');
}
$amount = $valid;
$amount[1] = '123456789012345678.50';
if (!str_contains(smw_form_snapshot($form,$amount), '123,456,789,012,345,678.50')) {
    throw new RuntimeException('금액의 자릿수 또는 소수점이 달라졌습니다.');
}
smw_form_check_evidence('optional',0);
smw_form_check_evidence('required',2);
smw_form_check_evidence('off',0);
foreach ([['required',0],['off',1],['unknown',1]] as [$policy,$count]) {
    try {
        smw_form_check_evidence($policy,$count);
        throw new RuntimeException('증빙 첨부 정책 위반을 허용했습니다.');
    } catch (DomainException $expected) {}
}
$leave = smw_form_starters()['leave'];
$leave['company_name'] = '본사';
$leave['fields'] = smw_form_fields($leave['fields']);
if (strpos(smw_form_snapshot($leave,['오전 반차']), '오전 반차') === false) throw new RuntimeException('선택 항목 누락');
try {
    smw_form_snapshot($leave, ['임의의 휴가']);
    throw new RuntimeException('목록에 없는 선택값 허용');
} catch (DomainException $expected) {}
foreach (['A', 'A, A', 'A,,B'] as $invalid) {
    try {
        smw_form_fields([['type'=>'choice','label'=>'종류','options'=>$invalid]]);
        throw new RuntimeException('잘못된 선택지 허용');
    } catch (DomainException $expected) {}
}
$catalog = smw_form_catalog();
if (count($catalog) < 20 || count(array_unique(array_column($catalog,'name'))) !== count($catalog)) {
    throw new RuntimeException('기본 결재 양식 이름이 중복되거나 누락되었습니다.');
}
foreach ($catalog as $preset) {
    if (empty($preset['category']) || !isset(SMW_DOC_TYPES[$preset['doc_type']])) throw new RuntimeException('양식 분류 오류');
    $preset['fields'] = smw_form_fields($preset['fields']);
    $preset['company_name'] = null;
    $sample = [];
    foreach ($preset['fields'] as $f) {
        $sample[] = match ($f['type']) {
            'date'=>'2028-01-01', 'number'=>'12500', 'choice'=>explode(',',$f['options'])[0],
            default=>'검증용 <내용>'
        };
    }
    $snapshot = smw_form_snapshot($preset, $sample);
    if (!str_contains($snapshot, $preset['name']) || str_contains($snapshot,'<내용>') ||
        substr_count($snapshot, '<th>') !== count($preset['fields'])) {
        throw new RuntimeException('기본 양식 문서 검증 실패 · '.$preset['name']);
    }
}
echo "approval form checks passed\n";
