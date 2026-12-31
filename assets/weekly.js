(() => {
    const byId = id => document.getElementById(id);
    const options = byId('wpOptions');
    document.querySelector('.wp-week').onchange = event => {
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
    const density=byId('wpDensity');
    const sections=['actual','plan'];
    const tasks=new Map();
    const links=new Map();
    const pref='weekly-density:'+location.pathname;
    try { if (localStorage.getItem(pref)==='large') density.value='large'; } catch {}
    function sheet(key) {
        const page=node('section','wp-sheet '+key);
        const head=node('header','wp-top');
        const title=node('h2','',periods[key].title);
        title.append(node('span','',periods[key].range));
        const label=node('div');
        label.append(node('b','','주간 업무 보고'),meeting);
        head.append(title,label);
        page.append(head);
        return page;
    }
    function task(item,index,newSpeaker,continued) {
        const el=node('section','wp-task');
        el.dataset.person=index;
        const person=people[index];
        if (newSpeaker) {
            const name=node('h3','',person.name);
            name.append(node('span','',person.position));
            el.append(name);
        }
        const heading=node('div','wp-topic');
        const title=[item.category==='일반업무'?'':item.category,item.project].filter(Boolean).join(' · ');
        const action=node('button');
        action.type='button';
        action.dataset.weekComment=item.ids.join(',');
        action.dataset.title=item.summary || title;
        action.append('코멘트 ',node('b','',item.comments));
        heading.append(node('span','',(title||'일반 업무')+(continued?' · 계속':'')),node('small','',item.date),action);
        el.append(heading);
        return el;
    }
    // Fill a period in reading order, including short reports from the next person.
    // Measure in the destination so the screen, printout and JPEGs use the same rules.
    function deck(host) {
        const result=[];
        for (const key of sections) {
            let slide, rows, part;
            const columns=host.clientWidth>=850 ? 2 : 1;
            function nextColumn() {
                if (!slide || slide.body.children.length===columns) {
                    slide?.page.remove();
                    const page=sheet(key);
                    const body=node('div','wp-panes');
                    page.append(body);
                    host.append(page);
                    slide={page,body,key,people:[]};
                    result.push(slide);
                }
                rows=node('div','wp-rows');
                slide.body.append(rows);
            }
            const fits=()=>rows.scrollHeight<=rows.clientHeight+1;
            for (const [index,person] of people.entries()) {
                for (const item of person[key]) {
                    let offset=0;
                    function begin(continued=false) {
                        if (!rows) nextColumn();
                        part=task(item,index,rows.lastElementChild?.dataset.person!==String(index),continued);
                        part.dataset.offset=offset;
                        rows.append(part);
                    }
                    const lines=[node('strong','',item.summary||'업무 내용')];
                    for (const result of item.results) {
                        const p=node('p','',result.text);
                        if (result.date) p.append(node('time','',result.date));
                        lines.push(p);
                    }
                    begin();
                    part.append(...lines);
                    if (fits()) continue;
                    if (rows.children.length>1) {
                        part.remove();
                        nextColumn();
                        begin();
                        part.append(...lines);
                        if (fits()) continue;
                    }
                    for (const line of lines) line.remove();
                    for (let line of lines) {
                        part.append(line);
                        while (!fits()) {
                            const chars=Array.from(line.firstChild.textContent);
                            const stamp=line.querySelector('time');
                            stamp?.remove();
                            let low=0, high=chars.length-1;
                            while (low<high) {
                                const mid=Math.ceil((low+high)/2);
                                line.textContent=chars.slice(0,mid).join('');
                                if (fits()) low=mid;
                                else high=mid-1;
                            }
                            if (!low) {
                                if (line.previousElementSibling?.matches('strong,p')) {
                                    line.textContent=chars.join('');
                                    if (stamp) line.append(stamp);
                                    line.remove();
                                    nextColumn();
                                    begin(true);
                                    part.append(line);
                                    continue;
                                }
                                // Keep the column scrollable if only its heading fits.
                                line.textContent=chars.join('');
                                if (stamp) line.append(stamp);
                                break;
                            }
                            const stop=chars.lastIndexOf('.',low-1);
                            const space=chars.lastIndexOf(' ',low-1);
                            if (stop>low*.8) low=stop+1;
                            else if (space>low*.75) low=space+1;
                            line.textContent=chars.slice(0,low).join('');
                            offset+=low;
                            const rest=line.cloneNode(false);
                            rest.textContent=chars.slice(low).join('');
                            if (stamp) rest.append(stamp);
                            nextColumn();
                            begin(true);
                            part.append(rest);
                            line=rest;
                        }
                        offset+=Array.from(line.firstChild.textContent).length;
                    }
                }
            }
            // On the last page, balance complete speaker groups without splitting a report.
            if (slide && columns===2) {
                const left=slide.body.firstElementChild;
                const right=slide.body.lastElementChild===left ? node('div','wp-rows') : slide.body.lastElementChild;
                if (!right.isConnected) slide.body.append(right);
                const height=col=>col.childElementCount ?
                    col.lastElementChild.getBoundingClientRect().bottom-col.getBoundingClientRect().top : 0;
                while (left.childElementCount>1) {
                    const person=left.lastElementChild.dataset.person;
                    if (right.firstElementChild?.dataset.person===person) break;
                    const group=Array.from(left.children).filter(t=>t.dataset.person===person);
                    if (group.length===left.childElementCount) break;
                    const gap=height(left)-height(right);
                    if (gap<=0) break;
                    right.prepend(...group);
                    if (right.scrollHeight>right.clientHeight+1 || Math.abs(height(left)-height(right))>=gap) {
                        left.append(...group);
                        break;
                    }
                }
                if (!right.childElementCount) right.remove();
            }
            slide?.page.remove();
            // Photos follow their own period and never interrupt the text of a report.
            for (const [index,person] of people.entries()) {
                for (const image of person.images) {
                    if (image.period!==key) continue;
                    const page=sheet(key);
                    const box=node('div','wp-photo');
                    const img=node('img');
                    img.alt=image.title || '업무 첨부 사진';
                    img.onerror=()=>img.replaceWith(node('p','wp-note','첨부 사진을 불러오지 못했습니다.'));
                    img.src=image.path;
                    box.append(img,node('div','',[person.name,image.date,image.project,image.title].filter(Boolean).join(' · ')));
                    page.append(box);
                    result.push({key,page,people:[index],photo:image});
                }
            }
        }
        for (const slide of result) {
            if (slide.photo) continue;
            if (slide.body.children.length===1) slide.body.classList.add('wp-single');
            const entries=slide.page.querySelectorAll('.wp-task');
            slide.people=[...new Set(Array.from(entries,el=>Number(el.dataset.person)))];
        }
        return result;
    }
    function show(number,focus) {
        if (!pages.length) return;
        at=Math.max(0,Math.min(number,pages.length-1));
        const {key,page,people:indices}=pages[at];
        stage.replaceChildren(page);
        page.querySelectorAll('.wp-picked').forEach(el=>el.classList.remove('wp-picked'));
        if (focus!=null) page.querySelector('[data-person="'+focus+'"] h3')?.classList.add('wp-picked');
        byId('wpCounter').textContent=(at+1)+' / '+pages.length;
        byId('wpPrev').disabled=at===0;
        byId('wpNext').disabled=at===pages.length-1;
        speaker.value=key+':'+(focus??indices[0]);
        for (const [id,b] of links) {
            if (id===speaker.value) b.setAttribute('aria-current','page');
            else b.removeAttribute('aria-current');
            b.classList.toggle('wp-shown',indices.some(i=>id===key+':'+i));
        }
        const button=links.get(speaker.value);
        if (button && (button.offsetTop<list.scrollTop || button.offsetTop+button.offsetHeight>list.scrollTop+list.clientHeight)) {
            list.scrollTop=button.offsetTop-8;
        }
        document.querySelector('.wp-controls').style.setProperty('--progress',(at+1)*100/pages.length+'%');
    }
    function move(n) {
        const focused=document.activeElement;
        show(at+n);
        if (focused?.disabled) stage.focus({preventScroll:true});
    }
    function jump(key,index) {
        const page=pages.findIndex(p=>p.key===key && p.people.includes(index));
        if (page>=0) show(page,index);
    }
    for (const key of sections) {
        const group=node('optgroup');
        group.label=periods[key].title;
        const label=node('h3',key,periods[key].title);
        label.append(node('small','',periods[key].range));
        list.append(label);
        for (const [index,person] of people.entries()) {
            const entries=person[key];
            if (!entries.length) continue;
            for (const item of entries) tasks.set(item.ids.join(','),item);
            const id=key+':'+index;
            const name=person.name+' '+(person.position||'');
            const b=node('button');
            b.append(node('span','',name),node('small','',entries.length+'건'));
            b.onclick=()=>jump(key,index);
            list.append(b);
            links.set(id,b);
            group.append(new Option(periods[key].title+' · '+person.name,id));
        }
        if (group.children.length) speaker.append(group);
        else list.append(node('p','wp-note','등록된 업무가 없습니다.'));
    }
    speaker.onchange=()=>{
        const [key,index]=speaker.value.split(':');
        jump(key,Number(index));
        stage.focus({preventScroll:true});
    };
    byId('wpPrev').onclick=()=>move(-1);
    byId('wpNext').onclick=()=>move(1);
    let size='';
    byId('weekComments').addEventListener('close',()=>{
        for (const b of stage.querySelectorAll('[data-week-comment]')) {
            const key=b.dataset.weekComment;
            const count=Number(b.querySelector('b').textContent);
            const item=tasks.get(key);
            if (!item || item.comments===count) continue;
            item.comments=count;
            for (const p of pages) {
                for (const other of p.page.querySelectorAll('[data-week-comment="'+key+'"] b')) other.textContent=count;
            }
        }
    });
    function render() {
        const dimensions=[stage.clientWidth,stage.clientHeight,live,density.value].join(':');
        if (!stage.clientWidth || !stage.clientHeight || dimensions===size) return;
        size=dimensions;
        byId('week').classList.toggle('wp-large',density.value==='large');
        const active=pages[at];
        const first=active?.page.querySelector('.wp-task');
        const ids=first?.querySelector('[data-week-comment]').dataset.weekComment;
        stage.replaceChildren();
        pages=deck(stage);
        let same=0;
        if (active?.photo) same=pages.findIndex(p=>p.photo===active.photo);
        else if (ids) {
            pages.forEach((p,n)=>{
                const found=p.page.querySelector('[data-week-comment="'+ids+'"]');
                if (found && +found.closest('.wp-task').dataset.offset<=+first.dataset.offset) same=n;
            });
        }
        show(same);
    }
    density.onchange=()=>{
        try { localStorage.setItem(pref,density.value); } catch {}
        render();
        stage.focus({preventScroll:true});
    };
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
        for (const [n,slide] of pages.entries()) {
            const title=slide.photo?.title || slide.people.map(i=>people[i].name).join(' · ');
            const b=node('button');
            b.append(node('b','',n+1),node('span','',periods[slide.key].title),node('span','',title));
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
