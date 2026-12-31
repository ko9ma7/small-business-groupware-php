<?php
session_start();
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
require_once 'smw_extensions.php';
require_once __DIR__.'/weekly_report.php';

function comment_response(int $code, string $message='', array $data=[]): never
{
    http_response_code($code);
    echo json_encode(['success'=>$code===200,'msg'=>$message]+$data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$user=smw_current_user($conn);
if (!$user) comment_response(403,'다시 로그인하세요.');
if ($_SERVER['REQUEST_METHOD']!=='POST' || !is_string($_POST['smw_csrf']??null) ||
    !hash_equals(smw_csrf_token(),$_POST['smw_csrf'])) comment_response(419,'요청이 만료되었습니다.');
$uid=(int)$user['id'];
$scope=smw_report_scope($user);
$action=$_POST['action']??'';

try {
    if ($action==='delete') {
        $id=(int)($_POST['comment_id']??0);
        $conn->query("DELETE c FROM task_comments c JOIN report_tasks r ON r.id=c.task_id
            WHERE $scope AND c.id=$id AND c.user_id=$uid");
        if ($conn->affected_rows!==1) comment_response(403,'삭제할 수 없는 코멘트입니다.');
        comment_response(200);
    }
    $raw=$_POST['task_id']??null;
    if (!in_array($action,['load','add'],true) || !is_string($raw) || !preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$raw)) {
        comment_response(400,'선택한 업무를 확인하세요.');
    }
    $ids=array_unique(array_map('intval',explode(',',$raw)));
    $in=implode(',',$ids);
    $allowed=$conn->query("SELECT COUNT(*) FROM report_tasks r WHERE $scope AND r.id IN ($in)");
    if ((int)$allowed->fetch_row()[0]!==count($ids)) comment_response(403,'열람할 수 없는 업무가 포함되어 있습니다.');
    if ($action==='add') {
        $content=$_POST['content']??'';
        if (!is_string($content) || trim($content)==='') comment_response(400,'내용을 입력하세요.');
        $stmt=$conn->prepare('INSERT INTO task_comments (task_id,user_id,content) VALUES (?,?,?)');
        $stmt->bind_param('iis',$ids[0],$uid,$content);
        $stmt->execute();
        comment_response(200);
    }
    if (!$conn->query("SHOW COLUMNS FROM task_comments LIKE 'read_by'")->num_rows) {
        $conn->query("ALTER TABLE task_comments ADD COLUMN read_by TEXT DEFAULT ''");
    }
    $conn->query("UPDATE task_comments SET read_by=CONCAT(',',TRIM(BOTH ',' FROM COALESCE(read_by,'')),',$uid,')
        WHERE task_id IN ($in) AND user_id!=$uid AND IFNULL(read_by,'') NOT LIKE '%,$uid,%'");
    $result=$conn->query("SELECT c.id,c.task_id,c.user_id,c.content,c.created_at,u.nickname,u.position
        FROM task_comments c JOIN users u ON c.user_id=u.id
        WHERE c.task_id IN ($in) ORDER BY c.created_at,c.id");
    comment_response(200,'',['data'=>$result->fetch_all(MYSQLI_ASSOC),'current_uid'=>$uid]);
} catch (Throwable $e) {
    error_log('Task comments: '.$e->getCode());
    comment_response(500,'코멘트를 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.');
}
