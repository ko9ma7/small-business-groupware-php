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
    $pending = $ready = $months = [];
    for ($i=5; $i>=0; $i--) $months[date('Y-m',strtotime($yearMonth.'-01 -'.$i.' months'))] = ['sale'=>0,'purchase'=>0];
    foreach ($v['docs'] as $d) {
        if ($d['status']==='posted') {
            $month = substr($d['posted_date'],0,7);
            if (isset($months[$month])) $months[$month][$d['kind']] += (int)$d['total'];
        }
        if ($d['status']==='pending') $pending[] = $d;
        if ($d['status']==='approved') $ready[] = $d;
    }
    $low = array_filter($v['items'],fn($i)=>$i['active'] && $i['tracked'] && $i['stock']<=$i['min_stock']);
    $month = $months[$yearMonth];
    $max = max(1,max(array_column($months,'sale')),max(array_column($months,'purchase')));
    ?>
    <div class="erp-top">
        <h2><?= (int)substr($today,5,2) ?>월 거래 현황</h2>
        <?php if ($v['write']): ?><div class="erp-row">
            <?php foreach (erp_kinds() as $kind=>$name): ?><a class="erp-btn <?= $kind==='quote'?'primary':'' ?>" href="<?= smw_h(erp_url('docs',['new'=>$kind])) ?>">+ <?= $name ?> 작성</a><?php endforeach; ?>
        </div><?php endif; ?>
    </div>
    <?php if (!$v['docs'] && $v['write']): ?>
    <section class="erp-panel erp-start">
        <h3>첫 거래 준비</h3>
        <div class="erp-row">
        <?php if ($v['admin']): ?><a href="<?= smw_h(erp_url('access')) ?>">직원 권한과 본인 승인 설정</a><?php endif; ?>
        <a href="<?= smw_h(erp_url('partners')) ?>">거래처 <?= count($v['partners']) ?>곳</a>
        <a href="<?= smw_h(erp_url('items')) ?>">품목 <?= count($v['items']) ?>개</a>
        <?php if ($v['manage']): ?><a href="<?= smw_h(erp_url('stock')) ?>">기초 재고 입력</a><?php endif; ?>
        </div>
        <p>기존 재고는 재고 조정으로 한 번만 입력하세요. 승인된 발주를 입고하면 해당 수량이 자동 반영됩니다.</p>
    </section>
    <?php endif;
    erp_metrics([
        ['이번 달 매출',$month['sale'],erp_url('docs',['kind'=>'sale','status'=>'posted','month'=>$yearMonth]),'출고 확정 · 세액 포함'],
        ['이번 달 매입',$month['purchase'],erp_url('docs',['kind'=>'purchase','status'=>'posted','month'=>$yearMonth]),'입고 확정 · 세액 포함'],
        ['받을 금액',$totals['sale'],erp_url('balances',['kind'=>'sale']),'기한 경과 '.number_format($totals['late_sale']).'원'],
        ['지급할 금액',$totals['purchase'],erp_url('balances',['kind'=>'purchase']),'기한 경과 '.number_format($totals['late_purchase']).'원']
    ]);
    ?>
    <?php if (!empty($v['overview'])): ?>
    <section class="erp-panel erp-overview">
        <div class="erp-top"><h2>사업자별 비교</h2><span class="erp-muted">사용 중인 전체 사업자 · 관리자 전용</span></div>
        <div class="erp-scroll" tabindex="0" role="region" aria-label="사업자별 금액과 승인 대기 건수">
        <table class="erp-table">
            <thead><tr><th>사업자</th><th>이번 달 매출</th><th>이번 달 매입</th><th>미수금</th><th>미지급금</th><th>승인 대기</th></tr></thead>
            <tbody>
            <?php foreach ($v['overview'] as $row): ?>
            <tr><th scope="row"><a href="erp.php?company=<?= (int)$row['id'] ?>"><?= smw_h($row['name'].' · '.$row['code']) ?></a></th>
            <?php foreach (['sale'=>'매출','purchase'=>'매입','receivable'=>'미수금','payable'=>'미지급금'] as $field=>$label): ?><td data-label="<?= $label ?>"><?= number_format($row[$field]) ?>원</td><?php endforeach; ?>
            <td data-label="승인 대기"><a href="erp.php?company=<?= (int)$row['id'] ?>&amp;tab=docs&amp;status=pending"><?= (int)$row['pending'] ?>건</a></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>
    <?php endif; ?>
    <div class="erp-grid">
        <section class="erp-panel">
            <div class="erp-top"><h2>월별 매출·매입</h2><span class="erp-muted">확정일 기준 · 원</span></div>
            <table class="erp-table erp-trend"><thead><tr><th>월</th><th>매출</th><th>매입</th></tr></thead><tbody>
            <?php foreach (array_reverse($months,true) as $key=>$values): ?>
            <tr><th scope="row"><?= substr($key,2,2).'.'.substr($key,5,2) ?></th>
            <?php foreach ($values as $kind=>$value): ?><td><?= number_format($value) ?><i class="<?= $kind ?>" style="width:<?= round(100*$value/$max,2) ?>%"></i></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <section class="erp-panel">
            <div class="erp-top"><h2>안전 재고 이하 · <?= count($low) ?>건</h2><a href="<?= smw_h(erp_url('items')) ?>">품목 대장</a></div>
            <?php if (!$low): ?><p class="erp-muted">안전 재고 이하인 품목이 없습니다.</p><?php endif; ?>
            <?php foreach (array_slice($low,0,6) as $i): ?>
            <a class="erp-line" href="<?= smw_h(erp_url('stock',['item_id'=>$i['id']])) ?>">
                <span><?= smw_h($i['name']) ?><small><?= smw_h($i['code'].' · '.$i['spec']) ?></small></span>
                <b class="erp-late"><?= number_format($i['stock']).smw_h($i['unit']) ?><small>기준 <?= number_format($i['min_stock']) ?></small></b>
            </a><?php endforeach; ?>
        </section>
        <?php foreach (['pending'=>['승인 대기',$pending], 'approved'=>['전환·입출고 대기',$ready]] as $state=>[$label,$rows]):
            usort($rows,fn($a,$b)=>strcmp($a['due_date'],$b['due_date'])); ?>
        <section class="erp-panel">
            <div class="erp-top"><h2><?= $label ?> · <?= count($rows) ?>건</h2><a href="<?= smw_h(erp_url('docs',['status'=>$state])) ?>">전체 보기</a></div>
            <?php if (!$rows): ?><p class="erp-muted">대기 중인 문서가 없습니다.</p><?php endif; ?>
            <?php foreach (array_slice($rows,0,5) as $d): ?>
            <a class="erp-line" href="<?= smw_h(erp_url('docs',['id'=>$d['id']])) ?>">
                <span><?= smw_h($d['title']) ?><small><?= erp_kinds()[$d['kind']].' · '.smw_h($d['partner_name']) ?></small></span>
                <b><?= number_format($d['total']) ?>원<small><?= $d['due_date'] ?>까지</small></b>
            </a><?php endforeach; ?>
        </section>
        <?php endforeach; ?>
    </div>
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
    <section class="erp-panel">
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
