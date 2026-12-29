(() => {
    const root = document.querySelector('.ed-wrap');
    if (!root) return;
    root.querySelector('[data-ed-print]')?.addEventListener('click', () => window.print());
    root.querySelectorAll('[data-ed-confirm]').forEach(form => {
        form.addEventListener('submit', event => {
            if (!window.confirm(form.dataset.edConfirm)) event.preventDefault();
        });
    });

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
