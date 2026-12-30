(() => {
    const menu = document.querySelector('.ew-show');
    if (!menu) return;
    const guide = document.getElementById('ewGuide');
    const help = document.querySelector('.ew-guide');
    const create = document.querySelector('.ew-create');
    menu.onclick = () => menu.setAttribute('aria-expanded', String(menu.getAttribute('aria-expanded') !== 'true'));
    guide.onclick = () => help.showModal();
    document.addEventListener('click', event => {
        if (create && !create.contains(event.target)) create.open = false;
        if (!event.target.closest('.ew-rail')) menu.setAttribute('aria-expanded','false');
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        if (create?.open) {
            create.open = false;
            create.querySelector('summary').focus();
        } else if (menu.getAttribute('aria-expanded')==='true') {
            menu.setAttribute('aria-expanded','false');
            menu.focus();
        }
    });
})();
