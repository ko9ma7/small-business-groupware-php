<?php
ini_set('display_errors','0');
header('Cache-Control: private, no-store, max-age=0');
set_exception_handler(static function (Throwable $error): void {
    error_log('SMW login: ' . get_class($error) . ' #' . $error->getCode() . ' in ' . basename($error->getFile()) . ':' . $error->getLine());
    header('Content-Type: text/html; charset=utf-8');
    echo '<html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>로그인 연결 확인</title>',
        '<h1>로그인 화면을 준비하지 못했습니다.</h1><p>잠시 후 다시 시도하세요. 계속되면 관리자에게 포털 파일 전송 상태와 DB 연결 확인을 요청하세요.</p>',
        '<a href="login.php">로그인 다시 열기</a></html>';
});
require_once __DIR__ . '/portal_session.php';
if (isset($_SESSION['uid'])) { header("Location: index.php"); exit; }
require __DIR__ . '/db_conn.php';
require_once __DIR__ . '/smw_extensions.php';

$mode = ($_GET['mode'] ?? '') === 'register' ? 'register' : 'login';
$msg = $_SESSION['request_expired'] ?? '';
unset($_SESSION['request_expired']);
$created = false;
$id = '';
$site_settings = smw_site_settings($conn);
$user_count_result = $conn->query("SELECT COUNT(*) AS total FROM users");
if (!$user_count_result) throw new RuntimeException('Account lookup failed');
$user_count = (int)$user_count_result->fetch_assoc()['total'];
$registration_enabled = $user_count === 0 || $site_settings['registration_enabled'] === '1';
if ($mode === 'register' && !$registration_enabled) {
    $mode = 'login';
    $msg = '현재 신규 회원가입이 중지되어 있습니다. 관리자에게 계정 등록을 요청해 주세요.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id = is_string($_POST['username'] ?? null) ? mb_substr(trim($_POST['username']), 0, 80, 'UTF-8') : '';
    $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (!smw_valid_csrf()) {
        // Never replay an expired login or signup. The form below supplies a current token.
        $msg = isset($_COOKIE[session_name()])
            ? '이 화면의 유효 시간이 지났습니다. 비밀번호를 다시 입력해 주세요.'
            : '로그인 연결이 만료되었습니다. 쿠키를 허용하고 비밀번호를 다시 입력해 주세요.';
    } elseif ($action === 'login') {
        $ipHash = smw_client_ip_hash();
        $limit = smw_login_throttle($conn, $id, $ipHash);
        if ($limit['locked']) {
            $minutes = max(1, (int)ceil($limit['retry_after'] / 60));
            $msg = "로그인 시도가 많아 잠시 보호 중입니다. 약 {$minutes}분 후 다시 시도해 주세요.";
        } else {
            $stmt = $conn->prepare("SELECT * FROM users WHERE username=? LIMIT 1");
            $stmt->bind_param('s', $id);
            $stmt->execute();
            $res = $stmt->get_result();
            $user = $res && $res->num_rows > 0 ? $res->fetch_assoc() : null;
            $validPassword = $user
                ? password_verify($pw, $user['password'])
                : password_verify($pw, '$2y$10$CwTycUXWue0Thq9StjUM0uJ8LmjiI61unXHSzKItSLvCAEhX7WwYu');
            $stmt->close();
            if ($user && $validPassword) {
                smw_record_login_attempt($conn, $id, $ipHash, true);
                if (!session_regenerate_id(true)) throw new RuntimeException('Session refresh failed');
                unset($_SESSION['smw_csrf']);
                $_SESSION['uid'] = $user['id'];
                $_SESSION['admin'] = $user['is_admin'];
                smw_audit_log($conn, 'login.success', 'user', (int)$user['id'], '사용자가 로그인했습니다.', (int)$user['id']);
                header("Location: index.php"); exit;
            }
            smw_record_login_attempt($conn, $id, $ipHash, false);
            $msg = "아이디 또는 비밀번호를 확인해 주세요.";
        }
    } elseif ($action === 'register') {
        if (!$registration_enabled) {
            $msg = '현재 신규 회원가입이 중지되어 있습니다.';
            $mode = 'login';
        } else {
            $mode = 'register';
            $nickname = mb_substr(trim((string)($_POST['nickname'] ?? '')), 0, 100, 'UTF-8');
            $phone = mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 30, 'UTF-8');
            $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 190, 'UTF-8');
            $birth_type = in_array($_POST['birth_type'] ?? '', ['solar', 'lunar'], true) ? (string)$_POST['birth_type'] : 'solar';
            $birth_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['birth_date'] ?? ''))
                ? (string)$_POST['birth_date']
                : null;
            $passwordError = smw_password_error($pw);

            if ($id === '' || $nickname === '') {
                $msg = "아이디와 이름을 입력해 주세요.";
            } elseif ($passwordError !== '') {
                $msg = $passwordError;
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $msg = "이메일 주소 형식을 확인해 주세요.";
            } else {
                $checkStmt = $conn->prepare("SELECT id FROM users WHERE username=?");
                $checkStmt->bind_param('s', $id);
                $checkStmt->execute();
                $check = $checkStmt->get_result();
                $alreadyExists = $check && $check->num_rows > 0;
                $checkStmt->close();
                if ($alreadyExists) {
                    $msg = "이미 존재하는 아이디입니다.";
                } else {
                    $hashed_pw = password_hash($pw, PASSWORD_DEFAULT);
                    $default_position = $user_count === 0 ? '사장' : '사원';
                    $default_admin = $user_count === 0 ? 1 : 0;
                    $insertStmt = $conn->prepare(
                        "INSERT INTO users (username, password, nickname, position, phone, email, birth_type, birth_date, is_admin)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $insertStmt->bind_param(
                        'ssssssssi',
                        $id,
                        $hashed_pw,
                        $nickname,
                        $default_position,
                        $phone,
                        $email,
                        $birth_type,
                        $birth_date,
                        $default_admin
                    );
                    if ($insertStmt->execute()) {
                        $created = true;
                        $newUserId = (int)$insertStmt->insert_id;
                        smw_audit_log($conn, 'user.register', 'user', $newUserId, '새 사용자 계정이 생성되었습니다.', $newUserId);
                        $msg = $default_admin === 1
                            ? "첫 관리자 계정이 생성되었습니다. 로그인 후 회사와 그룹웨어 설정을 완료해 주세요."
                            : "회원가입이 완료되었습니다. 바로 로그인할 수 있습니다.";
                        $mode = 'login';
                    } else {
                        $msg = "회원가입 처리 중 오류가 발생했습니다.";
                    }
                    $insertStmt->close();
                }
            }
        }
    }
}
$portal_identity = smw_portal_identity($conn);
$register = $mode === 'register';
$caption = $register ? '회원가입' : '로그인';
$fieldPrefix = $register ? 'register' : 'login';
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= smw_h($portal_identity['name']) ?> · <?= $caption ?></title>
    <link rel="stylesheet" href="assets/login.css?v=85">
    <script defer src="assets/login.js?v=85"></script>
