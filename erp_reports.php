<?php
function erp_policy_form(array $v): void
{
    $policy = $v['policy'];
    ?>
    <section class="erp-panel">
        <h2>승인 정책과 마감</h2>
        <p class="erp-muted">이 사업자에만 적용됩니다. 마감일까지의 입출고·재고 조정·정산과 해당 거래 취소를 막습니다. 날짜를 비우면 마감을 해제합니다.</p>
        <form method="post" class="erp-row erp-policy" onsubmit="return confirm('이 사업자의 승인 정책과 마감일을 변경하시겠습니까? 변경 내역은 기록됩니다.')">
            <?= erp_fields('policy') ?>
            <input type="hidden" name="version" value="<?= (int)$policy['version'] ?>">
            <label class="erp-field">본인이 작성·수정·승인 요청한 문서
                <select name="allow_self"><option value="0">다른 관리자가 승인</option><option value="1" <?= $policy['allow_self']?'selected':'' ?>>본인 승인 허용 (관리자만)</option></select>
            </label>
            <label class="erp-field">마감일 (선택)<input name="closed_until" type="date" value="<?= smw_h($policy['closed_until']??'') ?>" max="<?= $v['today'] ?>"></label>
            <button class="erp-btn primary">정책 저장</button>
        </form>
    </section>
    <?php
}

function erp_unpaid(array $docs): array
{
    $open = array_filter($docs,fn($d)=>$d['status']==='posted' && $d['total']>$d['paid']);
    usort($open,fn($a,$b)=>[$a['due_date'],$a['id']]<=>[$b['due_date'],$b['id']]);
    return $open;
}

function erp_totals(array $docs, string $today): array
{
    $amounts = ['sale'=>0,'purchase'=>0,'late_sale'=>0,'late_purchase'=>0];
    foreach ($docs as $d) {
        $balance = $d['total']-$d['paid'];
        $amounts[$d['kind']] += $balance;
        if ($d['due_date']<$today) $amounts['late_'.$d['kind']] += $balance;
    }
    return $amounts;
}

function erp_metrics(array $metrics): void
{
    echo '<div class="erp-metrics">';
    foreach ($metrics as [$label,$amount,$href,$hint]) {
        echo '<a href="'.smw_h($href).'"><span>'.smw_h($label).'</span><strong>'.number_format($amount).'<small>원</small></strong><span>'.smw_h($hint).'</span></a>';
    }
    echo '</div>';
}

