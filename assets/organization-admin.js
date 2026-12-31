(() => {
    const list = document.querySelector('[data-org-list]');
    const filter = list?.querySelector('.org-filter');
    if (filter) {
        const search = filter.querySelector('input');
        const rows = [...list.querySelectorAll('.org-row')];
        filter.hidden = false;
        const refresh = () => {
            const term = search.value.trim().toLowerCase();
            let shown = 0;
            for (const row of rows) {
                row.hidden = !row.textContent.toLowerCase().includes(term);
                if (!row.hidden) shown++;
            }
            filter.querySelector('[role=status]').textContent = shown ? shown + '건' : '검색 결과가 없습니다.';
        };
        search.addEventListener('input', refresh);
        refresh();
    }

    async function send(form) {
        const button = form.querySelector('button[type=submit]');
        if (button.disabled) return;
        const data = new FormData(form);
        button.disabled = true;
        try {
            const response = await fetch(form.getAttribute('action'), {method:'POST', body:data});
            if (response.status === 419 || response.redirected) {
                alert('로그인 상태가 변경되었습니다. 새로고침 후 다시 시도하세요.');
                return;
            }
            const result = await response.json();
            if (!result.success) {
                alert(result.msg || '변경하지 못했습니다. 입력 내용을 확인하세요.');
                return;
            }
            // Only the confirmed server response is shown after refreshing the list.
            try { sessionStorage.setItem('org-notice:' + location.pathname, result.msg); }
            catch { alert(result.msg); }
            location.reload();
        } catch {
            alert('처리 결과를 확인할 수 없습니다. 새로고침 후 목록을 확인하세요.');
        } finally {
            button.disabled = false;
        }
    }

    if (list) {
        const key = 'org-notice:' + location.pathname;
        try {
            const message = sessionStorage.getItem(key);
            if (message) {
                sessionStorage.removeItem(key);
                const notice = document.createElement('div');
                notice.className = 'ex-message success';
                notice.setAttribute('role', 'status');
                notice.textContent = message;
                list.prepend(notice);
                notice.scrollIntoView({block:'nearest'});
            }
        } catch { /* Private browsing may disable session storage. */ }
        list.addEventListener('submit', event => {
            const form = event.target;
            if (!form.matches('[data-org-remote]')) return;
            event.preventDefault();
            const name = form.closest('.org-row').querySelector('strong').textContent;
            if (confirm('‘' + name + '’ 결재선을 삭제할까요? 삭제하면 복구할 수 없습니다.')) send(form);
        });
        list.querySelectorAll('[data-org-remote] button').forEach(button => { button.disabled = false; });
    }

    const staff = document.getElementById('org-staff');
    if (!staff) return;
    const search = document.getElementById('org-search');
    const choices = [...staff.querySelectorAll('.org-staff-list label')];
    const selected = document.getElementById('org-selected');
    const button = staff.querySelector('button[type=submit]');
    const viewer = document.getElementById('viewer_id');
    const selection = () => choices.filter(label => label.querySelector('input').checked);
    function update() {
        const names = selection().map(label => label.querySelector('span').firstChild.textContent.trim());
        selected.textContent = names.length ? names.length + '명 선택 · ' + names.join(', ') : '선택한 직원이 없습니다.';
        if (viewer && !viewer.value) selected.textContent = '먼저 작성자를 선택하세요.';
        button.disabled = !names.length;
    }
    function syncViewer() {
        const linked = new Set((viewer.selectedOptions[0].dataset.linked || '').split(','));
        for (const label of choices) {
            const box = label.querySelector('input');
            const reason = label.querySelector('em');
            const self = viewer.value === box.value;
            box.checked = false;
            box.disabled = !viewer.value || self || linked.has(box.value);
            reason.hidden = !viewer.value || !box.disabled;
            reason.textContent = self ? '작성자 본인' : (linked.has(box.value) ? '연결됨' : '');
        }
        update();
    }
    if (viewer) {
        viewer.addEventListener('change', syncViewer);
        syncViewer();
    }
    search.addEventListener('input', () => {
        const query = search.value.toLowerCase().trim();
        for (const label of choices) label.hidden = !label.textContent.toLowerCase().includes(query);
        document.getElementById('org-empty').hidden = choices.some(label => !label.hidden);
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    staff.addEventListener('change', update);
    staff.addEventListener('submit', event => {
        if (viewer) {
            event.preventDefault();
            const note = viewer.selectedOptions[0].textContent + '\n' + selected.textContent;
            if (selection().length && confirm(note + '\n작성자가 선택한 직원의 주간 보고를 볼 수 있습니다. 연결할까요?')) send(staff);
            return;
        }
        const dept = document.getElementById('org_department').selectedOptions[0].textContent;
        const primary = staff.elements.is_primary.checked ? '주 소속 변경' : '기존 주 소속 유지';
        if (!selection().length || !confirm(button.textContent + '\n' + selected.textContent + '\n' + dept + ' · ' + primary)) {
            event.preventDefault();
        }
    });
    update();
    staff.hidden = false;
})();
