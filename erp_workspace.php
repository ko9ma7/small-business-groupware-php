<?php
// Visible navigation and search share the same grant-checked URLs.
function erp_finder(mysqli $db, array $v, array $tabs): array
{
    $company = (int)$v['company']['id'];
    $entries = [];
    $add = static function(string $title,string $detail,string $group,string $url) use (&$entries) {
        $entries[] = compact('title','detail','group','url');
    };
    foreach ($tabs as $key=>$name) $add($name,erp_tips()[$key][0],'메뉴',erp_url($key));
    if ($v['admin']) {
        $add('관리 홈','직원 계정과 포털 설정','관리','admin.php');
        $add('직원 소속','이 사업자의 직원 배정','관리','organization_admin.php?tab=people&company_id='.$company);
    }
    if ($v['write']) {
        foreach (erp_kinds() as $kind=>$name) $add($name.' 작성','새 거래 문서','바로가기',erp_url('docs',['new'=>$kind]));
        foreach (['partners','items'] as $key) $add($tabs[$key].' 등록','새로 입력','바로가기',erp_url($key,['new'=>1]));
    }
    $add('미수금 확인','기한이 지난 매출','바로가기',erp_url('balances',['late'=>1,'kind'=>'sale']));
    $add('미지급금 확인','기한이 지난 매입','바로가기',erp_url('balances',['late'=>1,'kind'=>'purchase']));
    $add('재고 실사표','안전 재고 이하 품목 확인과 실사표 인쇄','바로가기',erp_url('items',['low'=>1]).'#item-list');
    $add('재고 보충','입출고 예정과 발주 검토','바로가기',erp_url('stock').'#replenish');
    foreach (['partners','items'] as $key) {
        $rows = $v[$key] ?? erp_rows($db,$key==='partners' ? 'SELECT id,name,code FROM erp_partners WHERE company_id=?'
            : 'SELECT id,name,code FROM erp_items WHERE company_id=?',[$company]);
        foreach ($rows as $r) $add($r['name'],$r['code'],$tabs[$key],erp_url($key,['focus'=>$r['id']]).'#entry-'.$r['id']);
    }
    $docs = $v['docs'] ?? erp_rows($db,'SELECT id,title,kind,partner_name,status FROM erp_docs WHERE company_id=? ORDER BY id DESC',[$company]);
    foreach ($docs as $d) {
        $add($d['title'],erp_number($d).' · '.$d['partner_name'].' · '.erp_statuses()[$d['status']],erp_kinds()[$d['kind']],erp_url('docs',['id'=>$d['id']]));
    }
    return ['uid'=>$v['uid'],'company'=>$company,'entries'=>$entries];
}

function erp_tips(): array
{
    return [
        'monitor'=>['경영 현황 읽기','사업자와 기간을 선택하고 직전 기간과 매출·매입을 비교하세요. 미정산 잔액과 승인 대기는 현재 기준입니다. 날짜별 금액을 CSV로 받거나 그래프를 함께 인쇄할 수 있습니다.'],
        'week'=>['이번 주 처리 순서','문서의 거래 기한을 기준으로 모았습니다. 확정 전에는 입출고 일정을, 거래 확정 후에는 남은 수금·지급액을 확인하세요. 회의 화면에는 거래 금액이 자동으로 표시되지 않습니다.'],
        'home'=>['오늘 처리할 일','기한을 넘긴 건부터 확인하세요. 처리 목록에서 문서를 열면 상태에 따라 다음 작업이 표시됩니다.'],
        'docs'=>['견적부터 수금까지','견적을 승인받은 뒤 수주로 전환하세요. 수주와 발주는 별도 승인이 필요합니다. 입출고 확정 전에는 재고가 바뀌지 않습니다.'],
        'items'=>['품목과 안전 재고','단가는 품목을 선택할 때 문서에 입력됩니다. 서비스는 재고 관리를 끄세요. 거래 이력이 있는 품목은 새 코드로 등록하고 기존 코드는 사용을 중지하세요.'],
        'partners'=>['거래처 정리','같은 거래처를 매입과 매출에 함께 사용하세요. 코드는 사업자 안에서 중복될 수 없습니다. 거래처 이름을 누르면 관련 문서를 볼 수 있습니다.'],
        'stock'=>['재고 확인과 발주','실사 차이와 기초 재고만 수동 조정하세요. 이미 발주한 건은 입고 확정으로 반영합니다. 발주 작성을 누르면 저장 전에 단가와 수량을 검토할 수 있습니다.'],
        'balances'=>['입금과 지급 대조','은행 거래 내역과 금액을 대조한 후 문서별로 기록하세요. 일부만 받았다면 실제 받은 금액을 입력합니다. 잘못 입력한 금액은 취소 후 다시 등록하세요.'],
        'review'=>['월 마감 전 확인','미확정 거래와 기한이 지난 잔액을 먼저 확인하세요. 재고와 수금·지급을 대조하고 포털 관리자에게 마감일 설정을 요청하세요.'],
        'history'=>['처리 근거 확인','재고나 금액이 예상과 다르다면 최근 처리자와 일시를 확인하세요. 문서에서 취소 사유와 정산 내역을 대조할 수 있습니다.'],
        'access'=>['직원 배정과 마감','직원 소속을 먼저 등록하고 업무에 맞는 권한만 부여하세요. 작성자와 승인자를 나누는 것이 기본입니다. 마감일 변경은 해당 사업자에만 반영됩니다.']
    ];
}

