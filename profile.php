<?php
// 파일명: /smw/profile.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0); ini_set('display_errors', 0);
include 'db_conn.php';

if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'groupware_shell.php';
$uid = (int)$_SESSION['uid'];

// 정보 수정 처리
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    smw_verify_csrf();
    $phone = $conn->real_escape_string($_POST['phone']);
    $email = $conn->real_escape_string($_POST['email']);
    $birth_type = $conn->real_escape_string($_POST['birth_type']);
    $birth_date = !empty($_POST['birth_date']) ? "'" . $conn->real_escape_string($_POST['birth_date']) . "'" : "NULL";

    // 비밀번호 변경이 입력된 경우에만 쿼리 추가
    $pw_query = "";
    if (!empty($_POST['new_password'])) {
        $password_error = smw_password_error((string)$_POST['new_password']);
        if ($password_error !== '') {
            $message = $password_error;
        } else {
        $hashed_pw = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
        $pw_query = ", password = '$hashed_pw'";
        }
    }

    if (!isset($message)) {
        $sql = "UPDATE users SET phone='$phone', email='$email', birth_type='$birth_type', birth_date=$birth_date $pw_query WHERE id=$uid";
    
        if ($conn->query($sql)) {
            smw_audit_log($conn, 'profile.update', 'user', $uid, '사용자가 내 정보 또는 비밀번호를 변경했습니다.');
            echo "<script>alert('내 정보가 성공적으로 수정되었습니다.'); location.href='index.php';</script>";
            exit;
        } else {
            $message = "저장 중 오류가 발생했습니다.";
        }
    }
}

// 내 정보 불러오기
$u_info = $conn->query("SELECT * FROM users WHERE id = $uid")->fetch_assoc();
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>내 정보 수정</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/legacy-pages.css?v=84">
</head>
<body class="gw-body">

    <?php smw_render_shell_header('profile', '내 정보 수정', (int)($u_info['is_admin'] ?? 0) === 1, (string)$u_info['nickname']); ?>

    <main class="gw-page legacy-page">
        <header class="gw-page-head">
            <h1>내 정보</h1>
            <button type="submit" form="profileForm" class="gw-btn gw-primary">변경 사항 저장</button>
        </header>
        <?php if(isset($message)): ?><p class="legacy-error" role="alert"><?= smw_h($message) ?></p><?php endif; ?>
        <div class="profile-layout">
            <section class="legacy-panel legacy-pad">
                <h2>계정 정보</h2>
                <dl class="profile-account">
                    <dt>이름</dt><dd><?= smw_h($u_info['nickname']) ?></dd>
                    <dt>아이디</dt><dd><?= smw_h($u_info['username']) ?></dd>
                    <dt>직급</dt><dd><?= smw_h($u_info['position']) ?></dd>
                </dl>
                <p class="legacy-note">이름과 직급은 관리자만 변경할 수 있습니다.</p>
            </section>
            <form id="profileForm" method="POST" class="legacy-panel legacy-pad">
                <input type="hidden" name="smw_csrf" value="<?= smw_h(smw_csrf_token()) ?>">
                <h2>연락처와 생일</h2>
                <p class="legacy-note">휴대전화와 이메일은 사내 주소록에, 생일은 일정에 표시됩니다.</p>
                <div class="legacy-fields profile-fields">
                    <div>
                        <label for="phone">휴대전화</label>
                        <input type="tel" id="phone" name="phone" autocomplete="tel" value="<?= smw_h($u_info['phone'] ?? '') ?>" placeholder="010-0000-0000">
                    </div>
                    <div>
                        <label for="email">이메일 주소</label>
                        <input type="email" id="email" name="email" autocomplete="email" value="<?= smw_h($u_info['email'] ?? '') ?>" placeholder="example@company.com">
                    </div>
                    <div>
                        <label for="birth_type">생일 구분</label>
                        <select id="birth_type" name="birth_type">
                            <option value="solar" <?= ($u_info['birth_type']=='solar')?'selected':'' ?>>양력</option>
                            <option value="lunar" <?= ($u_info['birth_type']=='lunar')?'selected':'' ?>>음력</option>
                        </select>
                    </div>
                    <div>
                        <label for="birth_date">생년월일</label>
                        <input type="date" id="birth_date" name="birth_date" value="<?= smw_h($u_info['birth_date'] ?? '') ?>">
                    </div>
                </div>
                <div class="legacy-fields profile-password">
                    <div>
                        <label for="new_password">새 비밀번호 (선택)</label>
                        <input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="8" aria-describedby="profile_password_help" placeholder="변경할 때만 입력하세요">
                        <p id="profile_password_help" class="legacy-note">영문과 숫자를 포함해 8자 이상 입력하세요. 비워 두면 기존 비밀번호를 유지합니다.</p>
                    </div>
                </div>
            </form>
        </div>
    </main>
</body>
</html>
