(() => {
    const data = JSON.parse(document.getElementById('formsData').textContent);
    const draft = document.getElementById('draftForm');
    function render(container, fields, values = []) {
        container.replaceChildren();
        fields.forEach((field, i) => {
            const label = document.createElement('label');
            label.textContent = field.label + (field.required ? ' (필수)' : '');
            const input = document.createElement(field.type === 'choice' ? 'select' : field.type === 'memo' ? 'textarea' : 'input');
            if (field.type === 'memo') {
                input.rows = 4;
                label.className = 'forms-wide';
            } else if (field.type === 'choice') {
                input.add(new Option('선택하세요', ''));
                const options = (field.options || '').split(',').map(value => value.trim()).filter(Boolean);
                options.forEach(value => input.add(new Option(value, value)));
            } else input.type = field.type;
            if (field.type === 'number') input.step = 'any';
            if (field.type !== 'choice') input.maxLength = field.type === 'memo' ? 3000 : 200;
            input.required = !!field.required;
            input.name = 'values[' + i + ']';
            input.value = values[i] ?? '';
            label.append(input);
            container.append(label);
        });
    }

    if (draft) {
        const controls = draft.elements;
        const dates = document.getElementById('leavePeriod');
        const container = document.getElementById('draftFields');
        const cache = new Map([[controls.form_id.value, data.values]]);
        let previous = controls.form_id.value;
        function showPeriod() {
            const leave = controls.doc_type.value === 'leave';
            dates.hidden = !leave;
            dates.querySelectorAll('input').forEach(field => {
                field.required = leave;
                field.disabled = !leave;
            });
            controls.leave_end.min = controls.leave_start.value;
        }
        function apply(changed) {
            const key = controls.form_id.value;
            const form = data.forms[key];
            if (changed) {
                cache.set(previous, Array.from(container.querySelectorAll('input,textarea,select'), field => field.value));
                const oldTitle = data.forms[previous]?.name;
                if (!controls.title.value || controls.title.value === oldTitle) controls.title.value = form?.name ?? '';
                controls.doc_type.value = form?.doc_type ?? 'draft';
                controls.template_id.value = form?.template_id ?? '';
            }
            previous = key;
            if (form) controls.doc_type.value = form.doc_type;
            controls.doc_type.disabled = !!form;
            controls.revision.value = form?.revision ?? '';
            render(container, form?.fields ?? [], cache.get(key));
            showPeriod();
        }
        controls.form_id.addEventListener('change', () => apply(true));
        controls.doc_type.addEventListener('change', showPeriod);
        controls.leave_start.addEventListener('change', showPeriod);
        apply(false);
        return;
    }

    const builder = document.getElementById('builder');
    const rows = document.getElementById('fieldRows');
    const add = document.getElementById('addField');
    const preview = document.getElementById('formsPreview');
    function renumber() {
        Array.from(rows.children).forEach((row, i) => {
            row.querySelectorAll('[data-key]').forEach(field => {
                field.name = 'fields[' + i + '][' + field.dataset.key + ']';
            });
            row.querySelector('[data-action=up]').disabled = !i;
            row.querySelector('[data-action=down]').disabled = !row.nextElementSibling;
            row.querySelector('[data-action=remove]').disabled = rows.childElementCount === 1;
        });
        add.disabled = rows.childElementCount >= 30;
    }
    function append(field = {}) {
        const row = document.getElementById('fieldRow').content.firstElementChild.cloneNode(true);
        row.querySelector('[data-key=label]').value = field.label ?? '';
        const type = row.querySelector('[data-key=type]');
        const options = row.querySelector('[data-key=options]');
        type.value = field.type ?? 'text';
        options.value = field.options ?? '';
        function showOptions() {
            const choice = type.value === 'choice';
            options.parentElement.hidden = options.disabled = !choice;
            options.required = choice;
        }
        type.onchange = showOptions;
        showOptions();
        row.querySelector('[data-key=required]').checked = !!field.required;
        rows.append(row);
        return row;
    }
    data.forEach(append);
    if (!rows.childElementCount) append();
    renumber();
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const row = button.closest('.form-row');
        const action = button.dataset.action;
        let focus = row;
        if (action === 'remove') {
            if (row.querySelector('input').value && !confirm('이 입력 항목을 삭제할까요?')) return;
            focus = row.nextElementSibling || row.previousElementSibling;
            row.remove();
        } else if (action === 'up') row.previousElementSibling.before(row);
        else row.nextElementSibling.after(row);
        renumber();
        focus.querySelector('input').focus();
    });
    add.onclick = () => {
        append().querySelector('input').focus();
        renumber();
    };
    document.getElementById('previewFields').onclick = () => {
        const fields = Array.from(rows.children, row => ({
            label: row.querySelector('[data-key=label]').value || '항목 이름',
            type: row.querySelector('[data-key=type]').value,
            options: row.querySelector('[data-key=options]').value,
            required: row.querySelector('[data-key=required]').checked
        }));
        if (builder.elements.doc_type.value === 'leave') {
            fields.unshift(...['휴가 시작일','휴가 종료일'].map(label => ({label, type:'date', required:true})));
        }
        render(preview.querySelector('.form-pair'), fields);
        preview.showModal();
    };
    preview.querySelector('button').onclick = () => preview.close();
    const save = builder.querySelector('button[type=submit]');
    save.disabled = false;
    builder.addEventListener('submit', () => { save.disabled = true; });
})();