function erp_icon(string $key): string
{
    $paths = [
        'home'=>'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
        'monitor'=>'M3 3v18h18 M7 17v-4 M12 17V7 M17 17V4',
        'week'=>'M3 5h18v16H3z M7 3v4 M17 3v4 M3 10h18 M8 14h2 M14 14h2 M8 17h2',
        'docs'=>'M5 3h9l5 5v13H5z M14 3v6h5 M9 13h6 M9 17h4',
        'partners'=>'M4 21V5l10-2v18 M14 9h6v12 M2 21h20 M8 8h2 M8 12h2 M8 16h2',
        'items'=>'M3 7l9-5 9 5v10l-9 5-9-5z M3 7l9 5 9-5 M12 12v10 M7.5 4.5l9 5',
        'stock'=>'M2 20V9l10-6 10 6v11h-3V11H5v9z M8 20h8v-6H8z M12 14v2',
        'balances'=>'M3 6h18v14H3z M4 6l13-4v4 M21 11h-7v4h7 M17 13h.1',
        'review'=>'M5 3h14v18H5z M8 8h8 M8 12h2 M8 16h2 M13 15l2 2 3-5',
        'history'=>'M3 11a9 9 0 1 1 2 7 M3 5v6h6 M12 7v6l4 2',
        'access'=>'M12 2l8 4v6q0 6-8 10-8-4-8-10V6z M9 12l2 2 4-5',
        'search'=>'M17 17l5 5 M18 10a8 8 0 1 1-16 0 8 8 0 1 1 16 0',
        'help'=>'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0 M9 9a3 3 0 1 1 4 3q-1 0-1 2 M12 17h.1',
        'menu'=>'M3 5h18 M3 12h18 M3 19h18',
        'next'=>'M9 6l6 6-6 6',
    ];
    return '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"><path d="'.$paths[$key].'"/></svg>';
}

