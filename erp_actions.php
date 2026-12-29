<?php
require_once __DIR__ . '/erp_core.php';

// Serialize writes per business. Re-read the account, current assignment and grant
// inside the same transaction as the inventory, balance and activity records.
function erp_change(mysqli $db, int $uid, int $cid, array $p): array
{
    erp_check(erp_num($p['company_id'] ?? 0) === $cid, '선택한 사업자가 변경되었습니다.');
    $action = erp_text($p,'action',24,true);
    $key = erp_text($p,'request_key',32,true);
    erp_check((bool)preg_match('/^[a-f0-9]{32}$/D',$key));
    $db->begin_transaction();
    try {
        $company = erp_one($db,'SELECT name FROM companies WHERE id=? AND is_active=1 FOR UPDATE',[$cid]);
        $user = erp_one($db,'SELECT id,nickname,is_admin FROM users WHERE id=? FOR UPDATE',[$uid]);
        erp_check($company && $user, '사용 가능한 사업자와 계정을 확인해 주세요.');
        $admin = (int)$user['is_admin'] === 1;
        $role = $admin ? 'admin' : (erp_one($db,'SELECT r.access_level FROM erp_roles r
            JOIN user_org_assignments a ON a.user_id=r.user_id AND a.company_id=r.company_id
            WHERE r.company_id=? AND r.user_id=? FOR UPDATE',[$cid,$uid])['access_level'] ?? 'none');
        $allowed = match ($action) {
            'role','policy' => $admin,
            'adjust','approve','reject','void','unpay' => $admin || $role === 'manage',
            'save_partner','save_item','save_doc','submit','convert','post_doc','pay' => in_array($role,['admin','manage','write'],true),
            default => false,
        };
        erp_check($allowed,'이 사업자에서 해당 작업을 할 권한이 없습니다.');
        erp_check(!erp_one($db,'SELECT id FROM erp_events WHERE company_id=? AND request_key=?',[$cid,$key]),'이미 처리한 요청입니다. 목록을 새로고침해 주세요.');
        $policy = erp_policy($db,$cid);
        [$tab,$id,$message] = match ($action) {
            'role','policy' => erp_settings_change($db,$cid,$p,$policy),
            'save_partner','save_item' => erp_master_change($db,$cid,$p),
            'adjust' => erp_adjust($db,$cid,$uid,$p,$policy),
            'save_doc' => erp_save_doc($db,$cid,$uid,$p,$policy),
            default => erp_transition($db,$cid,$uid,$p,$policy),
        };
        erp_query($db,'INSERT INTO erp_events (company_id,actor_id,actor_name,action,target_id,summary,request_key) VALUES (?,?,?,?,?,?,?)',
            [$cid,$uid,$user['nickname'],$action,$id,$message,$key]);
        if ($tab === 'access') smw_audit_log($db,'erp.'.$action,'company',$cid,$company['name'].' · '.$message,$uid);
        $db->commit();
        return compact('tab','id','message');
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}

function erp_settings_change(mysqli $db, int $c, array $p, array $policy): array
{
    if ($p['action'] === 'policy') {
        erp_version($policy,$p);
        $self = erp_num($p['allow_self'] ?? 0,0,1);
        $end = empty($p['closed_until']) ? null : erp_date($p['closed_until']);
        erp_check(!$end || $end <= date('Y-m-d'),'미래 날짜까지 마감할 수 없습니다.');
        erp_query($db,'INSERT INTO erp_policy (company_id,allow_self,closed_until) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE allow_self=VALUES(allow_self),closed_until=VALUES(closed_until),version=version+1',[$c,$self,$end]);
        return ['access',$c,'본인 승인 '.($self?'허용':'제한').' · 마감일 '.($policy['closed_until'] ?: '없음').' → '.($end ?: '없음')];
    }
    $id = erp_num($p['user_id'] ?? 0);
    $target = erp_one($db,'SELECT nickname,is_admin FROM users WHERE id=? FOR UPDATE',[$id]);
    erp_check($target && !$target['is_admin'],'포털 관리자 권한은 시스템 관리에서 설정합니다.');
    $level = erp_text($p,'role',12,true);
    erp_check(in_array($level,['view','write','manage','none'],true));
    $before = erp_one($db,'SELECT access_level FROM erp_roles WHERE company_id=? AND user_id=? FOR UPDATE',[$c,$id])['access_level'] ?? 'none';
    erp_check($before === ($p['previous_role'] ?? ''),'권한이 이미 변경되었습니다. 새로고침해 주세요.');
    if ($level === 'none') {
        erp_query($db,'DELETE FROM erp_roles WHERE company_id=? AND user_id=?',[$c,$id]);
    } else {
        erp_check((bool)erp_one($db,'SELECT user_id FROM user_org_assignments WHERE company_id=? AND user_id=? FOR UPDATE',[$c,$id]),'먼저 이 사업자의 소속 직원으로 등록해 주세요.');
        erp_query($db,'INSERT INTO erp_roles (company_id,user_id,access_level) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE access_level=VALUES(access_level)',[$c,$id,$level]);
    }
    return ['access',$id,$target['nickname'].' (#'.$id.') · '.erp_roles()[$before].' → '.erp_roles()[$level]];
}

function erp_master_change(mysqli $db,int $c,array $p): array
{
    $partner = $p['action']==='save_partner';
    $id = erp_num($p['id'] ?? 0,0);
    $code = erp_text($p,'code',32,true);
    $name = erp_text($p,'name',100,true);
    $active = erp_num($p['active'] ?? 0,0,1);
    if ($id) {
        $row = erp_one($db,$partner ? 'SELECT * FROM erp_partners WHERE company_id=? AND id=? FOR UPDATE'
            : 'SELECT * FROM erp_items WHERE company_id=? AND id=? FOR UPDATE',[$c,$id]);
        erp_check((bool)$row,'목록에서 다시 선택해 주세요.');
        erp_version($row,$p);
    }
    $args = [$code,$name,$active];
    if ($partner) {
        $email = erp_text($p,'email',100);
        erp_check(!$email || filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'이메일 주소를 확인해 주세요.');
        array_push($args,erp_text($p,'contact',100),erp_text($p,'phone',100),$email,erp_text($p,'biz_no',100),erp_text($p,'address',255),erp_text($p,'memo',255),$c);
        $sql = $id ? 'UPDATE erp_partners SET code=?,name=?,active=?,contact=?,phone=?,email=?,biz_no=?,address=?,memo=?,version=version+1 WHERE company_id=? AND id=?'
            : 'INSERT INTO erp_partners (code,name,active,contact,phone,email,biz_no,address,memo,company_id) VALUES (?,?,?,?,?,?,?,?,?,?)';
    } else {
        $tracked = erp_num($p['tracked'] ?? 0,0,1);
        if ($id && (int)$row['tracked']!==$tracked) {
            erp_check(!erp_one($db,'SELECT id FROM erp_moves WHERE company_id=? AND item_id=? LIMIT 1',[$c,$id])
                && !erp_one($db,'SELECT id FROM erp_lines WHERE company_id=? AND item_id=? LIMIT 1',[$c,$id]),'이미 사용한 품목의 재고 관리 방식은 바꿀 수 없습니다.');
        }
        array_push($args,erp_text($p,'spec',100),erp_text($p,'unit',12,true),erp_num($p['cost']??0,0,1000000000),
            erp_num($p['price']??0,0,1000000000),$tracked ? erp_num($p['min_stock']??0,0,1000000) : 0,$tracked,$c);
        $sql = $id ? 'UPDATE erp_items SET code=?,name=?,active=?,spec=?,unit=?,cost=?,price=?,min_stock=?,tracked=?,version=version+1 WHERE company_id=? AND id=?'
            : 'INSERT INTO erp_items (code,name,active,spec,unit,cost,price,min_stock,tracked,company_id) VALUES (?,?,?,?,?,?,?,?,?,?)';
    }
    if ($id) $args[] = $id;
    erp_query($db,$sql,$args);
    return [$partner?'partners':'items',$id ?: (int)$db->insert_id,($partner?'거래처':'품목')." [$code] $name ".($id?'수정':'등록').($active?'':' · 사용 중지')];
}

function erp_move(mysqli $db,int $c,int $uid,array $item,int $delta,string $reason,?int $doc): void
{
    $balance = $item['stock'] + $delta;
    erp_check($balance >= 0,$item['name'].'의 재고가 부족합니다. 현재 '.number_format($item['stock']).$item['unit'].'입니다.');
    erp_query($db,'UPDATE erp_items SET stock=?, version=version+1 WHERE company_id=? AND id=?',[$balance,$c,$item['id']]);
    erp_query($db,'INSERT INTO erp_moves (company_id,item_id,delta,balance,doc_id,actor_id,reason) VALUES (?,?,?,?,?,?,?)',
        [$c,$item['id'],$delta,$balance,$doc,$uid,$reason]);
}

function erp_adjust(mysqli $db,int $c,int $uid,array $p,array $policy): array
{
    erp_open($policy,date('Y-m-d'));
    $id = erp_num($p['item_id'] ?? 0);
    $item = erp_one($db,'SELECT * FROM erp_items WHERE company_id=? AND id=? AND tracked=1 AND active=1 FOR UPDATE',[$c,$id]);
    erp_check((bool)$item,'사용 중인 재고 관리 품목을 선택해 주세요.');
    erp_version($item,$p);
    $delta = erp_num($p['delta']??0,-1000000,1000000);
    erp_check($delta!==0,'조정 수량을 입력해 주세요.');
    $reason = erp_text($p,'reason',150,true);
    erp_move($db,$c,$uid,$item,$delta,$reason,null);
    return ['stock',$id,$item['name'].' '.sprintf('%+d',$delta).$item['unit'].' · '.$reason];
}

function erp_doc_lock(mysqli $db,int $c,array $p): array
{
    $doc = erp_one($db,'SELECT * FROM erp_docs WHERE company_id=? AND id=? FOR UPDATE',[$c,erp_num($p['id']??0)]);
    erp_check((bool)$doc,'이 사업자의 문서가 아닙니다.');
    erp_version($doc,$p);
    return $doc;
}

function erp_save_doc(mysqli $db,int $c,int $uid,array $p,array $policy): array
{
    $id = erp_num($p['id']??0,0);
    $kind = erp_text($p,'kind',12,true);
    erp_check(isset(erp_kinds()[$kind]));
    if ($id) {
        $doc = erp_doc_lock($db,$c,$p);
        erp_check($doc['status']==='draft' && $kind===$doc['kind'],'작성 중인 문서만 수정할 수 있습니다.');
        erp_open($policy,$doc['doc_date']);
    }
    $partner = erp_one($db,'SELECT * FROM erp_partners WHERE company_id=? AND id=? AND active=1',[$c,erp_num($p['partner_id']??0)]);
    erp_check((bool)$partner,'사용 중인 거래처를 선택해 주세요.');
    $date = erp_date($p['doc_date']??'');
    $due = erp_date($p['due_date']??'');
    erp_open($policy,$date);
    erp_check($due >= $date,'기한은 작성일과 같거나 늦어야 합니다.');
    $rate = erp_num($p['tax_rate']??0,0,10);
    erp_check(in_array($rate,[0,10],true));
    $ids = $p['item_id']??null;
    erp_check(is_array($ids) && count($ids)>0 && count($ids)<=50 && is_array($p['qty']??null) && is_array($p['price']??null)
        && array_keys($ids)===array_keys($p['qty']) && array_keys($ids)===array_keys($p['price']),'품목을 1~50개 입력해 주세요.');
    $lines = [];
    $subtotal = 0;
    foreach ($ids as $i=>$value) {
        $itemId = erp_num($value);
        erp_check(!isset($lines[$itemId]),'동일한 품목은 수량을 합쳐 한 줄에 입력해 주세요.');
        $item = erp_one($db,'SELECT * FROM erp_items WHERE company_id=? AND id=? AND active=1',[$c,$itemId]);
        erp_check((bool)$item,'사용 중인 품목을 선택해 주세요.');
        $qty = erp_num($p['qty'][$i],1,1000000);
        $price = erp_num($p['price'][$i],0,1000000000);
        $amount = $qty*$price;
        $subtotal += $amount;
        erp_check($subtotal<=1000000000000,'공급가액 합계는 1조 원까지 입력할 수 있습니다.');
        $lines[$itemId] = [$itemId,$item['name'],$item['code'],$item['spec'],$item['unit'],$qty,$price,$amount];
    }
    $tax = intdiv($subtotal*$rate,100);
    $args = [$partner['id'],$partner['name'],$date,$due,erp_text($p,'title',120,true),erp_text($p,'memo',1000),$rate,$subtotal,$tax,$subtotal+$tax,$c];
    if ($id) {
        erp_query($db,"UPDATE erp_docs SET partner_id=?,partner_name=?,doc_date=?,due_date=?,title=?,memo=?,tax_rate=?,subtotal=?,tax=?,total=?,
            version=version+1,reason='' WHERE company_id=? AND id=?",[...$args,$id]);
        erp_query($db,'DELETE FROM erp_lines WHERE company_id=? AND doc_id=?',[$c,$id]);
    } else {
        erp_query($db,'INSERT INTO erp_docs (partner_id,partner_name,doc_date,due_date,title,memo,tax_rate,subtotal,tax,total,company_id,kind,created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',[...$args,$kind,$uid]);
        $id = (int)$db->insert_id;
    }
    foreach ($lines as $line) {
        erp_query($db,'INSERT INTO erp_lines (company_id,doc_id,item_id,item_name,item_code,spec,unit,qty,price,amount) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$c,$id,...$line]);
    }
    return ['docs',$id,erp_number(['id'=>$id,'kind'=>$kind]).' · '.$partner['name'].' · '.number_format($subtotal+$tax).'원 저장'];
}

function erp_transition(mysqli $db,int $c,int $uid,array $p,array $policy): array
{
    $d = erp_doc_lock($db,$c,$p);
    $id = (int)$d['id'];
    $number = erp_number($d);
    $status = $d['status'];
    $kind = $d['kind'];
    $action = $p['action'];
    $today = date('Y-m-d');
    $where = [$c,$id];
    $states = [
        'submit'=>['draft'], 'approve'=>['pending'], 'reject'=>['pending'], 'convert'=>['approved'],
        'post_doc'=>['approved'], 'void'=>['draft','pending','approved','posted'], 'pay'=>['posted'], 'unpay'=>['posted'],
    ];
    erp_check(in_array($status,$states[$action],true),'현재 문서 상태에서는 처리할 수 없습니다.');
    if (in_array($action,['approve','submit','post_doc','convert'],true)) {
        erp_check((bool)erp_one($db,'SELECT id FROM erp_partners WHERE company_id=? AND id=? AND active=1',[$c,$d['partner_id']]),'사용 중지된 거래처입니다.');
        erp_check(!erp_one($db,'SELECT l.id FROM erp_lines l LEFT JOIN erp_items i ON l.company_id=i.company_id AND l.item_id=i.id
            WHERE l.company_id=? AND l.doc_id=? AND (i.id IS NULL OR i.active=0) LIMIT 1',$where),'사용 중지된 품목이 있습니다.');
    }
    switch ($action) {
        case 'submit':
            erp_query($db,"UPDATE erp_docs SET status='pending',reason='',version=version+1 WHERE company_id=? AND id=?",$where);
            $message = '승인 요청';
            break;
        case 'approve':
            erp_check($policy['allow_self'] || ((int)$d['created_by']!==$uid && !erp_participated($db,$c,$id,$uid)),'다른 승인 관리자에게 승인을 요청해 주세요.');
            erp_query($db,"UPDATE erp_docs SET status='approved',approved_by=?,approved_at=NOW(),version=version+1 WHERE company_id=? AND id=?",[$uid,...$where]);
            $message = '승인 완료';
            break;
        case 'reject':
            $reason = erp_text($p,'reason',150,true);
            erp_query($db,"UPDATE erp_docs SET status='draft',reason=?,version=version+1 WHERE company_id=? AND id=?",[$reason,...$where]);
            $message = '반려 · '.$reason;
            break;
        case 'convert':
            erp_check($kind==='quote','승인된 견적만 수주로 전환할 수 있습니다.');
            erp_open($policy,$today);
            erp_query($db,"INSERT INTO erp_docs (company_id,kind,partner_id,partner_name,doc_date,due_date,title,memo,tax_rate,subtotal,tax,total,source_id,created_by)
                SELECT company_id,'sale',partner_id,partner_name,?,GREATEST(due_date,?),title,memo,tax_rate,subtotal,tax,total,id,?
                FROM erp_docs WHERE company_id=? AND id=?",[$today,$today,$uid,...$where]);
            $id = (int)$db->insert_id;
            erp_query($db,'INSERT INTO erp_lines (company_id,doc_id,item_id,item_name,item_code,spec,unit,qty,price,amount)
                SELECT company_id,?,item_id,item_name,item_code,spec,unit,qty,price,amount FROM erp_lines WHERE company_id=? AND doc_id=? ORDER BY id',[$id,...$where]);
            erp_query($db,"UPDATE erp_docs SET status='converted',version=version+1 WHERE company_id=? AND id=?",$where);
            $message = '수주 초안 생성 · 거래 기한을 확인해 주세요.';
            break;
        case 'post_doc':
        case 'void':
            $void = $action==='void';
            if ($void) {
                erp_check((int)$d['paid']===0,'먼저 수금·지급 내역을 취소해 주세요.');
                $reason = erp_text($p,'reason',150,true);
                if ($status==='posted') erp_open($policy,$d['posted_date']);
            } else {
                erp_check($kind!=='quote' && $today >= $d['doc_date'],'수주·발주 문서의 작성일부터 입출고할 수 있습니다.');
            }
            if (!$void || $status==='posted') {
                erp_open($policy,$today);
                $items = erp_rows($db,'SELECT i.*,l.qty FROM erp_lines l JOIN erp_items i ON i.company_id=l.company_id AND i.id=l.item_id
                    WHERE l.company_id=? AND l.doc_id=? AND i.tracked=1 ORDER BY i.id FOR UPDATE',$where);
                foreach ($items as $item) {
                    $delta = $item['qty'] * ($kind==='purchase'?1:-1) * ($void?-1:1);
                    erp_move($db,$c,$uid,$item,$delta,$number.($void?' 거래 취소':($kind==='purchase'?' 입고':' 출고')),$id);
                }
            }
            if ($void) {
                erp_query($db,"UPDATE erp_docs SET status='void',reason=?,version=version+1 WHERE company_id=? AND id=?",[$reason,...$where]);
                $message = '문서 취소 · '.$reason;
            } else {
                erp_query($db,"UPDATE erp_docs SET status='posted',posted_date=?,version=version+1 WHERE company_id=? AND id=?",[$today,...$where]);
                $message = ($kind==='purchase'?'입고':'출고').' 확정 · '.number_format($d['total']).'원';
            }
            break;
        case 'pay':
        case 'unpay':
            $label = $kind==='purchase'?'지급':'수금';
            if ($action==='pay') {
                $amount = erp_num($p['amount']??0,1,1100000000000);
                erp_check($amount<=$d['total']-$d['paid'],'잔액보다 큰 금액은 처리할 수 없습니다.');
                $date = erp_date($p['pay_date']??'');
                erp_open($policy,$date);
                erp_check($date>=$d['posted_date'] && $date<=$today,'입출고 확정일부터 오늘 사이의 날짜를 선택하세요.');
                erp_query($db,'INSERT INTO erp_payments (company_id,doc_id,actor_id,amount,pay_date,memo) VALUES (?,?,?,?,?,?)',
                    [$c,$id,$uid,$amount,$date,erp_text($p,'memo',150)]);
                $message = $label.' '.number_format($amount).'원';
            } else {
                $payment = erp_one($db,'SELECT * FROM erp_payments WHERE company_id=? AND doc_id=? AND id=? AND cancelled=0 FOR UPDATE',[...$where,erp_num($p['payment_id']??0)]);
                erp_check((bool)$payment,'이 문서에 유효한 결제 내역이 없습니다.');
                erp_open($policy,$payment['pay_date']);
                $reason = erp_text($p,'reason',150,true);
                $amount = -(int)$payment['amount'];
                erp_query($db,'UPDATE erp_payments SET cancelled=1,cancel_reason=? WHERE company_id=? AND id=?',[$reason,$c,$payment['id']]);
                $message = $label.' 취소 '.number_format(-$amount).'원 · '.$reason;
            }
            erp_query($db,'UPDATE erp_docs SET paid=paid+?,version=version+1 WHERE company_id=? AND id=?',[$amount,...$where]);
            break;
    }
    return ['docs',$id,$number.' · '.$message];
}
