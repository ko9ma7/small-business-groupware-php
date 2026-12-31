(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    byId('aePrint').onclick = () => window.print();
    const save = byId('saveImgBtn');
    save.onclick = async () => {
        save.disabled = true;
        save.textContent = '저장 중…';
        try {
            if (!window.html2canvas) {
                await new Promise((resolve, reject) => {
                    const script = document.createElement('script');
                    script.onload = resolve;
                    script.onerror = reject;
                    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js';
                    document.head.append(script);
                });
            }
            const canvas = await window.html2canvas(byId('captureArea'), {
                scale: 2, backgroundColor: '#fff', useCORS: true,
                ignoreElements: el => el.classList.contains('no-print')
            });
            const link = document.createElement('a');
            link.download = '결재서류_' + Date.now() + '.png';
            link.href = canvas.toDataURL('image/png');
            link.click();
        } catch {
            alert('이미지 저장에 실패했습니다. 인쇄에서 PDF로 저장할 수 있습니다.');
        } finally {
            save.disabled = false;
            save.textContent = '이미지 저장';
        }
    };

    const viewer = byId('aeViewer');
    if (!viewer?.showModal) return;
    const previews = [...document.querySelectorAll('.ae-preview')];
    const image = byId('aeImage');
    const stage = byId('aeStage');
    const error = byId('aeError');
    const prev = byId('aePrev');
    const next = byId('aeNext');
    const saveFile = byId('aeDownload');
    let current = 0;
    let zoom = 1;

    function resize(factor) {
        zoom = Math.min(5, Math.max(1, factor));
        byId('aeZoomOut').disabled = zoom === 1;
        byId('aeZoomIn').disabled = zoom === 5;
        byId('aeFit').textContent = zoom === 1 ? '맞춤' : Math.round(zoom * 100) + '%';
        if (!image.naturalWidth || image.hidden) return;
        const scale = Math.min(stage.clientWidth / image.naturalWidth, stage.clientHeight / image.naturalHeight);
        const x = (stage.scrollLeft + stage.clientWidth / 2) / stage.scrollWidth;
        const y = (stage.scrollTop + stage.clientHeight / 2) / stage.scrollHeight;
        image.style.width = Math.floor(image.naturalWidth * scale * zoom) + 'px';
        stage.scrollLeft = x * stage.scrollWidth - stage.clientWidth / 2;
        stage.scrollTop = y * stage.scrollHeight - stage.clientHeight / 2;
    }

    function show(index) {
        const item = previews[index];
        if (!item) return;
        current = index;
        prev.disabled = !index;
        next.disabled = index === previews.length - 1;
        byId('aePage').textContent = (index + 1) + ' / ' + previews.length;
        byId('aeName').textContent = image.alt = saveFile.download = item.dataset.name;
        saveFile.href = item.closest('li').querySelector('.ae-save').href;
        error.hidden = true;
        image.hidden = true;
        if (!viewer.open) viewer.showModal();
        image.src = item.href;
    }
    image.onload = () => {
        image.hidden = false;
        resize(1);
    };
    image.onerror = () => { error.hidden = false; };
    previews.forEach((item, index) => {
        item.setAttribute('aria-haspopup', 'dialog');
        item.onclick = event => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            show(index);
        };
    });
    prev.onclick = () => show(current - 1);
    next.onclick = () => show(current + 1);
    byId('aeClose').onclick = () => viewer.close();
    byId('aeZoomIn').onclick = () => resize(zoom + .5);
    byId('aeZoomOut').onclick = () => resize(zoom - .5);
    byId('aeFit').onclick = () => resize(1);
    viewer.onkeydown = event => {
        if (event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.target === stage && zoom > 1 && event.key.startsWith('Arrow')) return;
        switch (event.key) {
            case 'ArrowRight': show(current + 1); break;
            case 'ArrowLeft': show(current - 1); break;
            case '+': case '=': resize(zoom + .5); break;
            case '-': resize(zoom - .5); break;
            case '0': resize(1); break;
            default: return;
        }
        event.preventDefault();
    };
    window.addEventListener('resize', () => { if (viewer.open) resize(zoom); });
})();
