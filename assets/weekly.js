(() => {
    const byId = id => document.getElementById(id);
    const options = byId('wpOptions');
    document.querySelector('.wp-week input').onchange = event => {
        if (event.target.value) event.target.form.requestSubmit();
    };
    document.addEventListener('click', event => {
        if (!options.contains(event.target) || event.target.closest('button,a')) options.open = false;
    });
    document.addEventListener('keydown', event => {
        if (options.open && event.key === 'Escape') {
            event.preventDefault();
            options.open = false;
            options.querySelector('summary').focus();
        }
    });
    if (!byId('wpData')) return;
    const {people, periods, meeting, date} = JSON.parse(byId('wpData').textContent);
    const stage = byId('wpStage'), speaker = byId('wpSpeaker'), list = byId('wpList');
    const start = byId('wpStart'), end = byId('wpEnd'), outline = byId('wpOutline');
    let pages = [], at = 0, live = false;
    const node = (tag, cls, text) => {
        const el = document.createElement(tag);
        if (cls) el.className = cls;
        if (text != null) el.textContent = text;
        return el;
    };
    function sheet(person) {
        const el = node('section','wp-sheet');
        const head = node('header','wp-top');
        const title = node('h2','',person.name);
        title.append(node('span','',person.position));
        const label = node('div');
        label.append(node('b','','주간 업무 보고'),meeting);
        head.append(title,label);
        el.append(head);
        return el;
    }
    function pane(key) {
        const col = node('div','wp-pane '+key);
        const period = node('div','wp-period');
        period.append(node('b','',periods[key].title),node('span','',periods[key].range));
        col.append(period,node('div','wp-rows'));
        return col;
    }
    function task(item,continued) {
        const el = node('section','wp-task');
        const heading = node('div','wp-topic');
        const title = [item.category==='일반업무'?'':item.category,item.project].filter(Boolean).join(' · ');
        heading.append(node('span','',(title||'일반 업무')+(continued?' · 계속':'')),node('small','',item.date));
        const action = node('button');
        action.type = 'button';
        action.dataset.weekComment = item.ids.join(',');
        action.dataset.title = item.summary || title;
        action.append('코멘트 ',node('b','',item.comments));
        el.append(heading,action);
        return el;
    }
    // Fit at the actual display size. Split long text by measured line breaks, never clip it.
    function columnPages(person,key,measure) {
        const columns = [];
        let col, rows;
        function next() {
            col = pane(key);
            measure.replaceChildren(col);
            columns.push(col);
            rows = col.lastChild;
        }
        const fits = () => rows.scrollHeight <= rows.clientHeight + 1;
        next();
        for (const item of person[key]) {
            let part = task(item,false);
            const lines = [node('strong','',item.summary||'업무 내용')];
            for (const result of item.results) {
                const p = node('p','',result.text);
                if (result.date) p.append(node('time','',result.date));
                lines.push(p);
            }
            part.lastChild.before(...lines);
            rows.append(part);
            if (fits()) continue;
            if (rows.children.length > 1) {
                part.remove();
                next();
                rows.append(part);
                if (fits()) continue;
            }
            for (const line of lines) line.remove();
            for (let line of lines) {
                part.lastChild.before(line);
                if (fits()) continue;
                if (part.children.length > 3) {
                    line.remove();
                    next();
                    rows.append(part = task(item,true));
                    part.lastChild.before(line);
                }
                while (!fits()) {
                    const chars = Array.from(line.firstChild.textContent);
                    const stamp = line.querySelector('time');
                    stamp?.remove();
                    let low = 0, high = chars.length - 1;
                    while (low < high) {
                        const mid = Math.ceil((low+high)/2);
                        line.textContent = chars.slice(0,mid).join('');
                        if (fits()) low = mid;
                        else high = mid-1;
                    }
                    if (!low) {
                        // A very small landscape window can fit only the heading. Keep it scrollable.
                        line.textContent = chars.join('');
                        if (stamp) line.append(stamp);
                        break;
                    }
                    const stop = chars.lastIndexOf('.',low-1);
                    const space = chars.lastIndexOf(' ',low-1);
                    if (stop > low*.8) low = stop+1;
                    else if (space > low*.75) low = space+1;
                    line.textContent = chars.slice(0,low).join('');
                    const rest = line.cloneNode(false);
                    rest.textContent = chars.slice(low).join('');
                    if (stamp) rest.append(stamp);
                    next();
                    rows.append(part = task(item,true));
                    part.lastChild.before(rest);
                    line = rest;
                }
            }
        }
        return columns;
    }
    function deck(host) {
        const result = [];
        const narrow = host.clientWidth < 720;
        for (const [index,person] of people.entries()) {
            const probe = sheet(person);
            const body = node('div','wp-panes');
            probe.append(body);
            host.append(probe);
            const cols = {};
            for (const key of ['actual','plan']) cols[key] = person[key].length ? columnPages(person,key,body) : [];
            probe.remove();
            function add(parts) {
                const page = sheet(person);
                const content = node('div','wp-panes');
                content.append(...parts);
                page.append(content);
                result.push({index,page});
            }
            if (narrow) {
                for (const col of [...cols.actual,...cols.plan]) add([col]);
            } else {
                const length = Math.max(cols.actual.length,cols.plan.length);
                for (let i=0;i<length;i++) {
                    add(['actual','plan'].map(key => {
                        if (cols[key][i]) return cols[key][i];
                        const empty = pane(key);
                        empty.lastChild.append(node('div','wp-note',i?'앞 페이지에서 모두 확인했습니다.':'등록된 업무가 없습니다.'));
                        return empty;
                    }));
                }
            }
            for (const image of person.images) {
                const page = sheet(person);
                const box = node('div','wp-photo');
                const img = node('img');
                img.alt = image.title || '업무 첨부 사진';
                img.onerror = () => img.replaceWith(node('p','wp-note','첨부 사진을 불러오지 못했습니다.'));
                img.src = image.path;
                box.append(img,node('div','',[image.date,image.project,image.title].filter(Boolean).join(' · ')));
                page.append(box);
                result.push({index,page});
            }
        }
        return result;
    }
    function show(number) {
        if (!pages.length) return;
        at = Math.max(0,Math.min(number,pages.length-1));
        const {index,page} = pages[at];
        stage.replaceChildren(page);
        byId('wpCounter').textContent=(at+1)+' / '+pages.length;
        byId('wpPrev').disabled=at===0;
        byId('wpNext').disabled=at===pages.length-1;
        speaker.value=String(index);
        list.querySelector('[aria-current]')?.removeAttribute('aria-current');
        const button=list.children[index];
        button.setAttribute('aria-current','true');
        if (button.offsetTop < list.scrollTop || button.offsetTop+button.offsetHeight > list.scrollTop+list.clientHeight) {
            list.scrollTop=button.offsetTop-8;
        }
        document.querySelector('.wp-controls').style.setProperty('--progress',(at+1)*100/pages.length+'%');
    }
    function move(n) {
        const focused=document.activeElement;
        show(at+n);
        if (focused?.disabled) stage.focus({preventScroll:true});
    }
    function jump(i) { show(pages.findIndex(p=>p.index===i)); }
    for (const [index,person] of people.entries()) {
        const name=person.name+' '+(person.position||'');
        const b=node('button'), copy=node('div','',name);
        copy.append(node('small','','실적 '+person.actual.length+' · 계획 '+person.plan.length+(person.images.length?' · 사진 '+person.images.length:'')));
        b.append(node('span','',String(index+1).padStart(2,'0')),copy);
        b.onclick=()=>jump(index);
        list.append(b);
        speaker.add(new Option(name,index));
    }
    speaker.onchange=()=>jump(Number(speaker.value));
    byId('wpPrev').onclick=()=>move(-1);
    byId('wpNext').onclick=()=>move(1);
    let size='';
    byId('weekComments').addEventListener('close',()=>{
        const active = stage.querySelectorAll('[data-week-comment]');
        for (const b of active) {
            const key=b.dataset.weekComment;
            const count=Number(b.querySelector('b').textContent);
            const person=people[pages[at].index];
            const item=[...person.actual,...person.plan].find(entry=>entry.ids.join(',')===key);
            if (!item || item.comments===count) continue;
            item.comments=count;
            for (const p of pages) {
                const other=p.page.querySelector('[data-week-comment="'+key+'"] b');
                if (other) other.textContent=count;
            }
        }
    });
    function render() {
        const dimensions=[stage.clientWidth,stage.clientHeight,live].join(':');
        if (!stage.clientWidth || !stage.clientHeight || dimensions===size) return;
        size=dimensions;
        const active=pages[at];
        const first=active?.page.querySelector('[data-week-comment]')?.dataset.weekComment;
        const photo=active?.page.querySelector('img')?.src;
        stage.replaceChildren();
        pages=deck(stage);
        const same=pages.findIndex(p=>p.index===active?.index &&
            (photo ? p.page.querySelector('img')?.src===photo : first && p.page.querySelector('[data-week-comment="'+first+'"]')));
        if (same>=0) show(same);
        else jump(active?.index||0);
    }
    function present(value) {
        live=value;
        document.body.classList.toggle('wp-live',value);
        end.hidden=!value;
        outline.hidden=value;
        window.scrollTo(0,0);
        render();
        (live ? stage : start).focus({preventScroll:true});
    }
    function enter() {
        present(true);
        if (document.fullscreenEnabled) document.documentElement.requestFullscreen().catch(()=>{});
    }
    function leave() {
        if (document.fullscreenElement) document.exitFullscreen().catch(()=>{});
        present(false);
    }
    document.addEventListener('fullscreenchange',()=>{if (!document.fullscreenElement && live) present(false);});
    const contents=byId('wpContents');
    outline.onclick=()=>{
        const links=contents.querySelector('div');
        links.replaceChildren();
        for (const [n,{index,page}] of pages.entries()) {
            const title=page.querySelector('img')?.alt || page.querySelector('.wp-task strong')?.textContent || '계속';
            const b=node('button');
            b.append(node('b','',n+1),node('span','',people[index].name),node('span','',title));
            if (n===at) b.setAttribute('aria-current','page');
            b.onclick=()=>{ contents.close();show(n);stage.focus({preventScroll:true}); };
            links.append(b);
        }
        contents.showModal();
        links.querySelector('[aria-current]')?.scrollIntoView({block:'nearest'});
    };
    start.onclick=enter;
    end.onclick=leave;
    document.addEventListener('keydown',event=>{
        if (event.defaultPrevented || event.isComposing || event.metaKey || event.ctrlKey || event.altKey ||
            options.open || document.querySelector('dialog[open],.gw-menu[open]') ||
            event.target.closest('textarea,input,select,[contenteditable=true]')) return;
        const key=event.key;
        if (['Enter',' '].includes(key) && event.target.closest('button,a,summary')) return;
        if (['ArrowRight','ArrowDown','PageDown',' ','Enter','n','N'].includes(key)) move(1);
        else if (['ArrowLeft','ArrowUp','PageUp','Backspace','p','P'].includes(key)) move(-1);
        else if (key==='Home') show(0);
        else if (key==='End') show(pages.length-1);
        else if (key.toLowerCase()==='f') live?leave():enter();
        else if (key==='Escape' && live) leave();
        else return;
        event.preventDefault();
    });
    let touch;
    stage.addEventListener('touchstart',e=>{touch=e.touches.length===1?e.touches[0]:null;},{passive:true});
    stage.addEventListener('touchcancel',()=>{touch=null;});
    stage.addEventListener('touchmove',e=>{
        if (!touch || e.touches.length!==1 || !e.cancelable) return;
        const dx=Math.abs(e.touches[0].clientX-touch.clientX), dy=Math.abs(e.touches[0].clientY-touch.clientY);
        if (dx>8 && dx>dy*1.6) e.preventDefault();
    },{passive:false});
    stage.addEventListener('touchend',e=>{
        if (!touch || e.touches.length) return;
        const dx=e.changedTouches[0].clientX-touch.clientX, dy=e.changedTouches[0].clientY-touch.clientY;
        if (Math.abs(dx)>50 && Math.abs(dx)>Math.abs(dy)*1.6) move(dx<0?1:-1);
        touch=null;
    },{passive:true});
    if (new URLSearchParams(location.search).get('present')==='1') present(true);
    else render();
    new ResizeObserver(()=>requestAnimationFrame(render)).observe(stage);

    function printable() {
        const host=node('div','wp-print');
        byId('week').append(host);
        const all=deck(host);
        for (const [i,{page}] of all.entries()) {
            page.querySelector('.wp-top b').textContent+='　'+(i+1)+' / '+all.length;
            host.append(page);
        }
        return host;
    }
    let paper;
    window.addEventListener('beforeprint',()=>{paper ??= printable();});
    window.addEventListener('afterprint',()=>{paper?.remove();paper=null;});
    byId('wpPrint').onclick=()=>window.print();

    // Only the optional JPEG archive needs a CDN. Normal presenting and printing are local.
    function library(name,path) {
        if (window[name]) return Promise.resolve();
        return new Promise((resolve,reject)=>{
            const script=node('script');
            const timer=setTimeout(reject,14000);
            script.src='https://cdnjs.cloudflare.com/ajax/libs/'+path;
            script.onload=()=>{clearTimeout(timer);window[name]?resolve():reject();};
            script.onerror=()=>{clearTimeout(timer);reject();};
            document.head.append(script);
        });
    }
    byId('wpZip').onclick=async()=>{
        const dialog=byId('wpSaving');
        const status=dialog.querySelector('p');
        status.textContent='이미지 저장 도구를 불러오는 중입니다.';
        dialog.querySelector('button').onclick=()=>dialog.close();
        dialog.showModal();
        byId('wpZip').disabled=true;
        let host;
        try {
            await Promise.all([library('html2canvas','html2canvas/1.4.1/html2canvas.min.js'),library('JSZip','jszip/3.10.1/jszip.min.js')]);
            if (!dialog.open) return;
            host=printable();
            const zip=new JSZip();
            const sheets=Array.from(host.children);
            // Avoid cloning the full deck for every single page.
            host.replaceChildren();
            for (const [i,page] of sheets.entries()) {
                if (!dialog.open) return;
                status.textContent=(i+1)+' / '+sheets.length+'장 저장 중';
                host.replaceChildren(page);
                await Promise.all(Array.from(page.querySelectorAll('img'),img=>img.decode()));
                const canvas=await window.html2canvas(page,{scale:1.5,windowWidth:1660,backgroundColor:'#fff',logging:false});
                const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.93));
                if (!blob) throw new Error();
                zip.file('weekly-'+String(i+1).padStart(3,'0')+'.jpg',blob);
            }
            const blob=await zip.generateAsync({type:'blob'});
            if (!dialog.open) return;
            const link=node('a');
            link.download='주간회의_'+date+'.zip';
            link.href=URL.createObjectURL(blob);
            link.click();
            setTimeout(()=>URL.revokeObjectURL(link.href),30000);
            dialog.close();
        } catch {
            status.textContent='슬라이드를 저장하지 못했습니다. 네트워크와 첨부 사진을 확인하거나 회의 도구에서 인쇄 · PDF 저장을 선택하세요.';
        } finally {
            host?.remove();
            byId('wpZip').disabled=false;
        }
    };
})();