function erp_home(array $v): void
{
    $today = $v['today'];
    $yearMonth = substr($today,0,7);
    $totals = erp_totals(erp_unpaid($v['docs']),$today);
    $months = [];
    for ($i=5; $i>=0; $i--) $months[date('Y-m',strtotime($yearMonth.'-01 -'.$i.' months'))] = ['sale'=>0,'purchase'=>0];
    foreach ($v['docs'] as $d) {
        if ($d['status']!=='posted') continue;
        $key = substr($d['posted_date'],0,7);
        if (isset($months[$key])) $months[$key][$d['kind']] += (int)$d['total'];
    }
    $stock = erp_forecast($v['items'],$v['planned']);
    $low = array_filter($stock,fn($i)=>$i['short']>0);
    $month = $months[$yearMonth];
    $max = max(1,max(array_column($months,'sale')),max(array_column($months,'purchase')));
    if (!$v['docs'] && $v['write']) erp_starter($v);
    erp_metrics([
        ['이번 달 매출',$month['sale'],erp_url('docs',['kind'=>'sale','status'=>'posted','month'=>$yearMonth]),'출고 확정 · 세액 포함'],
        ['이번 달 매입',$month['purchase'],erp_url('docs',['kind'=>'purchase','status'=>'posted','month'=>$yearMonth]),'입고 확정 · 세액 포함'],
        ['받을 금액',$totals['sale'],erp_url('balances',['kind'=>'sale']),'기한 경과 '.number_format($totals['late_sale']).'원'],
        ['지급할 금액',$totals['purchase'],erp_url('balances',['kind'=>'purchase']),'기한 경과 '.number_format($totals['late_purchase']).'원']
    ]);
    ?>
    <div class="ew-columns">
        <?php erp_inbox($v); ?>
        <div class="ew-side">
            <section class="erp-panel">
                <div class="erp-top"><h2>매출·매입 추이 <small>최근 6개월</small></h2><a href="<?= smw_h(erp_url('monitor')) ?>">경영 현황 · 인쇄</a></div>
                <div class="ew-legend"><i></i> 매출 <i></i> 매입</div>
                <div class="ew-bars">
                    <?php foreach ($months as $key=>$values): ?>
                    <a href="<?= smw_h(erp_url('docs',['status'=>'posted','month'=>$key])) ?>" aria-label="<?= $key ?> 매출 <?= number_format($values['sale']) ?>원 매입 <?= number_format($values['purchase']) ?>원">
                        <span><?php foreach ($values as $kind=>$amount): ?><i style="height:<?= $amount?max(2,round(100*$amount/$max,1)):0 ?>%"></i><?php endforeach; ?></span>
                        <?= (int)substr($key,5,2) ?>월
                        <em><?= $key ?><br>매출 <?= number_format($values['sale']) ?>원<br>매입 <?= number_format($values['purchase']) ?>원</em>
                    </a>
                    <?php endforeach; ?>
                </div>
                <details class="ew-values"><summary>월별 금액 보기</summary>
                <table class="erp-table"><thead><tr><th>확정월</th><th>매출</th><th>매입</th></tr></thead>
                <tbody><?php foreach (array_reverse($months,true) as $key=>$values): ?><tr><th><?= $key ?></th>
                <?php foreach($values as $value): ?><td><?= number_format($value) ?>원</td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></details>
            </section>
            <section class="erp-panel">
                <div class="erp-top"><h2>보충 필요 <small><?= count($low) ?>품목</small></h2><a href="<?= smw_h(erp_url('stock')) ?>#replenish">재고 검토</a></div>
                <?php if (!$low): ?><p class="erp-muted"><?= !$stock?'등록된 재고 관리 품목이 없습니다.':'예상 재고가 안전 재고보다 적은 품목이 없습니다.' ?></p><?php endif; ?>
                <?php foreach(array_slice($low,0,3) as $i): ?>
                <a class="erp-line" href="<?= smw_h(erp_url('stock',['item_id'=>$i['id']])) ?>#replenish">
                    <span><?= smw_h($i['name']) ?><small>예상 <?= number_format($i['expected']) ?> · 기준 <?= number_format($i['min_stock']) ?></small></span>
                    <b class="erp-late"><?= number_format($i['short']).smw_h($i['unit']) ?> 부족</b>
                </a><?php endforeach; ?>
            </section>
        </div>
    </div>
    <?php if (!empty($v['overview'])): ?>
    <section class="erp-panel erp-overview">
        <div class="erp-top"><h2>사업자별 비교</h2><span class="erp-muted">사용 중인 전체 사업자 · 관리자 전용</span></div>
        <div class="erp-scroll" tabindex="0" role="region" aria-label="사업자별 금액과 승인 대기 건수">
        <table class="erp-table">
            <thead><tr><th>사업자</th><th>이번 달 매출</th><th>이번 달 매입</th><th>미수금</th><th>미지급금</th><th>승인 대기</th></tr></thead>
            <tbody>
            <?php foreach ($v['overview'] as $row): ?>
            <tr><th scope="row"><a href="erp.php?company=<?= (int)$row['id'] ?>"><?= smw_h($row['name'].' · '.$row['code']) ?></a></th>
            <?php foreach (['sale'=>'매출','purchase'=>'매입','receivable'=>'미수금','payable'=>'미지급금'] as $field=>$label):
                $query = in_array($field,['sale','purchase'],true)
                    ? ['tab'=>'docs','status'=>'posted','kind'=>$field,'month'=>$yearMonth]
                    : ['tab'=>'balances','kind'=>$field==='receivable'?'sale':'purchase'];
                $url = 'erp.php?'.http_build_query(['company'=>$row['id']]+$query);
                ?>
                <td data-label="<?= $label ?>"><a href="<?= smw_h($url) ?>" aria-label="<?= smw_h($row['name'].' '.$label.' '.number_format($row[$field]).'원') ?>"><?= number_format($row[$field]) ?>원</a></td>
            <?php endforeach; ?>
            <td data-label="승인 대기"><a href="erp.php?company=<?= (int)$row['id'] ?>&amp;tab=docs&amp;status=pending"><?= (int)$row['pending'] ?>건</a></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
    <?php endif; ?>
    <?php
}

