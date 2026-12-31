(() => {
    const trigger = document.getElementById('erpFind');
    const source = document.getElementById('erpFindData');
    if (!trigger || !source) return;
    const {uid, company, entries} = JSON.parse(source.textContent);
    const endpoint = new URL('erp.php', location.href);
    const pinKey = 'erp-pins:' + endpoint.pathname + ':' + uid + ':' + company;
    const normalize = value => value.normalize('NFC').toLowerCase().replace(/\s+/g, '');
    const initials = value => value.replace(/[·._\/-]/g,'').replace(/[가-힣]/g, c => 'ㄱㄲㄴㄷㄸㄹㅁㅂㅃㅅㅆㅇㅈㅉㅊㅋㅌㅍㅎ'[Math.floor((c.charCodeAt(0)-44032)/588)]);
    // Storage supplies only the ordering of links authorized by this response.
    const available = new Map();
    for (const entry of entries) {
        if (available.has(entry.url)) continue;
        const url = new URL(entry.url, endpoint);
        const local = url.pathname === endpoint.pathname && url.searchParams.get('company') === String(company);
        const settings = entry.url === 'admin.php' || entry.url === 'organization_admin.php?tab=people&company_id=' + company;
        if (url.origin !== endpoint.origin || (!local && !settings)) continue;
        const label = normalize(entry.title);
        const text = [label, normalize(entry.detail || ''), normalize(entry.group)].join(' ');
        available.set(entry.url, {...entry, label, text, initialLabel: initials(label), initials: initials(text)});
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text) node.textContent = text;
        return node;
    }
    const dialog = el('dialog', 'ef-dialog');
    dialog.id = 'erpFinder';
    dialog.setAttribute('aria-labelledby', 'ef-label');
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.setAttribute('aria-controls', dialog.id);
    trigger.setAttribute('aria-keyshortcuts', 'Control+K Meta+K');
    const bar = el('header');
    const label = el('label', '', 'ERP 빠른 찾기');
    label.id = 'ef-label';
    label.htmlFor = 'ef-input';
    const close = el('button', 'ef-close', '닫기');
    close.type = 'button';
    close.onclick = () => dialog.close();
    bar.append(label, close);
    const input = el('input');
    input.type = 'search';
    input.id = 'ef-input';
    input.autocomplete = 'off';
    input.placeholder = '메뉴, 거래처, 품목, 문서 번호 검색';
    input.maxLength = 100;
    input.setAttribute('aria-describedby', 'ef-help');
    input.setAttribute('enterkeyhint','go');
    const status = el('div','ef-status');
    status.setAttribute('role', 'status');
    const results = el('div', 'ef-results');
    const help = el('footer', '', '별표를 누르면 이 브라우저에서만 상단에 고정됩니다.');
    help.id = 'ef-help';
    help.append(el('span', '', '↑ ↓ 이동　Enter 열기　Esc 닫기'));
    dialog.append(bar, input, status, results, help);
    document.body.append(dialog);

    let pinned = new Set();
    let persistent = true;
    let limit;
    function loadPins() {
        if (!persistent) return;
        try {
            const saved = JSON.parse(localStorage.getItem(pinKey) || '[]');
            if (Array.isArray(saved)) pinned = new Set(saved.filter(url => available.has(url)));
        } catch { persistent = false; }
    }
    function togglePin(entry) {
        const add = !pinned.has(entry.url);
        if (add) pinned.add(entry.url);
        else pinned.delete(entry.url);
        try {
            localStorage.setItem(pinKey, JSON.stringify([...pinned]));
        } catch { persistent = false; }
        render(entry.url);
        status.textContent = entry.title + (add ? ' 고정됨' : ' 고정 해제됨') + (persistent ? '' : ' · 이 화면을 닫으면 저장되지 않습니다.');
    }
    function render(keepFocus) {
        const query = input.value.toLowerCase().normalize('NFC').trim();
        const terms = query.split(/\s+/).filter(Boolean);
        const compact = normalize(query);
        const matches = [];
        if (!query) {
            for (const url of pinned) matches.push(available.get(url));
        }
        for (const entry of available.values()) {
            if (!query && pinned.has(entry.url)) continue;
            if (terms.every(t => entry.text.includes(t) || entry.initials.includes(t))) matches.push(entry);
        }
        if (query) {
            const score = e => {
                if (e.label === compact || e.initialLabel === compact) return 0;
                if (e.label.startsWith(compact) || e.initialLabel.startsWith(compact)) return 1;
                return e.label.includes(compact) || e.initialLabel.includes(compact) ? 2 : 3;
            };
            matches.sort((a,b) => score(a)-score(b));
        }
        const body = document.createDocumentFragment();
        status.textContent = query ? '검색 결과 ' + matches.length.toLocaleString('ko-KR') + '건' : '선택한 사업자에서 검색 · 한글 초성도 지원합니다.';
        if (!matches.length) body.append(el('p','ef-empty', query ? '일치하는 항목이 없습니다. 문서 번호나 짧은 단어로 다시 검색하세요.' : '현재 권한으로 열 수 있는 항목이 없습니다.'));
        let previous;
        let restore;
        for (const entry of matches.slice(0,limit)) {
            const isPinned = pinned.has(entry.url);
            const group = !query && isPinned ? '즐겨찾기' : entry.group;
            if (!query && previous !== group) body.append(el('h3','',group));
            previous = group;
            const row = el('div','ef-row');
            const link = el('a');
            link.href = entry.url;
            const title = el('span','ef-name',entry.title);
            if (entry.detail) title.append(el('small','',entry.detail));
            link.append(title);
            if (query || isPinned) link.append(el('span','ef-type',entry.group));
            const pin = el('button','ef-star', isPinned ? '★' : '☆');
            pin.type = 'button';
            pin.title = isPinned ? '고정 해제' : '즐겨찾기 고정';
            pin.setAttribute('aria-label', entry.title + ' 즐겨찾기');
            pin.setAttribute('aria-pressed', String(isPinned));
            pin.onclick = () => togglePin(entry);
            row.append(link,pin);
            body.append(row);
            if (keepFocus === entry.url) restore = pin;
        }
        if (matches.length > limit) {
            const more = el('button','ef-more','결과 더 보기 (' + limit + ' / ' + matches.length + ')');
            more.type = 'button';
            more.onclick = () => {
                const firstNew = limit;
                limit += 30;
                render();
                results.querySelectorAll('a')[firstNew]?.focus();
            };
            body.append(more);
        }
        results.replaceChildren(body);
        if (keepFocus) (restore || input).focus();
    }
    function reset() {
        limit = 30;
        results.scrollTop = 0;
        render();
    }
    function open() {
        if (!dialog.open) {
            loadPins();
            input.value = '';
            reset();
            if (document.activeElement === document.body) trigger.focus({preventScroll:true});
            dialog.showModal();
        }
        input.focus();
        input.select();
    }
    trigger.addEventListener('click', open);
    document.addEventListener('keydown', event => {
        if (event.isComposing || event.altKey || event.shiftKey || !(event.ctrlKey || event.metaKey) || (event.key.toLowerCase() !== 'k' && event.code !== 'KeyK')) return;
        if (!dialog.open && document.querySelector('dialog[open]')) return;
        event.preventDefault();
        open();
    });
    input.oninput = reset;
    dialog.addEventListener('keydown', event => {
        if (event.isComposing || event.keyCode === 229 || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            dialog.close();
        } else if (event.target === input && event.key === 'Enter') {
            event.preventDefault();
            results.querySelector('a')?.click();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            const links = Array.from(results.querySelectorAll('a,.ef-more'));
            const active = event.target.closest('.ef-row')?.querySelector('a') || event.target;
            const index = links.indexOf(active);
            const next = event.key === 'ArrowDown' ? links[index+1] : links[index-1] || input;
            event.preventDefault();
            next?.focus();
        }
    });
    dialog.onclick = event => {
        if (event.target !== dialog) return;
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
    };
})();