function erp_workspace(array $v,array $tabs,array $companies,array $finder): void
{
    $tab = $v['tab'];
    $company = $v['company'];
    $tips = erp_tips();
    ?>
    <div class="ew-frame">
    <aside class="ew-rail no-print">
        <div class="ew-identity">
        <form method="get">
            <input type="hidden" name="tab" value="<?= !$v['admin'] && in_array($tab,['review','history'],true) ? 'home' : $tab ?>">
            <?php if ($tab==='week'): ?><input type="hidden" name="date" value="<?= smw_h($v['week_date']) ?>"><?php endif; ?>
            <?php if ($tab==='monitor'): ?>
            <input type="hidden" name="from" value="<?= smw_h($v['monitor']['from']) ?>">
            <input type="hidden" name="to" value="<?= smw_h($v['monitor']['to']) ?>">
            <?php endif; ?>
            <label for="erp-company">사업자 선택</label>
            <select id="erp-company" name="company" autocomplete="off">
            <?php foreach ($companies as $org): ?><option value="<?= (int)$org['id'] ?>" <?= $org['id']==$company['id']?'selected':'' ?>><?= smw_h($org['name'].' · '.$org['code']) ?></option><?php endforeach; ?>
            </select>
            <?php if (count($companies)>1): ?><button class="erp-btn">전환</button><?php endif; ?>
        </form>
        <button class="ew-show" type="button" aria-expanded="false" aria-controls="ewNav"><?= erp_icon('menu') ?> ERP 메뉴</button>
        </div>
        <nav id="ewNav" aria-label="ERP 업무">
        <?php foreach (['업무'=>['home','monitor','week','docs','balances'],'거래·물류'=>['partners','items','stock'],'관리'=>['review','history','access']] as $group=>$keys):
            if (!array_intersect($keys,array_keys($tabs))) continue; ?>
            <span><?= $group ?></span>
            <?php foreach ($keys as $key): if (!isset($tabs[$key])) continue; ?>
            <a href="<?= smw_h(erp_url($key)) ?>" <?= $key===$tab?'aria-current="page"':'' ?>><?= erp_icon($key).$tabs[$key] ?></a>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </nav>
        <div class="ew-role"><?= erp_icon('access') ?><span><?= smw_h(erp_roles()[$company['access_level']]) ?><small><?= $v['policy']['closed_until']?smw_h($v['policy']['closed_until']).'까지 마감':'마감일 미설정' ?></small></span></div>
    </aside>
    <main class="erp-app" id="erp">
    <header class="no-print ew-tools">
        <div><h1><?= $tabs[$tab] ?></h1><span><?= smw_h($company['name']) ?> · <?= date('Y년 n월 j일') ?></span></div>
        <div class="erp-row">
            <button class="erp-find-btn" id="erpFind" type="button"><?= erp_icon('search') ?>빠른 찾기 <kbd>Ctrl K</kbd></button>
            <button id="ewGuide" type="button" aria-haspopup="dialog"><?= erp_icon('help') ?>사용법</button>
            <?php if ($v['write'] && ($tab!=='docs' || isset($_GET['id']))): ?>
            <details class="ew-create"><summary>＋ 새 문서</summary><div>
                <?php foreach (erp_kinds() as $kind=>$name): ?><a href="<?= smw_h(erp_url('docs',['new'=>$kind])) ?>"><?= $name ?> 작성</a><?php endforeach; ?>
                <a href="<?= smw_h(erp_url('partners',['new'=>1])) ?>">거래처 등록</a>
                <a href="<?= smw_h(erp_url('items',['new'=>1])) ?>">품목 등록</a>
            </div></details>
            <?php endif; ?>
        </div>
    </header>
    <script type="application/json" id="erpFindData"><?= json_encode($finder,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <dialog class="ew-guide no-print" aria-labelledby="ewTitle">
        <div class="erp-top"><h2 id="ewTitle"><?= $tabs[$tab] ?> 사용법</h2><form method="dialog"><button class="erp-btn">닫기</button></form></div>
        <h3><?= $tips[$tab][0] ?></h3><p><?= $tips[$tab][1] ?></p>
        <p>현재 권한은 <b><?= smw_h(erp_roles()[$company['access_level']]) ?></b>입니다.
        <?= !$v['write']?'기록을 조회하고 인쇄할 수 있습니다. 작성이 필요하면 포털 관리자에게 권한을 요청하세요.':(!$v['manage']?'문서 작성과 입출고·정산은 가능하며 승인과 취소는 관리자가 처리합니다.':'거래를 승인하거나 사유를 남기고 반려·취소할 수 있습니다.') ?></p>
        <h3>업무별 순서</h3>
        <?php foreach (['영업'=>['docs','견적 작성 → 승인 → 수주 전환 → 재승인 → 출고 → 수금'],
            '구매'=>['stock','재고 확인 → 발주 작성 → 승인 → 입고 → 지급'],
            '정산'=>['balances','거래 기한 확인 → 실제 입출금 대조 → 금액 등록'],
            '월 마감'=>['review','미확정 거래 확인 → 미수금·미지급금 대조 → 마감일 설정'],
            '직원 등록'=>['access','조직 관리에서 사업자 배정 → 직원별 ERP 권한 저장']] as $name=>[$key,$text]): if(!isset($tabs[$key])) continue; ?>
            <a class="erp-line" href="<?= smw_h(erp_url($key)) ?>"><span><?= $name ?><small><?= $text ?></small></span><?= erp_icon('next') ?></a>
        <?php endforeach; ?>
        <p class="erp-muted">빠른 찾기에서 거래처·문서·품목을 초성으로 검색하고 자주 여는 항목을 고정할 수 있습니다.</p>
    </dialog>
    <?php
}

// Approved transactions change projected units only. Unconfirmed orders are
// shown next to a shortage to prevent staff from ordering the same stock twice.
function erp_forecast(array $items,array $planned): array
{
    $rows = [];
    foreach ($items as $i) {
        if ($i['active'] && $i['tracked']) $rows[$i['id']]=$i+['inbound'=>0,'outbound'=>0,'open'=>[],'pending'=>[]];
    }
    foreach ($planned as $l) {
        $id = $l['item_id'];
        if (!isset($rows[$id])) continue;
        if ($l['status']!=='approved') {
            $rows[$id]['pending'][] = $l;
            continue;
        }
        $rows[$id][$l['kind']==='sale'?'outbound':'inbound'] += (int)$l['qty'];
        $rows[$id]['open'][]=$l;
    }
    foreach ($rows as $id=>$i) {
        $expected = $i['stock']+$i['inbound']-$i['outbound'];
        $rows[$id]['expected']=$expected;
        $rows[$id]['short']=max(0,$i['min_stock']-$expected);
    }
    uasort($rows,static fn($a,$b)=>[$a['expected']>=0,!$a['short'],$a['name']]<=>[$b['expected']>=0,!$b['short'],$b['name']]);
    return $rows;
}

function erp_replenish(array $v): void
{
    $selected = (int)($_GET['item_id']??0);
    $items = erp_forecast($v['items'],$v['planned']);
    $rows = array_filter($items,fn($r)=>$selected ? $r['id']==$selected : ($r['short'] || $r['stock']<=$r['min_stock']));
    ?>
    <section class="erp-panel ew-supply" id="replenish">
    <div class="erp-top"><h2>재고 보충 검토 <small><?= count($rows) ?>품목</small></h2>
    <?php if ($selected): ?><a href="<?= smw_h(erp_url('stock')) ?>">전체 부족 품목</a><?php endif; ?></div>
    <p class="erp-muted">승인된 입출고 예정량을 현재고에 반영해 안전 재고까지 부족한 수량을 계산합니다. 입고일이 출고일보다 늦지 않은지 확인하세요.</p>
    <?php if (!$rows): ?><p>검토할 재고 관리 품목이 없습니다.</p><?php endif; ?>
    <?php foreach ($rows as $i):
        $unit=smw_h($i['unit']);
        $qty=min(1000000,$i['short']);
        ?>
        <div class="ew-stockrow">
            <div><a href="<?= smw_h(erp_url('stock',['item_id'=>$i['id']])) ?>#stock-item"><?= smw_h($i['name']) ?></a><small><?= smw_h($i['code']) ?> · 안전 재고 <?= number_format($i['min_stock']).$unit ?></small></div>
            <?php foreach (['stock'=>'현재고','inbound'=>'입고 예정','outbound'=>'출고 예정','expected'=>'예상 재고'] as $field=>$label): ?>
            <div><small><?= $label ?></small><b class="<?= $i[$field]<0?'erp-late':'' ?>"><?= number_format($i[$field]).$unit ?></b></div>
            <?php endforeach; ?>
            <div>
            <?php if ($qty && $v['write'] && !$i['pending']): ?>
                <a class="erp-btn" href="<?= smw_h(erp_url('docs',['new'=>'purchase','prefill'=>$i['id'],'suggest_qty'=>$qty])) ?>"><?= number_format($qty).$unit ?> 발주 작성</a>
                <?php if ($qty<$i['short']): ?><small>총 부족량 <?= number_format($i['short']).$unit ?> · 한 번에 100만 단위까지</small><?php endif; ?>
            <?php else: ?>
                <b><?= $qty ? number_format($i['short']).$unit.' 부족' : '추가 발주 불필요' ?></b>
            <?php endif; ?>
            </div>
            <?php if ($i['pending'] || $i['open']): ?>
            <details <?= $i['pending']?'open':'' ?>><summary><?= $i['pending']?'작성 중이거나 승인 대기 중인 발주를 먼저 확인하세요':'입출고 예정 문서 보기' ?></summary>
                <?php foreach (array_merge($i['pending'],$i['open']) as $l): ?>
                    <a href="<?= smw_h(erp_url('docs',['id'=>$l['id']])) ?>"><?= smw_h($l['due_date'].' · '.$l['partner_name'].' · '.erp_number($l).' · '.erp_statuses()[$l['status']].' · '.number_format($l['qty']).$i['unit']) ?></a>
                <?php endforeach; ?>
            </details>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    </section>
    <?php
}

function erp_queue(array $v): array
{
    $rows=[];
    foreach ($v['docs'] as $d) {
        $own = (int)$d['created_by']===$v['uid'] || isset($v['participated'][$d['id']]);
        $status=$d['status'];
        $amount=(int)$d['total'];
        if ($status==='pending') {
            $blocked = !$v['policy']['allow_self'] && $own;
            $label = $v['manage'] && !$blocked ? '승인 검토' : '승인 대기';
            $group='approval';
        } elseif ($status==='approved') {
            $label= ['quote'=>'수주 전환','purchase'=>'입고 확인','sale'=>'출고 확인'][$d['kind']];
            $group='fulfill';
        } elseif ($status==='posted' && $amount>$d['paid']) {
            $label = $d['kind']==='sale'?'수금 확인':'지급 확인';
            $group='cash';
            $amount-=$d['paid'];
        } elseif ($status==='draft') {
            $label=$d['reason']?'반려 확인':'작성 중';
            $group='draft';
        } else continue;
        $days=(int)(new DateTimeImmutable($v['today']))->diff(new DateTimeImmutable($d['due_date']))->format('%r%a');
        $rows[]=$d+compact('days','group','label','amount','own');
    }
    usort($rows,fn($a,$b)=>[$a['days'],$a['id']]<=>[$b['days'],$b['id']]);
    return $rows;
}

function erp_inbox(array $v): void
{
    $all = erp_queue($v);
    $filters=['all'=>'전체','late'=>'기한 경과','approval'=>'승인','fulfill'=>'전환·입출고','cash'=>'정산','draft'=>'작성 중'];
    if ($v['write']) $filters['mine']='참여 문서';
    if ($v['manage']) $filters['eligible']='승인 가능';
    $current=is_string($_GET['queue']??null) && isset($filters[$_GET['queue']]) ? $_GET['queue'] : 'all';
    $sets=['all'=>$all];
    foreach ($all as $r) {
        $sets[$r['group']][]=$r;
        if ($r['days']<0) $sets['late'][]=$r;
        if ($r['label']==='승인 검토') $sets['eligible'][]=$r;
        if ($r['own']) $sets['mine'][]=$r;
    }
    $list=$sets[$current]??[];
    $pages=max(1,(int)ceil(count($list)/6));
    $page=max(1,min($pages,(int)($_GET['page']??1)));
    ?>
    <section class="erp-panel ew-queue" id="queue">
        <div class="erp-top"><h2>처리할 문서 <small><?= count($list) ?>건</small></h2><a href="<?= smw_h(erp_url('docs')) ?>">거래 문서 전체 <?= erp_icon('next') ?></a></div>
        <nav class="ew-filters" aria-label="처리할 문서 필터">
        <?php foreach ($filters as $key=>$title): ?>
            <a href="<?= smw_h(erp_url('home',['queue'=>$key])) ?>#queue" <?= $key===$current?'aria-current="true"':'' ?>><?= $title ?> <span><?= count($sets[$key]??[]) ?></span></a>
        <?php endforeach; ?>
        </nav>
        <?php if (!$list): ?><p class="erp-muted">선택한 조건에서 처리할 문서가 없습니다.</p><?php endif; ?>
        <?php foreach (array_slice($list,($page-1)*6,6) as $r): ?>
            <a class="ew-job" href="<?= smw_h(erp_url('docs',['id'=>$r['id']])) ?>">
                <span class="ew-type ew-<?= $r['group'] ?>"><?= $r['label'] ?></span>
                <span><b><?= smw_h($r['title']) ?></b><small><?= smw_h($r['number'].' · '.$r['partner_name']) ?></small></span>
                <span><?= number_format($r['amount']) ?>원<small><?= $r['group']==='cash'?'미정산 잔액':smw_h($r['creator']) ?></small></span>
                <span class="<?= $r['days']<0?'erp-late':'' ?>"><?= $r['days']<0?(-$r['days']).'일 경과':($r['days']===0?'오늘까지':$r['days'].'일 남음') ?><small><?= smw_h($r['due_date']) ?></small></span>
                <?= erp_icon('next') ?>
            </a>
        <?php endforeach; ?>
        <?php if ($pages>1): ?><div class="ew-pages">
            <?php if ($page>1): ?><a href="<?= smw_h(erp_url('home',['queue'=>$current,'page'=>$page-1])) ?>#queue">이전</a><?php endif; ?>
            <?= $page ?> / <?= $pages ?>
            <?php if ($page<$pages): ?><a href="<?= smw_h(erp_url('home',['queue'=>$current,'page'=>$page+1])) ?>#queue">다음</a><?php endif; ?>
        </div><?php endif; ?>
    </section>
    <?php
}

function erp_starter(array $v): void
{
    $steps = [];
    if ($v['admin']) {
        $steps[]=['access','직원 권한 지정',$v['grants']['granted'].'명 배정', $v['grants']['granted']>0 || $v['policy']['allow_self']];
    }
    foreach(['partners'=>'거래처 등록','items'=>'품목 등록'] as $key=>$label) {
        $n=count(array_filter($v[$key],fn($r)=>$r['active']));
        $steps[]=[$key,$label,$n.'건 사용 중',$n>0];
    }
    $steps[]=['docs','첫 문서 작성','견적·수주·발주',false];
    ?>
    <section class="erp-panel ew-start">
        <h2>첫 거래 준비</h2>
        <div><?php foreach($steps as $n=>[$key,$title,$note,$done]): ?>
            <a href="<?= smw_h(erp_url($key)) ?>"><b class="<?= $done?'done':'' ?>"><?= $done?'✓':$n+1 ?></b><span><?= $title ?><small><?= smw_h($note) ?></small></span></a>
        <?php endforeach; ?></div>
        <p class="erp-muted">혼자 작성과 승인을 맡는다면 포털 관리자가 권한·마감에서 본인 승인을 허용해야 합니다. 기초 재고는 재고 화면에서 한 번만 등록하세요.</p>
    </section>
    <?php
}

function erp_readiness(array $v): void
{
    $approvers=$members=$grants=0;
    foreach ($v['users'] as $person) {
        if ($person['is_admin']) { $approvers++; continue; }
        if (!$person['assigned']) continue;
        $members++;
        if ($person['role']!=='none') $grants++;
        if ($person['role']==='manage') $approvers++;
    }
    ?>
    <section class="erp-panel ew-ready">
        <div class="erp-top"><h2>권한 점검</h2><a href="<?= smw_h(erp_url('review')) ?>">마감 전 확인 <?= erp_icon('next') ?></a></div>
        <p>포털 관리자를 제외한 소속 직원 <?= $members ?>명 중 <?= $grants ?>명에게 ERP 권한을 부여했습니다. 포털 관리자를 포함해 <?= $approvers ?>명이 승인 권한을 갖고 있습니다.</p>
        <?php if ($approvers===1 && !$v['policy']['allow_self']): ?>
            <p class="erp-late">승인자가 한 명뿐이라 그 사람이 작성한 문서는 승인할 수 없습니다. 다른 직원에게 승인 권한을 주거나 단독 운영 시에만 본인 승인을 허용하세요.</p>
        <?php endif; ?>
        <div class="erp-row"><a href="organization_admin.php?tab=people&amp;company_id=<?= (int)$v['company']['id'] ?>">직원 소속 관리</a>
        <?php if ($members>$grants): ?><a href="<?= smw_h(erp_url('access',['unassigned'=>1])) ?>#erp-team">권한 미지정 <?= $members-$grants ?>명 확인</a><?php endif; ?>
        <a href="<?= smw_h(erp_url('history')) ?>">권한 변경 이력 확인</a></div>
    </section>
    <?php
}

function erp_week_plan(array $v): array
{
    $first=(new DateTimeImmutable($v['week_date']))->modify('monday this week');
    $days=[];
    for ($i=0;$i<7;$i++) {
        $date=$first->modify("+$i days")->format('Y-m-d');
        $days[$date]=['docs'=>[],'sale'=>0,'purchase'=>0];
    }
    foreach (erp_queue($v) as $job) {
        $date=$job['due_date'];
        if (!isset($days[$date])) continue;
        $days[$date]['docs'][]=$job;
        if ($job['group']==='cash') $days[$date][$job['kind']]+=$job['amount'];
    }
    return $days;
}

function erp_week(array $v): void
{
    $days=erp_week_plan($v);
    $first=new DateTimeImmutable(array_key_first($days));
    $total=array_sum(array_map('count',array_column($days,'docs')));
    ?>
    <section class="erp-panel ew-week">
        <div class="erp-top">
            <h2><?= $first->format('Y.m.d') ?> – <?= $first->modify('+6 days')->format('m.d') ?> <small><?= $total ?>건</small></h2>
            <nav aria-label="주간 처리 일정 이동" class="erp-row no-print">
                <?php foreach (['-7 days'=>'지난주','today'=>'이번 주','+7 days'=>'다음 주'] as $delta=>$label): ?>
                <a class="erp-btn" href="<?= smw_h(erp_url('week',['date'=>$delta==='today'?$v['today']:$first->modify($delta)->format('Y-m-d')])) ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <p class="erp-muted">선택한 주에 기한이 있는 미처리 문서입니다. 수금·지급은 거래 확정 후 현재 남은 금액입니다.</p>
        <nav class="ew-weekdays" aria-label="날짜별 미처리 문서">
        <?php foreach ($days as $date=>$day): ?>
            <a href="#due-<?= $date ?>" <?= $date===$v['today']?'aria-current="date"':'' ?>>
                <span><?= date('n.j',strtotime($date)) ?> <small><?= mb_substr(smw_weekday_label((int)date('N',strtotime($date))),0,1,'UTF-8') ?></small></span>
                <b><?= count($day['docs']) ?>건</b>
            </a>
        <?php endforeach; ?>
        </nav>
        <div class="ew-cash-summary">
            <span>받을 금액 <b><?= number_format(array_sum(array_column($days,'sale'))) ?>원</b></span>
            <span>지급할 금액 <b><?= number_format(array_sum(array_column($days,'purchase'))) ?>원</b></span>
            <a href="<?= smw_h(erp_url('home',['queue'=>'late'])) ?>#queue">전체 기한 경과 문서</a>
        </div>
    </section>
    <section class="erp-panel ew-dates">
        <?php foreach ($days as $date=>$day): ?>
        <div id="due-<?= $date ?>" tabindex="-1">
            <h3><?= date('n월 j일',strtotime($date)) ?> <?= smw_weekday_label((int)date('N',strtotime($date))) ?><?= $date===$v['today']?' · 오늘':'' ?></h3>
            <?php if (!$day['docs']): ?><span class="erp-muted">처리할 문서 없음</span><?php endif; ?>
            <?php foreach ($day['docs'] as $d): ?>
                <a class="erp-line" href="<?= smw_h(erp_url('docs',['id'=>$d['id']])) ?>">
                    <span><b><?= smw_h($d['label']) ?></b>　<?= smw_h($d['title']) ?>
                        <small><?= smw_h($d['partner_name'].' · '.$d['number'].' · '.$d['creator']) ?></small></span>
                    <strong><?= number_format($d['amount']) ?>원<small><?= $d['group']==='cash'?'미정산 잔액':'문서 금액' ?></small></strong>
                </a>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </section>
    <?php
}
