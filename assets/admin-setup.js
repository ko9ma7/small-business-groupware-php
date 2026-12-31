(() => {
    const page = document.querySelector('.admin-main');
    if (!page) return;
    const oldTabs = {
        '#tab-portal': 'admin.php?section=portal',
        '#tab-users': 'admin.php?section=accounts',
        '#tab-relations': 'organization_admin.php?tab=relations',
        '#tab-templates': 'organization_admin.php?tab=approvals',
        '#tab-api': 'admin.php?section=portal#api',
    };
    if (oldTabs[location.hash]) {
        location.replace(oldTabs[location.hash]);
        return;
    }

    const modal = document.querySelector('#editModal');
    if (modal) {
        const edit = modal.querySelector('form');
        const search = document.querySelector('#account-search');
        const filter = document.querySelector('#account-filter');
        const staff = Array.from(page.querySelectorAll('tbody tr'));
        const refresh = () => {
            const keyword = search.value.trim().toLocaleLowerCase();
            let count = 0;
            for (const row of staff) {
                row.hidden = (filter.value !== 'all' && row.dataset[filter.value] !== '1') ||
                    !row.textContent.toLocaleLowerCase().includes(keyword);
                if (!row.hidden) count++;
            }
            page.querySelector('#account-count').textContent = count + '명';
            page.querySelector('.adm-empty').hidden = count !== 0;
        };
        search.addEventListener('input', refresh);
        filter.addEventListener('change', () => {
            const url = new URL(location.href);
            if (filter.value === 'all') url.searchParams.delete('filter');
            else url.searchParams.set('filter', filter.value);
            history.replaceState(null, '', url);
            refresh();
        });
        refresh();
        page.querySelector('.adm-accounts').addEventListener('click', event => {
            const button = event.target.closest('[data-edit]');
            if (!button) return;
            const account = JSON.parse(button.dataset.edit);
            edit.reset();
            edit.elements.target_uid.value = account.id;
            for (const name of ['nickname','position','phone','email','birth_date','birth_type','is_admin']) {
                edit.elements[name].value = account[name] ?? '';
            }
            edit.elements.is_admin.dataset.original = account.is_admin;
            modal.querySelector('h2').textContent = account.nickname + ' 계정 수정';
            modal.showModal();
        });
        modal.querySelectorAll('[data-dismiss]').forEach(btn => btn.onclick = () => modal.close());
        modal.addEventListener('close', () => edit.reset());
    }

    const portal = page.querySelector('#registration');
    if (portal) {
        const preview = portal.querySelector('.adm-preview');
        const dates = JSON.parse(preview.dataset.periods);
        const update = () => {
            const period = dates[portal.elements.weekly_meeting_weekday.value][portal.elements.weekly_period_basis.value];
            preview.querySelectorAll('dd').forEach((node, i) => node.textContent = period[i]);
        };
        portal.addEventListener('change', update);
        update();
        page.querySelectorAll('[data-secret]').forEach(button => {
            const input = document.getElementById(button.getAttribute('aria-controls'));
            button.onclick = () => {
                input.type = input.type === 'password' ? 'text' : 'password';
                button.textContent = input.type === 'password' ? '보기' : '숨기기';
            };
            const clear = input.form.elements['clear_' + input.name];
            if (clear) clear.onchange = () => { input.disabled = button.disabled = clear.checked; };
        });
    }

    for (const form of page.querySelectorAll('form[method=post]')) {
        const feedback = document.createElement('p');
        feedback.setAttribute('role', 'status');
        feedback.className = 'adm-feedback';
        form.querySelector('.adm-actions').before(feedback);
        form.addEventListener('input', () => feedback.textContent = '');
        form.addEventListener('reset', () => feedback.textContent = '');
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const save = form.querySelector('button[type=submit]');
            if (save.disabled) return;
            const {is_admin: role, approval_timeout: timeout} = form.elements;
            if (role && role.value !== role.dataset.original && !confirm('포털 권한을 변경하면 이 직원의 기존 ERP 권한이 회수됩니다. 변경하시겠습니까?')) return;
            if (timeout && timeout.value !== '0' && timeout.value !== timeout.dataset.original &&
                !confirm('이미 대기 중인 문서도 새 기한을 넘기면 자동으로 반려됩니다. 적용하시겠습니까?')) return;
            if (form.querySelector('input[name^=clear_]:checked') && !confirm('선택한 API 키를 삭제하시겠습니까?')) return;
            if (form.id === 'modules') {
                const disabled = Array.from(form.querySelectorAll('select'))
                    .filter(field => field.value === 'off' && field.dataset.original !== 'off')
                    .map(field => field.dataset.label);
                if (disabled.length && !confirm(disabled.join(', ') + '\n모든 사업자에서 사용을 중지할까요? 저장된 자료와 직원 권한은 유지됩니다.')) return;
            }
            const data = new FormData(form);
            save.disabled = true;
            form.inert = true;
            feedback.classList.remove('saved');
            feedback.textContent = '저장 중입니다.';
            try {
                const response = await fetch('admin.php', {method:'POST', body:data});
                if (response.redirected || [403,419].includes(response.status)) {
                    feedback.textContent = '로그인 상태나 권한을 확인한 뒤 다시 시도하세요.';
                    return;
                }
                const result = await response.json();
                if (!response.ok || !result.success) {
                    feedback.textContent = result.msg || '입력한 내용을 확인해 주세요.';
                    return;
                }
                if (role) {
                    alert(result.msg);
                    location.reload();
                    return;
                }
                if (timeout) timeout.dataset.original = timeout.value;
                if (form.id === 'modules') {
                    form.elements.original_modes.value = JSON.stringify(result.modes);
                    for (const field of form.querySelectorAll('select')) {
                        field.dataset.original = field.value;
                        for (const option of field.options) option.defaultSelected = option.selected;
                    }
                }
                if (form.id === 'api') {
                    form.reset();
                    form.elements.gemini_model.value = form.elements.gemini_model.defaultValue = result.model;
                    for (const [name, saved] of Object.entries(result.keys)) {
                        const input = form.elements[name];
                        input.disabled = false;
                        input.type = 'password';
                        input.labels[0].querySelector('span').textContent = saved ? '키 저장됨' : '저장된 키 없음';
                        form.elements['clear_' + name].closest('label').hidden = !saved;
                        const button = input.parentNode.querySelector('button');
                        button.textContent = '보기';
                        button.disabled = false;
                    }
                }
                if (form === portal) {
                    const brand = document.querySelector('.gw-brand-copy strong');
                    const previous = form.dataset.name;
                    if (brand?.textContent.endsWith(previous)) {
                        brand.textContent = brand.textContent.slice(0, -previous.length) + result.portal_name;
                        brand.closest('a').setAttribute('aria-label', result.portal_name + ' 대시보드');
                    }
                    form.dataset.name = result.portal_name;
                    form.elements.portal_name.value = result.portal_name;
                    document.title = '포털 설정 · ' + result.portal_name;
                }
                feedback.classList.add('saved');
                feedback.textContent = result.msg;
            } catch {
                feedback.textContent = '저장 결과를 확인하지 못했습니다. 새로고침해 반영 여부를 확인하세요.';
            } finally {
                form.inert = false;
                save.disabled = false;
                save.focus({preventScroll:true});
            }
        });
        form.closest('dialog')?.addEventListener('close', () => feedback.textContent = '');
    }
})();
