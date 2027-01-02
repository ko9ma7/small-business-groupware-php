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
    const sizes=['compact','auto','large'];
    const counts={};
    for (const key of sections) {
        counts[key]=people.reduce((n,p)=>n+p[key].length,0);
    }
    try {
        const saved=localStorage.getItem(pref);
        if (sizes.includes(saved)) density.value=saved;
    } catch {}
    function sheet(key) {
        const page=node('section','wp-sheet '+key);
        const head=node('header','wp-top');
        const title=node('h2','',periods[key].title);
        title.append(node('span','',periods[key].range),node('small','wp-total',counts[key]+'건'));
        const label=node('div');
        label.append(node('b','','주간 업무 보고'),meeting);
        head.append(title,label);
        const other=key==='actual'?'plan':'actual';
        if (counts[other]) {
            const target=node('button','wp-switch',key==='actual' ? periods.plan.title+' →' : '← '+periods.actual.title);
            target.type='button';
            target.title=periods[other].title+' 첫 장으로 이동 ('+(key==='actual'?'2':'1')+')';
            target.onclick=()=>toPeriod(other);
            head.append(target);
        }
        page.append(head);
        return page;
    }
    function personName(index) {
        const person=people[index];
        const name=node('h3','',person.name);
        if (person.position) name.append(node('span','',person.position));
        return name;
    }
    function task(item,index,newSpeaker,continued) {
        const el=node('section','wp-task');
        el.dataset.person=index;
        const byline=node('div','wp-byline');
        if (newSpeaker) byline.append(personName(index));
        const heading=node('div','wp-topic');
        const title=[item.category==='일반업무'?'':item.category,item.project].filter(Boolean).join(' · ');
        const action=node('button');
        action.type='button';
        action.dataset.weekComment=item.ids.join(',');
        action.dataset.title=item.summary || title;
        action.append('코멘트 ',node('b','',item.comments));
        heading.append(node('span','',(title||'일반 업무')+(continued?' · 계속':'')),node('small','',item.date),action);
        byline.append(heading);
        el.append(byline);
        return el;
    }
    // Rebalance only the last page of a period. Keep the same DOM entries,
    // in reading order, and repeat a person's name at the top of each column.
    function finishPage(panes,columns,screen) {
        const used=col=>col.childElementCount ?
            col.lastElementChild.getBoundingClientRect().bottom-col.getBoundingClientRect().top : 0;
        function syncNames(col) {
            let previous;
            for (const part of col.children) {
                const index=part.dataset.person;
                const head=part.querySelector('h3');
                if (index===previous) head?.remove();
                else if (!head) part.firstElementChild.prepend(personName(index));
                previous=index;
            }
        }
        const total=panes.querySelectorAll('.wp-task').length;
        const left=panes.firstElementChild;
        if (panes.childElementCount===1 && columns>1 && (total>=4 ||
            left.firstElementChild.dataset.person!==left.lastElementChild.dataset.person)) {
            panes.append(node('div','wp-rows wp-edge'));
        }
        for (let i=1;i<panes.childElementCount;i++) {
            const from=panes.children[i-1], to=panes.children[i];
            while (from.childElementCount>1) {
                const gap=used(from)-used(to);
                if (gap<=0) break;
                const part=from.lastElementChild;
                to.prepend(part);
                syncNames(to);
                if (to.scrollHeight>to.clientHeight+1 || Math.abs(used(from)-used(to))>=gap) {
                    from.append(part);
                    syncNames(from);
                    syncNames(to);
                    break;
                }
            }
        }
        if (!panes.lastElementChild.childElementCount) panes.lastElementChild.remove();
        panes.style.setProperty('--wp-columns',panes.childElementCount);
        panes.lastElementChild.classList.add('wp-edge');
        if (!screen || density.value==='compact') return;

        // Increase type only when the complete page still fits. Never enlarge
        // dense pages at the expense of another page or shrink below the base.
        const rows=[...panes.children];
        const fits=()=>rows.every(r=>r.scrollHeight<=r.clientHeight+1 && r.scrollWidth<=r.clientWidth+1);
        if (total===1 && used(left)<left.clientHeight*.6) {
            panes.classList.add('wp-focus');
            if (!fits()) panes.classList.remove('wp-focus');
        }
        if (rows.some(r=>used(r)>r.clientHeight*.88)) return;
        let low=100, high=panes.clientWidth<620 ? 118 : total<3 ? 152 : 128;
        while (high-low>2) {
            const candidate=Math.round((low+high)/2);
            panes.style.setProperty('--wp-grow',candidate/100);
            if (fits()) low=candidate;
            else high=candidate-1;
        }
        panes.style.setProperty('--wp-grow',low/100);
    }

    // Fill a period in reading order, including short reports from the next person.
    // Measure in the destination so the screen, printout and JPEGs use the same rules.
    function deck(host) {
        const result=[];
        for (const key of sections) {
            let slide, rows, part;
            const wide=host.clientWidth>=1450 && density.value==='compact' && counts[key]>=9;
            const columns=wide ? 3 : host.clientWidth>=800 ? 2 : 1;
            function nextColumn() {
                if (!slide || slide.body.children.length===columns) {
                    slide?.page.remove();
                    const page=sheet(key);
                    const body=node('div','wp-panes');
                    body.style.setProperty('--wp-columns',columns);
                    page.append(body);
                    host.append(page);
                    slide={page,body,key,people:[]};
                    result.push(slide);
                }
                rows=node('div','wp-rows');
                if (slide.body.childElementCount+1===columns) rows.classList.add('wp-edge');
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
                    // Use the remaining space for a long item if its heading and the
                    // beginning of its body fit together. Move short items intact.
                    const bottom=rows.getBoundingClientRect().bottom;
                    const split=part.offsetHeight>rows.clientHeight*.55 &&
                        bottom-part.getBoundingClientRect().top>rows.clientHeight*.38 &&
                        bottom-(lines[1]||lines[0]).getBoundingClientRect().top>=1.6*parseFloat(getComputedStyle(rows).fontSize);
                    if (rows.children.length>1 && !split) {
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
                            const chars=Array.from(line.firstChild?.textContent ?? '');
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
                        offset+=Array.from(line.firstChild?.textContent ?? '').length;
                    }
                }
            }
            if (slide) finishPage(slide.body,columns,host===stage);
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
    function toPeriod(key) {
        const next=pages.findIndex(p=>p.key===key);
        if (next<0) return;
        show(next);
        stage.focus({preventScroll:true});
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
        byId('week').classList.toggle('wp-compact',density.value==='compact');
        byId('wpSmaller').disabled=density.value==='compact';
        byId('wpLarger').disabled=density.value==='large';
        const active=pages[at];
        const selected=speaker.value.split(':')[1];
        const first=active?.page.querySelector('.wp-task[data-person="'+selected+'"]') || active?.page.querySelector('.wp-task');
        const ids=first?.querySelector('[data-week-comment]').dataset.weekComment;
        stage.replaceChildren();
        pages=deck(stage);
        let same=0;
        if (active?.photo) same=pages.findIndex(p=>p.photo===active.photo);
        else if (ids) {
            pages.forEach((p,n)=>{
                if (p.key!==active.key) return;
                for (const found of p.page.querySelectorAll('[data-week-comment="'+ids+'"]')) {
                    if (+found.closest('.wp-task').dataset.offset<=+first.dataset.offset) same=n;
                }
            });
        }
        show(same,first ? Number(first.dataset.person) : null);
    }
    function scale(step) {
        const index=sizes.indexOf(density.value);
        const next=step===0 ? 'auto' : sizes[index+step];
        if (!next || next===density.value) return;
        density.value=next;
        density.onchange();
    }
    byId('wpSmaller').onclick=()=>scale(-1);
    byId('wpLarger').onclick=()=>scale(1);
    density.onchange=()=>{
        try { localStorage.setItem(pref,density.value); } catch {}
        render();
        stage.focus({preventScroll:true});
    };
    function present(value) {
        live=value;
        document.body.classList.toggle('wp-live',value);
        end.hidden=!value;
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
        else if (key==='1' || key==='2') toPeriod(key==='1' ? 'actual' : 'plan');
        else if (key==='+' || key==='=') scale(1);
        else if (key==='-') scale(-1);
        else if (key==='0') scale(0);
        else if (key.toLowerCase()==='m') outline.click();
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
