<?php
require_once __DIR__ . '/portal_session.php';
header('Cache-Control: private, no-store');
if (empty($_SESSION['uid'])) { header('Location: login.php'); exit; }
require_once __DIR__ . '/groupware_shell.php';
$user = smw_current_user($conn);
if (!$user) { header('Location: login.php'); exit; }
$uid = (int)$user['id'];
$peer = (int)($_GET['peer'] ?? 0);
$contacts = [];
$ready = false;
try {
    $result = $conn->query("SELECT u.id, u.nickname, u.position, u.username, MAX(d.id) AS latest
        FROM users u LEFT JOIN (
            SELECT sender_id AS peer, MAX(id) AS id FROM direct_messages WHERE recipient_id=$uid GROUP BY sender_id
            UNION ALL
            SELECT recipient_id AS peer, MAX(id) AS id FROM direct_messages WHERE sender_id=$uid GROUP BY recipient_id
        ) d ON d.peer=u.id WHERE u.id<>$uid
        GROUP BY u.id, u.nickname, u.position, u.username ORDER BY latest DESC, u.nickname, u.id");
    if ($result) {
        $contacts = array_column($result->fetch_all(MYSQLI_ASSOC), null, 'id');
        $ready = true;
    }
} catch (mysqli_sql_exception $e) {
    // Display installation guidance below without exposing SQL errors.
}
$person = $contacts[$peer] ?? null;
$filesReady = false;
if ($person) {
    try {
        // Keep private attachments out of public upload directories.
        $filesReady = $conn->query("CREATE TABLE IF NOT EXISTS direct_message_files (
            message_id BIGINT UNSIGNED PRIMARY KEY,
            filename VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_size INT UNSIGNED NOT NULL,
            payload MEDIUMBLOB NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (mysqli_sql_exception $e) {
        // Links and text remain usable when the host disallows table creation.
    }
}
?>
<!doctype html>
<html lang="ko">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>사내 메신저</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/messenger.css?v=85">
</head>
<body class="gw-body">
<?php smw_render_shell_header('messenger'); ?>
<?php if (!$ready): ?>
<main class="msg-notice"><h1>사내 메신저 연결 대기 중</h1>관리자에게 messenger.sql 설치 여부와 데이터베이스 연결 상태를 확인해 달라고 요청해 주세요.</main>
<?php else: ?>
<main id="messenger" class="<?= $person ? 'chat-open' : '' ?>" data-peer="<?= $person ? $peer : 0 ?>" data-csrf="<?= smw_h(smw_csrf_token()) ?>">
    <aside>
        <h1>사내 메신저</h1>
        <input type="search" id="search" aria-label="직원 검색" placeholder="이름, 직급, 아이디 검색">
        <nav aria-label="대화 상대">
        <?php foreach ($contacts as $id => $contact): ?>
            <a href="messenger.php?peer=<?= $id ?>" data-id="<?= $id ?>" <?= $id === $peer ? 'aria-current="page"' : '' ?>>
                <span><strong><?= smw_h($contact['nickname']) ?></strong> <?= smw_h($contact['position']) ?><small>@<?= smw_h($contact['username']) ?></small></span>
                <b hidden></b>
            </a>
        <?php endforeach; ?>
        <p id="empty" <?= $contacts ? 'hidden' : '' ?>><?= $contacts ? '검색 결과가 없습니다.' : '다른 직원이 아직 없습니다.' ?></p>
        </nav>
    </aside>
    <section aria-label="1대1 대화">
    <?php if ($person): ?>
        <header><a href="messenger.php" aria-label="직원 목록으로 돌아가기">← 목록</a><span><strong><?= smw_h($person['nickname']) ?> <?= smw_h($person['position']) ?></strong> @<?= smw_h($person['username']) ?></span><button type="button" id="msgFind" aria-haspopup="dialog">대화 검색</button></header>
        <div id="thread" tabindex="0" aria-label="메시지 내역">
            <button id="older" hidden>이전 메시지 보기</button>
            <p id="welcome" hidden>첫 메시지를 보내 보세요.</p>
            <div id="messages" role="log" aria-label="대화 내용"></div>
        </div>
        <button id="bottom" hidden>새 메시지 보기 ↓</button>
        <form id="compose">
            <?php if ($filesReady): ?>
            <div id="selectedFile" role="status" hidden>
                <span></span><button type="button" aria-label="첨부 취소">취소</button>
            </div>
            <input id="attachment" type="file" accept="<?= smw_h(implode(',', array_map(fn($ext) => '.'.$ext, array_keys(smw_upload_rules('attachment')['extensions'])))) ?>" hidden>
            <button type="button" id="attach" aria-label="파일 첨부" title="파일 첨부">첨부</button>
            <?php endif; ?>
            <textarea maxlength="2000" rows="2" aria-label="보낼 메시지" aria-describedby="composeHelp" placeholder="메시지 또는 OneDrive 링크"></textarea>
            <button type="submit">전송</button>
            <small id="composeHelp"><?= $filesReady ? '사진·문서 1개, 최대 2MB · 큰 파일은 OneDrive 링크로 공유하세요.' : '현재 파일 첨부가 제한됩니다. OneDrive 링크를 이용하세요.' ?> <span>Ctrl+Enter로 전송</span></small>
        </form>
        <dialog id="msgArchive" aria-labelledby="msgTitle">
            <div class="msg-title">
                <h2 id="msgTitle"><?= smw_h($person['nickname']) ?>님과의 대화</h2>
                <button type="button" id="msgClose">닫기</button>
            </div>
            <form id="msgQuery" role="search">
                <select aria-label="검색 범위" name="kind">
                    <option value="all">전체</option>
                    <option value="links">링크</option>
                    <?php if ($filesReady): ?><option value="files">첨부파일</option><?php endif; ?>
                </select>
                <input name="term" type="search" placeholder="<?= $filesReady ? '메시지 또는 파일명' : '메시지 검색' ?>" aria-label="대화 검색어" maxlength="100" autocomplete="off" autofocus>
                <button type="submit">검색</button>
            </form>
            <p id="msgSummary" role="status"></p>
            <div id="msgResults" tabindex="0" role="region" aria-label="검색 결과">
                <div id="msgHits"></div>
                <button type="button" id="msgMore" hidden>이전 결과 더 보기</button>
            </div>
        </dialog>
    <?php else: ?>
        <p class="msg-intro"><?= $peer ? '대화 상대를 찾을 수 없습니다.' : '직원을 선택해 1대1 대화를 시작하세요.' ?></p>
    <?php endif; ?>
    </section>
    <div id="status" role="alert"></div>
</main>
<script src="assets/messenger.js?v=85"></script>
<?php endif; ?>
</body>
</html>
