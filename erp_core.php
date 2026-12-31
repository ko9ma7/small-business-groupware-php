<?php
function erp_kinds(): array { return ['quote'=>'견적', 'sale'=>'수주', 'purchase'=>'발주']; }
function erp_statuses(): array
{
    return ['draft'=>'작성 중','pending'=>'승인 대기','approved'=>'승인 완료','converted'=>'수주 전환','posted'=>'거래 확정','void'=>'취소'];
}
function erp_roles(): array { return ['none'=>'접근 없음','view'=>'조회','write'=>'실무','manage'=>'승인 관리자','admin'=>'포털 관리자']; }

function erp_query(mysqli $db, string $sql, array $args = []): mysqli_result|bool
{
    if (!$args) return $db->query($sql);
    $stmt = $db->prepare($sql);
    $stmt->bind_param(str_repeat('s', count($args)), ...$args);
    $stmt->execute();
    return $stmt->field_count ? $stmt->get_result() : true;
}

function erp_rows(mysqli $db, string $sql, array $args = []): array
{
    return erp_query($db, $sql, $args)->fetch_all(MYSQLI_ASSOC);
}

function erp_one(mysqli $db, string $sql, array $args = []): ?array
{
    return erp_query($db, $sql, $args)->fetch_assoc();
}

function erp_check(bool $ok, string $message = '입력한 값을 확인해 주세요.'): void
{
    if (!$ok) throw new DomainException($message);
}

function erp_num($raw, int $min = 1, int $max = 4294967295): int
{
    erp_check(is_string($raw) || is_int($raw));
    erp_check(preg_match('/^[+-]?[0-9]{1,15}$/D', (string)$raw) === 1, '수량과 금액은 정수로 입력해 주세요.');
    $n = (int)$raw;
    erp_check($n >= $min && $n <= $max, '수량, 금액 또는 선택 항목의 허용 범위를 확인해 주세요.');
    return $n;
}

function erp_text(array $p, string $key, int $limit, bool $required = false): string
{
    $s = $p[$key] ?? '';
    erp_check(is_string($s));
    $s = trim($s);
    erp_check((!$required || $s !== '') && mb_strlen($s, 'UTF-8') <= $limit, "필수 항목과 글자 수({$limit}자 이내)를 확인해 주세요.");
    return $s;
}

function erp_date($s): string
{
    erp_check(is_string($s) && preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $s) &&
        checkdate((int)substr($s,5,2), (int)substr($s,8), (int)$s), '날짜를 확인해 주세요.');
    return $s;
}

function erp_version(array $row, array $p): void
{
    erp_check((int)$row['version'] === erp_num($p['version'] ?? 0, 0), '다른 변경이 먼저 저장되었습니다. 새로고침 후 변경 내용을 확인해 주세요.');
}

function erp_policy(mysqli $db, int $cid): array
{
    return erp_one($db, 'SELECT * FROM erp_policy WHERE company_id=?', [$cid])
        ?? ['allow_self'=>0, 'closed_until'=>null, 'version'=>0];
}

function erp_open(array $policy, string $date): void
{
    erp_check($date > (string)$policy['closed_until'], '마감한 기간의 거래입니다. 관리자에게 마감일을 확인해 주세요.');
}

