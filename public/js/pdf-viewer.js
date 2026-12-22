(() => {
    const dialog = document.getElementById('pdf-viewer');
    if (!dialog) return;
    const base = new URL('pdfjs/', document.currentScript.src);
    const pages = dialog.querySelector('#pdf-pages');
    const message = dialog.querySelector('#pdf-message');
    const button = action => dialog.querySelector('[data-action="'+action+'"]');
    const notice = (value, warning = false) => {
        message.textContent = value;
        message.classList.toggle('warning', warning);
    };
    let active;
    function close() {
        if (!active) return;
        const s = active;
        active = null;
        s.abort.abort();
        s.observer?.disconnect();
        s.task?.destroy();
        if (s.url) URL.revokeObjectURL(s.url);
        pages.replaceChildren();
        dialog.close();
        dialog.classList.remove('expanded');
        if (document.fullscreenElement === dialog) document.exitFullscreen();
        s.link.focus({preventScroll:true});
    }
    dialog.oncancel = event => { event.preventDefault(); close(); };
    window.addEventListener('keydown', event => {
        if (!active || event.key !== 'Escape') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        close();
    }, true);

    function paginate() {
        const s = active;
        if (!s?.ready) return;
        const step = pages.firstChild.offsetHeight + 14;
        s.current = Math.min(s.total-1, Math.round(pages.scrollTop/step));
        if (pages.scrollHeight-pages.clientHeight-pages.scrollTop < 1 && pages.scrollTop > 0) s.current = s.total-1;
        dialog.querySelector('#pdf-count').textContent = (s.current+1)+' / '+s.total;
        button('prev').disabled = !s.current;
        button('next').disabled = s.current === s.total-1;
    }
    pages.onscroll = paginate;
    function zoom(value) {
        const s = active;
        if (!s?.ready) return;
        const ratio = pages.scrollTop/(pages.firstChild.offsetHeight+14);
        s.zoom = Math.max(1, Math.min(4,value));
        for (const el of pages.children) el.style.width = (s.zoom*100)+'%';
        pages.scrollTop = ratio*(pages.firstChild.offsetHeight+14);
        button('reset').textContent = Math.round(s.zoom*100)+'%';
        button('minus').disabled = s.zoom <= 1;
        button('plus').disabled = s.zoom >= 4;
        paginate();
    }
    let pinch;
    const distance = ([a,b]) => Math.hypot(a.clientX-b.clientX,a.clientY-b.clientY);
    pages.ontouchstart = e => { if (e.touches.length===2) pinch = distance(e.touches)/active.zoom; };
    pages.addEventListener('touchmove', e => {
        if (e.touches.length===2 && pinch) { e.preventDefault(); zoom(distance(e.touches)/pinch); }
    }, {passive:false});

    async function draw(s, el) {
        if (s !== active || el.childElementCount) return;
        const canvas = document.createElement('canvas');
        el.append(canvas);
        try {
            const page = await s.doc.getPage(Number(el.dataset.page));
            if (!canvas.isConnected) return;
            const viewport = page.getViewport({scale:Math.min(3, Math.max(2, pages.clientWidth/350))});
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            const render = page.render({canvasContext:canvas.getContext('2d'),viewport});
            canvas.cancel = () => render.cancel();
            await render.promise;
            canvas.dataset.ready = 'true';
            page.cleanup();
        } catch (err) {
            if (s===active && canvas.isConnected) notice('No se pudo mostrar esta página. Puedes descargar el PDF.',true);
        }
    }
    async function open(link) {
        if (active) return;
        const s = active = {link,abort:new AbortController(),zoom:1};
        dialog.querySelector('#pdf-title').textContent = 'Kardex';
        dialog.querySelector('#pdf-info').textContent = '';
        dialog.querySelector('#pdf-count').textContent = '';
        for (const b of dialog.querySelectorAll('button')) b.disabled = b !== button('close');
        notice('Preparando PDF…');
        dialog.showModal();
        try {
            const native = document.body.dataset.device==='android' && window.KardexPDF;
            const response = await fetch(link.href,{signal:s.abort.signal,cache:'no-store',
                headers:{Accept:native?'application/json':'application/pdf'}});
            if (!response.ok) throw Error();
            if (native) {
                const data = await response.json();
                if (s !== active) return;
                if (!data.pdf) throw Error();
                native.postMessage(JSON.stringify(data));
                close();
                return;
            }
            if (!response.headers.get('content-type')?.includes('application/pdf')) throw Error();
            const meta = JSON.parse(decodeURIComponent(response.headers.get('X-Kardex-Pdf') || '{}'));
            const blob = await response.blob();
            if (s !== active) return;
            s.file = new File([blob],meta.filename || 'Kardex.pdf',{type:'application/pdf'});
            s.url = URL.createObjectURL(s.file);
            s.missing = meta.missing;
            dialog.querySelector('#pdf-title').textContent = meta.title || 'Kardex';
            dialog.querySelector('#pdf-info').textContent = [meta.type,meta.status].filter(Boolean).join(' · ');
            dialog.querySelectorAll('.pdf-actions button').forEach(b => b.disabled=false);
            const lib = await import(new URL('pdf.min.js',base).href);
            lib.GlobalWorkerOptions.workerSrc = new URL('pdf.worker.min.js',base).href;
            const data = new Uint8Array(await blob.arrayBuffer());
            if (s !== active) return;
            s.task = lib.getDocument({data,isEvalSupported:false});
            s.doc = await s.task.promise;
            if (s !== active) return;
            s.total = s.doc.numPages;
            s.observer = new IntersectionObserver(entries => {
                for (const entry of entries) {
                    if (entry.isIntersecting) draw(s,entry.target);
                    else {
                        entry.target.firstChild?.cancel?.();
                        entry.target.replaceChildren();
                    }
                }
            },{root:pages,rootMargin:'240px'});
            for (let i=1;i<=s.total;i++) {
                const el = document.createElement('section');
                el.dataset.page = i;
                el.setAttribute('aria-label','Página '+i);
                pages.append(el);
                s.observer.observe(el);
            }
            s.ready = true;
            dialog.querySelectorAll('button').forEach(b => b.disabled=false);
            zoom(1);
            notice(s.missing ? 'PDF incompleto · Fotos faltantes: '+s.missing : 'Última versión guardada',!!s.missing);
        } catch {
            if (active===s) notice(s.file?'No se pudo mostrar la vista previa. Puedes descargar el PDF.':'No se pudo generar el PDF. Vuelve a intentarlo.',true);
        }
    }
    document.addEventListener('click',event => {
        const link = event.target.closest('a[href$="/imprimir"]');
        if (!link || link.origin!==location.origin) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (link.getAttribute('aria-disabled')!=='true') open(link);
    },true);

    dialog.onclick = async event => {
        const action = event.target.closest('button')?.dataset.action;
        const s = active;
        if (!s || !action) return;
        if (action==='close') return close();
        if (action==='expand') {
            dialog.classList.toggle('expanded');
            if (document.fullscreenElement) await document.exitFullscreen();
            else await dialog.requestFullscreen?.().catch(()=>{});
            return;
        }
        if (action==='prev'||action==='next') {
            pages.scrollTop = (s.current+(action==='prev'?-1:1))*(pages.firstChild.offsetHeight+14);
            return;
        }
        if (action==='reset') return zoom(1);
        if (action==='plus'||action==='minus') return zoom(s.zoom+(action==='plus'?0.25:-0.25));
        if (s.missing && !confirm('Faltan fotos en este PDF ('+s.missing+'). ¿Continuar de todos modos?')) return;
        if (action==='share') {
            try {
                if (navigator.canShare?.({files:[s.file]})) return await navigator.share({files:[s.file]});
                notice('Este navegador no permite compartir archivos. Descarga el PDF para enviarlo.',true);
            } catch (err) { if(err.name!=='AbortError') notice('No se pudo compartir el PDF.',true); }
        } else if (action==='download') {
            const a = document.createElement('a');
            a.href = s.url;
            a.download = s.file.name;
            a.click();
        } else if (action==='print') {
            const frame = document.createElement('iframe');
            frame.style.cssText = 'position:fixed;width:1px;height:1px;opacity:0';
            frame.onload = () => {
                try { frame.contentWindow.print(); }
                catch { notice('Descarga el PDF para imprimirlo en este navegador.',true); }
            };
            frame.src = s.url;
            dialog.append(frame);
            s.abort.signal.addEventListener('abort',()=>frame.remove());
        }
    };
})();
