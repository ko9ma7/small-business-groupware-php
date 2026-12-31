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
            if (field.type === 'number' && /금액|단가|예산|비용/.test(field.label) && /원/.test(field.label)) {
                const hint = document.createElement('small');
                hint.className = 'won-hint';
                hint.setAttribute('aria-live','polite');
                const display = () => {
                    hint.textContent = input.value ? input.value.replace(/^-?\d+/, digits => digits.replace(/\B(?=(\d{3})+(?!\d))/g,',')) + '원' : '';
                };
                input.addEventListener('input', display);
                input.addEventListener('paste', event => {
                    const amount = event.clipboardData.getData('text').trim();
                    if (/^\d{1,3}(,\d{3})+(\.\d+)?\s*원?$/.test(amount)) {
                        event.preventDefault();
                        input.value = amount.replace(/[,\s원]/g,'');
                        input.dispatchEvent(new Event('input', {bubbles:true}));
                    }
                });
                label.append(hint);
                display();
            }
            container.append(label);
        });
    }

    const preview = document.getElementById('formsPreview');
    function showPreview(name, type, fields) {
        if (type === 'leave') {
            fields = [...['휴가 시작일','휴가 종료일'].map(label => ({label, type:'date', required:true})), ...fields];
        }
        preview.querySelector('h2').textContent = (name || '새 양식') + ' · 미리보기';
        render(preview.querySelector('.form-pair'), fields);
        preview.showModal();
    }
    if (preview) preview.querySelector('button').onclick = () => preview.close();

    const catalog = document.getElementById('formCatalog');
    if (catalog) {
        const search = document.getElementById('formSearch');
        const category = document.getElementById('formCategory');
        const status = document.getElementById('formStatus');
        const normalize = text => text.toLowerCase().replace(/\s+/g,'');
        const entries = Array.from(catalog.querySelectorAll('.form-entry'), row => {
            const item = data[row.dataset.id];
            const text = normalize([item.name,item.company_name || '전체 회사',item.category,...item.fields.map(f=>f.label)].join(' '));
            row.querySelector('[data-preview]').onclick=()=>showPreview(item.name,item.doc_type,item.fields);
            return {row,text};
        });
        function filter() {
            const keyword = normalize(search.value);
            let count = 0;
            for (const {row,text} of entries) {
                row.hidden = (status.value==='current' ? row.dataset.state==='trash' : row.dataset.state!==status.value)
                    || (category.value && row.dataset.category!==category.value) || !text.includes(keyword);
                if (!row.hidden) ++count;
            }
            document.getElementById('formCount').textContent = '양식 ' + count + '개';
            document.getElementById('formEmpty').hidden = count>0;
        }
        search.oninput = category.onchange = status.onchange = filter;
        filter();
        catalog.addEventListener('submit',event=>{
            if (event.submitter?.value !== 'trash') return;
            const item = data[event.target.closest('.form-entry').dataset.id];
            if (!confirm('‘'+item.name+'’ 양식을 휴지통으로 옮길까요? 기본 결재선 연결이 해제됩니다. 기존 문서는 유지됩니다.')) event.preventDefault();
        });
        return;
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
            draft.dispatchEvent(new Event('formpolicychange'));
            render(container, form?.fields ?? [], cache.get(key));
            showPeriod();
        }
        controls.form_id.addEventListener('change', () => apply(true));
        controls.doc_type.addEventListener('change', showPeriod);
        controls.leave_start.addEventListener('change', showPeriod);
        const picker = document.getElementById('draftPicker');
        if (picker) {
            const search = picker.querySelector('input');
            const buttons = [...picker.querySelectorAll('[data-form-id]')];
            function filter() {
                const term = search.value.toLowerCase().replace(/\s+/g,'');
                let count=0;
                for (const button of buttons) {
                    button.hidden = !button.textContent.toLowerCase().replace(/\s+/g,'').includes(term);
                    if (!button.hidden) count++;
                }
                picker.querySelector('p').hidden = count>0;
            }
            document.getElementById('draftChoose').onclick = () => {
                search.value='';
                filter();
                picker.showModal();
            };
            search.oninput = filter;
            picker.querySelector('[data-close]').onclick = () => picker.close();
            for (const button of buttons) {
                button.onclick = () => {
                    controls.form_id.value = button.dataset.formId;
                    apply(true);
                    picker.close();
                    controls.form_id.focus();
                };
            }
        }
        apply(false);
        return;
    }

    const builder = document.getElementById('builder');
    const rows = document.getElementById('fieldRows');
    const add = document.getElementById('addField');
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
        showPreview(builder.elements.name.value,builder.elements.doc_type.value,fields);
    };
    const save = builder.querySelector('button[type=submit]');
    save.disabled = false;
    builder.addEventListener('submit', () => { save.disabled = true; });
})();
