(() => {
    const root = document.querySelector('.ed-wrap');
    if (!root) return;
    root.querySelector('[data-ed-print]')?.addEventListener('click', () => window.print());
    root.querySelectorAll('[data-ed-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.edConfirm)) event.preventDefault();
        });
    });

    const ledger = root.querySelector('.ed-ledger');
    if (ledger) {
        const form = ledger.querySelector('.ed-filters');
        const storeKey = ['smw', location.pathname, 'doc-views', ledger.dataset.user, form.elements.company.value].join(':');
        const fields = ['kind','status','partner_id','q','from','to','month'];
        const views = ledger.querySelector('[data-ed-views]');
        const apply = ledger.querySelector('[data-ed-apply]');
        const remove = ledger.querySelector('[data-ed-delete]');
        const toggle = ledger.querySelector('[data-ed-save]');
        const panel = ledger.querySelector('#ed-save-panel');
        const input = panel.querySelector('input');
        const info = ledger.querySelector('[role=status]');
        const enabled = () => { remove.disabled = apply.disabled = !views.value; };
        const saved = () => {
            try {
                const data = JSON.parse(localStorage.getItem(storeKey) || '[]');
                if (Array.isArray(data)) return data.filter(v => v && typeof v.name === 'string' && v.values && typeof v.values === 'object');
            } catch { /* Storage may be unavailable on a shared device. */ }
            return [];
        };
        const render = (list, name = '') => {
            views.options.length = 1;
            list.forEach(view => views.add(new Option(view.name, view.name)));
            views.value = name;
            enabled();
        };
        const persist = (list, name) => {
            try {
                localStorage.setItem(storeKey, JSON.stringify(list));
            } catch {
                info.textContent = '이 브라우저에 저장할 수 없습니다. 사이트 저장 권한을 확인하세요.';
                return false;
            }
            render(list, name);
            return true;
        };
        render(saved());
        ledger.querySelector('.ed-saved').hidden = false;
        views.addEventListener('change', enabled);
        toggle.addEventListener('click', () => {
            panel.hidden = !panel.hidden;
            toggle.setAttribute('aria-expanded', String(!panel.hidden));
            if (!panel.hidden) input.focus();
        });
        panel.addEventListener('submit', event => {
            event.preventDefault();
            const name = input.value.trim();
            if (!name) { info.textContent = '이름을 입력하세요.'; input.focus(); return; }
            if (!form.reportValidity()) return;
            const list = saved();
            const existing = list.find(v => v.name === name);
            const values = Object.fromEntries(fields.map(key => [key, form.elements[key].value]));
            if (existing) {
                if (!confirm('같은 이름의 조회 조건을 바꾸시겠습니까?')) return;
                existing.values = values;
            } else {
                list.push({name, values});
            }
            if (persist(list,name)) {
                panel.hidden = true;
                toggle.setAttribute('aria-expanded','false');
                input.value = '';
                info.textContent = '현재 조회 조건을 저장했습니다.';
                views.focus();
            }
        });
        apply.addEventListener('click', () => {
            const entry = saved().find(v => v.name === views.value);
            if (!entry) { render(saved()); info.textContent = '저장된 조건을 다시 선택하세요.'; return; }
            fields.forEach(key => {
                const value = entry.values[key];
                form.elements[key].value = typeof value === 'string' ? value : '';
            });
            if (fields.some(key => entry.values[key] && !form.elements[key].value)) {
                info.textContent = '사용할 수 없는 필터가 있습니다. 조건을 다시 확인하세요.';
                return;
            }
            form.requestSubmit();
        });
        remove.addEventListener('click', () => {
            if (!confirm('선택한 조회 조건을 이 브라우저에서 삭제하시겠습니까?')) return;
            if (persist(saved().filter(v => v.name !== views.value),'')) {
                info.textContent = '조회 조건을 삭제했습니다.';
                views.focus();
            }
        });
        const selection = ledger.querySelector('.ed-selection');
        if (selection) {
            const boxes = Array.from(ledger.querySelectorAll('[data-ed-row]'));
            const all = selection.querySelector('input');
            const csv = selection.querySelector('[data-ed-csv]');
            const selected = () => boxes.filter(box => box.checked);
            const refresh = () => {
                const rows = selected();
                const sum = rows.reduce((total, box) => total + Number(box.dataset.amount), 0);
                all.checked = rows.length === boxes.length;
                all.indeterminate = !!rows.length && !all.checked;
                csv.disabled = !rows.length;
                selection.querySelector('output').textContent = rows.length
                    ? rows.length + '건 선택 · 문서 합계 ' + sum.toLocaleString('ko-KR') + '원'
                    : '선택하면 합계를 확인할 수 있습니다.';
            };
            all.addEventListener('change', () => { boxes.forEach(box => box.checked = all.checked); refresh(); });
            boxes.forEach(box => box.addEventListener('change',refresh));
            csv.addEventListener('click', () => {
                const records = selected().map(box => JSON.parse(box.dataset.edRow));
                if (!records.length) return;
                records.unshift(['번호','유형','상태','거래처','제목','작성일','기한','확정일','공급가액','세액','합계','정산액','잔액']);
                const quote = val => {
                    const str = String(val ?? '').replaceAll('"','""');
                    return '"' + (/^[\s\p{C}]*[=+@-]/u.test(str) ? "'" : '') + str + '"';
                };
                const content = records.map(record => record.map(quote).join(',')).join('\r\n');
                const file = URL.createObjectURL(new Blob(['\ufeff',content], {type:'text/csv;charset=utf-8'}));
                const link = document.createElement('a');
                link.download = 'erp-' + form.elements.company.value + '-selected.csv';
                link.href = file;
                link.click();
                setTimeout(() => URL.revokeObjectURL(file), 10000);
            });
            selection.hidden = false;
            ledger.querySelectorAll('.ed-tick').forEach(cell => cell.hidden = false);
            window.addEventListener('pageshow', refresh);
            refresh();
        }
    }

    const editor = root.querySelector('[data-ed-editor]');
    if (!editor) return;
    const rows = editor.querySelector('[data-ed-rows]');
    const add = editor.querySelector('[data-ed-add]');
    const won = value => value.toLocaleString('ko-KR') + '원';
    const refresh = () => {
        const used = new Set();
        let subtotal = 0;
        for (const [i, row] of Array.from(rows.children).entries()) {
            const select = row.querySelector('select');
            const [qty, price] = row.querySelectorAll('input');
            const amount = Number(qty.value) * Number(price.value);
            const remove = row.querySelector('[data-ed-remove]');
            row.setAttribute('aria-label', '품목 ' + (i+1));
            remove.setAttribute('aria-label', '품목 ' + (i+1) + ' 삭제');
            remove.disabled = rows.children.length === 1;
            select.setCustomValidity(used.has(select.value) ? '같은 품목은 수량을 합쳐 입력하세요.' : '');
            if (select.value) used.add(select.value);
            row.querySelector('[data-ed-amount]').textContent = won(amount);
            subtotal += amount;
        }
        editor.elements.due_date.min = editor.elements.doc_date.value;
        rows.querySelector('input[name="price[]"]').setCustomValidity(subtotal > 1e12 ? '공급가액은 1조 원 이하여야 합니다.' : '');
        add.disabled = rows.children.length >= 50;
        const tax = Math.floor(subtotal * Number(editor.elements.tax_rate.value) / 100);
        editor.querySelector('[data-ed-sub]').textContent = won(subtotal);
        editor.querySelector('[data-ed-tax]').textContent = won(tax);
        editor.querySelector('[data-ed-total]').textContent = won(subtotal + tax);
    };

    editor.addEventListener('input', event => {
        const input = event.target;
        if (input.name === 'item_id[]') {
            input.closest('.ed-line').querySelector('input[name="price[]"]').value = input.selectedOptions[0].dataset.price || '0';
        }
        if (input.name === 'doc_date' && editor.elements.due_date.value < input.value) {
            editor.elements.due_date.value = input.value;
        }
        refresh();
    });
    add.addEventListener('click', () => {
        const line = rows.firstElementChild.cloneNode(true);
        const select = line.querySelector('select');
        select.value = '';
        line.querySelector('input[name="qty[]"]').value = 1;
        line.querySelector('input[name="price[]"]').value = 0;
        rows.append(line);
        refresh();
        select.focus();
    });
    rows.addEventListener('click', event => {
        const remove = event.target.closest('[data-ed-remove]');
        if (!remove || rows.children.length < 2) return;
        const line = remove.closest('.ed-line');
        const next = line.nextElementSibling || line.previousElementSibling;
        line.remove();
        refresh();
        next.querySelector('select').focus();
    });
    refresh();
})();
