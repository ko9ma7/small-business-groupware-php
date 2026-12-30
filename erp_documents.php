<?php
// Document views receive the current company's authorized rows from erp.php.
function erp_documents(array $v): void
{
    $id = (int)($_GET['edit'] ?? $_GET['id'] ?? 0);
    $doc = $v['docs'][$id] ?? null;
    $kind = is_string($_GET['new'] ?? null) ? $_GET['new'] : '';
    echo '<div class="ed-wrap">';
    $ambiguous = count(array_intersect(['id','edit','new'],array_keys($_GET))) > 1
        || (isset($_GET['copy']) && isset($_GET['prefill']));
    if ($ambiguous) {
        echo '<p class="erp-panel" role="alert">문서 주소를 확인해 주세요. <a href="'.smw_h(erp_url('docs')).'">거래 목록으로</a></p>';
    } elseif (isset($_GET['id']) && $doc) {
        ed_detail($v, $doc);
    } elseif ($v['write'] && (isset($_GET['edit']) && $doc && $doc['status'] === 'draft' ||
        !$id && isset(erp_kinds()[$kind]))) {
        ed_editor($v, $doc, $doc['kind'] ?? $kind);
    } elseif (isset($_GET['id']) || isset($_GET['new']) || isset($_GET['edit'])) {
        echo '<p class="erp-panel">해당 문서를 열거나 수정할 수 없습니다. <a href="' . smw_h(erp_url('docs')) . '">거래 목록으로</a></p>';
    } else {
        ed_ledger($v);
    }
    echo '</div>';
}

function ed_status(array $d): string
{
    $tone = match ($d['status']) {
        'approved','converted','posted' => 'ed-ok',
        'pending' => 'ed-open', 'void' => 'ed-warn', default => '',
    };
    return '<span class="ed-status ' . $tone . '">' . smw_h(erp_statuses()[$d['status']]) . '</span>';
}

