<?php
// Posted amounts use the selected month. Aging always uses today's open balances.
function erp_review_data(array $v): array
{
    $month = $v['month'];
    $today = new DateTimeImmutable($v['today']);
    $lastDay = (new DateTimeImmutable($month.'-01'))->format('Y-m-t');
    $cutoff = min($lastDay, $v['today']);
    $totals = $payments = ['sale'=>0, 'purchase'=>0];
    $rank = ['sale'=>[], 'purchase'=>[]];
    $checks = ['draft'=>[], 'pending'=>[], 'approved'=>[]];
    $age = array_fill(0, 5, ['sale'=>0, 'purchase'=>0, 'docs'=>[]]);
    $counts = $paymentCounts = $totals;
    foreach ($v['docs'] as $d) {
        $status = $d['status'];
        if (isset($checks[$status])) {
            $key = $status === 'approved' ? 'due_date' : 'doc_date';
            if ($d[$key] <= $cutoff) $checks[$status][] = $d;
        }
        $kind = $d['kind'];
        if ($status !== 'posted' || !isset($totals[$kind])) continue;
        if (substr($d['posted_date'],0,7) === $month) {
            $totals[$kind] += (int)$d['total'];
            $counts[$kind]++;
            $pid = $d['partner_id'];
            $rank[$kind][$pid] = ($rank[$kind][$pid] ?? 0) + (int)$d['total'];
        }
        $remaining = (int)$d['total'] - (int)$d['paid'];
        if ($remaining <= 0) continue;
        $days = (int)(new DateTimeImmutable($d['due_date']))->diff($today)->format('%r%a');
        $bucket = match (true) {
            $days <= 0 => 0, $days <= 7 => 1, $days <= 30 => 2, $days <= 60 => 3, default => 4
        };
        $age[$bucket][$kind] += $remaining;
        $age[$bucket]['docs'][] = $d;
    }
    foreach ($v['cash'] as $p) {
        $doc = $v['docs'][$p['doc_id']] ?? null;
        if ($p['cancelled'] || !$doc || $doc['status'] !== 'posted' ||
            !isset($payments[$doc['kind']]) || substr($p['pay_date'],0,7) !== $month) continue;
        $payments[$doc['kind']] += (int)$p['amount'];
        $paymentCounts[$doc['kind']]++;
    }
    foreach ($rank as &$partners) arsort($partners, SORT_NUMERIC);
    unset($partners);
    return compact('lastDay','cutoff','totals','payments','rank','checks','age','counts','paymentCounts');
}

function erp_review_records(array $docs, bool $balance = false): void
{
    usort($docs, fn($a,$b)=>[$a['due_date'],$a['id']] <=> [$b['due_date'],$b['id']]);
    foreach ($docs as $d): ?>
        <a class="er-document" href="<?= smw_h(erp_url('docs',['id'=>$d['id']])) ?>">
            <span><?= smw_h($d['partner_name']) ?> · <?= smw_h($d['title']) ?>
                <small><?= smw_h($d['number'].' · '.erp_kinds()[$d['kind']].' · '.$d['creator']) ?></small>
            </span>
            <span><?= number_format($d['total']-($balance ? $d['paid'] : 0)) ?>원
                <small>기한 <?= smw_h($d['due_date']) ?></small>
            </span>
        </a>
    <?php endforeach;
}

