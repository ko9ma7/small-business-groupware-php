<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../erp_workspace.php';
require_once __DIR__.'/../erp_review.php';

function check_result(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

$item = ['active'=>1,'tracked'=>1,'name'=>'부품','stock'=>2,'min_stock'=>10];
$stock = erp_forecast([
    ['id'=>1]+$item, ['id'=>2,'active'=>0]+$item, ['id'=>3,'tracked'=>0]+$item,
], [
    ['item_id'=>1,'kind'=>'sale','qty'=>8,'status'=>'approved'],
    ['item_id'=>1,'kind'=>'purchase','qty'=>3,'status'=>'approved'],
    ['item_id'=>1,'kind'=>'purchase','qty'=>20,'status'=>'pending'],
    ['item_id'=>2,'kind'=>'purchase','qty'=>9,'status'=>'approved'],
]);
check_result(array_keys($stock)===[1], 'Inactive and untracked items are excluded');
check_result($stock[1]['expected']===-3 && $stock[1]['short']===13, 'Approved receipts and shipments');
check_result(count($stock[1]['open'])===2 && count($stock[1]['pending'])===1, 'Pending order is separate');

$base = ['created_by'=>1,'due_date'=>'2026-03-02','doc_date'=>'2026-02-03','posted_date'=>'2026-02-28',
    'partner_id'=>1,'status'=>'pending','kind'=>'sale','paid'=>0,'total'=>500];
$v = ['today'=>'2026-03-09','month'=>'2026-02','uid'=>2,'manage'=>true,'participated'=>[3=>0],
    'policy'=>['allow_self'=>0], 'docs'=>[
        1=>['id'=>1,'due_date'=>'2026-03-12']+$base,
        2=>['id'=>2,'created_by'=>2]+$base,
        3=>['id'=>3]+$base,
        4=>['id'=>4,'status'=>'posted','paid'=>100]+$base,
        5=>['id'=>5,'status'=>'posted','paid'=>500,'posted_date'=>'2026-03-01']+$base,
        6=>['id'=>6,'status'=>'void']+$base,
        7=>['id'=>7,'status'=>'posted','due_date'=>'2026-03-01','kind'=>'purchase']+$base,
    ], 'cash'=>[
        ['doc_id'=>4,'cancelled'=>0,'pay_date'=>'2026-02-28','amount'=>100],
        ['doc_id'=>4,'cancelled'=>1,'pay_date'=>'2026-02-28','amount'=>500],
        ['doc_id'=>5,'cancelled'=>0,'pay_date'=>'2026-03-01','amount'=>500],
    ]];
$q = erp_queue($v);
check_result(array_column($q,'id')===[7,2,3,4,1], 'Sort by due date and exclude cancelled and settled documents');
check_result(array_column($q,'label')===['지급 확인','승인 대기','승인 대기','수금 확인','승인 검토'], 'Creator and editor need a separate approver');
check_result($q[3]['amount']===400, 'Show only outstanding amount');
$v['manage']=false;
check_result(!in_array('승인 검토', array_column(erp_queue($v),'label'),true), 'Non-manager queue');
$review=erp_review_data($v);
check_result($review['lastDay']==='2026-02-28' && $review['totals']===['sale'=>500,'purchase'=>500], 'Month of posting');
check_result($review['payments']===['sale'=>100,'purchase'=>0], 'Ignore cancelled and out-of-month payments');
check_result($review['age'][1]['sale']===400 && $review['age'][2]['purchase']===500, 'Current outstanding balances at 7 and 8 days');
$week=erp_week_plan(['week_date'=>'2026-03-08']+$v);
check_result(array_key_first($week)==='2026-03-02' && array_key_last($week)==='2026-03-08', 'Monday to Sunday, even on Sunday');
check_result(array_column($week['2026-03-02']['docs'],'id')===[2,3,4], 'Only open documents due in selected week');
check_result(array_sum(array_column($week,'sale'))===400 && array_sum(array_column($week,'purchase'))===0, 'Weekly cash is unpaid posted balance only');
echo "ERP workspace passed\n";
