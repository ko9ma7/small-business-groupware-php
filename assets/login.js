(() => {
    const form = document.querySelector('.auth form');
    const password = form.elements.password;
    const toggle = document.getElementById('showPassword');
    const caps = document.getElementById('caps');
    const submit = form.querySelector('[type=submit]');
    toggle.hidden = false;
    function reveal(show) {
        password.type = show ? 'text' : 'password';
        toggle.textContent = show ? '숨기기' : '보기';
        toggle.setAttribute('aria-pressed', String(show));
        toggle.setAttribute('aria-label', show ? '비밀번호 숨기기' : '비밀번호 보기');
    }
    reveal(false);
    toggle.addEventListener('click',()=>reveal(password.type === 'password'));
    function showCaps(event) {
        caps.hidden = !event.getModifierState?.('CapsLock');
    }
    password.addEventListener('keydown', showCaps);
    password.addEventListener('keyup', showCaps);
    password.addEventListener('blur',()=>{ caps.hidden=true; });
    form.addEventListener('submit',()=>{
        reveal(false);
        submit.disabled = true;
        form.setAttribute('aria-busy','true');
    });
    window.addEventListener('pageshow',event=>{
        submit.disabled = false;
        form.removeAttribute('aria-busy');
        if (event.persisted) {
            reveal(false);
            password.value = '';
            location.replace(form.getAttribute('action'));
        }
    });
})();