function erp_companies(mysqli $db, array $user): array
{
    if ((int)$user['is_admin'] === 1) {
        $rows = erp_rows($db, "SELECT id,name,code,'admin' AS access_level FROM companies WHERE is_active=1 ORDER BY sort_order,name,id");
    } else {
        $rows = erp_rows($db, "SELECT c.id,c.name,c.code,r.access_level FROM companies c
            JOIN user_org_assignments a ON a.company_id=c.id
            JOIN erp_roles r ON r.company_id=c.id AND r.user_id=a.user_id
            WHERE c.is_active=1 AND a.user_id=? AND r.access_level IN ('view','write','manage')
            ORDER BY a.is_primary DESC,c.sort_order,c.name,c.id", [$user['id']]);
    }
    return array_column($rows, null, 'id');
}

// A portal administrator must be able to open ERP for its first-time setup.
function erp_menu_access(mysqli $db, int $uid, bool $admin): bool
{
    if ($uid < 1) return false;
    if ($admin) return true;
    try {
        // During initial setup the portal may have no ERP tables yet.
        if (!$db->query("SHOW TABLES LIKE 'erp_events'")->num_rows) return false;
        return (bool)erp_companies($db,['id'=>$uid,'is_admin'=>0]);
    } catch (mysqli_sql_exception $e) {
        error_log('ERP menu #'.$e->getCode());
        return false;
    }
}

function erp_number(array $d): string
{
    return ['quote'=>'Q','sale'=>'S','purchase'=>'P'][$d['kind']].'-'.str_pad($d['id'],6,'0',STR_PAD_LEFT);
}

function erp_load(mysqli $db, array $v, array $get): array
{
    $c = (int)$v['company']['id'];
    $tab = $v['tab'];
    $v['policy'] = erp_policy($db, $c);
    if ($tab === 'monitor') {
        require_once __DIR__.'/erp_monitor.php';
        $v['monitor'] = erp_monitor_load($db,$v,$get);
        return $v;
    }
    if ($tab === 'review') erp_check($v['manage'],'월 마감 검토는 승인 관리자만 열 수 있습니다.');
    if ($tab === 'access') {
        erp_check($v['admin'], '권한 설정은 포털 관리자 전용입니다.');
        $v['users'] = erp_rows($db, "SELECT u.id,u.username,u.nickname,u.position,u.is_admin,
            (a.user_id IS NOT NULL) AS assigned, COALESCE(r.access_level,'none') AS role
            FROM users u LEFT JOIN user_org_assignments a ON a.user_id=u.id AND a.company_id=?
            LEFT JOIN erp_roles r ON r.user_id=u.id AND r.company_id=?
            ORDER BY u.is_admin DESC,assigned DESC,u.nickname,u.id", [$c,$c]);
        return $v;
    }
    if ($tab === 'history') {
        erp_check($v['manage'], '승인 관리자만 이력을 조회할 수 있습니다.');
        $v['events'] = erp_rows($db,'SELECT * FROM erp_events WHERE company_id=? ORDER BY id DESC LIMIT 500',[$c]);
        return $v;
    }
    $v['partners'] = array_column(erp_rows($db,'SELECT * FROM erp_partners WHERE company_id=? ORDER BY name,id',[$c]), null, 'id');
    $v['items'] = array_column(erp_rows($db,'SELECT i.*,
        EXISTS(SELECT 1 FROM erp_moves m WHERE m.company_id=i.company_id AND m.item_id=i.id) AS has_moves,
        EXISTS(SELECT 1 FROM erp_lines l WHERE l.company_id=i.company_id AND l.item_id=i.id) AS has_lines
        FROM erp_items i WHERE i.company_id=? ORDER BY i.name,i.id',[$c]), null, 'id');
    if (in_array($tab,['stock','home'],true)) {
        $v['planned'] = erp_rows($db,"SELECT l.item_id,l.qty,d.id,d.kind,d.due_date,d.partner_name,d.status
            FROM erp_docs d JOIN erp_lines l ON d.id=l.doc_id AND l.company_id=d.company_id
            WHERE d.company_id=? AND ((d.status='approved' AND d.kind IN ('sale','purchase'))
            OR (d.status IN ('draft','pending') AND d.kind='purchase')) ORDER BY d.due_date,d.id",[$c]);
    }
    if ($tab === 'week') $v['week_date']=erp_date($get['date']??$v['today']);
    if ($tab === 'home' || $tab === 'week') {
        $v['participated'] = array_flip(array_column(erp_rows($db,"SELECT DISTINCT target_id FROM erp_events
            WHERE company_id=? AND actor_id=? AND action IN ('save_doc','submit','convert')",[$c,$v['uid']]),'target_id'));
        if ($tab==='home' && $v['admin']) {
            $v['grants'] = erp_one($db,"SELECT COUNT(*) AS members,COUNT(r.user_id) AS granted,
                SUM(CASE WHEN r.access_level='manage' THEN 1 ELSE 0 END) AS managers
                FROM user_org_assignments a JOIN users u ON u.id=a.user_id AND u.is_admin=0
                LEFT JOIN erp_roles r ON a.company_id=r.company_id AND a.user_id=r.user_id
                WHERE a.company_id=?",[$c]);
        }
    }
    if ($tab === 'stock') {
        $item = empty($get['item_id']) ? 0 : erp_num($get['item_id']);
        $v['moves'] = erp_rows($db, "SELECT m.*,COALESCE(u.nickname,'탈퇴 계정') AS actor FROM erp_moves m
            LEFT JOIN users u ON u.id=m.actor_id WHERE m.company_id=? AND (?=0 OR m.item_id=?) ORDER BY m.id DESC LIMIT 500",[$c,$item,$item]);
    }
    if (in_array($tab,['home','balances','docs','review','week'],true)) {
        $docs = erp_rows($db, "SELECT d.*,COALESCE(u.nickname,'탈퇴 계정') AS creator,a.nickname AS approver
            FROM erp_docs d LEFT JOIN users u ON u.id=d.created_by LEFT JOIN users a ON a.id=d.approved_by
            WHERE d.company_id=? ORDER BY d.id DESC",[$c]);
        $v['docs'] = [];
        foreach ($docs as $doc) {
            $doc['number'] = erp_number($doc);
            $v['docs'][$doc['id']] = $doc;
        }
    }
    if (in_array($tab, ['balances','review'],true)) {
        $month = erp_text($get,'month',7) ?: substr($v['today'],0,7);
        erp_check((bool)preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$month),'조회 월을 확인해 주세요.');
        $v['month'] = $month;
        $v['cash'] = erp_rows($db,"SELECT p.*,COALESCE(u.nickname,'탈퇴 계정') AS actor FROM erp_payments p
            LEFT JOIN users u ON u.id=p.actor_id WHERE p.company_id=? AND p.pay_date BETWEEN ? AND ?
            ORDER BY p.pay_date DESC,p.id DESC",[$c,$month.'-01',date('Y-m-t',strtotime($month.'-01'))]);
    }
    if ($tab === 'docs') {
        $id = erp_num($get['id'] ?? $get['edit'] ?? $get['copy'] ?? 0,0);
        $v['lines'] = $v['payments'] = [];
        if ($id) {
            erp_check(isset($v['docs'][$id]), '이 사업자에서 찾을 수 없는 전표입니다.');
            $v['docs'][$id]['participated'] = erp_participated($db,$c,$id,$v['uid']);
            $v['lines'] = erp_rows($db, 'SELECT * FROM erp_lines WHERE company_id=? AND doc_id=? ORDER BY id',[$c,$id]);
            $v['payments'] = erp_rows($db, "SELECT p.*,COALESCE(u.nickname,'탈퇴 계정') AS actor FROM erp_payments p
                LEFT JOIN users u ON u.id=p.actor_id WHERE p.company_id=? AND p.doc_id=? ORDER BY p.id DESC",[$c,$id]);
        }
    }
    return $v;
}

function erp_participated(mysqli $db,int $c,int $id,int $uid): bool
{
    return (bool)erp_one($db,"SELECT id FROM erp_events WHERE company_id=? AND target_id=? AND actor_id=?
        AND action IN ('save_doc','submit','convert') LIMIT 1",[$c,$id,$uid]);
}

// A single aggregate for the dashboard and the administrator's multi-company view.
function erp_overview(mysqli $db, int $uid, string $today): array
{
    $month = substr($today,0,7).'-01';
    $next = date('Y-m-d',strtotime($month.' +1 month'));
    return erp_rows($db,"SELECT c.id,c.name,c.code,
        SUM(CASE WHEN d.status='posted' AND d.kind='sale' AND d.posted_date>=? AND d.posted_date<? THEN d.total ELSE 0 END) AS sale,
        SUM(CASE WHEN d.status='posted' AND d.kind='purchase' AND d.posted_date>=? AND d.posted_date<? THEN d.total ELSE 0 END) AS purchase,
        SUM(CASE WHEN d.status='posted' AND d.kind='sale' THEN d.total-d.paid ELSE 0 END) AS receivable,
        SUM(CASE WHEN d.status='posted' AND d.kind='purchase' THEN d.total-d.paid ELSE 0 END) AS payable,
        COUNT(CASE WHEN d.status='pending' THEN 1 END) AS pending,
        COUNT(CASE WHEN d.status='approved' THEN 1 END) AS ready
        FROM companies c JOIN users u ON u.id=?
        LEFT JOIN user_org_assignments a ON a.company_id=c.id AND a.user_id=u.id
        LEFT JOIN erp_roles r ON r.company_id=c.id AND r.user_id=a.user_id
        LEFT JOIN erp_docs d ON d.company_id=c.id
        WHERE c.is_active=1 AND (u.is_admin=1 OR r.access_level IN ('manage','write','view'))
        GROUP BY c.id,c.name,c.code,c.sort_order ORDER BY c.sort_order,c.name,c.id",[$month,$next,$month,$next,$uid]);
}
