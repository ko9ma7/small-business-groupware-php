<?php
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../weekly_report.php';

function meeting_check(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$base=['user_id'=>2,'user_name'=>'이정민','position'=>'차장','task_category'=>'기술지원',
    'company_name'=>'첫 번째 현장','plan_content'=>'설비 점검','result_content'=>'<p>검수 완료</p>',
    'c_count'=>1,'target_date'=>'2026-12-31'];
$people=smw_meeting_people([
    ['id'=>1]+$base,
    ['id'=>2,'target_date'=>'2027-01-01','result_content'=>'<p>검수 완료</p><p>보고서 전달</p>']+$base,
    ['id'=>3,'target_date'=>'2027-01-04']+$base,
    ['id'=>4,'user_id'=>3,'company_name'=>'현장 일지']+$base,
    ['id'=>5,'user_id'=>3,'company_name'=>'현장 일지','target_date'=>'2027-01-01']+$base,
], [1=>['uploads/tasks/a.png'],2=>['uploads/tasks/a.png'],3=>['uploads/tasks/a.png']], '2027-01-03');
meeting_check(count($people)===2 && count($people[1]['actual'])===2,'Same names remain separate and field logs stay on their respective dates');
$entry=$people[0]['actual'][0];
meeting_check(count($people[0]['actual'])===1 && $entry['ids']===[1,2] && $entry['comments']===2,'Grouped days preserve IDs and comment counts');
meeting_check($entry['category']==='기술지원' && count($entry['results'])===2,'Custom category and distinct result lines');
meeting_check($entry['results'][0]['date']==='' && $entry['results'][1]['date']==='1.1(금)','Only show per-line dates when they differ');
meeting_check(array_column($people[0]['images'],'period')===['actual','plan'] && $people[0]['plan'][0]['ids']===[3],'Photo deduplication and next period');
foreach (['2026-02-29',[], 'invalid', null] as $bad) {
    meeting_check(smw_meeting_date($bad,'2027-01-04')==='2027-01-04','Invalid date falls back to scheduled meeting');
}
echo "Weekly report passed\n";
