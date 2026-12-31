(() => {
    const dialog = document.getElementById('weekComments');
    if (!dialog) return;
    dialog.innerHTML = `
        <div class="wc-head">
            <div><h2 id="weekCommentTitle">업무 코멘트 <span></span></h2><p></p></div>
            <button type="button" autofocus>닫기</button>
        </div>
        <div class="wc-list" role="region" aria-label="코멘트 목록" tabindex="0"></div>
        <form>
            <div class="wc-input">
                <textarea rows="3" aria-label="새 코멘트" placeholder="코멘트를 입력하세요"></textarea>
                <div class="wc-editor" hidden></div>
            </div>
            <div class="wc-notice"><span role="status"></span><button type="button" hidden>다시 불러오기</button></div>
            <div class="wc-actions"><button type="button">서식·이미지</button><button type="submit">코멘트 등록</button></div>
        </form>`;
    const get = selector => dialog.querySelector(selector);
    const list = get('.wc-list'), note = get('[role=status]'), retry = get('.wc-notice button');
    const rich = get('.wc-editor'), format = get('.wc-actions button'), plain = get('textarea');
    const close = get('.wc-head button'), submit = get('[type=submit]');
    let current, editor, assets;

    // Rebuild the limited markup used by the existing editor. Saved comments
    // may predate server-side validation and must never supply event handlers.
    function commentBody(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        const body = document.createElement('div');
        body.className = 'wc-content';
        function copy(source, target) {
            for (const child of source.childNodes) {
                if (child.nodeType === Node.TEXT_NODE) { target.append(child.data); continue; }
                if (child.nodeType !== Node.ELEMENT_NODE) continue;
                const tag = child.localName;
                if (['script','style','iframe','object','svg','math','template'].includes(tag)) continue;
                if (!/^(p|div|br|ol|ul|li|strong|b|em|i|s|del|u|a|img|blockquote|code|pre)$/.test(tag)) {
                    copy(child, target);
                    continue;
                }
                const clean = document.createElement(tag);
                if (tag === 'a') {
                    const href = child.getAttribute('href') || '';
                    if (/^https?:\/\//i.test(href)) {
                        clean.href = href;
                        clean.rel = 'noopener noreferrer';
                        clean.target = '_blank';
                    }
                } else if (tag === 'img') {
                    let src = child.getAttribute('src') || '';
                    if (/\/smwww\/[^/]*$/.test(location.pathname) && src.startsWith('uploads/')) {
                        src = '../smw/' + src;
                    }
                    if (!/^(?:\.\.\/smw\/)?uploads\/[\w/-]+\.(?:jpe?g|png|gif|webp)$/i.test(src)
                        && !/^data:image\/(?:jpe?g|png|gif|webp);base64,/i.test(src)) {
                        if (/^https?:\/\//i.test(src)) {
                            const link = document.createElement('a');
                            link.href = src;
                            link.rel = 'noopener noreferrer';
                            link.target = '_blank';
                            link.textContent = child.getAttribute('alt') || '외부 이미지 열기';
                            target.append(link);
                        }
                        continue;
                    }
                    clean.alt = child.getAttribute('alt') || '코멘트 이미지';
                    clean.src = src;
                }
                copy(child, clean);
                target.append(clean);
            }
        }
        copy(template.content, body);
        return body;
    }

    function draft() {
        if (editor) return commentBody(editor.getHTML());
        const body = document.createElement('p');
        plain.value.trim().split('\n').forEach((line, i) => {
            if (i) body.append(document.createElement('br'));
            body.append(line);
        });
        return body;
    }
    function hasContent(body) {
        return body.textContent.trim() || body.querySelector('img');
    }
    async function post(url, fields) {
        const data = new FormData();
        data.set('smw_csrf', dialog.dataset.csrf);
        for (const [key,value] of Object.entries(fields)) data.set(key, value);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 25000);
        try {
            const response = await fetch(url, {method:'POST', body:data, signal:controller.signal});
            if (response.status === 419) throw new Error('요청이 만료되었습니다. 새로고침 후 다시 시도하세요.');
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.msg || result.message || '요청을 처리하지 못했습니다.');
            return result;
        } catch (error) {
            if (error instanceof SyntaxError || error instanceof TypeError || error.name === 'AbortError') {
                throw new Error('서버 응답을 확인할 수 없습니다. 등록 여부를 먼저 확인하세요.');
            }
            throw error;
        } finally {
            clearTimeout(timeout);
        }
    }

    function render({data, current_uid}) {
        list.replaceChildren();
        if (!data.length) list.textContent = '아직 코멘트가 없습니다.';
        for (const item of data) {
            const entry = document.createElement('article');
            const byline = document.createElement('div');
            byline.className = 'wc-byline';
            const name = document.createElement('strong');
            name.textContent = [item.nickname, item.position].filter(Boolean).join(' ');
            const time = document.createElement('time');
            time.textContent = item.created_at.slice(0,16);
            byline.append(name, time);
            if (Number(item.user_id) === Number(current_uid)) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.textContent = '삭제';
                remove.onclick = () => {
                    if (confirm('이 코멘트를 삭제할까요?')) update('delete', {comment_id:item.id});
                };
                byline.append(remove);
            }
            entry.append(byline, commentBody(item.content));
            list.append(entry);
        }
        list.scrollTop = list.scrollHeight;
        get('h2 span').textContent = data.length + '건';
        document.querySelectorAll('[data-week-comment]').forEach(button => {
            if (button.dataset.weekComment !== current.ids) return;
            const count = button.querySelector(':scope > b');
            if (count) count.textContent = data.length;
        });
    }

    function controls() {
        submit.disabled = !current.loaded || current.busy || current.uploads > 0;
        list.inert = current.busy;
        get('.wc-input').inert = current.writing;
        close.disabled = current.writing;
        format.disabled = current.writing || current.formatting;
    }
    async function update(action, fields = {}) {
        const session = current;
        if (session.busy) return;
        session.busy = true;
        session.writing = action !== 'load';
        retry.hidden = true;
        note.textContent = session.writing ? '저장 중…' : '코멘트를 불러오는 중…';
        controls();
        try {
            const send = (operation, values) => post('task_comment_api.php', {action:operation, task_id:session.ids, ...values});
            if (session.writing) {
                await send(action, fields);
                if (current !== session) return;
                if (action === 'add') {
                    plain.value = '';
                    editor?.setHTML('');
                }
                session.writing = false;
                controls();
            }
            const result = await send('load');
            if (current !== session) return;
            render(result);
            session.loaded = true;
            note.textContent = action === 'delete' ? '삭제했습니다.' : action === 'add' ? '등록했습니다.' : '';
        } catch (error) {
            if (current !== session) return;
            session.loaded = false;
            note.textContent = error.message;
            retry.hidden = false;
        } finally {
            if (current === session) {
                session.busy = session.writing = false;
                controls();
            }
        }
    }

    retry.onclick = () => update('load');
    get('form').onsubmit = event => {
        event.preventDefault();
        if (event.submitter !== submit || submit.disabled) return;
        const body = draft();
        if (!hasContent(body)) {
            note.textContent = '등록할 코멘트를 입력하세요.';
            if (editor) editor.focus(); else plain.focus();
            return;
        }
        update('add', {content:editor ? body.innerHTML : body.outerHTML});
    };

    function loadEditor() {
        if (window.toastui?.Editor && !assets) return Promise.resolve();
        if (!assets) {
            const base = 'https://uicdn.toast.com/editor/latest/toastui-editor';
            const css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = base + '.min.css';
            const js = document.createElement('script');
            js.src = base + '-all.min.js';
            assets = Promise.all([css,js].map(node => new Promise((resolve, reject) => {
                node.onload = resolve;
                node.onerror = reject;
                document.head.append(node);
            })));
        }
        return assets;
    }
    format.onclick = async () => {
        const session = current;
        session.formatting = true;
        format.textContent = '편집기 여는 중…';
        controls();
        try {
            await loadEditor();
            if (session !== current || session.writing) return;
            const content = draft().outerHTML;
            rich.hidden = false;
            editor = new toastui.Editor({
                el:rich, height:'180px', initialEditType:'wysiwyg', hideModeSwitch:true, usageStatistics:false,
                toolbarItems:[['bold','italic','strike'],['image','link']],
                hooks:{addImageBlobHook:async (file, insert) => {
                    session.uploads++;
                    controls();
                    try {
                        const result = await post('upload_image.php', {file});
                        if (current === session) insert(result.url, '첨부 이미지');
                    } catch (error) {
                        if (current === session) note.textContent = error.message;
                    } finally {
                        session.uploads--;
                        if (current === session) controls();
                    }
                }}
            });
            editor.setHTML(content);
            plain.hidden = format.hidden = true;
            editor.focus();
        } catch {
            if (current !== session) return;
            editor?.destroy();
            editor = null;
            rich.hidden = format.hidden = true;
            plain.hidden = false;
            note.textContent = '서식 편집기를 열 수 없어 일반 입력을 사용합니다.';
            plain.focus();
        } finally {
            if (current === session) {
                session.formatting = false;
                format.textContent = '서식·이미지';
                controls();
            }
        }
    };

    function dismiss() {
        if (current.writing) return;
        if ((current.uploads || hasContent(draft())) && !confirm('작성 중인 코멘트를 지우고 닫을까요?')) return;
        current = null;
        editor?.destroy();
        editor = null;
        rich.replaceChildren();
        plain.value = '';
        dialog.close();
    }
    close.onclick = dismiss;
    dialog.oncancel = event => { event.preventDefault(); dismiss(); };
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-week-comment]');
        if (!button || dialog.open) return;
        current = {ids:button.dataset.weekComment, uploads:0, loaded:false, busy:false, writing:false, formatting:false};
        get('.wc-head p').textContent = button.dataset.title;
        get('h2 span').textContent = '';
        list.replaceChildren();
        rich.hidden = true;
        plain.hidden = format.hidden = false;
        format.textContent = '서식·이미지';
        dialog.showModal();
        update('load');
    });
})();