function erp_balances(array $v): void
{
    $open = erp_unpaid($v['docs']);
    $totals = erp_totals($open,$v['today']);
    $kind = $_GET['kind']??'';
    $late = !empty($_GET['late']);
    $partner = (int)($_GET['partner_id']??0);
    $list = array_filter($open,fn($d)=>(!$kind || $d['kind']===$kind) && (!$late || $d['due_date']<$v['today']) && (!$partner || $d['partner_id']==$partner));
    erp_metrics([
        ['미수금',$totals['sale'],erp_url('balances',['kind'=>'sale']),'전체 매출 잔액'],
        ['기한 지난 미수금',$totals['late_sale'],erp_url('balances',['kind'=>'sale','late'=>1]),'회수 확인'],
        ['미지급금',$totals['purchase'],erp_url('balances',['kind'=>'purchase']),'전체 매입 잔액'],
        ['기한 지난 미지급금',$totals['late_purchase'],erp_url('balances',['kind'=>'purchase','late'=>1]),'지급 확인']
    ]);
    ?>
    <section class="erp-panel">
        <h2>미정산 거래 · <?= count($list) ?>건</h2>
        <form method="get" class="erp-row erp-filter">
            <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>"><input type="hidden" name="tab" value="balances">
            <select name="kind" aria-label="정산 방향"><option value="">수금·지급 전체</option><option value="sale" <?= $kind==='sale'?'selected':'' ?>>수금</option><option value="purchase" <?= $kind==='purchase'?'selected':'' ?>>지급</option></select>
            <select name="partner_id" aria-label="거래처"><option value="">모든 거래처</option>
            <?php foreach ($v['partners'] as $row): ?><option value="<?= (int)$row['id'] ?>" <?= $row['id']==$partner?'selected':'' ?>><?= smw_h($row['name']) ?></option><?php endforeach; ?></select>
            <label class="erp-row"><input type="checkbox" name="late" value="1" <?= $late?'checked':'' ?>>기한 경과만</label>
            <button class="erp-btn">조회</button><a href="<?= smw_h(erp_url('balances')) ?>">초기화</a>
        </form>
        <?php if (!$list): ?><p class="erp-muted">조건에 맞는 미정산 거래가 없습니다.</p><?php endif; ?>
        <?php foreach ($list as $d): ?>
        <a class="erp-line" href="<?= smw_h(erp_url('docs',['id'=>$d['id']])) ?>">
            <span><?= $d['kind']==='sale'?'수금':'지급' ?> · <?= smw_h($d['partner_name']) ?><small><?= smw_h($d['number'].' · '.$d['title']) ?></small></span>
            <b><?= number_format($d['total']-$d['paid']) ?>원<small class="<?= $d['due_date']<$v['today']?'erp-late':'' ?>"><?= $d['due_date'] ?>까지</small></b>
        </a><?php endforeach; ?>
        <p class="erp-muted">거래 기한 순입니다. 문서를 열어 수금·지급 내역을 확인하세요. 잔액이 0원인 문서는 거래 문서에서 조회할 수 있습니다.</p>
    </section>
    <?php
}

function erp_cash(array $v): void
{
    $amounts = ['sale'=>0,'purchase'=>0];
    foreach ($v['cash'] as $p) {
        if (!$p['cancelled']) $amounts[$v['docs'][$p['doc_id']]['kind']] += (int)$p['amount'];
    }
    ?>
    <section class="erp-panel" id="cash-history">
        <div class="erp-top">
            <h2>월별 수금·지급 내역</h2>
            <form method="get" class="erp-row">
                <input type="hidden" name="tab" value="balances">
                <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>">
                <input aria-label="수금·지급 월" type="month" name="month" required value="<?= smw_h($v['month']) ?>" style="width:auto;max-width:100%">
                <button class="erp-btn">조회</button>
            </form>
        </div>
        <p class="erp-muted">전체 거래처 · 취소 제외 · 수금 <?= number_format($amounts['sale']) ?>원 / 지급 <?= number_format($amounts['purchase']) ?>원</p>
        <?php foreach ($v['cash'] as $p): $doc=$v['docs'][$p['doc_id']]; ?>
            <a class="erp-line" href="<?= smw_h(erp_url('docs',['id'=>$doc['id']])) ?>">
                <span><?= smw_h($p['pay_date'].' · '.$doc['partner_name']) ?><small><?= smw_h($doc['number'].' · '.$p['actor'].' · '.$p['memo']) ?></small></span>
                <b><?= $doc['kind']==='sale'?'수금':'지급' ?> <?= number_format($p['amount']) ?>원
                <?php if ($p['cancelled']): ?><small class="erp-late">취소 · <?= smw_h($p['cancel_reason']) ?></small><?php endif; ?></b>
            </a>
        <?php endforeach; ?>
        <?php if ($v['cash']): ?><a class="erp-btn" href="<?= smw_h(erp_url('balances',['month'=>$v['month'],'csv'=>'cash'])) ?>">이달 수금·지급 CSV 저장</a>
        <?php else: ?><p class="erp-muted">해당 월에 기록된 수금·지급이 없습니다.</p><?php endif; ?>
    </section>
    <?php
}

