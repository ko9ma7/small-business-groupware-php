(() => {
    const staff = document.getElementById('org-staff');
    if (!staff) return;
    const search = document.getElementById('org-search');
    const choices = [...staff.querySelectorAll('.org-staff-list label')];
    const selected = document.getElementById('org-selected');
    const button = staff.querySelector('button[type=submit]');
    const selection = () => choices.filter(label => label.querySelector('input').checked);
    function update() {
        const names = selection().map(label => label.querySelector('span').firstChild.textContent.trim());
        selected.textContent = names.length ? names.length + '명 선택 · ' + names.join(', ') : '선택한 직원이 없습니다.';
        button.disabled = !names.length;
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
        const count = selection().length;
        const dept = document.getElementById('org_department').selectedOptions[0].textContent;
        const primary = staff.elements.is_primary.checked ? '주 소속 변경' : '기존 주 소속 유지';
        if (!count || !confirm(button.textContent + '\n' + selected.textContent + '\n' + dept + ' · ' + primary)) {
            event.preventDefault();
        }
    });
    update();
})();
