<?php
// 파일명: /smw/address_book.php
require_once __DIR__ . '/portal_session.php';
include 'db_conn.php';
if (!isset($_SESSION['uid'])) { header("Location: login.php"); exit; }
require_once 'smw_extensions.php';
require_once 'groupware_shell.php';

// 직급 순서대로 정렬하고 회사/사업부 소속을 함께 표시
$query = "SELECT
              u.id,
              u.username,
              u.nickname,
              u.position,
              u.phone,
              u.email,
              GROUP_CONCAT(
                  DISTINCT CONCAT(
                      c.name,
                      IF(d.name IS NULL OR d.name = '', '', CONCAT(' / ', d.name))
                  )
                  ORDER BY oa.is_primary DESC, c.sort_order ASC, c.name ASC
                  SEPARATOR ', '
              ) AS org_label
          FROM users u
          LEFT JOIN user_org_assignments oa ON oa.user_id = u.id
          LEFT JOIN companies c ON c.id = oa.company_id AND c.is_active = 1
          LEFT JOIN departments d ON d.id = oa.department_id AND d.is_active = 1
          GROUP BY u.id, u.username, u.nickname, u.position, u.phone, u.email
          ORDER BY 
          FIELD(u.position, '사장', '전무', '상무', '이사', '부장', '차장', '과장', '대리', '주임', '사원'), 
          u.nickname ASC";
$users = $conn->query($query)->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="ko">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>임직원 주소록</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="assets/groupware-shell.css?v=85">
<link rel="stylesheet" href="assets/directory.css">
</head>
<body class="gw-body min-h-screen pb-10">

    <?php smw_render_shell_header('people', '사내 임직원 주소록'); ?>

    <main class="directory">
        <header>
            <h1>임직원 주소록 <span id="directory-count" role="status"><?= count($users) ?>명</span></h1>
            <input id="directory-search" type="search" aria-label="직원 검색" placeholder="이름, 부서, 전화번호 검색">
        </header>
        <ul>
            <?php foreach ($users as $u):
                $phone = trim($u['phone'] ?? '');
                $dial = preg_replace('/[^0-9+]/', '', $phone);
                $email = trim($u['email'] ?? '');
            ?>
                <li>
                    <div class="directory-person">
                        <div><strong><?= smw_h($u['nickname']) ?></strong> <?= smw_h($u['position']) ?></div>
                        <small>@<?= smw_h($u['username']) ?></small>
                    </div>
                    <div class="directory-org"><?= smw_h($u['org_label'] ?: '소속 미지정') ?></div>
                    <div class="directory-contact">
                        <?php if ($dial): ?><a href="tel:<?= smw_h($dial) ?>"><?= smw_h($phone) ?></a><?php endif; ?>
                        <?php if ($email): ?><a href="mailto:<?= smw_h($email) ?>"><?= smw_h($email) ?></a><?php endif; ?>
                        <?php if (!$dial && !$email): ?>연락처 미등록<?php endif; ?>
                    </div>
                    <?php if ((int)$u['id'] !== (int)$_SESSION['uid'] && smw_module_shown('messenger')): ?>
                        <a class="directory-chat" href="messenger.php?peer=<?= (int)$u['id'] ?>" aria-label="<?= smw_h($u['nickname']) ?>님에게 메시지 보내기">메시지 보내기</a>
                    <?php elseif ((int)$u['id'] === (int)$_SESSION['uid']): ?>
                        <a class="directory-chat" href="profile.php">내 정보 수정</a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <p id="directory-empty" <?= $users ? 'hidden' : '' ?>>일치하는 직원이 없습니다.</p>
    </main>
    <script>
        const normalizeContact = value => value.toLowerCase().replace(/[\s()-]/g, '');
        const contacts = Array.from(document.querySelectorAll('.directory li'), item => ({
            item, text: normalizeContact(Array.from(item.querySelectorAll(':scope > div'), field => field.textContent).join(' '))
        }));
        document.getElementById('directory-search').addEventListener('input', event => {
            const query = normalizeContact(event.target.value);
            let count = 0;
            for (const { item, text } of contacts) {
                item.hidden = !text.includes(query);
                if (!item.hidden) count++;
            }
            document.getElementById('directory-count').textContent = count + '명';
            document.getElementById('directory-empty').hidden = count > 0;
        });
    </script>
</body>
</html>