function ed_ledger(array $v): void
{
    $filters = ['kind'=>erp_kinds(), 'status'=>erp_statuses(), 'partner_id'=>array_column($v['partners'], 'name', 'id')];
    $params = [];
    foreach ($filters as $key=>$options) {
        $val = $_GET[$key] ?? '';
        if (is_string($val) && isset($options[$val])) $params[$key] = $val;
    }
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 80) : '';
    if ($q !== '') $params['q'] = $q;
    $month = is_string($_GET['month'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $_GET['month']) ? $_GET['month'] : '';
    if ($month !== '') $params['month'] = $month;
    foreach (['from','to'] as $field) {
        $raw = $_GET[$field] ?? '';
        if (is_string($raw) && preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D',$raw,$parts) && checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])) {
            $params[$field] = $raw;
        }
    }
    $badRange = isset($params['from'],$params['to']) && $params['from'] > $params['to'];
    $list = [];
    foreach ($v['docs'] as $d) {
        if (isset($params['from']) && $d['doc_date'] < $params['from']) continue;
        if (isset($params['to']) && $d['doc_date'] > $params['to']) continue;
        if ($month && substr($d['posted_date']??'',0,7) !== $month) continue;
        foreach ($filters as $key=>$options) {
            if (isset($params[$key]) && (string)$d[$key] !== $params[$key]) continue 2;
        }
        if ($q === '' || mb_stripos($d['number'].' '.$d['partner_name'].' '.$d['title'], $q) !== false) $list[] = $d;
    }
    $pages = max(1, (int)ceil(count($list)/25));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    ?>
    <div class="ed-head">
        <h2>조회 결과 <span class="ed-count"><?= number_format(count($list)) ?>건</span></h2>
        <?php if ($v['write']): ?><div class="ed-actions">
            <?php foreach (erp_kinds() as $kind=>$name): ?>
                <a class="erp-btn <?= $kind === 'quote' ? 'primary' : '' ?>" href="<?= smw_h(erp_url('docs',['new'=>$kind])) ?>">+ <?= smw_h($name) ?> 작성</a>
            <?php endforeach; ?>
        </div><?php endif; ?>
    </div>
    <section class="erp-panel ed-ledger" aria-label="거래 문서 목록" data-user="<?= (int)$v['uid'] ?>">
        <div class="ed-saved" hidden>
            <div class="ed-actions">
                <select aria-label="저장한 조회 조건" data-ed-views><option value="">저장한 조회 조건</option></select>
                <button type="button" class="erp-btn" data-ed-apply disabled>불러오기</button>
                <button type="button" class="ed-link" data-ed-delete disabled>삭제</button>
            </div>
            <button type="button" class="ed-link" data-ed-save aria-expanded="false" aria-controls="ed-save-panel">조회 조건 저장</button>
            <form id="ed-save-panel" hidden>
                <label>조회 조건 이름<input type="text" maxlength="32" required placeholder="예) 승인 대기 중인 발주" autocomplete="off"></label>
                <button class="erp-btn">저장</button>
                <small>현재 필터를 이 브라우저에만 저장합니다. 공용 PC에서는 주의하세요.</small>
            </form>
            <span class="ed-muted" role="status"></span>
        </div>
        <form method="get" class="ed-filters">
            <input type="hidden" name="tab" value="docs">
            <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>">
            <?php foreach ($filters as $key=>$options): ?>
                <label><?= ['kind'=>'유형','status'=>'진행 상태','partner_id'=>'거래처'][$key] ?>
                    <select name="<?= $key ?>"><option value="">전체</option>
                    <?php foreach ($options as $value=>$name): ?>
                        <option value="<?= smw_h($value) ?>" <?= ($params[$key] ?? '') === (string)$value ? 'selected' : '' ?>><?= smw_h($name) ?></option>
                    <?php endforeach; ?></select>
                </label>
            <?php endforeach; ?>
            <label class="ed-keyword">문서 검색<input type="search" maxlength="80" name="q" value="<?= smw_h($q) ?>" placeholder="문서 번호, 거래처, 제목"></label>
            <div class="ed-actions"><button class="erp-btn primary">조회</button>
                <?php if ($params): ?><a class="erp-btn" href="<?= smw_h(erp_url('docs')) ?>">초기화</a><?php endif; ?>
            </div>
            <details class="ed-period" <?= isset($params['from']) || isset($params['to']) || $month ? 'open' : '' ?>>
                <summary>기간 지정</summary>
                <div>
                    <label>작성 시작일<input type="date" name="from" value="<?= smw_h($params['from']??'') ?>"></label>
                    <label>작성 종료일<input type="date" name="to" value="<?= smw_h($params['to']??'') ?>"></label>
                    <label>입출고 확정월<input type="month" name="month" value="<?= smw_h($month) ?>"></label>
                </div>
            </details>
        </form>
        <?php if ($badRange): ?><p class="ed-note ed-warn" role="alert">작성 종료일을 시작일과 같거나 늦게 선택하세요.</p>
        <?php elseif (!$list): ?><p class="ed-empty"><?= $params ? '검색 조건에 맞는 문서가 없습니다.' : '아직 등록된 거래 문서가 없습니다.' ?></p>
        <?php else: ?>
        <div class="ed-selection" hidden>
            <label><input type="checkbox" data-ed-all>이 페이지 전체</label>
            <output aria-live="polite"></output>
            <button class="erp-btn" type="button" data-ed-csv disabled>선택 항목 CSV 저장</button>
        </div>
        <table class="ed-table ed-results" aria-label="거래 목록">
            <thead><tr><th class="ed-tick" hidden>선택</th><th style="width:13%">작성일</th><th style="width:24%">문서</th><th>거래처</th><th style="width:13%">기한</th><th style="width:18%" class="ed-num">합계 (원)</th><th style="width:13%">상태</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($list,($page-1)*25,25) as $d):
                $csv = [$d['number'],erp_kinds()[$d['kind']],erp_statuses()[$d['status']],$d['partner_name'],$d['title'],
                    $d['doc_date'],$d['due_date'],$d['posted_date'],$d['subtotal'],$d['tax'],$d['total'],$d['paid'],
                    $d['status']==='posted'?$d['total']-$d['paid']:''];
                ?>
                <tr>
                    <td class="ed-tick" data-label="선택" hidden>
                        <input type="checkbox" data-ed-row="<?= smw_h(json_encode($csv, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                            data-amount="<?= (int)$d['total'] ?>" aria-label="<?= smw_h($d['number'].' '.$d['title'].' 선택') ?>">
                    </td>
                    <td data-label="작성일"><span><?= smw_h($d['doc_date']) ?><small><?= smw_h(erp_kinds()[$d['kind']]) ?></small></span></td>
                    <td data-label="문서"><a href="<?= smw_h(erp_url('docs',['id'=>$d['id']])) ?>"><?= smw_h($d['title']) ?><small><?= smw_h($d['number']) ?></small></a></td>
                    <td data-label="거래처"><?= smw_h($d['partner_name']) ?></td>
                    <td data-label="기한"><?= smw_h($d['due_date']) ?></td>
                    <td data-label="합계 (원)" class="ed-num"><span><?= number_format($d['total']) ?>
                        <?php if ($d['status'] === 'posted'): ?>
                            <small><?= $d['total'] > $d['paid'] ? '잔액 '.number_format($d['total'] - $d['paid']).'원' : '정산 완료' ?></small>
                        <?php endif; ?>
                    </span></td>
                    <td data-label="상태"><?= ed_status($d) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($pages > 1): ?>
            <nav class="ed-page" aria-label="문서 목록 페이지">
                <?php if ($page > 1): ?><a class="erp-btn" href="<?= smw_h(erp_url('docs',$params+['page'=>$page-1])) ?>">이전</a><?php endif; ?>
                <?= $page ?> / <?= $pages ?>
                <?php if ($page < $pages): ?><a class="erp-btn" href="<?= smw_h(erp_url('docs',$params+['page'=>$page+1])) ?>">다음</a><?php endif; ?>
            </nav>
        <?php endif; endif; ?>
    </section>
    <?php
}

