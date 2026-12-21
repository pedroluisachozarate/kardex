(() => {
    'use strict';
    const body = document.body, bar = document.querySelector('#device-status');
    if (!bar) return;
    let running = null, timer, retry = 3000, online = false, expired = false, pending = 0;
    const api = async path => {
        const form = document.querySelector('[data-recovery-mode="edit"]');
        const editing = form?.dataset.recoveryId;
        const r = await fetch('/device/' + path + (editing ? '?editing='+encodeURIComponent(editing) : ''), {method:'POST', cache:'no-store',
            headers:{'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content, Accept:'application/json'}});
        if (r.status === 401 || r.status === 419) return {login:true};
        if (!r.ok) throw new Error('Servicio local no disponible');
        const data = await r.json();
        if (data.editor && form?.isConnected && String(data.editor.id) === form.dataset.recoveryId) {
            form.toggleAttribute('data-readonly', !data.editor.writable);
            form.querySelector('.technical-inputs')?.toggleAttribute('data-existing-technical', !data.editor.provisional);
        }
        return data;
    };
    const message = text => {
        bar.hidden = !text;
        bar.textContent = text;
        body.style.setProperty('--device-bar', (text ? bar.offsetHeight : 0) + 'px');
    };
    function permissions() {
        const controls = document.querySelectorAll('[data-online-only],[data-existing-technical] input:not([data-record-location]),[data-existing-technical] select');
        const toggle = (el, disabled) => {
            if (disabled) {
                if (!el.hasAttribute('data-blocked')) {
                    el.dataset.blocked = el.title || '';
                    el.dataset.wasDisabled = el.disabled ? '1' : '0';
                }
                el.title = 'Requiere conexión';
                el.setAttribute('aria-disabled', 'true');
                if ('disabled' in el) el.disabled = true;
            } else if (el.hasAttribute('data-blocked')) {
                el.title = el.dataset.blocked;
                el.removeAttribute('aria-disabled');
                if ('disabled' in el) el.disabled = el.dataset.wasDisabled === '1';
                delete el.dataset.blocked;
                delete el.dataset.wasDisabled;
            }
        };
        controls.forEach(el => toggle(el, !online || expired || !!el.closest('[data-readonly]')));
        document.querySelectorAll('[data-reservation-hint]').forEach(el => el.hidden = !el.closest('[data-readonly]'));
        document.querySelectorAll('[data-online-hint]').forEach(el => el.hidden = online || !el.closest('form')?.querySelector('[data-existing-technical]'));
        document.querySelectorAll('[data-recovery-form] input,[data-recovery-form] textarea,[data-recovery-form] select,[data-recovery-form] button:not(.footer-cancel,[data-keep-editing],[data-confirm-discard]),[data-register-asset],.equipment-add-maintenance')
            .forEach(el => { if (!el.closest('[data-existing-technical]') || el.hasAttribute('data-record-location')) toggle(el, expired || !!el.closest('[data-readonly]')); });
    }
    const offline = warning => {
        online = false;
        const text = expired ? 'Sin conexión – solo lectura. Conéctate para continuar.' :
            'Sin conexión – los cambios se guardan en el celular' + (warning ? ' · Conéctate antes del día 7.' : '');
        message(text + ' · ' + pending + ' pendientes');
        permissions();
    };
    function clearRemoved(result) {
        const user = body.dataset.workspaceUser;
        if (body.dataset.device === 'android') window.KardexPDF?.postMessage('clear-cache');
        for (const store of [localStorage, sessionStorage]) {
            for (const key of Object.keys(store)) {
                if (!key.startsWith('kardex:') || !key.includes(':' + user + ':')) continue;
                if (result.purged || store === window.sessionStorage || result.removed.some(id => key.includes('project-' + id + ':'))) store.removeItem(key);
            }
        }
        const scope = document.querySelector('[data-recovery-scope]')?.dataset.recoveryScope;
        if (!result.purged && scope && !result.removed.some(id => scope.endsWith('-project-' + id))) return;
        window.kardexExperience?.forget?.();
        location.replace(result.purged ? '/mobile' : '/proyectos');
    }
    let lastIssue = '', rerun = false;
    const flash = text => window.kardexExperience?.notice(text, {duration:1800, transient:true});
    async function cycle() {
        clearTimeout(timer);
        let delay = 30000;
        const progress = (pending || !bar.hidden) && navigator.onLine
            ? setTimeout(() => flash('Sincronizando…'), 900) : null;
        try {
            const r = await api('sync');
            clearTimeout(progress);
            if (r.login) { location.replace('/mobile'); return false; }
            if (r.purged || r.removed?.length) { clearRemoved(r); return false; }
            if (r.busy) { delay = 2000; return false; }
            online = r.online;
            expired = r.expired;
            pending = r.pending;
            if (!online) offline(r.warning);
            else {
                message('');
                const issue = r.duplicate_pending ? 'Posible equipo duplicado. Pendiente de revisión del supervisor.' :
                    pending && r.retry ? 'Cambios pendientes. Se reintentará automáticamente.' : '';
                if (issue && lastIssue !== issue) flash(issue);
                lastIssue = issue;
                permissions();
                if (r.changed && !document.querySelector('[data-recovery-form],.detail-review textarea:focus,.detail-reopen textarea:focus')) {
                    const root = document.querySelector('.project-workspace');
                    if (root) await window.Livewire?.find(root.getAttribute('wire:id'))?.$refresh();
                    else if (['/', '/proyectos'].includes(location.pathname) && !document.querySelector('input:focus,select:focus,textarea:focus')) location.reload();
                }
            }
            if (!online || pending) { delay = retry; retry = Math.min(60000, retry * 2); }
            else retry = 3000;
            return online;
        } catch {
            online = false;
            permissions();
            offline(false);
            lastIssue = 'sync';
            delay = 10000;
            return false;
        } finally {
            clearTimeout(progress);
            timer = setTimeout(sync, rerun ? 200 : delay);
            rerun = false;
        }
    }
    function sync() {
        if (document.hidden) return false;
        if (!running) running = cycle().finally(() => running = null);
        return running;
    }
    window.kardexSync = sync;
    addEventListener('online', () => { retry = 3000; if (running) rerun = true; else sync(); });
    addEventListener('offline', () => { offline(false); if (running) rerun = true; else sync(); });
    addEventListener('pageshow', sync);
    document.addEventListener('visibilitychange', sync);
    addEventListener('kardex-saved', () => { pending++; if (running) rerun = true; else setTimeout(sync, 150); });
    document.addEventListener('click', e => {
        if (pending && e.target.closest('form[action$="/logout"] button')) {
            e.preventDefault(); e.stopImmediatePropagation();
            window.kardexExperience?.notice('Sincroniza los cambios pendientes antes de salir.');
            return;
        }
        const pdf = e.target.closest('a[href$="/imprimir"]');
        if (pdf && body.dataset.device === 'android' && window.KardexPDF) {
            e.preventDefault(); e.stopImmediatePropagation();
            fetch(pdf.href, {cache:'no-store', headers:{Accept:'application/json'}})
                .then(r => r.json()).then(data => {
                    if (!data.pdf) throw new Error('PDF');
                    window.KardexPDF.postMessage(data.pdf);
                }).catch(() => window.kardexExperience?.notice('No se pudo generar el PDF.'));
            return;
        }
        if (e.target.closest('[data-blocked]')) {
            e.preventDefault(); e.stopImmediatePropagation();
            window.kardexExperience?.notice('Requiere conexión');
        }
    }, true);
    new MutationObserver(permissions).observe(document.querySelector('main'), {childList:true, subtree:true});
    permissions();
    sync();
})();
