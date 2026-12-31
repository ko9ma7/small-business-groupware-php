<?php
// Run once against a fresh, empty, disposable MariaDB instance on loopback.
// No connection files are loaded. Data is left in the test schema for inspection.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$database = getenv('SMW_ERP_TEST_DB');
$port = getenv('SMW_ERP_TEST_PORT');
$password = getenv('SMW_ERP_TEST_PASSWORD');
if ($database === false && $port === false && $password === false) {
    echo "SKIP ERP integration (set SMW_ERP_TEST_DB, SMW_ERP_TEST_PORT, SMW_ERP_TEST_PASSWORD)\n";
    exit;
}
if (!preg_match('/^smwqa_auto(?:_[0-9]{1,8})?$/D', (string)$database) || !is_string($password) || $password === ''
    || !filter_var($port, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]])) {
    throw new RuntimeException('Expected smwqa_auto, a local test port and a test password.');
}

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../erp_core.php';
require_once __DIR__ . '/../erp_actions.php';
date_default_timezone_set('Asia/Seoul');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'root', $password, $database, (int)$port);
unset($password);
$db->set_charset('utf8mb4');
if ($db->query('SELECT DATABASE()')->fetch_row()[0] !== $database || $db->query('SHOW TABLES')->num_rows) {
    throw new RuntimeException('Only an empty smwqa_auto database can be used.');
}
$db->multi_query(file_get_contents(__DIR__ . '/../install.sql'));
do {
    if ($rows = $db->store_result()) $rows->free();
} while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO users (id,username,password,nickname,is_admin) VALUES
    (1,'admin','!','관리자',1),(2,'buy','!','실무',0),(3,'review','!','승인',0),(4,'view','!','조회',0)");
$db->query("INSERT INTO companies (id,code,name) VALUES (1,'A','사업자 A'),(2,'B','사업자 B')");
$db->query('INSERT INTO user_org_assignments (user_id,company_id) VALUES (2,1),(3,1),(4,1)');

function qa_check(bool $passed, string $label): void
{
    if (!$passed) throw new RuntimeException("ERP check failed: $label");
}
function qa_denied(callable $operation, string $label): void
{
    try {
        $operation();
    } catch (DomainException $expected) {
        return;
    }
    throw new RuntimeException("ERP allowed: $label");
}
$run = static fn(int $uid, string $action, array $args, int $cid = 1): array =>
    erp_change($db, $uid, $cid, $args + ['action'=>$action,'company_id'=>$cid,'request_key'=>bin2hex(random_bytes(16))]);
$doc = static fn(int $id): array => erp_one($db, 'SELECT * FROM erp_docs WHERE id=?', [$id]);
$item = static fn(int $id): array => erp_one($db, 'SELECT * FROM erp_items WHERE id=?', [$id]);
$step = static fn(int $uid, string $action, int $id, array $args = []): array =>
    $run($uid, $action, $args + ['id'=>$id,'version'=>$doc($id)['version']]);
$role = static fn(int $uid, string $role): array => ['user_id'=>$uid,'role'=>$role,'previous_role'=>'none'];
$today = date('Y-m-d');
$partner = ['code'=>'P1','name'=>'공급처','active'=>'1','id'=>0,'version'=>0];
$product = ['code'=>'A1','name'=>'부속 A','unit'=>'개','tracked'=>'1','active'=>'1',
    'cost'=>100,'price'=>101,'min_stock'=>1,'id'=>0,'version'=>0];

qa_denied(fn() => $run(2,'save_partner',$partner), 'unassigned ERP role');
qa_denied(fn() => $run(1,'role',$role(2,'write'),2), 'grant outside employee membership');
foreach ([2=>'write',3=>'manage',4=>'view'] as $uid=>$level) $run(1,'role',$role($uid,$level));
qa_denied(fn() => $run(3,'role',['previous_role'=>'view'] + $role(4,'manage')), 'non-admin role delegation');
qa_denied(fn() => $run(4,'save_partner',$partner), 'viewer write');
qa_denied(fn() => $run(2,'save_partner',$partner,2), 'cross-company write');
$partnerId = (int)$run(2,'save_partner',$partner)['id'];
$other = (int)$run(1,'save_partner',$partner,2)['id'];
$a = (int)$run(2,'save_item',$product)['id'];
$b = (int)$run(2,'save_item',['code'=>'B1','name'=>'부속 B'] + $product)['id'];
$template = ['id'=>0,'version'=>0,'kind'=>'purchase','partner_id'=>$partnerId,
    'title'=>'두 품목','doc_date'=>$today,'due_date'=>$today,'tax_rate'=>10,
    'item_id'=>[$a,$b], 'qty'=>[5,2],'price'=>[101,100]];
qa_denied(fn() => $run(2,'save_doc',['partner_id'=>$other] + $template), 'foreign partner id');
qa_denied(fn() => $run(2,'save_doc',['qty'=>[5,-1]] + $template), 'negative quantity');
$purchase = (int)$run(2,'save_doc',$template)['id'];
qa_check((int)$doc($purchase)['total'] === 775, 'tax truncation after subtotal');
$v = $doc($purchase)['version'];
$step(2,'submit',$purchase);
qa_denied(fn() => $step(2,'approve',$purchase), 'writer approval');
$step(3,'reject',$purchase,['reason'=>'확인 후 재상신']);
qa_check($doc($purchase)['status'] === 'draft', 'rejection returns draft');
qa_denied(fn() => $step(2,'submit',$purchase,['version'=>$v]), 'stale document version');
$step(3,'submit',$purchase);
qa_denied(fn() => $step(3,'approve',$purchase), 'requester cannot approve another employee draft');
$step(1,'approve',$purchase);
$posting = ['id'=>$purchase,'version'=>$doc($purchase)['version'],'request_key'=>bin2hex(random_bytes(16))];
$run(2,'post_doc',$posting);
try {
    $run(2,'post_doc',$posting);
} catch (DomainException $duplicate) {
    // A replay may be rejected or acknowledged, but must never change the ledger.
}
qa_check((int)$item($a)['stock'] === 5 && (int)$item($b)['stock'] === 2, 'exactly one receipt');
qa_check((int)$db->query('SELECT COUNT(*) FROM erp_moves')->fetch_row()[0] === 2, 'one move per line');