function erp_review(array $v): void
{
    if (empty($v['manage'])) return;
    $r = erp_review_data($v);
    $month = $v['month'];
    $today = $v['today'];
    $closed = $v['policy']['closed_until'] ?? '';
    $pending = array_sum(array_map('count',$r['checks']));
    $balanceUrl = erp_url('balances',['month'=>$month]).'#cash-history';
    $checkLabels = [
        'draft'=>['미제출·반려 문서','내용을 보완해 승인을 요청하거나 불필요한 초안을 취소하세요.'],
        'pending'=>['승인 대기','품목과 단가를 검토한 뒤 승인하거나 사유를 남겨 반려하세요.'],
        'approved'=>['승인 후 미처리 문서','견적은 수주 여부를 확인하고, 수주·발주는 실제 출고·입고 후 확정하세요.'],
    ];
    ?>
    <div class="er-review">
        <header class="erp-top">
            <div><h2><?= (int)substr($month,0,4) ?>년 <?= (int)substr($month,5) ?>월 점검</h2>
                <span class="erp-muted"><?= smw_h($v['company']['name']) ?> · <?= smw_h($today) ?> 조회 · 금액은 원 단위</span>
            </div>
            <form method="get" class="erp-row no-print">
                <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>">
                <input type="hidden" name="tab" value="review">
                <input type="month" name="month" aria-label="점검 월" value="<?= smw_h($month) ?>" required>
                <button class="erp-btn primary">조회</button>
                <button class="erp-btn" type="button" onclick="window.print()">인쇄</button>
            </form>
        </header>
        <section class="erp-panel er-totals" aria-label="조회 월 거래와 입출금">
            <?php foreach (['sale'=>['매출','수금'], 'purchase'=>['매입','지급']] as $kind=>[$book,$cash]): ?>
                <div>
                    <a href="<?= smw_h(erp_url('docs',['month'=>$month,'kind'=>$kind,'status'=>'posted'])) ?>">
                        <span><?= $book ?> 확정 · <?= number_format($r['counts'][$kind]) ?>건</span>
                        <strong><?= number_format($r['totals'][$kind]) ?></strong>
                    </a>
                    <a href="<?= smw_h($balanceUrl) ?>">
                        <span><?= $cash ?> · <?= number_format($r['paymentCounts'][$kind]) ?>건</span>
                        <strong><?= number_format($r['payments'][$kind]) ?></strong>
                    </a>
                </div>
            <?php endforeach; ?>
            <p class="erp-muted">매출·매입은 입출고 확정일 기준이며 세액을 포함합니다. 수금·지급은 결제일 기준으로 집계해 전월 거래의 정산도 포함합니다. 취소 건은 제외합니다.</p>
        </section>
        <div class="er-pair">
            <section class="erp-panel">
                <div class="erp-top"><h3>마감 전 확인</h3><span class="er-count"><?= number_format($pending) ?>건</span></div>
                <p class="erp-muted"><?= smw_h($r['cutoff']) ?> 기준입니다. 초안과 승인 대기는 작성일, 승인 완료 건은 거래 기한을 기준으로 현재 남은 문서를 표시합니다.</p>
                <?php foreach ($checkLabels as $state=>[$label,$suggestion]): $docs = $r['checks'][$state]; ?>
                    <?php if ($docs): ?>
                        <details class="er-check">
                            <summary><?= $label ?> <b><?= number_format(count($docs)) ?>건</b></summary>
                            <p><?= $suggestion ?></p>
                            <div class="er-list"><?= erp_review_records($docs) ?></div>
                        </details>
                    <?php else: ?>
                        <div class="er-clear"><?= $label ?> <span>0건</span></div>
                    <?php endif; ?>
                <?php endforeach; ?>
                <div class="er-foot">
                    <b><?= $closed ? smw_h($closed).'까지 마감' : '마감일 미설정' ?></b>
                    <p><?= $closed >= $r['lastDay'] ? '이달은 마감되었습니다. 수정이 필요하면 포털 관리자와 마감일을 확인하세요.' :
                        ($r['lastDay'] > $today ? '월말 전에 입력 누락과 실물 재고를 대조하세요. 미래 날짜로 마감할 수 없습니다.' : '실물 재고와 통장 내역을 대조한 후 마감일을 설정하세요. 미정산 잔액은 다음 달에도 남습니다.') ?></p>
                    <div class="erp-row no-print">
                        <a href="<?= smw_h(erp_url('stock')) ?>">재고 이력</a>
                        <a href="<?= smw_h(erp_url('balances',['month'=>$month,'csv'=>'cash'])) ?>">정산 내역 저장</a>
                        <?php if ($v['admin']): ?><a href="<?= smw_h(erp_url('access')) ?>">마감일 설정</a><?php endif; ?>
                    </div>
                </div>
            </section>
            <section class="erp-panel">
                <div class="erp-top"><h3>현재 미정산 잔액</h3><b><?= smw_h($today) ?></b></div>
                <p class="erp-muted">조회 월과 관계없이 오늘 기준 잔액입니다. 기한이 오래 지난 구간을 펼쳐 거래처와 수금·지급 일정을 확인하세요.</p>
                <div class="er-age er-key"><span>기한 경과</span><span>미수금</span><span>미지급금</span></div>
                <?php foreach ([4=>'61일 이상',3=>'31~60일',2=>'8~30일',1=>'1~7일',0=>'기한 이내'] as $i=>$label):
                    $bucket=$r['age'][$i];
                    $filled = !empty($bucket['docs']);
                    if ($filled): ?><details><summary><?php endif; ?>
                    <span class="er-age <?= $filled && $i ? 'er-over' : '' ?>">
                        <span><?= $label ?><?= $filled?' ▾':'' ?></span>
                        <span><?= number_format($bucket['sale']) ?></span><span><?= number_format($bucket['purchase']) ?></span>
                    </span>
                    <?php if ($filled): ?></summary><div class="er-list"><?= erp_review_records($bucket['docs'],true) ?></div></details><?php endif; ?>
                <?php endforeach; ?>
                <div class="er-age er-sum"><span>전체 잔액</span>
                    <?php foreach (['sale','purchase'] as $kind): ?><a href="<?= smw_h(erp_url('balances',['kind'=>$kind])) ?>"><?= number_format(array_sum(array_column($r['age'],$kind))) ?></a><?php endforeach; ?>
                </div>
            </section>
        </div>
        <section class="erp-panel">
            <h3>거래처별 비중</h3>
            <p class="erp-muted">선택한 달의 매출과 매입 상위 5개 거래처입니다. 거래처를 선택하면 해당 문서를 볼 수 있습니다.</p>
            <div class="er-pair">
                <?php foreach (['sale'=>'매출','purchase'=>'매입'] as $kind=>$label): ?>
                    <div class="er-rank"><h4><?= $label ?> · <?= count($r['rank'][$kind]) ?>곳</h4>
                        <?php if (!$r['totals'][$kind]): ?><p class="erp-muted">선택한 달에 확정된 <?= $label ?> 금액이 없습니다.</p><?php endif; ?>
                        <?php foreach (array_slice($r['rank'][$kind],0,5,true) as $pid=>$amount):
                            if (!$amount) continue;
                            $ratio = round($amount/$r['totals'][$kind]*100,1); ?>
                            <a href="<?= smw_h(erp_url('docs',['status'=>'posted','kind'=>$kind,'month'=>$month,'partner_id'=>$pid])) ?>">
                                <span><?= smw_h($v['partners'][$pid]['name'] ?? '거래처 #'.$pid) ?></span>
                                <b><?= number_format($amount) ?></b>
                                <span><?= $ratio ?>%</span>
                                <i aria-hidden="true" style="width:<?= $ratio ?>%"></i>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
    <?php
}
