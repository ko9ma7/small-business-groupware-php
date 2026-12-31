(() => {
    const report = document.querySelector('.em-report');
    if (!report) return;
    document.getElementById('emPrint').onclick = () => window.print();
    // Hover, tap or focus keeps both readouts on the same days, even when one amount is zero.
    const charts = Array.from(report.querySelectorAll('.em-bars'), bars => ({
        buttons: bars.querySelectorAll('button'),
        fields: bars.closest('.em-chart').querySelector('.em-readout').children
    }));
    function inspect(index) {
        for (const {buttons, fields} of charts) {
            if (buttons[index].getAttribute('aria-pressed') === 'true') continue;
            buttons.forEach((button, i) => button.setAttribute('aria-pressed', String(i === index)));
            JSON.parse(buttons[index].dataset.label).forEach((text, i) => { fields[i].textContent = text; });
        }
    }
    for (const {buttons} of charts) {
        buttons.forEach((button, i) => {
            button.onclick = button.onfocus = button.onmouseenter = () => inspect(i);
        });
    }
    const form = report.querySelector('.em-filter');
    const {from, to} = form.elements;
    const auto = document.getElementById('emAuto');
    const url = new URL(location.href);
    auto.parentElement.hidden = false;
    auto.checked = url.searchParams.get('watch') === '1';
    let timer;
    function schedule() {
        clearTimeout(timer);
        if (!auto.checked || document.hidden) return;
        timer = setTimeout(() => {
            if (!document.querySelector('dialog[open]') && document.activeElement?.form !== form) {
                location.replace(url);
            } else schedule();
        }, 300000);
    }
    auto.onchange = () => {
        if (auto.checked) url.searchParams.set('watch','1');
        else url.searchParams.delete('watch');
        history.replaceState(null,'',url);
        schedule();
    };
    document.addEventListener('visibilitychange',schedule);
    schedule();
    form.addEventListener('input', () => {
        // Prevent auto refresh while a date is being edited.
        if (auto.checked) { auto.checked=false; auto.onchange(); }
        const days = (to.valueAsNumber - from.valueAsNumber) / 86400000 + 1;
        to.setCustomValidity(days < 1 ? '종료일은 시작일과 같거나 늦어야 합니다.' :
            days > 366 ? '한 번에 최대 366일까지 조회할 수 있습니다.' : '');
    });
})();