$quote = (int)$run(3,'save_doc',['kind'=>'quote','qty'=>[3,4]] + $template)['id'];
$step(3,'submit',$quote);
qa_denied(fn() => $step(3,'approve',$quote), 'self approval disabled');
$step(1,'approve',$quote);
$step(3,'convert',$quote);
$sale = erp_one($db, 'SELECT * FROM erp_docs WHERE source_id=?', [$quote]);
qa_check($sale && $sale['kind'] === 'sale' && $sale['status'] === 'draft', 'quote conversion');
qa_denied(fn() => $step(3,'convert',$quote), 'second conversion');
$saleId = (int)$sale['id'];
$step(2,'submit',$saleId);
$step(1,'approve',$saleId);
qa_denied(fn() => $step(2,'post_doc',$saleId), 'insufficient second line');
qa_check((int)$item($a)['stock'] === 5 && $doc($saleId)['status'] === 'approved'
    && (int)$db->query('SELECT COUNT(*) FROM erp_moves')->fetch_row()[0] === 2, 'multi-line rollback');
$adjust = ['item_id'=>$b,'delta'=>2,'reason'=>'실사 반영','version'=>$item($b)['version']];
qa_denied(fn() => $run(2,'adjust',$adjust), 'writer stock adjustment');
$run(3,'adjust',$adjust);
qa_denied(fn() => $run(3,'adjust',$adjust), 'stale stock version');
$step(2,'post_doc',$saleId);
qa_check((int)$item($a)['stock'] === 2 && (int)$item($b)['stock'] === 0, 'sale shipment');
$undo = ['reason'=>'취소 검증'];
qa_denied(fn() => $step(3,'void',$purchase,$undo), 'receipt reversal below zero');
$pay = ['amount'=>300,'pay_date'=>$today,'memo'=>'부분 수금'];
$step(2,'pay',$saleId,$pay);
qa_check((int)$doc($saleId)['paid'] === 300, 'partial payment');
qa_denied(fn() => $step(2,'pay',$saleId,['amount'=>500] + $pay), 'overpayment');
qa_denied(fn() => $step(3,'void',$saleId,$undo), 'cancel before refund');
$payment = erp_one($db, 'SELECT id FROM erp_payments WHERE doc_id=?', [$saleId]);
$reverse = ['payment_id'=>$payment['id']] + $undo;
qa_denied(fn() => $step(3,'unpay',$purchase,$reverse), 'payment of other document');
$step(3,'unpay',$saleId,$reverse);
qa_denied(fn() => $step(3,'unpay',$saleId,$reverse), 'double refund');
qa_check((int)$doc($saleId)['paid'] === 0, 'payment reversal');
$step(3,'void',$saleId,$undo);
qa_check((int)$item($a)['stock'] === 5 && (int)$item($b)['stock'] === 4, 'shipment reversal');
$step(2,'pay',$purchase,$pay);
$ledger = erp_load($db,['uid'=>1,'tab'=>'balances','company'=>['id'=>1],'today'=>$today],[]);
qa_check(count($ledger['cash'])===2 && array_sum(array_column($ledger['cash'],'cancelled'))===1, 'cashbook includes cancelled records');
qa_check(erp_menu_access($db,2,false) && erp_menu_access($db,1,true), 'assigned staff and portal administrator see ERP');
$overview=erp_overview($db,2,$today);
qa_check(count($overview)===1 && (int)$overview[0]['sale']===0 && (int)$overview[0]['payable']===475, 'business scope and remaining payable');
$report = erp_load($db,['uid'=>2,'tab'=>'monitor','company'=>['id'=>1],'today'=>$today],['from'=>$today,'to'=>$today])['monitor'];
qa_check($report['total']===['sale'=>0,'purchase'=>775,'received'=>0,'sent'=>300], 'posted and paid totals exclude reversals');
qa_check((int)$report['open']['purchase']===475 && count($report['daily'])===1, 'current balance and inclusive date filter');
$policy = ['allow_self'=>'1','closed_until'=>$today,'version'=>0];
qa_denied(fn() => $run(3,'policy',$policy), 'non-admin policy change');
$run(1,'policy',$policy);
qa_denied(fn() => $step(2,'pay',$purchase,$pay), 'closed period');
qa_check((int)$doc($purchase)['paid'] === 300, 'closed period balance');

$db->query('DELETE FROM user_org_assignments WHERE user_id=2 AND company_id=1');
qa_denied(fn() => $run(2,'save_partner',['code'=>'P2'] + $partner), 'revoked membership');
$db->query('INSERT INTO user_org_assignments (user_id,company_id) VALUES (2,1)');
qa_check(!erp_menu_access($db,2,false), 'revoked role removes navigation immediately');
qa_check(!erp_companies($db,['id'=>2,'is_admin'=>0]), 'membership does not restore a revoked role');
qa_check((int)$db->query('SELECT COUNT(*) FROM erp_events')->fetch_row()[0] > 0, 'audit log');
echo "ERP integration passed\n";
