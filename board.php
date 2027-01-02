<?php
// 파일명: /smw/board.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'groupware_shell.php';
$portal_identity = smw_portal_identity($conn);

$uid = (int)$_SESSION['uid'];
$my_position = '사원';
$is_admin = false;

$u_res = $conn->query("SELECT position, is_admin FROM users WHERE id = $uid");
if ($u_res && $u_res->num_rows > 0) {
    $u_info = $u_res->fetch_assoc();
    $my_position = $u_info['position'] ?? '사원';
    $is_admin = ($u_info['is_admin'] == 1 || $my_position === '사장');
}

$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$categories = ['all' => '전체', '자료공유' => '자료공유', '양식공유' => '양식공유', '질문답변' => '질문답변'];
$category = $_GET['category'] ?? 'all';
if (!is_string($category) || !isset($categories[$category])) $category = 'all';

// 글 작성 및 수정 (HTML 코드로 통째로 저장하여 양식 완벽 보존)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_post'])) {
    smw_verify_csrf();
    $board_type = $conn->real_escape_string($_POST['board_type']);
    $title = $conn->real_escape_string($_POST['title']);
    $content = $conn->real_escape_string($_POST['content']); // 에디터의 HTML 데이터
    $post_id = !empty($_POST['post_id']) ? (int)$_POST['post_id'] : 0;

    if ($post_id > 0) {
        // 관리자이거나 본인이면 수정 통과
        $auth_check = $is_admin ? "" : "AND author_id=$uid";
        $conn->query("UPDATE boards SET board_type='$board_type', title='$title', content='$content' WHERE id=$post_id $auth_check");
        echo "<script>alert('게시글이 성공적으로 수정되었습니다.'); location.href='board.php?action=view&id=$post_id';</script>"; exit;
    } else {
        $conn->query("INSERT INTO boards (board_type, title, content, author_id) VALUES ('$board_type', '$title', '$content', $uid)");
        echo "<script>alert('새 게시글이 등록되었습니다.'); location.href='board.php';</script>"; exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_post'])) {
    smw_verify_csrf();
    $del_id = (int)($_POST['post_id'] ?? 0);
    if ($is_admin) {
        $conn->query("DELETE FROM boards WHERE id=$del_id");
    } else {
        $conn->query("DELETE FROM boards WHERE id=$del_id AND author_id=$uid");
    }
    echo "<script>alert('삭제되었습니다.'); location.href='board.php';</script>"; exit;
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>사내 게시판 - <?= smw_h($portal_identity['name']) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<?php if($action !== 'list'): ?><link rel="stylesheet" href="https://uicdn.toast.com/editor/latest/toastui-editor.min.css"><?php endif; ?>
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/legacy-pages.css?v=84">
</head>
<body class="gw-body">

    <?php smw_render_shell_header('board', '사내 통합 게시판', (bool)($u_info['is_admin'] ?? false)); ?>

    <main class="gw-page legacy-page">
        <?php if($action === 'list'): ?>
        <header class="gw-page-head">
            <h1>사내 게시판</h1>
            <a href="?action=write" class="gw-btn gw-primary"><i class="fa-solid fa-pen" aria-hidden="true"></i> 글쓰기</a>
        </header>
        <section class="legacy-panel" aria-label="게시글 목록">
            <nav class="board-categories gw-tabs" aria-label="게시글 분류">
                <?php foreach ($categories as $key => $label): ?>
                <a href="?category=<?= $key ?>"<?= $category === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <table class="legacy-table board-table">
                <thead><tr><th scope="col">번호</th><th scope="col">분류</th><th scope="col">제목</th><th scope="col">작성자</th><th scope="col">작성일</th></tr></thead>
                <tbody>
                    <?php
                    $cat_sql = $category === 'all' ? "" : "WHERE b.board_type = '$category'";
                    $list_res = $conn->query("SELECT b.*, u.nickname, u.position FROM boards b JOIN users u ON b.author_id = u.id $cat_sql ORDER BY b.id DESC");
                    if(!$list_res || $list_res->num_rows == 0): ?>
                        <tr><td colspan="5" class="legacy-empty">등록된 게시글이 없습니다.</td></tr>
                    <?php else: while($row = $list_res->fetch_assoc()): ?>
                        <tr class="board-row" onclick="if (!event.target.closest('a')) location.href='?action=view&id=<?= (int)$row['id'] ?>'">
                            <td><?= (int)$row['id'] ?></td>
                            <td><span class="legacy-tag"><?= smw_h($row['board_type']) ?></span></td>
                            <td><a href="?action=view&id=<?= (int)$row['id'] ?>"><?= smw_h($row['title']) ?></a></td>
                            <td><?= smw_h($row['nickname']) ?> <small><?= smw_h($row['position']) ?></small></td>
                            <td><?= substr($row['created_at'], 0, 10) ?></td>
                        </tr>
                    <?php endwhile; endif; ?>
                </tbody>
            </table>
        </section>

        <?php elseif($action === 'view' && isset($_GET['id'])): 
            $view_id = (int)$_GET['id'];
            $post_res = $conn->query("SELECT b.*, u.nickname, u.position FROM boards b JOIN users u ON b.author_id = u.id WHERE b.id = $view_id");
            if(!$post_res || $post_res->num_rows == 0) die("<script>alert('삭제되었거나 없는 글입니다.'); location.href='board.php';</script>");
            $post = $post_res->fetch_assoc();
            $is_author = ($post['author_id'] == $uid || $is_admin);
        ?>
        <header class="gw-page-head">
            <h1>사내 게시판</h1>
            <a href="board.php" class="gw-btn">목록으로</a>
        </header>
        <article class="legacy-panel legacy-pad">
            <span class="legacy-tag"><?= smw_h($post['board_type']) ?></span>
            <h2 class="board-title"><?= smw_h($post['title']) ?></h2>
            <p class="legacy-note"><?= smw_h($post['nickname']) ?> <?= smw_h($post['position']) ?> · <?= smw_h(substr($post['created_at'], 0, 10)) ?></p>
            <div class="board-content toastui-editor-contents">
                <?= $post['content'] ?>
            </div>
            <?php if($is_author): ?>
            <div class="legacy-actions">
                <form method="POST" onsubmit="return confirm('정말로 이 글을 삭제하시겠습니까?')">
                    <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                    <input type="hidden" name="delete_post" value="1">
                    <input type="hidden" name="post_id" value="<?= $post['id'] ?>">
                    <button type="submit" class="gw-btn gw-danger">삭제</button>
                </form>
                <a href="?action=write&id=<?= $post['id'] ?>" class="gw-btn gw-primary">수정</a>
            </div>
            <?php endif; ?>
        </article>

        <?php elseif($action === 'write'): 
            $edit_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
            $edit_data = ['board_type'=>'자료공유', 'title'=>'', 'content'=>''];
            if($edit_id > 0) {
                // 관리자면 본인 글 아니어도 수정 정보를 불러옴
                $auth_check = $is_admin ? "" : "AND author_id = $uid";
                $e_res = $conn->query("SELECT * FROM boards WHERE id = $edit_id $auth_check");
                if($e_res && $e_res->num_rows > 0) $edit_data = $e_res->fetch_assoc();
            }
        ?>
        <header class="gw-page-head">
            <h1><?= $edit_id > 0 ? '게시글 수정' : '새 게시글 작성' ?></h1>
            <a href="board.php" class="gw-btn">목록으로</a>
        </header>
        <form method="POST" id="postForm" class="legacy-panel legacy-pad">
            <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
            <input type="hidden" name="submit_post" value="1">
            <input type="hidden" name="post_id" value="<?= $edit_id ?>">
            <div class="legacy-fields board-fields">
                <div>
                    <label for="board_type">분류</label>
                    <select id="board_type" name="board_type">
                        <?php foreach (['자료공유', '양식공유', '질문답변'] as $type): ?>
                        <option value="<?= $type ?>" <?= $edit_data['board_type']===$type?'selected':'' ?>><?= $type ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="post_title">제목</label>
                    <input id="post_title" type="text" name="title" value="<?= smw_h($edit_data['title']) ?>" required>
                </div>
            </div>
            <div class="board-editor">
                <div id="editor" aria-label="게시글 내용"></div>
                <p id="editor_help" class="legacy-note" hidden>이미지를 붙여넣으면 자동으로 업로드됩니다.</p>
                <div id="source_editor" class="legacy-fields">
                    <label for="real_content">내용 (HTML 원문)</label>
                    <textarea name="content" id="real_content" rows="14"><?= smw_h($edit_data['content'] ?? '') ?></textarea>
                </div>
            </div>
            <div class="legacy-actions">
                <button type="button" onclick="history.back()" class="gw-btn">취소</button>
                <button type="submit" class="gw-btn gw-primary">저장</button>
            </div>
        </form>

        <script src="https://uicdn.toast.com/editor/latest/toastui-editor-all.min.js"></script>
        <script>
        if (window.toastui && window.toastui.Editor) {
            const source = document.getElementById('real_content');
            const editor = new toastui.Editor({
                el: document.querySelector('#editor'),
                height: '500px',
                initialEditType: 'wysiwyg', // ★ 기본 모드를 '일반 글쓰기(WYSIWYG)'로 고정
                previewStyle: 'vertical',
                hooks: {
                    // ★ 이미지 복사+붙여넣기 자동 WebP 서버 저장 로직
                    addImageBlobHook: async (blob, callback) => {
                        const fd = new FormData();
                        fd.append('file', blob);
                        fd.append('smw_csrf', <?= json_encode(smw_csrf_token()) ?>);
                        try {
                            const res = await fetch('upload_image.php?source=board', {method:'POST', body:fd}).then(r=>r.json());
                            if(res.success) {
                                callback(res.url, 'Image'); // 에디터 창에 서버 이미지 주소 반환
                            } else {
                                alert(res.message);
                            }
                        } catch(e) { alert('이미지 업로드 서버 통신 실패'); }
                    }
                }
            });
            
            editor.setHTML(source.value);
            document.getElementById('source_editor').hidden = true;
            document.getElementById('editor_help').hidden = false;
            document.getElementById('postForm').addEventListener('submit', function() {
                source.value = editor.getHTML();
            });
        }
        </script>
        <?php endif; ?>
    </main>
</body>
</html>
