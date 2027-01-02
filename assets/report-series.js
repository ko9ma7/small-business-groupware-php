(() => {
    const dialog = document.getElementById('series');
    const el = name => document.getElementById('series-' + name);
    const list = el('list');
    let rows = [], current, pending = false, generation = 0;
    const selected = () => rows.filter(row => row.box.checked);
    const counts = items => items.reduce((sum, r) => {
        sum.comments += Number(r.comments);
        sum.files += Number(r.files);
        return sum;
    }, {comments:0,files:0});

    async function request(action, data = {}) {
        const response = await fetch('daily.php', {
            method: 'POST',
            body: new URLSearchParams({action, task_id:dialog.dataset.anchor, smw_csrf:dialog.dataset.token, ...data})
        });
        if (response.redirected || [401,419].includes(response.status)) throw Error('로그인이 만료되었습니다. 다시 로그인해 주세요.');
        if (!response.headers.get('content-type')?.includes('application/json')) throw Error('서버 응답을 확인하지 못했습니다. 목록을 새로고침해 주세요.');
        const result = await response.json();
        if (!response.ok || !result.success) throw Error(result.msg || result.message || '처리하지 못했습니다.');
        return result;
    }

    function count() {
        const items = selected();
        const n = items.length;
        const sum = counts(items);
        el('count').textContent = n + ' / ' + rows.length + '건 선택 · 댓글 ' + sum.comments + '개 · 첨부 ' + sum.files + '개';
        el('delete').textContent = '선택 ' + n + '건 삭제';
        el('update').textContent = '선택 ' + n + '건 수정';
        el('none').disabled = pending || !n;
        el('delete').disabled = pending || !n;
        el('update').disabled = pending || !n || !el('value').value.trim();
    }

    function chooseRange() {
        const start = el('from').value, end = el('to').value;
        for (const r of rows) r.box.checked = start <= r.target_date && r.target_date <= end && !!start;
        count();
        if (!start || !end || end < start) el('count').textContent = '시작일과 종료일을 확인해 주세요.';
        else reveal(selected()[0]);
    }
    function reveal(row) {
        list.scrollTop = row ? row.box.parentElement.offsetTop : 0;
    }
    function choose(scope) {
        el('from').value = scope === 'all' ? rows[0].target_date : current.target_date;
        el('to').value = scope === 'current' ? current.target_date : rows[rows.length-1].target_date;
        if (scope === 'current') {
            for (const r of rows) r.box.checked = r === current;
            count();
            reveal(current);
        } else chooseRange();
    }

    function render() {
        current = rows.find(r => String(r.id) === dialog.dataset.anchor);
        if (!current) throw Error('해당 업무를 다시 확인해 주세요.');
        el('note').textContent = current.legacy
            ? '기존 업무 중 업체·분류·요약·구분이 일치하는 기록입니다. 서로 다른 업무일 수 있어 현재 건만 선택했습니다.'
            : '함께 등록하거나 연장한 업무입니다. 목록에 보이지 않던 날짜도 포함됩니다. 날짜 범위나 체크 표시로 선택하세요.';
        list.replaceChildren();
        for (const r of rows) {
            const label = document.createElement('label');
            r.box = document.createElement('input');
            r.box.type = 'checkbox';
            const text = document.createElement('span');
            const date = document.createElement('b');
            date.textContent = r.target_date + (r === current ? ' · 현재 업무' : '');
            const detail = document.createElement('small');
            detail.textContent = '댓글 ' + r.comments + ' · 첨부 ' + r.files + '   ' + r.detail;
            text.append(date, r.company_name + ' · ' + r.plan_content, detail);
            label.append(r.box, text);
            list.append(label);
        }
        el('value').value = '';
        el('field').selectedIndex = 0;
        el('field').onchange();
        el('body').hidden = false;
        dialog.scrollTop = 0;
        choose(current.legacy ? 'current' : 'all');
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-series-id]');
        if (!button || pending) return;
        dialog.dataset.anchor = button.dataset.seriesId;
        const version = ++generation;
        el('body').hidden = true;
        el('note').textContent = '등록 날짜를 확인하고 있습니다…';
        dialog.showModal();
        try {
            const result = await request('series_preview');
            if (version !== generation || !dialog.open) return;
            rows = result.rows;
            render();
        } catch (error) {
            if (version === generation) el('note').textContent = error.message;
        }
    });

    async function apply(remove) {
        const items = selected();
        if (pending || !items.length) return;
        const value = el('value').value.trim();
        if (!remove && !value) return;
        const field = el('field');
        const first = items[0].target_date, last = items[items.length-1].target_date;
        const scope = (first === last ? first : first+' ~ '+last) + ' · 선택한 업무 ' + items.length + '건';
        const sum = counts(items);
        const prompt = remove ? '과 댓글 '+sum.comments+'개, 첨부 '+sum.files+'개를 삭제할까요? 되돌릴 수 없습니다.'
            : '의 ' + field.selectedOptions[0].text + ' 항목을 “' + value + '”로 바꿀까요?';
        const dirty = typeof isTaskEntryDirty === 'function' && isTaskEntryDirty();
        if (!confirm(scope + prompt + (dirty ? '\n작성 중인 변경 사항도 사라집니다.' : ''))) return;
        pending = true;
        el('body').inert = true;
        el('close').disabled = true;
        el('note').textContent = '선택한 업무를 처리하고 있습니다.';
        try {
            const versions = Object.fromEntries(items.map(r => [r.id, r.version]));
            await request(remove ? 'series_delete' : 'series_update', {
                versions: JSON.stringify(versions), field: field.value, value
            });
            location.reload();
        } catch (error) {
            pending = false;
            el('body').inert = false;
            el('close').disabled = false;
            el('note').textContent = error.message;
            el('close').focus();
            dialog.scrollTop = 0;
            count();
        }
    }
    dialog.oncancel = event => { if (pending) event.preventDefault(); };
    el('close').onclick = () => dialog.close();
    el('from').onchange = el('to').onchange = chooseRange;
    for (const scope of ['all','current','after']) el(scope).onclick = () => choose(scope);
    el('none').onclick = () => { rows.forEach(row => row.box.checked = false); count(); };
    el('field').onchange = () => {
        el('value').value = '';
        el('value').placeholder = '새 ' + el('field').selectedOptions[0].text + ' 입력';
        count();
    };
    list.onchange = el('value').oninput = count;
    el('delete').onclick = () => apply(true);
    el('update').onclick = () => apply(false);
})();
