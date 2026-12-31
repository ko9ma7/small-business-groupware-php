<?php
// Read within the authorized company's ERP snapshot. None of these reports posts a transaction.
function erp_monitor_period(string $today, array $get): array
{
    $default = substr($today,0,7).'-01';
    $warning = '';
    try {
        $from = erp_date($get['from'] ?? $default);
        $to = erp_date($get['to'] ?? $today);
        erp_check($from <= $to && $to <= $today, '종료일은 시작일부터 오늘 사이로 지정하세요.');
        $days = (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
        erp_check($days <= 366, '한 번에 최대 366일까지 조회할 수 있습니다.');
    } catch (DomainException $error) {
        $from = $default;
        $to = $today;
        $days = (int)substr($today,8);
        $warning = $error->getMessage().' 이번 달 기준으로 표시합니다.';
    }
    $start = new DateTimeImmutable($from);
    $previous = $start->modify("-$days days")->format('Y-m-d');
    $previousEnd = $start->modify('-1 day')->format('Y-m-d');
    return compact('from','to','days','previous','previousEnd','warning');
}

// Compare the same number of calendar days. Fill gaps to preserve the scale of the timeline.
function erp_monitor_series(array $period, iterable $rows): array
{
    $zero = ['sale'=>0,'purchase'=>0,'received'=>0,'sent'=>0];
    $total = $prior = $zero;
    $daily = $bins = [];
    $unit = $period['days']<=10 ? '일' : ($period['days']<=70 ? '주' : '월');
    $start = new DateTimeImmutable($period['from']);
    for ($i=0; $i<$period['days']; $i++) {
        $date = $start->modify("+$i days")->format('Y-m-d');
        $daily[$date] = ['date'=>$date]+$zero;
    }
    foreach ($rows as $r) {
        $day = $r['on_day'];
        if ($day < $period['previous'] || $day > $period['to']) continue;
        $key = $r['metric'];
        if (!isset($zero[$key])) continue;
        $amount = (int)$r['amount'];
        if ($day < $period['from']) {
            $prior[$key] += $amount;
        } else {
            $total[$key] += $amount;
            $daily[$day][$key] += $amount;
        }
    }
    foreach (array_values($daily) as $i=>$row) {
        $date = $row['date'];
        $k = match ($unit) {
            '월'=>substr($date,0,7),
            '주'=>intdiv($i,7),
            default=>$i
        };
        $bins[$k] ??= ['first'=>$date]+$zero;
        $bins[$k]['last'] = $date;
        foreach ($zero as $key=>$_) $bins[$k][$key] += $row[$key];
    }
    return compact('daily','bins','total','prior','unit');
}

function erp_monitor_load(mysqli $db, array $v, array $get): array
{
    $cid = (int)$v['company']['id'];
    $period = erp_monitor_period($v['today'],$get);
    $args = [$cid,$period['previous'],$period['to']];
    // Separate sources: a partial payment must not repeat the underlying document's total.
    $rows = erp_rows($db,"SELECT posted_date AS on_day,kind AS metric,SUM(total) AS amount
        FROM erp_docs WHERE company_id=? AND status='posted' AND kind IN ('sale','purchase')
        AND posted_date BETWEEN ? AND ? GROUP BY posted_date,kind
        UNION ALL
        SELECT p.pay_date,CASE WHEN d.kind='sale' THEN 'received' ELSE 'sent' END,SUM(p.amount)
        FROM erp_payments p JOIN erp_docs d ON d.company_id=p.company_id AND d.id=p.doc_id
        WHERE p.company_id=? AND p.cancelled=0 AND d.status='posted' AND d.kind IN ('sale','purchase')
        AND p.pay_date BETWEEN ? AND ? GROUP BY p.pay_date,d.kind", [...$args,...$args]);

    $open = erp_one($db,"SELECT
        COUNT(CASE WHEN status='pending' THEN 1 END) AS pending,
        COUNT(CASE WHEN status='approved' THEN 1 END) AS approved,
        SUM(CASE WHEN status='posted' AND kind='sale' THEN total-paid ELSE 0 END) AS sale,
        SUM(CASE WHEN status='posted' AND kind='purchase' THEN total-paid ELSE 0 END) AS purchase,
        SUM(CASE WHEN status='posted' AND kind='sale' AND due_date<? THEN total-paid ELSE 0 END) AS late_sale,
        SUM(CASE WHEN status='posted' AND kind='purchase' AND due_date<? THEN total-paid ELSE 0 END) AS late_purchase
        FROM erp_docs WHERE company_id=?",[$v['today'],$v['today'],$cid]);
    $open['stock'] = erp_one($db,"SELECT COUNT(*) AS n FROM erp_items
        WHERE company_id=? AND tracked=1 AND active=1 AND stock<=min_stock",[$cid])['n'];
    return $period + erp_monitor_series($period,$rows) + ['open'=>$open];
}

function erp_monitor_csv(array $v): array
{
    erp_check(empty($v['monitor']['warning']),'조회 기간을 확인한 뒤 CSV를 다시 저장하세요.');
    return [['사업자','날짜','확정 매출(원)','확정 매입(원)','수금(원)','지급(원)','수금-지급(원)'],
        $v['monitor']['daily'],
        fn($r)=>[$v['company']['name'],$r['date'],$r['sale'],$r['purchase'],$r['received'],$r['sent'],$r['received']-$r['sent']]];
}

function erp_monitor_interval(array $row): string
{
    if ($row['first']===$row['last']) return $row['first'];
    $end = substr($row['first'],0,4)===substr($row['last'],0,4) ? substr($row['last'],5) : $row['last'];
    return $row['first'].' ~ '.$end;
}

function erp_monitor_chart(array $r, string $title, array $series): void
{
    [$a,$b] = array_keys($series);
    $peak = max(max(array_column($r['bins'],$a)),max(array_column($r['bins'],$b)));
    $first = array_key_first($r['bins']);
    foreach ($r['bins'] as $key=>$row) {
        if ($row['sale'] || $row['purchase'] || $row['received'] || $row['sent']) $first = $key;
    }
    ?>
    <section class="em-chart">
        <div class="erp-top">
            <h3><?= $title ?></h3>
            <div class="em-legend"><span><?= $series[$a] ?></span><span><?= $series[$b] ?></span></div>
        </div>
        <?php if (!$peak): ?>
            <p class="em-empty">이 기간에 집계된 <?= $series[$a] ?>·<?= $series[$b] ?> 금액이 없습니다.</p>
        <?php else: ?>
        <div class="em-readout" aria-live="polite" aria-atomic="true">
            <b><?= erp_monitor_interval($r['bins'][$first]) ?></b>
            <?php foreach ($series as $k=>$label): ?><span><?= $label ?> <?= number_format($r['bins'][$first][$k]) ?>원</span><?php endforeach; ?>
        </div>
        <div class="em-peak">최대 <?= number_format($peak) ?>원</div>
        <div class="em-bars" role="group" aria-label="<?= $title ?> · 기간별 금액 확인">
            <?php foreach ($r['bins'] as $key=>$row):
                $interval = erp_monitor_interval($row);
                $values = [$interval,$series[$a].' '.number_format($row[$a]).'원',$series[$b].' '.number_format($row[$b]).'원'];
                $tick = $r['unit']==='월' ? ((int)substr($row['first'],5,2)).'월' : date('n/j',strtotime($row['first']));
                ?>
                <button type="button" aria-label="<?= implode(', ',$values) ?>" aria-pressed="<?= $key===$first?'true':'false' ?>"
                    data-label="<?= smw_h(json_encode($values,JSON_UNESCAPED_UNICODE)) ?>">
                    <?php foreach ([$a,$b] as $k): ?><i style="height:<?= round($row[$k]*100/$peak,4) ?>%"></i><?php endforeach; ?>
                    <span><?= $tick ?></span>
                </button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
    <?php
}

function erp_monitor(array $v): void
{
    $r = $v['monitor'];
    $today = $v['today'];
    $date = new DateTimeImmutable($today);
    $open = $r['open'];
    $range = ['from'=>$r['from'],'to'=>$r['to']];
    $presets = [
        '이번 달'=>[substr($today,0,7).'-01',$today],
        '지난달'=>[$date->modify('first day of last month')->format('Y-m-d'),$date->modify('last day of last month')->format('Y-m-d')],
        '최근 90일'=>[$date->modify('-89 days')->format('Y-m-d'),$today],
        '올해'=>[substr($today,0,4).'-01-01',$today],
    ];
    $labels = ['sale'=>'매출','purchase'=>'매입','received'=>'수금','sent'=>'지급'];
    ?>
    <div class="em-report">
        <div class="em-toolbar no-print">
            <form method="get" class="em-filter">
                <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>">
                <input type="hidden" name="tab" value="monitor">
                <input type="date" name="from" value="<?= $r['from'] ?>" aria-label="조회 시작일" max="<?= $today ?>" required>
                <span>~</span>
                <input type="date" name="to" value="<?= $r['to'] ?>" aria-label="조회 종료일" max="<?= $today ?>" required>
                <button class="erp-btn primary">조회</button>
            </form>
            <nav aria-label="기간 바로 선택">
                <?php $chosen = array_search(array_values($range),$presets,true);
                foreach ($presets as $text=>[$from,$to]): ?>
                    <a href="<?= smw_h(erp_url('monitor',compact('from','to'))) ?>" <?= $chosen===$text?'aria-current="true"':'' ?>><?= $text ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="erp-row">
                <a class="erp-btn" href="<?= smw_h(erp_url('monitor',$range+['csv'=>1])) ?>">일별 CSV</a>
                <button type="button" class="erp-btn" id="emPrint">인쇄 · PDF</button>
            </div>
        </div>
        <?php if ($r['warning']): ?><p role="alert" class="erp-message bad"><?= smw_h($r['warning']) ?></p><?php endif; ?>
        <h1 class="em-paper"><?= smw_h($v['company']['name'].' · '.$v['company']['code']) ?>　경영 현황</h1>
        <section class="erp-panel">
            <div class="erp-top">
                <h2><?= $r['from'] ?> ~ <?= $r['to'] ?></h2>
                <span class="erp-muted">직전 <?= $r['days'] ?>일과 비교　<?= $r['previous'] ?> ~ <?= $r['previousEnd'] ?></span>
            </div>
            <div class="em-numbers">
                <?php foreach ($labels as $k=>$label):
                    $change = $r['total'][$k]-$r['prior'][$k]; ?>
                <div>
                    <h3><?= $label ?></h3>
                    <strong><?= number_format($r['total'][$k]) ?><small>원</small></strong>
                    <p><?= $change ? number_format(abs($change)).'원 '.($change>0?'증가':'감소') : '변동 없음' ?></p>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="em-figures">
                <?php erp_monitor_chart($r,'확정 거래',['sale'=>'매출','purchase'=>'매입']); ?>
                <?php erp_monitor_chart($r,'입출금',['received'=>'수금','sent'=>'지급']); ?>
            </div>
            <p class="em-note">세액 포함 · 취소 제외　매출·매입은 입출고 확정일, 수금·지급은 실제 정산일 기준입니다.</p>
        </section>
        <section class="erp-panel em-now">
            <div class="erp-top">
                <h2>현재 처리할 업무</h2>
                <div class="erp-row">
                    <span class="erp-muted">전체 기간 · <?= $today ?> <?= date('H:i') ?> 기준</span>
                    <label class="em-auto no-print" hidden><input type="checkbox" id="emAuto">5분마다 새로고침</label>
                    <a class="no-print" href="<?= smw_h(erp_url('monitor',$range)) ?>">새로고침</a>
                </div>
            </div>
            <div class="em-queue">
                <?php foreach (['sale'=>'미수금','purchase'=>'미지급금'] as $kind=>$text):
                    $late = (int)$open['late_'.$kind]; ?>
                <div>
                    <a href="<?= smw_h(erp_url('balances',['kind'=>$kind])) ?>"><?= $text ?><strong><?= number_format((int)$open[$kind]) ?>원</strong></a>
                    <a class="<?= $late?'erp-late':'' ?>" href="<?= smw_h(erp_url('balances',['kind'=>$kind,'late'=>1])) ?>">기한 경과<b><?= number_format($late) ?>원</b></a>
                </div>
                <?php endforeach; ?>
                <div>
                    <?php foreach (['pending'=>'승인 대기','approved'=>'승인 후 미처리','stock'=>'안전 재고 이하'] as $key=>$text): ?>
                    <a href="<?= smw_h($key==='stock'?erp_url('items',['low'=>1]).'#item-list':erp_url('docs',['status'=>$key])) ?>"><?= $text ?><b><?= number_format((int)$open[$key]).($key==='stock'?'품목':'건') ?></b></a>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
        <section class="erp-panel em-detail">
            <div class="erp-top">
                <h2><?= ['일'=>'일별','주'=>'7일 단위','월'=>'월별'][$r['unit']] ?> 집계</h2>
                <span class="erp-muted">조회 기간 내 금액 · 원</span>
            </div>
            <table class="erp-table">
                <thead><tr><th scope="col">기간</th><?php foreach ($labels as $label): ?><th scope="col"><?= $label ?></th><?php endforeach; ?><th scope="col">수금 − 지급</th></tr></thead>
                <tbody>
                    <?php foreach ($r['bins'] as $row): ?>
                    <tr>
                        <th scope="row"><?= erp_monitor_interval($row) ?></th>
                        <?php foreach ($labels as $key=>$label): ?><td data-caption="<?= $label ?>"><?= number_format($row[$key]) ?></td><?php endforeach; ?>
                        <td data-caption="수금 − 지급"><?= number_format($row['received']-$row['sent']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot><tr><th scope="row">합계</th>
                    <?php foreach ($labels as $key=>$label): ?><td data-caption="<?= $label ?>"><?= number_format($r['total'][$key]) ?></td><?php endforeach; ?>
                    <td data-caption="수금 − 지급"><?= number_format($r['total']['received']-$r['total']['sent']) ?></td></tr></tfoot>
            </table>
        </section>
    </div>
    <?php
}