function ed_totals(array $doc): void
{
    ?>
    <div class="ed-total" aria-live="polite">
        <span>공급가액 <b data-ed-sub><?= number_format($doc['subtotal'] ?? 0) ?>원</b></span>
        <span>부가세 <b data-ed-tax><?= number_format($doc['tax'] ?? 0) ?>원</b></span>
        <span>합계 <strong data-ed-total><?= number_format($doc['total'] ?? 0) ?>원</strong></span>
    </div>
    <?php
}

function ed_editor(array $v, ?array $doc, string $kind): void
{
    $old = ($v['old']['action'] ?? '') === 'save_doc' ? $v['old'] : [];
    $values = $old + ($doc ?? []);
    $lines = $doc ? $v['lines'] : [];
    if ($old && is_array($old['item_id'] ?? null)) {
        $lines = [];
        foreach (array_slice($old['item_id'],0,50,true) as $i=>$id) {
            $lines[] = ['item_id'=>(int)$id,'qty'=>(int)($old['qty'][$i] ?? 0),'price'=>(int)($old['price'][$i] ?? 0)];
        }
    }
    $partners = array_filter($v['partners'],fn($p)=>$p['active']);
    $items = array_filter($v['items'],fn($p)=>$p['active']);
    $copy = null;
    $hint = '';
    if (!$doc && isset($_GET['copy'])) {
        $copy = $v['docs'][(int)$_GET['copy']] ?? null;
        if (!$copy || $copy['kind'] !== $kind || !$v['lines'] || !isset($partners[$copy['partner_id']]) ||
            array_diff(array_column($v['lines'],'item_id'),array_keys($items))) {
            echo '<p class="erp-panel" role="alert">복사할 수 없는 문서입니다. 원본 문서, 거래처와 품목의 사용 상태를 확인하세요. <a href="'.smw_h(erp_url('docs')).'">거래 목록</a></p>';
            return;
        }
        if (!$old) {
            $values = array_intersect_key($copy,array_flip(['title','partner_id','tax_rate','memo']));
            foreach ($v['lines'] as $l) {
                $item = $items[$l['item_id']];
                $lines[] = ['item_id'=>$item['id'],'qty'=>$l['qty'],'price'=>$item[$kind==='purchase'?'cost':'price']];
            }
        }
        $hint = $copy['number'].' 복사본입니다. 현재 등록 단가와 오늘 날짜를 사용합니다. 수량과 단가, 기한을 확인한 뒤 새 초안으로 저장하세요.';
    } elseif (!$doc && $kind==='purchase' && isset($_GET['prefill'])) {
        $itemId = filter_var($_GET['prefill'],FILTER_VALIDATE_INT);
        $item = $items[$itemId] ?? null;
        if (!$item || !$item['tracked']) {
            echo '<p class="erp-panel" role="alert">현재 발주할 수 없는 품목입니다. <a href="'.smw_h(erp_url('items')).'">품목 확인</a></p>';
            return;
        }
        if (!$old) {
            $qty = max(1,min(1000000,filter_var($_GET['suggest_qty']??1,FILTER_VALIDATE_INT) ?: 1));
            $values['title'] = $item['name'].' 발주';
            $lines = [['item_id'=>$item['id'],'qty'=>$qty,'price'=>$item['cost']]];
        }
        $hint = '재고 보충용 초안입니다. 거래처와 기한을 정하고 수량과 단가를 확인하세요. 품목당 최대 수량은 100만입니다.';
    }
    $back = smw_h(erp_url('docs',($doc || $copy) ? ['id'=>($doc ?? $copy)['id']] : []));
    ?>
    <div class="ed-head">
        <h2><?= smw_h(erp_kinds()[$kind]) ?> <?= $doc ? '수정' : '작성' ?></h2>
        <a class="erp-btn" href="<?= $back ?>">돌아가기</a>
    </div>
    <?php if (!$partners || !$items): ?>
        <div class="erp-panel">
            <p>거래처와 품목을 먼저 등록하거나 사용 중으로 변경해 주세요.</p>
            <div class="ed-actions">
                <?php if (!$partners): ?><a class="erp-btn" href="<?= smw_h(erp_url('partners')) ?>">거래처 관리</a><?php endif; ?>
                <?php if (!$items): ?><a class="erp-btn" href="<?= smw_h(erp_url('items')) ?>">품목 관리</a><?php endif; ?>
            </div>
        </div>
        <?php return;
    endif; ?>
    <form class="erp-panel" method="post" data-ed-editor>
        <?= erp_fields('save_doc') ?>
        <?php if ($hint): ?><p class="ed-guide"><?= smw_h($hint) ?></p><?php endif; ?>
        <input type="hidden" name="id" value="<?= (int)($doc['id'] ?? 0) ?>">
        <input type="hidden" name="version" value="<?= (int)($values['version'] ?? 0) ?>">
        <input type="hidden" name="kind" value="<?= smw_h($kind) ?>">
        <div class="ed-fields">
            <label>거래처
                <select name="partner_id" required>
                    <option value="">거래처 선택</option>
                    <?php foreach ($partners as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= (int)($values['partner_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= smw_h($p['name'].' · '.$p['code']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>문서 제목<input name="title" maxlength="120" required value="<?= smw_h($values['title'] ?? '') ?>" placeholder="예) 조립 라인 예비 부품"></label>
            <label>작성일<input name="doc_date" type="date" value="<?= smw_h($values['doc_date'] ?? $v['today']) ?>" required></label>
            <label><?= $kind === 'quote' ? '견적 유효 기한' : '거래 기한' ?><input name="due_date" type="date" required value="<?= smw_h($values['due_date'] ?? $v['today']) ?>"></label>
        </div>
        <div class="ed-head"><h3>품목 명세</h3>
            <label class="ed-rate">부가세
                <select name="tax_rate">
                    <option value="10">10% 별도</option>
                    <option value="0" <?= (int)($values['tax_rate'] ?? 10) === 0 ? 'selected' : '' ?>>없음</option>
                </select>
            </label>
        </div>
        <div data-ed-rows>
        <?php foreach ($lines ?: [[]] as $index=>$line): ?>
            <div class="ed-line" role="group" aria-label="품목 <?= $index + 1 ?>">
                <label>품목
                    <select name="item_id[]" required>
                        <option value="">품목 선택</option>
                        <?php foreach ($items as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-price="<?= (int)$p[$kind === 'purchase' ? 'cost' : 'price'] ?>"
                                <?= (int)($line['item_id'] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= smw_h($p['code'].' · '.$p['name'].($p['spec'] !== '' ? ' / '.$p['spec'] : '').' ('.$p['unit'].')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>수량<input type="number" min="1" max="1000000" inputmode="numeric" required name="qty[]" value="<?= (int)($line['qty'] ?? 1) ?>"></label>
                <label>단가 (원)<input type="number" min="0" max="1000000000" inputmode="numeric" required name="price[]" value="<?= (int)($line['price'] ?? 0) ?>"></label>
                <div class="ed-num"><span class="ed-muted">공급가액</span><strong data-ed-amount><?= number_format($line['amount'] ?? 0) ?>원</strong></div>
                <button type="button" class="erp-btn" data-ed-remove aria-label="품목 <?= $index + 1 ?> 삭제">삭제</button>
            </div>
        <?php endforeach; ?>
        </div>
        <div class="ed-head"><button class="erp-btn" data-ed-add type="button">+ 품목 추가</button><span class="ed-muted">같은 품목은 수량을 합쳐 입력하세요. 최대 50개</span></div>
        <?php ed_totals($doc ?? []); ?>
        <label>비고 (선택)<textarea name="memo" maxlength="1000" placeholder="인쇄할 문서에 표시됩니다."><?= smw_h($values['memo'] ?? '') ?></textarea></label>
        <div class="ed-head">
            <p class="ed-muted">초안 저장 후 승인을 요청할 수 있습니다.</p>
            <button class="erp-btn primary" type="submit">초안 저장</button>
        </div>
    </form>
    <?php
}

function ed_hidden(array $d, string $action): void
{
    echo erp_fields($action);
    echo '<input type="hidden" name="id" value="'.(int)$d['id'].'">';
    echo '<input type="hidden" name="version" value="'.(int)$d['version'].'">';
}

function ed_reason(array $v, array $d, string $action, string $label, int $payment = 0): void
{
    $old = $v['old'] ?? [];
    $retry = ($old['action'] ?? '') === $action && (int)($old['payment_id'] ?? 0) === $payment;
    ?>
    <details class="ed-reason" <?= $retry ? 'open' : '' ?>>
        <summary><?= $label ?></summary>
        <form method="post" data-ed-confirm="<?= $label ?> 처리하시겠습니까?">
            <?php ed_hidden($d,$action); ?>
            <?php if ($payment): ?><input type="hidden" name="payment_id" value="<?= $payment ?>"><?php endif; ?>
            <label><?= $label ?> 사유<input name="reason" maxlength="150" value="<?= $retry ? smw_h($old['reason'] ?? '') : '' ?>" required></label>
            <button class="erp-btn danger"><?= $label ?> 확정</button>
        </form>
    </details>
    <?php
}

function ed_flow(array $v, array $d, bool $selfBlocked): void
{
    if ($d['status'] === 'void') return;
    $quote = $d['kind'] === 'quote';
    $purchase = $d['kind'] === 'purchase';
    $movement = $purchase ? '입고' : '출고';
    $money = $purchase ? '지급' : '수금';
    $steps = ['초안','승인 요청','승인 완료',...($quote ? ['수주 전환'] : [$movement.' 확정',$money.' 완료'])];
    $balance = $d['total'] - $d['paid'];
    $index = match ($d['status']) {
        'draft'=>0, 'pending'=>1, 'approved'=>2, 'converted'=>3, 'posted'=>$balance>0 ? 3 : 4
    };
    $note = match ($d['status']) {
        'draft'=>$v['write'] ? '거래처, 기한과 금액을 확인한 뒤 승인을 요청하세요.' : '작성자가 승인을 요청하기 전입니다.',
        'pending'=>$v['manage'] && !$selfBlocked ? '내용을 검토하고 승인하세요. 수정이 필요하면 처리 내역에서 반려할 수 있습니다.' : '다른 승인 관리자의 검토를 기다리고 있습니다.',
        'approved'=>$quote ? '수주로 전환하면 연결된 수주 초안이 한 번만 만들어집니다.' :
            ($v['write'] ? '실물과 수량을 대조한 뒤 '.$movement.'를 확정하세요. 재고와 '.$money.' 잔액이 반영됩니다.' : '실무 담당자의 '.$movement.' 확정을 기다리고 있습니다.'),
        'converted'=>'연결 수주에서 출고와 수금 상태를 확인하세요.',
        'posted'=>$balance ? $money.' 잔액 '.number_format($balance).'원 · '.($v['write'] ? '아래 내역에서 분할 등록할 수 있습니다.' : '담당자가 정산할 금액입니다.') : '정산이 완료되었습니다.'
    };
    ?>
    <section class="ed-flow" aria-label="문서 진행 단계">
        <ol>
            <?php foreach ($steps as $i=>$step): ?>
            <li <?= $i===$index?'aria-current="step"':'' ?> class="<?= $i<$index?'ed-done':'' ?>"><span><?= $i<$index?'✓':$i+1 ?></span><?= $step ?></li>
            <?php endforeach; ?>
        </ol>
        <p><?= smw_h($note) ?></p>
    </section>
    <?php
}

function ed_detail(array $v, array $d): void
{
    $status = $d['status'];
    $purchase = $d['kind'] === 'purchase';
    $quote = $d['kind'] === 'quote';
    $partner = $v['partners'][$d['partner_id']] ?? [];
    $source = $v['docs'][$d['source_id'] ?? 0] ?? null;
    $selfBlocked = $status === 'pending' && $v['manage'] && !$v['policy']['allow_self']
        && ((int)$d['created_by'] === (int)$v['uid'] || !empty($d['participated']));
    $action = match ($status) {
        'draft' => $v['write'] ? ['submit','승인 요청','이 문서의 승인을 요청하시겠습니까?'] : null,
        'pending' => $v['manage'] && !$selfBlocked ? ['approve','승인','품목과 금액을 확인하셨습니까? 승인 후에는 수정할 수 없습니다.'] : null,
        'approved' => !$v['write'] ? null : ($quote ? ['convert','수주로 전환','이 견적의 내용으로 수주 초안을 만드시겠습니까?'] :
            ['post_doc',$purchase ? '입고 확정' : '출고 확정', $purchase ? '입고를 확정하면 관리 품목의 재고가 늘고, 지급할 금액이 등록됩니다. 계속하시겠습니까?' :
            '출고를 확정하면 관리 품목의 재고가 줄고, 받을 금액이 등록됩니다. 계속하시겠습니까?']),
        default => null
    };
    ?>
    <div class="ed-head">
        <div class="ed-actions">
            <a class="erp-btn" href="<?= smw_h(erp_url('docs')) ?>">거래 목록</a>
            <?php if ($source): ?><a href="<?= smw_h(erp_url('docs',['id'=>$source['id']])) ?>">원본 견적 <?= smw_h($source['number']) ?></a><?php endif; ?>
            <?php if ($status === 'converted'): foreach ($v['docs'] as $sale):
                if ((int)$sale['source_id'] !== (int)$d['id']) continue; ?>
                <a href="<?= smw_h(erp_url('docs',['id'=>$sale['id']])) ?>">연결 수주 <?= smw_h($sale['number']) ?></a>
            <?php endforeach; endif; ?>
        </div>
        <div class="ed-actions">
            <?php if ($v['write']): ?>
                <a class="erp-btn" href="<?= smw_h(erp_url('docs',['new'=>$d['kind'],'copy'=>$d['id']])) ?>">복사해 새로 작성</a>
            <?php endif; ?>
            <button class="erp-btn" type="button" data-ed-print>문서 인쇄</button>
            <?php if ($status === 'draft' && $v['write']): ?>
                <a class="erp-btn" href="<?= smw_h(erp_url('docs',['edit'=>$d['id']])) ?>">초안 수정</a>
            <?php endif; ?>
            <?php if ($selfBlocked): ?>
                <span class="ed-muted">작성·수정·요청자는 다른 관리자에게 승인을 요청하세요.</span>
                <button class="erp-btn" type="button" disabled>승인</button>
            <?php elseif ($action): ?>
                <form method="post" data-ed-confirm="<?= smw_h($action[2]) ?>">
                    <?php ed_hidden($d,$action[0]); ?>
                    <button class="erp-btn primary"><?= $action[1] ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php if (!empty($d['reason'])): ?><p class="ed-note ed-warn"><?= $status === 'void' ? '취소' : '반려' ?> 사유　<?= smw_h($d['reason']) ?></p><?php endif; ?>
    <?php ed_flow($v,$d,$selfBlocked); ?>
    <article class="erp-panel ed-sheet">
        <div class="ed-head">
            <div class="ed-stage"><h2><?= ['quote'=>'견적서','sale'=>'수주서','purchase'=>'발주서'][$d['kind']] ?></h2><?= ed_status($d) ?></div>
            <strong><?= smw_h($d['number']) ?></strong>
        </div>
        <h3><?= smw_h($d['title']) ?></h3>
        <dl>
            <div class="ed-pair"><dt>작성 사업자</dt><dd><?= smw_h($v['company']['name']) ?></dd></div>
            <div class="ed-pair"><dt><?= $purchase ? '공급처' : '거래처' ?></dt><dd><?= smw_h($d['partner_name']) ?><?php if (!empty($partner['biz_no'])): ?><small><?= smw_h($partner['biz_no']) ?></small><?php endif; ?></dd></div>
            <div class="ed-pair"><dt>작성일</dt><dd><?= smw_h($d['doc_date']) ?></dd></div>
            <div class="ed-pair"><dt><?= $quote ? '견적 유효 기한' : '거래 기한' ?></dt><dd><?= smw_h($d['due_date']) ?></dd></div>
        </dl>
        <table class="ed-table" aria-label="품목 명세">
            <thead><tr><th style="width:33%">품목</th><th>규격</th><th style="width:13%" class="ed-num">수량</th><th style="width:18%" class="ed-num">단가 (원)</th><th style="width:21%" class="ed-num">공급가액 (원)</th></tr></thead>
            <tbody>
                <?php foreach ($v['lines'] as $line): ?>
                <tr>
                    <td data-label="품목"><span><?= smw_h($line['item_name']) ?><small><?= smw_h($line['item_code']) ?></small></span></td>
                    <td data-label="규격"><?= smw_h($line['spec'] ?: '–') ?></td>
                    <td data-label="수량" class="ed-num"><?= number_format($line['qty']) ?> <?= smw_h($line['unit']) ?></td>
                    <td data-label="단가 (원)" class="ed-num"><?= number_format($line['price']) ?></td>
                    <td data-label="공급가액 (원)" class="ed-num"><?= number_format($line['amount']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php ed_totals($d); ?>
        <?php if ($d['memo'] !== ''): ?><p class="ed-note"><?= smw_h($d['memo']) ?></p><?php endif; ?>
    </article>
    <section class="erp-panel">
        <div class="ed-head">
            <h3>처리 내역</h3>
            <div class="ed-actions">
                <?php if ($v['manage'] && $status === 'pending') ed_reason($v,$d,'reject','반려'); ?>
                <?php if ($v['manage'] && in_array($status,['draft','pending','approved','posted'],true) && !(int)$d['paid']) ed_reason($v,$d,'void','문서 취소'); ?>
            </div>
        </div>
        <div class="ed-actions">
            <span>작성　<?= smw_h($d['creator'] ?? '–') ?></span>
            <?php if ($d['approved_at']): ?><span>승인　<?= smw_h($d['approver'] ?? '–') ?> · <?= smw_h($d['approved_at']) ?></span><?php endif; ?>
            <?php if ($d['posted_date']): ?><span><?= $purchase ? '입고' : '출고' ?>　<?= smw_h($d['posted_date']) ?></span><?php endif; ?>
        </div>
    </section>
    <?php
    if ($status === 'posted' || $v['payments']) ed_payments($v,$d,$purchase ? '지급' : '수금');
}

function ed_payments(array $v, array $d, string $label): void
{
    $balance = (int)$d['total'] - (int)$d['paid'];
    $old = ($v['old']['action'] ?? '') === 'pay' ? $v['old'] : [];
    ?>
    <section class="erp-panel">
        <div class="ed-head">
            <h3><?= $label ?> 내역</h3>
            <?php if ($d['status'] === 'posted'): ?><span><?= $label ?>액 <?= number_format($d['paid']) ?>원　<strong>잔액 <?= number_format($balance) ?>원</strong></span><?php endif; ?>
        </div>
        <?php if ($v['payments']): ?>
            <?php foreach ($v['payments'] as $p): ?>
                <div class="ed-payment">
                    <span><?= smw_h($p['pay_date']) ?><small><?= smw_h($p['actor']) ?></small></span>
                    <strong class="ed-num"><?= number_format($p['amount']) ?>원</strong>
                    <span><?= smw_h($p['memo']) ?></span>
                    <?php if ($p['cancelled']): ?><span class="ed-warn">취소됨 <?= smw_h($p['cancel_reason'] ?? '') ?></span>
                    <?php elseif ($v['manage'] && $d['status'] === 'posted'): ed_reason($v,$d,'unpay',$label.' 취소',(int)$p['id']); endif; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?><p class="ed-muted">등록한 <?= $label ?> 내역이 없습니다.</p><?php endif; ?>
        <?php if ($v['write'] && $balance > 0 && $d['status'] === 'posted'): ?>
            <form method="post" class="ed-filters" data-ed-confirm="<?= $label ?> 금액과 날짜를 확인하셨습니까?">
                <?php ed_hidden($d,'pay'); ?>
                <label><?= $label ?>일<input type="date" name="pay_date" required min="<?= smw_h($d['posted_date'] ?? '') ?>" max="<?= smw_h($v['today']) ?>" value="<?= smw_h($old['pay_date'] ?? $v['today']) ?>"></label>
                <label><?= $label ?>액 (원)<input name="amount" type="number" inputmode="numeric" min="1" max="<?= $balance ?>" required value="<?= smw_h($old['amount'] ?? $balance) ?>"></label>
                <label class="ed-keyword">메모 (선택)<input name="memo" maxlength="150" value="<?= smw_h($old['memo'] ?? '') ?>"></label>
                <button class="erp-btn primary"><?= $label ?> 등록</button>
            </form>
        <?php endif; ?>
    </section>
    <?php
}
