(() => {
    const form = document.getElementById('draftForm');
    const submit = form.querySelector('button[type=submit]');
    const zone = document.getElementById('evidence');
    const limits = JSON.parse(zone.dataset.limits);
    const input = document.getElementById('draftFiles');
    const choose = document.getElementById('chooseEvidence');
    const list = document.getElementById('evidenceList');
    const status = document.getElementById('evidenceStatus');
    const base = new URL('assets/pdfjs/', document.baseURI).href;
    const entries = new Set();
    const allFiles = () => Array.from(entries).flatMap(entry => entry.files);
    const bytes = files => files.reduce((n,f) => n + f.size, 0);
    const size = n => n && n<1048576 ? Math.ceil(n/1024).toLocaleString('ko-KR')+' KB' : (n / 1048576).toLocaleString('ko-KR',{maximumFractionDigits:2}) + ' MB';
    let chain = Promise.resolve();
    let sending = false;
    let inlinePending = 0;
    const policy = () => form.elements.form_id.selectedOptions[0]?.dataset.evidence || 'optional';
    form.addEventListener('formpolicychange',refresh);
    function refresh() {
        const files = allFiles();
        const problem = Array.from(entries).some(item => item.error);
        const busy = Array.from(entries).some(item => item.pending);
        const large = bytes(files) + 4096 >= limits.post;
        const disabled = policy()==='off';
        const required = policy()==='required';
        zone.hidden = disabled && !entries.size;
        choose.disabled = disabled;
        document.getElementById('evidenceHeading').textContent = '견적서 · 증빙 첨부' + (required ? ' (필수)' : '');
        const note = disabled && entries.size ? '이 양식에는 첨부할 수 없습니다. 파일을 제거하거나 이전 양식을 선택하세요.' :
            required && !entries.size ? '증빙 파일을 한 개 이상 첨부하세요.' :
            problem ? '오류가 있는 파일을 제거하고 다시 추가하세요.' :
            busy ? '증빙을 준비하고 있습니다.' : large ? '전체 용량을 줄여 주세요.' : '';
        status.textContent = (note ? note + ' ' : '') + '저장 파일 ' + files.length + ' / ' + limits.count
            + '개 · ' + size(bytes(files)) + ' / 전체 ' + size(limits.post) + ' · 개별 ' + size(limits.file) + ' 이하';
        status.classList.toggle('file-error',problem || large || (disabled && !!entries.size));
        form.elements.expected_files.value = files.length;
        submit.disabled = !!note || inlinePending>0 || sending || form.dataset.ready !== '1';
    }

    function fail(message) { throw new Error(message); }
    const encode = (canvas,type,quality) => new Promise(resolve => canvas.toBlob(resolve,type,quality));
    async function pageFile(width,height,draw,name) {
        if (!Number.isFinite(width+height) || Math.min(width,height)<1 || Math.max(width,height)>2300) fail('잘못된 페이지 크기입니다.');
        const canvas = document.createElement('canvas');
        canvas.width = Math.ceil(width);
        canvas.height = Math.ceil(height);
        try {
            const ctx = canvas.getContext('2d',{alpha:false});
            ctx.fillStyle = '#fff';
            ctx.fillRect(0,0,canvas.width,canvas.height);
            await draw(ctx);
            let blob = await encode(canvas,'image/webp',.92);
            if (blob?.type !== 'image/webp' && limits.gd) blob = await encode(canvas,'image/jpeg',.97);
            if (!blob || !['image/webp','image/jpeg'].includes(blob.type)) fail('WebP 변환이 지원되는 최신 브라우저에서 다시 선택하세요.');
            return new File([blob],name+(blob.type==='image/webp'?'.webp':'.jpg'),{type:blob.type});
        } finally {
            canvas.width = canvas.height = 0;
        }
    }
    async function prepare(item,source,inline=false) {
        const name = source.name.replace(/\.[^.]+$/,'').slice(0,210);
        const room = limits.count - allFiles().length;
        const check = n => {
            if (n>room) fail('저장 가능 개수를 초과합니다. PDF는 한 쪽에 파일 1개입니다.');
        };
        if (!inline) check(1);
        if (!window.FormDataEvent) fail('파일 첨부를 지원하는 최신 브라우저를 사용하세요.');
        if (!source.size || source.size>52428800) fail('비어 있지 않은 50 MB 이하 원본을 선택하세요.');
        if (/\.pdf$/i.test(source.name)) {
            const pdf = await import(base + 'pdf.min.js').catch(() => fail('PDF 변환기를 불러오지 못했습니다. assets/pdfjs 폴더와 브라우저를 확인하세요.'));
            pdf.GlobalWorkerOptions.workerSrc = base+'pdf.worker.min.js';
            const task = pdf.getDocument({
                data:new Uint8Array(await source.arrayBuffer()), cMapUrl:base+'cmaps/', cMapPacked:true,
                standardFontDataUrl:base+'standard_fonts/', wasmUrl:base+'wasm/', iccUrl:base+'iccs/',
                isEvalSupported:false, stopAtErrors:true
            });
            try {
                const doc = await task.promise.catch(e => fail(e.name==='PasswordException' ?
                    '암호가 없는 PDF를 선택하세요.' : 'PDF를 열지 못했습니다. 원본과 변환기 설치를 확인하세요.'));
                check(doc.numPages);
                const converted = [];
                for (let i=1;i<=doc.numPages;i++) {
                    if (!entries.has(item)) return [];
                    item.note.textContent = i+' / '+doc.numPages+'쪽 변환 중';
                    const page = await doc.getPage(i);
                    const unit = page.getViewport({scale:1});
                    const viewport = page.getViewport({scale:2200/Math.max(unit.width,unit.height)});
                    const file = await pageFile(viewport.width,viewport.height,
                        canvasContext => page.render({canvasContext,viewport}).promise, name+'-'+String(i).padStart(2,'0'));
                    page.cleanup();
                    if (file.size>limits.file) fail(i+'쪽이 파일당 용량을 초과했습니다.');
                    converted.push(file);
                }
                return converted;
            } finally { await task.destroy(); }
        }
        if (/\.(png|jpe?g|webp)$/i.test(source.name)) {
            const image = new Image();
            image.src = URL.createObjectURL(source);
            try {
                await image.decode();
                const scale = Math.min(1,2200/Math.max(image.naturalWidth,image.naturalHeight));
                const w = image.naturalWidth*scale, h = image.naturalHeight*scale;
                return [await pageFile(w,h,ctx=>ctx.drawImage(image,0,0,w,h),name)];
            } finally { URL.revokeObjectURL(image.src); }
        }
        if (!/\.(docx?|xlsx?|pptx?|txt|csv|zip)$/i.test(source.name)) fail('지원하지 않는 파일 형식입니다.');
        return [source];
    }
    window.smwInsertApprovalImage = async (blob,callback) => {
        inlinePending++;
        refresh();
        try {
            const ext = {'image/jpeg':'jpg','image/png':'png','image/webp':'webp'}[blob.type];
            if (!ext) fail('JPG, PNG 또는 WebP 이미지를 선택하세요.');
            const [file] = await prepare({},new File([blob],'image.'+ext,{type:blob.type}),true);
            const data = new FormData();
            data.append('file',file);
            data.append('smw_csrf',form.elements.smw_csrf.value);
            const response = await fetch('upload_image.php?source=approval',{method:'POST',body:data});
            const result = await response.json();
            if (!result.success) fail(result.message || '본문 이미지 저장에 실패했습니다.');
            callback(result.url,'본문 이미지');
        } catch (e) {
            alert(/[가-힣]/.test(e.message) ? e.message : '본문 이미지를 저장하지 못했습니다. 다시 선택해 주세요.');
        } finally { inlinePending--; refresh(); }
    };

    function add(sources) {
        if (policy()==='off') return;
        for (const source of sources) {
            const item = {pending:true,files:[],urls:[],note:document.createElement('small')};
            entries.add(item);
            const row = document.createElement('li');
            const label = document.createElement('div');
            label.textContent = source.name;
            item.note.textContent = '준비 중';
            label.append(item.note);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'gw-btn';
            remove.textContent = '제거';
            remove.setAttribute('aria-label',source.name+' 제거');
            remove.onclick = () => {
                entries.delete(item);
                item.urls.forEach(url=>URL.revokeObjectURL(url));
                row.remove();
                refresh();
                choose.focus();
            };
            row.append(label,remove);
            list.append(row);
            chain = chain.then(async () => {
                if (!entries.has(item)) return;
                try {
                    const files = await prepare(item,source);
                    if (!entries.has(item)) return;
                    if (files.some(file=>file.size>limits.file)) fail('파일당 용량을 초과했습니다.');
                    item.files = files;
                    const images = files.filter(f=>['image/jpeg','image/webp'].includes(f.type));
                    item.note.textContent = (images.length ? 'WebP '+images.length+'장' : '원본 1개')+' · '+size(bytes(files));
                    if (images.length) {
                        const strip = document.createElement('div');
                        strip.className = 'evidence-pages';
                        for (const file of images) {
                            const img = new Image();
                            img.alt = file.name;
                            img.loading = 'lazy';
                            img.src = URL.createObjectURL(file);
                            item.urls.push(img.src);
                            strip.append(img);
                        }
                        row.append(strip);
                    }
                } catch (e) {
                    item.error = true;
                    item.note.className = 'file-error';
                    item.note.textContent = /[가-힣]/.test(e.message) ? e.message : '파일을 변환하지 못했습니다. 원본을 확인하세요.';
                } finally { item.pending=false; refresh(); }
            });
        }
        refresh();
    }
    choose.onclick = () => input.click();
    input.onchange = () => { add(Array.from(input.files)); input.value=''; };
    zone.ondragover = e => { e.preventDefault(); zone.classList.add('dragging'); };
    zone.ondragleave = () => zone.classList.remove('dragging');
    zone.ondrop = e => { e.preventDefault(); zone.classList.remove('dragging'); add(e.dataTransfer.files); };
    zone.addEventListener('paste', e => {
        if (e.clipboardData.files.length) { e.preventDefault(); add(e.clipboardData.files); }
    });
    form.addEventListener('formdata',e=>{
        for (const file of allFiles()) e.formData.append('attachments[]',file,file.name);
    });
    form.addEventListener('submit', event => {
        if (submit.disabled) { event.preventDefault(); return; }
        try {
            document.getElementById('real_content').value = editor.getHTML();
            const data = new FormData(form);
            const files = allFiles();
            if (data.getAll('attachments[]').length !== files.length) fail('첨부 전송을 지원하는 최신 브라우저에서 다시 시도하세요.');
            let total = bytes(files);
            for (const value of data.values()) if (typeof value==='string') total += new Blob([value]).size;
            if (total + (files.length+10)*1024 > limits.post) fail('본문과 증빙이 서버 전송 한도를 초과했습니다. 첨부 용량을 줄여 주세요.');
            sending = true;
            submit.disabled = true;
        } catch (e) {
            event.preventDefault();
            status.classList.add('file-error');
            status.textContent = /[가-힣]/.test(e.message) ? e.message : '작성 내용을 확인하지 못해 상신을 중단했습니다.';
            status.scrollIntoView({block:'center'});
        }
    });
    window.addEventListener('pageshow',()=>{ sending=false; refresh(); });
    refresh();
})();
