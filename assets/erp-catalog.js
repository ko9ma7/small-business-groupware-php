(() => {
    const list = document.querySelector('.ec-list');
    const rows = list?.querySelectorAll('tbody tr');
    if (rows?.length) {
        const controls = list.querySelector('.ec-search');
        const term = controls.querySelector('input');
        const filter = controls.querySelector('select');
        const empty = list.querySelector('.ec-empty');
        controls.hidden = false;
        if (list.id === 'erp-team' && new URLSearchParams(location.search).get('unassigned') === '1') {
            filter.value = 'missing';
        }
        function refresh() {
            const needle = term.value.trim().toLowerCase();
            let count = 0;
            rows.forEach(row => {
                const match = !filter?.value || row.dataset.state.split(' ').includes(filter.value);
                row.hidden = !(match && row.textContent.toLowerCase().includes(needle));
                if (!row.hidden) count++;
            });
            controls.querySelector('[role="status"]').textContent = count.toLocaleString('ko-KR') + '건';
            list.querySelector('table').hidden = !count;
            empty.hidden = count !== 0;
        }
        term.addEventListener('input', refresh);
        filter?.addEventListener('change', refresh);
        refresh();
    }

    const form = document.querySelector('.ec-adjust');
    const item = document.querySelector('.ec-stock-select select');
    if (item) {
        const current = form?.elements.item_id.value || item.value;
        const refresh = () => {
            const changed = item.value !== current;
            document.querySelector('[data-reselect]').hidden = !changed;
            if (form) form.hidden = changed;
        };
        item.addEventListener('change', refresh);
        window.addEventListener('pageshow', refresh);
        refresh();
    }
    if (!form || !('FormDataEvent' in window)) return;
    const stock = Number(form.dataset.stock);
    const qty = form.elements.delta;
    const direction = form.querySelector('[data-direction]');
    const preview = form.querySelector('output');
    direction.closest('label').hidden = false;
    form.querySelector('[data-sign]').hidden = true;
    if (Number(qty.value) < 0) {
        direction.value = '-1';
        qty.value = String(Math.abs(Number(qty.value)));
    }
    qty.min = '1';
    qty.inputMode = 'numeric';
    function update() {
        const next = stock + Number(qty.value) * Number(direction.value);
        qty.setCustomValidity(next < 0 ? '현재고보다 많이 출고할 수 없습니다.' : '');
        preview.textContent = next < 0 ? '출고 수량이 현재고를 초과합니다.' :
            (qty.validity.valid ? '조정 후 재고 ' + next.toLocaleString('ko-KR') : '');
    }
    qty.addEventListener('input', update);
    direction.addEventListener('change', update);
    form.addEventListener('formdata', event => {
        event.formData.set('delta', String(Number(qty.value) * Number(direction.value)));
    });
    update();
})();
