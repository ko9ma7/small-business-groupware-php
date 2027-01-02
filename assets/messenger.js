(() => {
    const root = document.querySelector('#messenger');
    const peer = root.dataset.peer;
    const contacts = Array.from(root.querySelectorAll('nav a'));
    const thread = root.querySelector('#thread');
    const messages = root.querySelector('#messages');
    const older = root.querySelector('#older');
    const bottom = root.querySelector('#bottom');
    const form = root.querySelector('#compose');
    const picker = root.querySelector('#attachment');
    const status = root.querySelector('#status');
    const seen = new Set();
    let busy = false, sending = false, retryKey, retryBody, pending = false, receiptTimer;

    root.querySelector('#search').addEventListener('input', event => {
        const query = event.target.value.trim().toLowerCase();
        for (const link of contacts) link.hidden = !link.querySelector('span').textContent.toLowerCase().includes(query);
        root.querySelector('#empty').hidden = contacts.some(link => !link.hidden);
    });

    async function request(action, fields, file) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), file ? 45000 : 15000);
        try {
            const body = new FormData();
            for (const [key, value] of Object.entries({ action, peer, smw_csrf: root.dataset.csrf, ...fields })) {
                body.append(key, value);
            }
            if (picker) body.append('files', '1');
            if (file) body.append('attachment', file);
            const response = await fetch('messenger_api.php', {
                method: 'POST', signal: controller.signal, body
            });
            if (response.status === 419) throw new Error('요청이 만료되었습니다. 새로고침해 주세요.');
            if (response.status === 413) throw new Error('업로드 한도를 넘었습니다. OneDrive 링크로 공유하세요.');
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !Object.keys(data).length) {
                throw new Error(data.error || (response.status === 403 ? '로그인 상태와 사용 권한을 확인해 주세요.' : '대화에 연결할 수 없습니다. 다시 시도해 주세요.'));
            }
            return data;
        } finally {
            clearTimeout(timeout);
        }
    }

    function badges(unread) {
        for (const link of contacts) {
            const count = unread[link.dataset.id] || 0;
            const badge = link.querySelector('b');
            badge.hidden = !count;
            badge.textContent = count;
            badge.setAttribute('aria-label', '안 읽음 ' + count + '건');
        }
        const count = Object.values(unread).reduce((a, b) => a + b, 0);
        const badge = document.querySelector('#gwUnread');
        if (!badge) return;
        badge.hidden = !count;
        badge.textContent = count > 99 ? '99+' : count;
        badge.setAttribute('aria-label', '안 읽은 메시지 ' + count + '건');
    }

    const observer = new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (entry.isIntersecting && !document.hidden) {
                seen.add(entry.target.dataset.id);
                observer.unobserve(entry.target);
                delete entry.target.dataset.unread;
                clearTimeout(receiptTimer);
                receiptTimer = setTimeout(() => { if (seen.size) sync(); }, 300);
            }
        }
    }, { root: thread });

    function appendText(el, text) {
        let offset = 0;
        for (const match of text.matchAll(/https?:\/\/[^\s<>"']+/giu)) {
            const value = match[0].replace(/[.,!?;:。。，）\]}]+$/u, '');
            let url;
            try { url = new URL(value); } catch { continue; }
            if (url.username || url.password) continue;
            el.append(text.slice(offset, match.index));
            const link = document.createElement('a');
            link.href = url.href;
            link.textContent = value;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            el.append(link);
            offset = match.index + value.length;
        }
        el.append(text.slice(offset));
    }

    function appendFile(el, file) {
        const url = 'messenger_api.php?file=' + encodeURIComponent(file.message_id);
        if (file.mime_type.startsWith('image/')) {
            const preview = document.createElement('a');
            preview.href = url + '&preview=1';
            preview.target = '_blank';
            preview.rel = 'noopener noreferrer';
            const image = document.createElement('img');
            image.src = preview.href;
            image.alt = file.filename + ' 크게 보기';
            image.loading = 'lazy';
            preview.append(image);
            el.append(preview);
        }
        const download = document.createElement('a');
        download.href = url;
        download.download = file.filename;
        download.className = 'msg-file';
        download.textContent = '↓ ' + file.filename + ' (' + Math.ceil(file.file_size / 1024) + ' KB)';
        el.append(download);
    }

    function bubble(row, trackRead = true) {
        const article = document.createElement('article');
        article.dataset.id = row.id;
        const mine = Number(row.mine);
        if (mine) article.className = 'mine';
        const body = document.createElement('p');
        appendText(body, row.body);
        if (row.file) appendFile(body, row.file);
        const time = document.createElement('time');
        time.textContent = (mine ? '나 · ' : '상대 · ') + row.sent_at.slice(0, 16);
        article.append(body, time);
        if (trackRead && !mine && !row.read_at) {
            article.dataset.unread = '1';
            observer.observe(article);
        }
        return article;
    }

    function goBottom() {
        thread.scrollTop = thread.scrollHeight;
        bottom.hidden = true;
    }

    async function sync(previous = false) {
        if (busy) { pending = true; return; }
        busy = true;
        const cursor = (previous ? messages?.firstElementChild : messages?.lastElementChild)?.dataset.id || '0';
        const read = Array.from(seen).slice(0, 100);
        try {
            if (older) older.disabled = true;
            const data = await request(previous ? 'older' : 'sync', {cursor, seen: read.join(',')});
            read.forEach(id => seen.delete(id));
            badges(data.unread);
            if (!retryKey) status.textContent = '';
            if (!thread) return;
            const height = thread.scrollHeight;
            const nearBottom = height - thread.scrollTop - thread.clientHeight < 80;
            const rows = data.messages.map(row => bubble(row));
            if (previous || cursor === '0') older.hidden = !data.more;
            if (previous) {
                messages.prepend(...rows);
                thread.scrollTop += thread.scrollHeight - height;
            } else if (rows.length) {
                messages.append(...rows);
                if (nearBottom || cursor === '0' || rows.at(-1).className === 'mine') goBottom();
                else bottom.hidden = false;
                if (cursor !== '0' && data.more) pending = true;
            }
            root.querySelector('#welcome').hidden = !!messages.childElementCount;
        } catch (error) {
            status.textContent = error.constructor === Error ? error.message : '연결을 확인해 주세요. 다시 불러오는 중입니다.';
        } finally {
            busy = false;
            if (older) older.disabled = false;
            if (pending) { pending = false; sync(); }
        }
    }

    if (form) {
        const archive = root.querySelector('#msgArchive');
        const query = root.querySelector('#msgQuery');
        const summary = root.querySelector('#msgSummary');
        const hits = root.querySelector('#msgHits');
        const more = root.querySelector('#msgMore');
        let serial = 0, criteria;
        async function search(previous = false) {
            const ticket = ++serial;
            if (!previous) {
                criteria = { kind: query.elements.kind.value, term: query.elements.term.value.trim() };
                hits.replaceChildren();
                more.hidden = true;
            }
            more.disabled = true;
            summary.textContent = '대화를 검색하고 있습니다.';
            try {
                const data = await request('search', { ...criteria, cursor: hits.lastElementChild?.dataset.id || 0 });
                if (ticket !== serial) return;
                hits.append(...data.messages.map(row => bubble(row, false)));
                const count = hits.childElementCount;
                summary.textContent = count ? '최신순 · ' + count + '건 표시' : '조건에 맞는 메시지가 없습니다.';
                more.hidden = !data.more;
                if (!previous) hits.parentElement.scrollTop = 0;
            } catch (error) {
                if (ticket === serial) summary.textContent = error.constructor === Error ? error.message : '검색하지 못했습니다. 다시 시도해 주세요.';
            } finally {
                if (ticket === serial) more.disabled = false;
            }
        }
        root.querySelector('#msgFind').onclick = () => {
            archive.showModal();
            search();
        };
        root.querySelector('#msgClose').onclick = () => archive.close();
        archive.onclose = () => { serial++; hits.replaceChildren(); };
        query.onsubmit = event => { event.preventDefault(); search(); };
        query.elements.kind.onchange = () => search();
        more.onclick = () => search(true);

        older.onclick = () => sync(true);
        bottom.onclick = goBottom;
        thread.onscroll = () => {
            if (thread.scrollHeight - thread.scrollTop - thread.clientHeight < 20) bottom.hidden = true;
        };
        const input = form.querySelector('textarea');
        const button = form.querySelector('[type=submit]');
        const attach = form.querySelector('#attach');
        const selected = form.querySelector('#selectedFile');
        let file, retryFile;
        function selectFile(value) {
            if (!picker) return;
            picker.value = '';
            if (value && (!value.size || value.size > 2097152)) {
                selected.hidden = false;
                selected.querySelector('span').textContent = '1바이트~2MB 파일을 선택하세요. 큰 파일은 OneDrive 링크로 보내세요.';
                file = null;
                return;
            }
            file = value;
            selected.hidden = !file;
            selected.querySelector('span').textContent = file ? file.name + ' · ' + Math.ceil(file.size / 1024) + ' KB' : '';
        }
        if (picker) {
            attach.onclick = () => picker.click();
            picker.onchange = () => selectFile(picker.files[0]);
            selected.querySelector('button').onclick = () => { selectFile(null); attach.focus(); };
            input.onpaste = event => {
                const image = event.clipboardData.files[0];
                if (!sending && image?.type.startsWith('image/')) {
                    event.preventDefault();
                    selectFile(image);
                }
            };
        }
        input.onkeydown = event => {
            if (!event.isComposing && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                form.requestSubmit();
            }
        };
        form.onsubmit = async event => {
            event.preventDefault();
            if (sending || (!file && (!input.value.trim() || (selected && !selected.hidden)))) return;
            sending = button.disabled = input.readOnly = true;
            if (picker) attach.disabled = selected.querySelector('button').disabled = true;
            if (!retryKey || retryBody !== input.value || retryFile !== file) {
                retryBody = input.value;
                retryFile = file;
                retryKey = Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
            }
            try {
                await request('send', { body: retryBody, key: retryKey }, file);
                input.value = '';
                selectFile(null);
                retryKey = retryBody = retryFile = null;
                status.textContent = '';
                sync();
            } catch (error) {
                status.textContent = error.constructor === Error ? error.message : '전송 결과를 확인할 수 없습니다. 다시 전송해 주세요.';
            } finally {
                sending = button.disabled = input.readOnly = false;
                if (picker) attach.disabled = selected.querySelector('button').disabled = false;
                input.focus();
            }
        };
        window.addEventListener('beforeunload', event => {
            if (input.value.trim() || file) { event.preventDefault(); event.returnValue = ''; }
        });
    }
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            observer.takeRecords();
            messages?.querySelectorAll('[data-unread]').forEach(el => {
                observer.unobserve(el);
                observer.observe(el);
            });
            sync();
        }
    });
    sync();
    setInterval(() => { if (!document.hidden && !busy) sync(); }, 5000);
})();