</head>
<body>
<main class="auth<?= $register ? ' register' : '' ?>">
    <header>
        <svg width="36" height="36" viewBox="0 0 30 30" aria-hidden="true">
            <path fill="#2f75c9" d="M1 3h12v10H1zM17 3h12v6H17z"/>
            <path fill="#15283d" d="M1 17h12v10H1zM17 13h12v14H17z"/>
        </svg>
        <div>
            <strong><?= smw_h($portal_identity['name']) ?></strong>
            <span><?= smw_h($portal_identity['companies']) ?></span>
        </div>
    </header>
    <h1><?= $caption ?></h1>
    <?php if ($msg !== ''): ?>
        <p id="authFeedback" role="<?= $created ? 'status' : 'alert' ?>"><?= smw_h($msg) ?></p>
    <?php endif; ?>
    <form method="POST" action="login.php<?= $register ? '?mode=register' : '' ?>">
        <input type="hidden" name="action" value="<?= $mode ?>">
        <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
        <label for="<?= $fieldPrefix ?>_username">아이디</label>
        <input id="<?= $fieldPrefix ?>_username" type="text" name="username" autocomplete="username"
               autocapitalize="none" spellcheck="false" value="<?= smw_h($id) ?>" maxlength="80" required>
        <label for="<?= $fieldPrefix ?>_password">비밀번호</label>
        <div class="password">
            <input id="<?= $fieldPrefix ?>_password" type="password" name="password"
                   autocomplete="<?= $register ? 'new-password' : 'current-password' ?>"
                   <?= $register ? 'minlength="8" aria-describedby="password_help caps"' : 'aria-describedby="caps"' ?> required>
            <button type="button" id="showPassword" aria-controls="<?= $fieldPrefix ?>_password" aria-pressed="false" hidden>보기</button>
        </div>
        <small id="caps" role="status" hidden>Caps Lock이 켜져 있습니다.</small>
        <?php if ($register): ?>
            <small id="password_help">영문과 숫자를 모두 포함해 8자 이상 입력하세요.</small>
            <label for="nickname">이름</label>
            <input id="nickname" name="nickname" autocomplete="name" required maxlength="100" value="<?= smw_h($nickname ?? '') ?>">
            <details <?= !empty($phone) || !empty($email) || !empty($birth_date) ? 'open' : '' ?>>
                <summary>연락처와 생일 입력 <span>선택</span></summary>
                <label for="phone">휴대전화</label>
                <input id="phone" type="tel" name="phone" autocomplete="tel" maxlength="30" value="<?= smw_h($phone ?? '') ?>">
                <label for="email">이메일</label>
                <input id="email" type="email" name="email" autocomplete="email" maxlength="190" value="<?= smw_h($email ?? '') ?>">
                <div class="birth">
                    <div><label for="birth_type">생일 구분</label>
                        <select id="birth_type" name="birth_type"><option value="solar">양력</option>
                            <option value="lunar" <?= ($birth_type ?? '') === 'lunar' ? 'selected' : '' ?>>음력</option>
                        </select>
                    </div>
                    <div><label for="birth_date">생년월일</label>
                        <input id="birth_date" type="date" name="birth_date" value="<?= smw_h($birth_date ?? '') ?>">
                    </div>
                </div>
            </details>
            <small><?= $user_count === 0 ? '처음 가입한 계정이 포털 관리자가 됩니다.' : '가입 후 관리자가 소속과 업무 권한을 설정합니다.' ?></small>
        <?php endif; ?>
        <button type="submit"><?= $register ? '계정 만들기' : '로그인' ?></button>
    </form>
    <footer>
        <?php if ($register): ?>
            <a href="login.php">로그인으로 돌아가기</a>
        <?php elseif ($registration_enabled): ?>
            <a href="login.php?mode=register">회원가입</a>
        <?php else: ?>
            계정이 필요하면 포털 관리자에게 요청하세요.
        <?php endif; ?>
    </footer>
    <p class="version">업무 포털 v8.5<?= defined('SMW_SHARED') ? ' · 운영 DB 공유' : '' ?></p>
</main>
</body>
</html>
