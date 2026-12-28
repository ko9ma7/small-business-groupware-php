(() => {
    const dialog = document.getElementById('series');
    const el = name => document.getElementById('series-' + name);
    let rows = [], anchor, pending = false, generation = 0;
    const selected = () => rows.filter(row => row.box.checked);

    async function request(action, data = {}) {
        const response = await fetch('daily.php', {
            method: 'POST',
            body: new URLSearchParams({action, task_id: anchor, smw_csrf: dialog.dataset.token, ...data})
        });
        if (!response.ok || response.redirected) throw Error('로그인 상태를 확인해 주세요.');
        const result = await response.json();
        if (!result.success) throw Error(result.msg || '처리하지 못했습니다.');
        return result;
    }

    function count() {
        const n = selected().length;
        el('count').textContent = '전체 ' + rows.length + '건 중 ' + n + '건 선택';
        el('delete').disabled = pending || !n;
        el('update').disabled = pending || !n || !el('value').value.trim();
    }

    function chooseRange() {
        const start = el('from').value, end = el('to').value;
        for (const r of rows) r.box.checked = start <= r.target_date && r.target_date <= end && !!start;
        count();
        if (!start || !end || end < start) el('count').textContent = '시작일과 종료일을 확인해 주세요.';
    }

    function all() {
        el('from').value = rows[0].target_date;
        el('to').value = rows[rows.length - 1].target_date;
        chooseRange();
    }

    function render() {
        const legacy = rows[0].legacy;
        el('note').textContent = legacy
            ? '과거 기록입니다. 업체·분류·요약·계획/실적이 같은 다른 업무가 포함될 수 있어 현재 업무 1건만 선택했습니다. 기간과 내용을 확인하세요.'
            : '함께 등록하거나 연장한 업무입니다. 최근 목록에 없는 날짜도 포함됩니다. 기간을 좁히거나 각 날짜의 선택을 해제할 수 있습니다.';
        const list = el('list');
        list.replaceChildren();
        for (const r of rows) {
            const label = document.createElement('label');
            r.box = document.createElement('input');
            r.box.type = 'checkbox';
            const text = document.createElement('span');
            text.textContent = r.target_date + ' · ' + r.company_name + ' · ' + r.plan_content;
            const detail = document.createElement('small');
            detail.textContent = '댓글 ' + r.comments + ' · 첨부 ' + r.files + '   ' + r.detail;
            text.append(detail);
            label.append(r.box, text);
            list.append(label);
        }
        el('value').value = '';
        el('field').selectedIndex = 0;
        el('body').hidden = false;
        all();
        if (legacy) {
            const current = rows.find(r => String(r.id) === anchor);
            el('from').value = el('to').value = current.target_date;
            for (const r of rows) r.box.checked = r === current;
            count();
            list.scrollTop = current.box.offsetTop - list.offsetTop - 20;
        }
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-series-id]');
        if (!button || pending) return;
        anchor = button.dataset.seriesId;
        const version = ++generation;
        el('body').hidden = true;
        el('note').textContent = '등록 날짜를 확인하고 있습니다…';
        dialog.showModal();
        try {
            const result = await request('series_preview');
            if (version !== generation) return;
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
        const field = el('field');
        const scope = items[0].target_date + ' ~ ' + items[items.length - 1].target_date + ' 중 ' + items.length + '건';
        const prompt = remove ? '과 해당 댓글·첨부를 삭제할까요? 되돌릴 수 없습니다.'
            : '의 ' + field.selectedOptions[0].text + ' 항목을 “' + value + '”로 바꿀까요?';
        if (!confirm(scope + prompt)) return;
        pending = true;
        el('close').disabled = true;
        count();
        try {
            const versions = Object.fromEntries(items.map(r => [r.id, r.version]));
            await request(remove ? 'series_delete' : 'series_update', {
                versions: JSON.stringify(versions), field: field.value, value
            });
            location.reload();
        } catch (error) {
            pending = false;
            el('close').disabled = false;
            count();
            alert(error.message);
        }
    }
    dialog.oncancel = event => { if (pending) event.preventDefault(); };
    el('close').onclick = () => dialog.close();
    el('from').onchange = el('to').onchange = chooseRange;
    el('all').onclick = all;
    el('list').onchange = el('value').oninput = count;
    el('delete').onclick = () => apply(true);
    el('update').onclick = () => apply(false);
})();
