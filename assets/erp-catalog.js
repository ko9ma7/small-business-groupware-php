(() => {
    const list = document.querySelector('.ec-list');
    const rows = list?.querySelectorAll('.ec-table tbody tr');
    const preset = document.getElementById('ecPreset');
    if (preset) {
        const apply = document.getElementById('ecApply');
        const fields = preset.form.elements;
        preset.closest('.ec-presets').hidden = false;
        preset.onchange = () => { apply.disabled = !preset.value; };
        apply.onclick = () => {
            const option = preset.selectedOptions[0];
            if (!option.value) return;
            if ((fields.code.value || fields.name.value || fields.unit.value !== '개' || !fields.tracked.checked)
                && !confirm('입력한 코드, 품목명, 단위와 재고 관리 설정을 바꿀까요? 규격과 가격은 유지됩니다.')) return;
            const codes = new Set(Array.from(rows, row => row.querySelector('th small').textContent.toUpperCase()));
            let n = 1;
            do { fields.code.value = option.value + '-' + String(n++).padStart(3,'0'); }
            while (codes.has(fields.code.value));
            fields.name.value = option.textContent;
            fields.unit.value = option.dataset.unit;
            fields.tracked.checked = option.dataset.tracked === '1';
            fields.spec.focus();
        };
    }
    if (rows?.length) {
        const controls = list.querySelector('.ec-search');
        const term = controls.querySelector('input');
        const filter = controls.querySelector('select');
        const empty = list.querySelector('.ec-empty');
        controls.hidden = false;
        if (list.id === 'erp-team' && new URLSearchParams(location.search).get('unassigned') === '1') {
            filter.value = 'missing';
        }
        const printButton = document.getElementById('ecCount');
        const counted = () => Array.from(rows).filter(row=> !row.hidden && row.matches('[data-state~="active"]:not([data-state~="service"])'));
        if (printButton) {
            if (new URLSearchParams(location.search).get('low') === '1') filter.value = 'low';
            printButton.parentElement.hidden = false;
            printButton.onclick = () => {
                const body = document.querySelector('#ecPaper tbody');
                body.replaceChildren();
                for (const row of counted()) {
                    const line = body.insertRow();
                    for (const i of [0,1,4]) line.insertCell().textContent = row.cells[i].innerText;
                    line.insertCell();
                    line.insertCell();
                }
                document.body.classList.add('ec-printing');
                window.print();
            };
            window.addEventListener('afterprint',()=>document.body.classList.remove('ec-printing'));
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
            list.querySelector('.ec-table').hidden = !count;
            if (printButton) {
                const n = counted().length;
                printButton.textContent = '재고 실사표 인쇄 (' + n + '개)';
                printButton.disabled = !n;
            }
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