function erp_history(array $v): void
{
    ?>
    <section class="erp-panel"><h2>최근 처리 이력 · <?= count($v['events']) ?>건</h2>
        <p class="erp-muted">해당 사업자의 최신 변경 500건을 표시합니다.</p>
        <?php foreach ($v['events'] as $e): ?>
        <div class="erp-line"><span><?= smw_h($e['summary']) ?><small><?= smw_h($e['actor_name'].' · '.$e['created_at']) ?></small></span>
        <?php if (!in_array($e['action'],['save_item','save_partner','adjust','role','policy'],true)): ?>
        <a href="<?= smw_h(erp_url('docs',['id'=>$e['target_id']])) ?>">문서</a>
        <?php endif; ?></div><?php endforeach; ?>
    </section>
    <?php
}

function erp_csv(array $v): void
{
    $tab = $v['tab'];
    if ($tab==='balances' && ($_GET['csv']??'')==='cash') $tab='cash';
    $rows = match ($tab) {
        'monitor'=>erp_monitor_csv($v),
        'cash'=>[['날짜','번호','거래처','구분','기록 금액','반영 금액','담당자','메모','취소 사유'],$v['cash'],
            fn($p)=>[$p['pay_date'],$v['docs'][$p['doc_id']]['number'],$v['docs'][$p['doc_id']]['partner_name'],
                $v['docs'][$p['doc_id']]['kind']==='sale'?'수금':'지급',$p['amount'],$p['cancelled']?0:$p['amount'],$p['actor'],$p['memo'],$p['cancel_reason']]],
        'docs'=>[['번호','유형','상태','거래처','제목','작성일','기한','확정일','공급가액','세액','합계','정산액','잔액'], $v['docs'],
            fn($d)=>[$d['number'],erp_kinds()[$d['kind']],erp_statuses()[$d['status']],$d['partner_name'],$d['title'],$d['doc_date'],$d['due_date'],$d['posted_date'],$d['subtotal'],$d['tax'],$d['total'],$d['paid'],$d['status']==='posted'?$d['total']-$d['paid']:'']],
        'balances'=>[['구분','번호','거래처','기한','합계','정산액','잔액'],erp_unpaid($v['docs']),
            fn($d)=>[$d['kind']==='sale'?'수금':'지급',$d['number'],$d['partner_name'],$d['due_date'],$d['total'],$d['paid'],$d['total']-$d['paid']]],
        'partners'=>[['코드','거래처','사업자등록번호','담당자','전화','이메일','주소','메모','사용'],$v['partners'],
            fn($p)=>[$p['code'],$p['name'],$p['biz_no'],$p['contact'],$p['phone'],$p['email'],$p['address'],$p['memo'],$p['active']]],
        'items'=>[['코드','품명','규격','단위','매입 단가','판매 단가','재고','안전 재고','사용'],$v['items'],
            fn($i)=>[$i['code'],$i['name'],$i['spec'],$i['unit'],$i['cost'],$i['price'],$i['tracked']?$i['stock']:'',$i['min_stock'],$i['active']]],
        'stock'=>[['일시','품목코드','품명','증감','잔량','사유','담당자'],$v['moves'],
            fn($m)=>[$m['created_at'],$v['items'][$m['item_id']]['code'],$v['items'][$m['item_id']]['name'],(int)$m['delta'],$m['balance'],$m['reason'],$m['actor']]],
        'history'=>[['일시','처리자','내역'],$v['events'],fn($e)=>[$e['created_at'],$e['actor_name'],$e['summary']]],
        default=>throw new DomainException('내보내기 대상이 아닙니다.')
    };
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="erp-'.(int)$v['company']['id'].'-'.$tab.'-'.$v['today'].'.csv"');
    $out = fopen('php://output','wb');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,$rows[0],',','"','');
    foreach ($rows[1] as $row) {
        $fields = array_map(static fn($s)=>is_string($s) && preg_match('/^[\s\p{C}]*[=+@-]/u',$s) ? "'".$s : $s, $rows[2]($row));
        fputcsv($out,$fields,',','"','');
    }
    fclose($out);
    exit;
}
