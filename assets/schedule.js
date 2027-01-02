(() => {
    const get = id => document.getElementById(id);
    const scope = get('scope-filter');
    const days = Array.from(document.querySelectorAll('.calendar button'));
    const events = Array.from(document.querySelectorAll('.schedule article'));
    let date = '';
    function intersects(row, day) {
        return row.dataset.start <= day && row.dataset.end >= day;
    }
    function refresh() {
        const visible = events.filter(row => !scope.value || row.dataset.scope === scope.value);
        days.forEach(button => {
            const day = button.dataset.day;
            const count = visible.filter(row => intersects(row, day)).length;
            button.classList.toggle('has-events', count > 0);
            button.setAttribute('aria-label', day + ' 일정 ' + count + '건');
            button.setAttribute('aria-pressed', String(date === day));
        });
        events.forEach(row => row.hidden = true);
        let count = 0;
        for (const row of visible) {
            row.hidden = Boolean(date && !intersects(row, date));
            if (!row.hidden) count++;
        }
        get('event-count').textContent = (date ? date.slice(5).replace('-', '/') : '월 전체') + ' ' + count + '건';
        const empty = get('empty-events');
        empty.hidden = count > 0;
        if (!count) empty.textContent = scope.value ? '이 범위의 일정이 없습니다. 다른 공개 범위를 선택해 보세요.'
            : date ? '선택한 날에 등록된 일정이 없습니다.' : '이번 달에 등록된 일정이 없습니다.';
        get('clear-day').hidden = !date;
    }
    function restoreDay() {
        const target = days.find(button => '#day-' + button.dataset.day === location.hash);
        date = target?.dataset.day || '';
        refresh();
        if (target) {
            const heading = get('event-count');
            heading.focus({preventScroll:true});
            if (heading.getBoundingClientRect().bottom > innerHeight * .7) heading.scrollIntoView({block:'start'});
        }
    }
    function selectDay(day) {
        date = day;
        const url = new URL(location.href);
        url.hash = day ? 'day-' + day : '';
        history.replaceState(history.state, '', url);
        refresh();
    }
    days.forEach(button => button.onclick = () => {
        selectDay(button.dataset.day === date ? '' : button.dataset.day);
    });
    get('clear-day').onclick = () => {
        const previous = days.find(day => day.dataset.day === date);
        selectDay('');
        previous?.focus();
    };
    scope.onchange = refresh;
    window.addEventListener('hashchange', restoreDay);
    restoreDay();

    const dialog = get('event-editor');
    const fields = get('event-form').elements;
    function help() {
        get('scope-help').textContent = fields.company_id.value === '0'
            ? '모든 사업자의 직원에게 공개됩니다.' : '선택한 사업자 소속 직원과 관리자에게만 공개됩니다.';
    }
    function startChanged() {
        fields.end_date.min = fields.start_date.value;
    }
    function open(button) {
        const row = button?.closest('article');
        get('event-heading').textContent = row ? '일정 수정' : '일정 추가';
        fields.action.value = row ? 'update' : 'create';
        fields.schedule_id.value = button?.dataset.edit || '';
        fields.version.value = row?.querySelector('[name=version]').value || '';
        fields.title.value = row?.querySelector('h3').textContent || '';
        fields.title.setCustomValidity('');
        fields.start_date.value = row ? row.dataset.start : date || fields.start_date.defaultValue;
        fields.end_date.value = row && row.dataset.end !== row.dataset.start ? row.dataset.end : '';
        if (row) fields.company_id.value = row.dataset.scope;
        else if (scope.value && scope.value !== 'private') fields.company_id.value = scope.value;
        else fields.company_id.selectedIndex = 0;
        help();
        startChanged();
        dialog.showModal();
    }
    fields.company_id.onchange = help;
    fields.start_date.onchange = startChanged;
    fields.title.oninput = () => fields.title.setCustomValidity(fields.title.value.trim() ? '' : '일정 내용을 입력해 주세요.');
    get('new-event').onclick = () => open();
    get('close-event').onclick = () => dialog.close();
    document.querySelectorAll('[data-edit]').forEach(button => button.onclick = () => open(button));
    document.querySelectorAll('.remove-event').forEach(form => {
        form.onsubmit = () => confirm('“' + form.closest('article').querySelector('h3').textContent + '” 일정을 삭제할까요?');
    });
    get('event-form').onsubmit = event => {
        if (fields.company_id.value === '0' && !confirm('모든 사업자의 직원에게 공개할까요?')) return false;
        event.submitter && (event.submitter.disabled = true);
    };
})();
