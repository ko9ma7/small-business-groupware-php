<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../erp_core.php';
require_once __DIR__.'/../erp_monitor.php';

function monitor_check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$period = erp_monitor_period('2024-03-09',[]);
monitor_check($period['from']==='2024-03-01' && $period['previous']==='2024-02-21' &&
    $period['previousEnd']==='2024-02-29','Nine-day comparison across leap day');
foreach ([['from'=>'2024-02-30'], ['from'=>[]], ['from'=>'2024-03-02','to'=>'2024-03-01'],
    ['to'=>'2024-03-10'], ['from'=>'2023-03-01']] as $bad) {
    $r = erp_monitor_period('2024-03-09',$bad);
    monitor_check($r['warning']!=='' && $r['from']==='2024-03-01' && $r['to']==='2024-03-09','Bad range returns a labeled fallback');
}
$rows = [
    ['on_day'=>'2024-02-20','metric'=>'sale','amount'=>'5000'],
    ['on_day'=>'2024-02-21','metric'=>'sale','amount'=>'3500'],
    ['on_day'=>'2024-02-29','metric'=>'received','amount'=>'1100'],
    ['on_day'=>'2024-03-01','metric'=>'purchase','amount'=>'1230'],
    ['on_day'=>'2024-03-03','metric'=>'received','amount'=>'300'],
    ['on_day'=>'2024-03-03','metric'=>'sent','amount'=>'500'],
    ['on_day'=>'2024-03-03','metric'=>'sale','amount'=>'1500'],
    ['on_day'=>'2024-03-09','metric'=>'received','amount'=>'650'],
    ['on_day'=>'2024-03-10','metric'=>'received','amount'=>'1100']
];
$r = erp_monitor_series($period,$rows);
monitor_check($r['prior']['sale']===3500 && $r['prior']['received']===1100,'Previous period inclusive boundaries');
monitor_check($r['total']===['sale'=>1500,'purchase'=>1230,'received'=>950,'sent'=>500],'Money correctly grouped by source');
monitor_check(count($r['bins'])===9 && $r['bins'][1]['sale']===0,'Missing days have no activity');
[$head,$daily,$map] = erp_monitor_csv(['monitor'=>$r,'company'=>['name'=>'사업자 A']]);
monitor_check(count($daily)===9 && $map($daily['2024-03-03'])===['사업자 A','2024-03-03',1500,0,300,500,-200],'CSV date, amounts and signed change');

$week = erp_monitor_series(erp_monitor_period('2024-03-09',['from'=>'2024-02-28']),$rows);
monitor_check($week['unit']==='주' && count($week['bins'])===2 && $week['bins'][0]['last']==='2024-03-05'
    && $week['bins'][1]['first']==='2024-03-06' && $week['bins'][1]['received']===650,'Last partial week is not padded with future dates');
$year = erp_monitor_series(erp_monitor_period('2025-01-02',['from'=>'2024-01-03']),$rows);
monitor_check($year['unit']==='월' && count($year['daily'])===366 && count($year['bins'])===13
    && $year['bins']['2024-03']['received']===2050 && $year['bins']['2025-01']['received']===0,'Monthly bins spanning two years');
monitor_check(erp_monitor_interval(['first'=>'2025-12-30','last'=>'2026-01-05'])==='2025-12-30 ~ 2026-01-05','Week spanning two years is unambiguous');
try {
    erp_monitor_csv(['monitor'=>['warning'=>'invalid range']]);
    throw new RuntimeException('An invalid query must not silently export another period.');
} catch (DomainException $expected) {
}
echo "ERP monitoring checks passed\n";
