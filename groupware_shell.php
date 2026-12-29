<?php
require_once __DIR__ . '/smw_extensions.php';
if (!function_exists('smw_render_shell_header')) {
    function smw_render_shell_header(string $active = '', string $subtitle = '', ?bool $isAdmin = null, string $nickname = ''): void
    {
        $page = basename((string)($_SERVER['PHP_SELF'] ?? ''));
        if ($active === '') {
            $map = [
                'erp.php' => 'erp', 'index.php' => 'dashboard', 'daily.php' => 'daily', 'task_history.php' => 'daily',
                'weekly_presentation.php' => 'weekly', 'approval_draft.php' => 'approval',
                'approval_list.php' => 'approval', 'approval_process.php' => 'approval',
                'board.php' => 'board', 'address_book.php' => 'people', 'profile.php' => 'profile',
                'admin.php' => 'admin', 'organization_admin.php' => 'organization', 'schedule.php' => 'schedule',
                'audit_log.php' => 'audit', 'messenger.php' => 'messenger',
            ];
            $active = $map[$page] ?? '';
        }
        if ($isAdmin === null) $isAdmin = (int)($_SESSION['admin'] ?? 0) === 1;
        $labels = [
            'erp' => '사업 관리 ERP', 'dashboard' => '통합 대시보드', 'daily' => '일일 업무 관리', 'weekly' => '주간 업무 보고',
            'approval' => '전자결재', 'board' => '사내 게시판', 'people' => '임직원 주소록',
            'profile' => '내 정보', 'admin' => '시스템 관리', 'organization' => '회사·사업부 관리', 'schedule' => '사내 일정',
            'audit' => '관리 변경 이력', 'messenger' => '사내 메신저',
        ];
        global $conn;
        $identity = isset($conn) && $conn instanceof mysqli
            ? smw_portal_identity($conn)
            : ['name'=>'GROUPWARE', 'companies'=>'업무 포털'];
        if ($subtitle === '') $subtitle = $labels[$active] ?? $identity['companies'];
        $unread = 0;
        $viewer = (int)($_SESSION['uid'] ?? 0);
        if ($viewer && isset($conn) && $conn instanceof mysqli) {
            try {
                $result = $conn->query("SELECT COUNT(*) FROM direct_messages m JOIN users u ON u.id=m.sender_id
                    WHERE m.recipient_id=$viewer AND m.read_at IS NULL");
                if ($result) $unread = (int)$result->fetch_row()[0];
            } catch (mysqli_sql_exception $e) {
                // The optional messenger migration may not have been installed yet.
            }
        }
        $items = [
            ['dashboard', 'index.php', 'fa-house', '대시보드'],
            ['daily', 'daily.php', 'fa-pen-to-square', '일일 업무'],
            ['weekly', 'weekly_presentation.php', 'fa-chart-column', '주간 보고'],
            ['approval', 'approval_list.php', 'fa-file-signature', '전자결재'],
            ['erp', 'erp.php', 'fa-boxes-stacked', 'ERP'],
            ['board', 'board.php', 'fa-clipboard-list', '게시판'],
            ['messenger', 'messenger.php', 'fa-comments', '메신저'],
            ['people', 'address_book.php', 'fa-address-book', '주소록'],
        ];
        $items[] = ['schedule', 'schedule.php', 'fa-calendar-days', '일정'];
        $menu = array_merge($items, [
            ['history', 'task_history.php', 'fa-clock-rotate-left', '업무 기록'],
            ['profile', 'profile.php', 'fa-user-gear', '내 정보'],
        ]);
        if ($isAdmin) {
            $menu[] = ['admin', 'admin.php', 'fa-gear', '시스템 관리'];
            $menu[] = ['organization', 'organization_admin.php', 'fa-sitemap', '조직 관리'];
            $menu[] = ['forms', 'form_admin.php', 'fa-rectangle-list', '결재 양식'];
            $menu[] = ['audit', 'audit_log.php', 'fa-shield-halved', '감사 로그'];
        }
        $menu[] = ['logout', 'logout.php', 'fa-arrow-right-from-bracket', '로그아웃'];
        $current = $page === 'task_history.php' ? 'history' : $active;
        ?>
        <header class="gw-topbar">
            <div class="gw-topbar-inner">
                <a class="gw-brand" href="index.php" aria-label="<?= smw_h($identity['name']) ?> 대시보드">
                    <svg width="30" height="30" viewBox="0 0 30 30" fill="none" aria-hidden="true">
                        <path fill="#8ec7ff" d="M1 3h12v10H1zM17 3h12v6H17z"/>
                        <path fill="#fff" d="M1 17h12v10H1zM17 13h12v14H17z"/>
                    </svg>
                    <span class="gw-brand-copy"><strong><?= smw_h($identity['name']) ?></strong><small><?= smw_h($subtitle) ?></small></span>
                </a>
                <nav class="gw-nav gw-global-nav" aria-label="주요 메뉴">
                    <?php foreach ($items as [$key, $href, $icon, $label]): ?>
                        <a href="<?= $href ?>" data-page="<?= $key ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
                            <?= $label ?>
                            <?php if ($key === 'messenger'): ?>
                                <b id="gwUnread" aria-label="안 읽은 메시지 <?= $unread ?>건"<?= $unread ? '' : ' hidden' ?>><?= $unread > 99 ? '99+' : $unread ?></b>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <details class="gw-menu">
                    <summary><svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true"><path d="M1 4h16M1 9h16M1 14h16" stroke="currentColor" stroke-width="1.8"/></svg>전체 메뉴</summary>
                    <nav aria-label="전체 메뉴">
                        <?php if ($nickname !== ''): ?><strong><?= smw_h($nickname) ?></strong><?php endif; ?>
                        <?php foreach ($menu as [$key, $href, $icon, $label]): ?>
                            <a href="<?= $href ?>"<?= $current === $key ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><?= $label ?></a>
                        <?php endforeach; ?>
                    </nav>
                </details>
            </div>
        </header>
        <script>
        (() => {
            const menu = document.querySelector('.gw-menu');
            function dismiss(event) {
                if (menu.open && !menu.contains(event.target)) menu.open = false;
            }
            document.addEventListener('click', dismiss);
            document.addEventListener('focusin', dismiss);
            document.addEventListener('keydown', event => {
                if (menu.open && event.key === 'Escape') {
                    menu.open = false;
                    menu.querySelector('summary').focus();
                }
            });
        })();
        </script>
        <?php
    }
}
