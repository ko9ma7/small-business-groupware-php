<?php
require_once __DIR__ . '/smw_extensions.php';
require_once __DIR__ . '/erp_core.php';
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
        if ($viewer && smw_module_shown('messenger') && isset($conn) && $conn instanceof mysqli) {
            try {
                $result = $conn->query("SELECT COUNT(*) FROM direct_messages m JOIN users u ON u.id=m.sender_id
                    WHERE m.recipient_id=$viewer AND m.read_at IS NULL");
                if ($result) $unread = (int)$result->fetch_row()[0];
            } catch (mysqli_sql_exception $e) {
                // The optional messenger migration may not have been installed yet.
            }
        }
        if ($isAdmin === null) {
            $isAdmin = $viewer && isset($conn) && (int)(smw_current_user($conn)['is_admin'] ?? 0) === 1;
        }
        $settings = [
            'home'=>['admin.php','관리 홈'],
            'accounts'=>['admin.php?section=accounts','직원 계정'],
            'organization'=>['organization_admin.php','조직·결재선'],
            'forms'=>['form_admin.php','결재 양식'],
            'access'=>['erp.php?tab=access','ERP 권한'],
            'portal'=>['admin.php?section=portal','포털 설정'],
            'audit'=>['audit_log.php','감사 로그'],
        ];
        $section = $isAdmin ? match ($active) {
            'admin'=>in_array($_GET['section']??'', ['accounts','portal'],true) ? $_GET['section'] : 'home',
            'organization','forms','audit'=>$active,
            'erp'=>($_GET['tab']??'') === 'access' ? 'access' : '',
            default=>''
        } : '';
        $items = [
            ['dashboard', 'index.php', 'fa-house', '대시보드'],
            ['daily', 'daily.php', 'fa-pen-to-square', '일일 업무'],
            ['weekly', 'weekly_presentation.php', 'fa-chart-column', '주간 회의'],
            ['approval', 'approval_list.php', 'fa-file-signature', '전자결재'],
            ['erp', 'erp.php', 'fa-boxes-stacked', 'ERP'],
            ['board', 'board.php', 'fa-clipboard-list', '게시판'],
            ['messenger', 'messenger.php', 'fa-comments', '메신저'],
            ['people', 'address_book.php', 'fa-address-book', '주소록'],
        ];
        $items[] = ['schedule', 'schedule.php', 'fa-calendar-days', '일정'];
        $items = array_filter($items, static fn($item) => $item[0] === 'dashboard' || smw_module_shown($item[0]));
        if (!smw_module_shown('erp') || !isset($conn) || !erp_menu_access($conn,$viewer,$isAdmin)) {
            $items = array_filter($items, static fn($item) => $item[0] !== 'erp');
        }
        $menu = array_values($items);
        $available = array_column($items, 0);
        if (in_array('daily', $available, true)) $menu[] = ['history', 'task_history.php', 'fa-clock-rotate-left', '업무 기록'];
        if (in_array('approval', $available, true)) $menu[] = ['draft', 'approval_draft.php', 'fa-file-pen', '결재 작성'];
        if (in_array('erp', $available, true)) $menu[] = ['monitor', 'erp.php?tab=monitor', 'fa-chart-line', 'ERP 경영 현황'];
        $menu[] = ['profile', 'profile.php', 'fa-user-gear', '내 정보'];
        if ($isAdmin) {
            $menu[] = ['admin', 'admin.php', 'fa-gear', '관리 홈'];
            $menu[] = ['organization', 'organization_admin.php', 'fa-sitemap', '조직 관리'];
            $menu[] = ['forms', 'form_admin.php', 'fa-rectangle-list', '결재 양식'];
            $menu[] = ['portal', 'admin.php?section=portal', 'fa-sliders', '포털 설정'];
            $menu[] = ['audit', 'audit_log.php', 'fa-shield-halved', '감사 로그'];
        }
        $menu[] = ['logout', 'logout.php', 'fa-arrow-right-from-bracket', '로그아웃'];
        $current = match (true) {
            $page === 'task_history.php' => 'history',
            $page === 'approval_draft.php' => 'draft',
            $page === 'erp.php' && ($_GET['tab'] ?? '') === 'monitor' => 'monitor',
            $section === 'portal' => 'portal',
            default => $active,
        };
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
                <?php if ($isAdmin): ?>
                <a class="gw-admin" href="admin.php"<?= $section==='home'?' aria-current="page"':'' ?>>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h4m4 0h10M3 12h10m4 0h4M3 18h6m4 0h8"/><circle cx="9" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="11" cy="18" r="2"/></svg>관리 홈
                </a>
                <?php endif; ?>
                <details class="gw-menu">
                    <summary><svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true"><path d="M1 4h16M1 9h16M1 14h16" stroke="currentColor" stroke-width="1.8"/></svg>전체 메뉴</summary>
                    <nav aria-label="전체 메뉴">
                        <?php if ($nickname !== ''): ?><strong><?= smw_h($nickname) ?></strong><?php endif; ?>
                        <input id="gwFind" type="search" placeholder="메뉴 찾기" aria-label="메뉴 이름으로 찾기" autocomplete="off" hidden>
                        <?php foreach ($menu as [$key, $href, $icon, $label]): ?>
                            <a href="<?= $href ?>"<?= $current === $key ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><?= $label ?></a>
                        <?php endforeach; ?>
                        <p role="status" hidden>일치하는 메뉴가 없습니다.</p>
                    </nav>
                </details>
            </div>
            <?php if ($section): ?>
            <div class="gw-adminbar">
                <nav aria-label="관리 설정">
                    <button type="button" aria-expanded="false" aria-controls="gwSettings">
                        <span>관리 설정　/　<?= $settings[$section][1] ?></span><span>메뉴 열기</span>
                    </button>
                    <div id="gwSettings">
                        <?php foreach ($settings as $id=>[$url,$name]): ?>
                            <a href="<?= smw_h($url) ?>"<?= $id===$section?' aria-current="page"':'' ?>><?= $name ?></a>
                        <?php endforeach; ?>
                    </div>
                </nav>
            </div>
            <?php endif; ?>
        </header>
        <script>
        (() => {
            const menu = document.querySelector('.gw-menu');
            const navigation = document.querySelector('.gw-global-nav');
            const active = navigation.querySelector('[aria-current]');
            // Keep the current section visible without scrolling the page or stealing focus.
            function revealActive() {
                if (!active || navigation.scrollWidth <= navigation.clientWidth) return;
                const bounds = navigation.getBoundingClientRect();
                const link = active.getBoundingClientRect();
                if (link.left < bounds.left || link.right > bounds.right) {
                    navigation.scrollLeft += link.left - bounds.left + (link.width - bounds.width) / 2;
                }
            }
            revealActive();
            window.addEventListener('resize', revealActive);
            const search = menu.querySelector('#gwFind');
            const links = Array.from(menu.querySelectorAll('a'));
            const empty = menu.querySelector('[role=status]');
            const clean = value => value.toLowerCase().replace(/\s+/g, '');
            function filterMenu() {
                const term = clean(search.value);
                for (const link of links) link.hidden = !clean(link.textContent).includes(term);
                empty.hidden = links.some(link => !link.hidden);
            }
            search.hidden = false;
            search.addEventListener('input', filterMenu);
            search.addEventListener('keydown', event => {
                if (event.isComposing) return;
                if (event.key === 'ArrowDown' || event.key === 'Enter') {
                    event.preventDefault();
                    const matches = links.filter(link => !link.hidden);
                    if (event.key === 'Enter' && matches.length === 1 && matches[0].getAttribute('href') !== 'logout.php') {
                        matches[0].click();
                    } else {
                        matches[0]?.focus();
                    }
                }
            });
            menu.addEventListener('toggle', () => {
                if (!menu.open) {
                    search.value = '';
                    filterMenu();
                    menu.querySelector('nav').scrollTop = 0;
                }
            });
            const settings = document.querySelector('.gw-adminbar button');
            function expand(open) {
                settings.setAttribute('aria-expanded',String(open));
                settings.lastElementChild.textContent=open?'메뉴 닫기':'메뉴 열기';
            }
            settings?.addEventListener('click',()=>expand(settings.getAttribute('aria-expanded') !== 'true'));
            function dismiss(event) {
                if (settings && !settings.parentNode.contains(event.target)) expand(false);
                if (menu.open && !menu.contains(event.target)) menu.open = false;
            }
            document.addEventListener('click', dismiss);
            document.addEventListener('focusin', dismiss);
            document.addEventListener('keydown', event => {
                if (event.isComposing) return;
                if (settings?.getAttribute('aria-expanded') === 'true' && event.key === 'Escape') {
                    expand(false);
                    settings.focus();
                }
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
