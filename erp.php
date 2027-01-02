<?php
require_once __DIR__ . '/portal_session.php';
ini_set('display_errors','0');
date_default_timezone_set('Asia/Seoul');
header('Cache-Control: no-store, private');
if (empty($_SESSION['uid'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/groupware_shell.php';
require_once __DIR__ . '/erp_actions.php';
require_once __DIR__ . '/erp_reports.php';
require_once __DIR__ . '/erp_workspace.php';
require_once __DIR__ . '/erp_review.php';
require_once __DIR__ . '/erp_catalog.php';
require_once __DIR__ . '/erp_documents.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn->query("SET time_zone = '+09:00'");

function erp_url(string $tab, array $params=[]): string
{
    global $cid;
    return 'erp.php?'.http_build_query(['company'=>$cid,'tab'=>$tab]+$params);
}

function erp_fields(string $action): string
{
    global $cid;
    return '<input type="hidden" name="company_id" value="'.$cid.'">'.
        '<input type="hidden" name="smw_csrf" value="'.smw_h(smw_csrf_token()).'">'.
        '<input type="hidden" name="action" value="'.smw_h($action).'">'.
        '<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'">';
}

$user = smw_current_user($conn);
if (!$user) { http_response_code(403); exit('현재 계정으로 접근할 수 없습니다.'); }
$uid = (int)$user['id'];
$admin = (int)$user['is_admin'] === 1;
$settingsOnly = !smw_module_enabled('erp');
$notice = $error = $stop = '';
$cid = 0;
$tab = 'home';
$tabs = ['home'=>'업무 현황','monitor'=>'경영 현황','week'=>'주간 처리 일정','docs'=>'거래 문서','partners'=>'거래처','items'=>'품목','stock'=>'재고','balances'=>'수금·지급'];
$companies = [];
$old = [];
$today = date('Y-m-d');
$post = $_SERVER['REQUEST_METHOD']==='POST';
if ($post) smw_verify_csrf();
try {
    try {
        $conn->query('SELECT id FROM erp_events LIMIT 0');
    } catch (mysqli_sql_exception $missing) {
        if ($missing->getCode() !== 1146) throw $missing;
        if (!$admin) throw new DomainException('포털 관리자가 ERP를 먼저 열어 초기 설정을 완료해야 합니다.');
        require_once __DIR__.'/erp_schema.php';
        erp_install($conn);
    }
    $companies = erp_companies($conn,$user);
    if (!$companies && $admin && $_SERVER['REQUEST_METHOD']==='GET' && !isset($_GET['csv'])) {
        $_SESSION['org_message'] = ['error','ERP를 사용하려면 사업자를 등록하거나 기존 사업자를 사용 중으로 바꾸세요.'];
        header('Location: organization_admin.php?tab=companies',true,303);
        exit;
    }
    erp_check((bool)$companies,$admin ? '먼저 사업자를 등록하거나 사용 상태로 변경해 주세요.' : 'ERP 권한이 없습니다. 포털 관리자에게 사업자 소속과 ERP 권한을 요청하세요.');
    $last = $_SESSION['erp_company'][$uid] ?? 0;
    $accessSettings = $admin && ($_GET['tab']??'')==='access';
    if ($accessSettings) $last = $_SESSION['org_company'][$uid] ?? $last;
    $cid = erp_num($_GET['company'] ?? (isset($companies[$last]) ? $last : array_key_first($companies)));
    erp_check(isset($companies[$cid]),'해당 사업자에 접근할 수 없습니다.');
    $company = $companies[$cid];
    if (!$post && !isset($_GET['csv'])) {
        $_SESSION['erp_company'][$uid] = $cid;
        if ($accessSettings) $_SESSION['org_company'][$uid] = $cid;
    }
    $manage = $admin || $company['access_level']==='manage';
    $write = $manage || $company['access_level']==='write';
    if ($manage) $tabs['review']='월 마감 검토';
    if ($manage) $tabs['history']='처리 이력';
    if ($admin) $tabs['access']='권한·마감';
    $tab = erp_text($_GET,'tab',18) ?: 'home';
    erp_check(isset($tabs[$tab]),'이 화면을 열 권한이 없습니다.');
    if ($post) {
        try {
            $result = erp_change($conn,$uid,$cid,$_POST);
            $_SESSION['erp_notice'] = [$cid,$result['message']];
            $params = match ($result['tab']) {
                'docs'=>['id'=>$result['id']], 'stock'=>['item_id'=>$result['id']], default=>[]
            };
            header('Location: '.erp_url($result['tab'],$params),true,303);
            exit;
        } catch (DomainException $e) {
            $error = $e->getMessage();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode()!==1062) throw $e;
            $error = '같은 코드 또는 전환된 문서가 이미 있습니다. 목록을 확인해 주세요.';
        }
        $old = array_filter($_POST, static fn($x)=>is_string($x));
        foreach (['item_id','qty','price'] as $key) {
            if (is_array($_POST[$key]??null)) $old[$key] = array_filter($_POST[$key],'is_string');
        }
        http_response_code(422);
    }
    if (isset($_SESSION['erp_notice'])) {
        if ($_SESSION['erp_notice'][0]===$cid) $notice = $_SESSION['erp_notice'][1];
        unset($_SESSION['erp_notice']);
    }
    $conn->begin_transaction(MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $v = erp_load($conn,compact('company','tab','uid','write','manage','admin','today','old'),$_GET);
    if ($admin && $tab==='home' && count($companies)>1) $v['overview']=erp_overview($conn,$uid,$today);
    if (!$settingsOnly && ($post || !isset($_GET['csv']))) $finder = erp_finder($conn,$v,$tabs);
    $conn->commit();
    if (!$post && isset($_GET['csv'])) erp_csv($v);
} catch (DomainException $e) {
    $conn->rollback();
    // A stale bookmark after revocation should lead back to the portal on shared
    // hosting. Do not redirect writes, exports or access to a different company.
    if (!$admin && !$companies && $_SERVER['REQUEST_METHOD']==='GET' && !isset($_GET['csv'])) {
        $_SESSION['erp_denied'] = true;
        header('Location: index.php',true,303);
        exit;
    }
    http_response_code(403);
    $stop = $e->getMessage();
} catch (Throwable $e) {
    $conn->rollback();
    http_response_code(500);
    error_log('ERP '.get_class($e).' #'.$e->getCode().' '.basename($e->getFile()).':'.$e->getLine());
    $stop = '처리를 완료하지 못했습니다. 목록을 다시 확인해 주세요. 관리자 확인 번호 '.(int)$e->getCode();
    if ($admin) $stop .= ' · 테이블 생성 권한과 DB 연결을 확인하세요.';
}
$asset = $tab==='docs' ? 'documents' : (in_array($tab,['access','partners','items','stock'],true)?'catalog':'');
?>
<!doctype html>
<html lang="ko"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= smw_h($tabs[$tab]??'사업 관리') ?> · ERP</title>
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/erp.css?v=82">
<?php if ($asset): ?>
<link rel="stylesheet" href="assets/erp-<?= $asset ?>.css?v=83">
<script src="assets/erp-<?= $asset ?>.js?v=83" defer></script>
<?php endif; ?>
<?php if (!$settingsOnly): ?>
<link rel="stylesheet" href="assets/erp-workspace.css?v=82">
<link rel="stylesheet" href="assets/erp-finder.css?v=82">
<script defer src="assets/erp-workspace.js?v=82"></script>
<script defer src="assets/erp-finder.js?v=82"></script>
<?php endif; ?>
<?php if ($tab==='review'): ?><link rel="stylesheet" href="assets/erp-review.css?v=82"><?php endif; ?>
<?php if ($tab==='monitor' && !$stop): ?>
<link rel="stylesheet" href="assets/erp-monitor.css?v=83">
<script defer src="assets/erp-monitor.js?v=83"></script>
<?php endif; ?>
</head>
<body class="gw-body">
<a class="gw-skip-link" href="#erp">본문으로 이동</a>
<?php smw_render_shell_header('erp','사업 관리 ERP',$admin,$user['nickname']); ?>
<?php if ($stop): ?>
<main class="erp-app" id="erp">
<section class="erp-panel"><h1>사업 관리 ERP</h1><p role="alert"><?= smw_h($stop) ?></p>
<div class="erp-row"><a class="erp-btn" href="index.php">대시보드</a>
<?php if ($companies && !$settingsOnly): ?><a class="erp-btn" href="erp.php">ERP 현황</a><?php endif; ?>
<?php if ($admin): ?><a class="erp-btn primary" href="organization_admin.php?tab=companies">사업자 관리</a><?php endif; ?></div></section>
</main>
<?php else: ?>
<?php if ($settingsOnly): ?>
<div><main class="erp-app" id="erp">
    <header class="erp-top">
        <h1>ERP 권한과 마감</h1>
        <form class="erp-row" method="get">
            <input type="hidden" name="tab" value="access">
            <label for="erp-company">사업자 선택</label>
            <select name="company" id="erp-company" autocomplete="off">
                <?php foreach ($companies as $org): ?>
                    <option value="<?= (int)$org['id'] ?>" <?= (int)$org['id']===$cid?'selected':'' ?>><?= smw_h($org['name'].' · '.$org['code']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (count($companies)>1): ?><button class="erp-btn">전환</button><?php endif; ?>
        </form>
    </header>
    <p class="erp-message">ERP 사용이 중지되어 권한과 마감 설정만 열립니다. <a href="admin.php?section=portal#modules">기능별 사용 설정</a></p>
<?php else: erp_workspace($v,$tabs,$companies,$finder); endif; ?>
<?php if ($error || $notice): ?><div class="no-print erp-message <?= $error?'bad':'' ?>" role="<?= $error?'alert':'status' ?>"><?= smw_h($error ?: $notice) ?></div><?php endif; ?>
<?php
if ($tab==='docs') erp_documents($v);
elseif ($tab==='home') erp_home($v);
elseif ($tab==='week') erp_week($v);
elseif ($tab==='monitor') erp_monitor($v);
elseif ($tab==='balances') erp_balances($v);
elseif ($tab==='review') erp_review($v);
elseif ($tab==='history') erp_history($v);
else {
    if ($tab==='access') {
        if (!$settingsOnly) erp_readiness($v);
        erp_policy_form($v);
    }
    if ($tab==='stock') erp_replenish($v);
    erp_catalog($v);
}
if (!in_array($tab,['home','week','monitor','access','review'],true) && !isset($_GET['id']) && !isset($_GET['edit']) && !isset($_GET['new'])):
    $params = ['csv'=>1];
    if ($tab==='stock' && !empty($_GET['item_id'])) $params['item_id']=(int)$_GET['item_id'];
?>
<div class="erp-row no-print"><a class="erp-btn" href="<?= smw_h(erp_url($tab,$params)) ?>"><?= smw_h($tab==='balances'?'미정산 거래':$tabs[$tab]) ?> <?= in_array($tab,['history','stock'])?'최근 500건':'전체' ?> CSV 저장</a></div>
<?php endif; if ($tab==='balances') erp_cash($v); ?>
</main></div>
<?php endif; ?>
<script>
(() => {
    const select = document.querySelector('#erp-company');
    if (!select) return;
    let edited = false;
    document.querySelectorAll('.erp-app form[method="post"]').forEach(form => {
        form.addEventListener('input', () => { edited = true; });
    });
    const reset = () => { select.value = String(<?= (int)$cid ?>); };
    window.addEventListener('pageshow', reset);
    select.form.addEventListener('submit', event => {
        if (edited && !confirm('저장하지 않은 내용을 닫고 다른 사업자로 전환하시겠습니까?')) {
            event.preventDefault();
            reset();
        }
    });
    const button = select.form.querySelector('button');
    if (button && select.form.requestSubmit) {
        button.hidden = true;
        select.addEventListener('change', () => select.form.requestSubmit());
    }
})();
</script>
</body></html>
