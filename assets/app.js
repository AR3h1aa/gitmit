/* ============================================================================
 * Local Git Hub — vanilla JS controller  (storage / drag-drop model)
 * Talks to api.php, manages the dark glassy UI.  No frameworks, no CDN.
 * ========================================================================== */
(function () {
    'use strict';

    const PROJECT = window.PROJECT ? window.PROJECT.uuid : null;

    /* ---------- tiny helpers ---------------------------------------------- */
    const $  = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const api = (action, opts = {}) => {
        const url = 'api.php?action=' + encodeURIComponent(action) +
            (opts.query ? '&' + new URLSearchParams(opts.query).toString() : '');
        const init = { method: opts.method || 'GET', headers: {} };
        if (opts.body !== undefined) {
            init.headers['Content-Type'] = 'application/json';
            init.body = typeof opts.body === 'string' ? opts.body : JSON.stringify(opts.body);
        }
        return fetch(url, init).then(r => r.json().then(j => ({ j, status: r.status })));
    };

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[c]));
    }
    function humanSize(b) {
        b = +b || 0;
        if (b < 1024) return b + ' B';
        if (b < 1048576) return (b / 1024).toFixed(1) + ' KB';
        if (b < 1073741824) return (b / 1048576).toFixed(1) + ' MB';
        return (b / 1073741824).toFixed(2) + ' GB';
    }
    function timeAgo(dt) {
        if (!dt) return '';
        const t = new Date(dt.replace(' ', 'T') + 'Z').getTime();
        if (isNaN(t)) return dt;
        const s = Math.max(1, Math.floor((Date.now() - t) / 1000));
        if (s < 60) return s + 's ago';
        if (s < 3600) return Math.floor(s / 60) + 'm ago';
        if (s < 86400) return Math.floor(s / 3600) + 'h ago';
        return Math.floor(s / 86400) + 'd ago';
    }
    function uuid() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
            const r = Math.random() * 16 | 0;
            return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
        });
    }
    function toast(msg, kind = '') {
        let wrap = $('.toast-wrap');
        if (!wrap) { wrap = document.createElement('div'); wrap.className = 'toast-wrap'; document.body.appendChild(wrap); }
        const el = document.createElement('div');
        el.className = 'toast ' + kind;
        el.textContent = msg;
        wrap.appendChild(el);
        setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .25s'; }, 2600);
        setTimeout(() => el.remove(), 3000);
    }
    async function run(action, opts = {}, okMsg) {
        try {
            const { j } = await api(action, opts);
            if (!j.ok) throw new Error(j.error || 'Request failed');
            if (okMsg) toast(okMsg, 'ok');
            return j;
        } catch (e) {
            toast(e.message, 'error');
            throw e;
        }
    }

    /* ======================================================================
     * HOME PAGE
     * ==================================================================== */
    function initHome() {
        const form = $('#newProjectForm');
        $('#newProjectBtn').addEventListener('click', () => openModal('newProjectModal'));

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const body = {};
            new FormData(form).forEach((v, k) => body[k] = v);
            try {
                const { j } = await api('project_create', { method: 'POST', body });
                if (j.ok) {
                    toast('Project created — redirecting…', 'ok');
                    setTimeout(() => location.href = j.url, 500);
                } else throw new Error(j.error);
            } catch (e) { toast(e.message, 'error'); }
        });
    }

    /* ======================================================================
     * PROJECT DASHBOARD
     * ==================================================================== */
    function initProject() {
        wireModals();
        wireTabs();
        wireShare();
        wireDropzone();
        wireActions();
        wireFiles();
        wireEditor();
        wireSettings();
        wireDiffModal();

        refreshAll();
    }

    function refreshAll() {
        loadState();
        loadPreview();
        loadFiles();
        loadVersions();
        loadActivity();
    }

    /* ---------- status strip --------------------------------------------- */
    async function loadState() {
        const { j } = await api('state', { query: { project: PROJECT } });
        if (!j || !j.ok) return;
        const pd = j.pending_drop || {};
        $('#statFiles').textContent    = j.files || 0;
        $('#statPending').textContent  = (pd.new || 0) + (pd.changed || 0) + (pd.delete || 0);
        $('#statVersions').textContent = j.versions || 0;
    }

    /* ---------- deploy preview ------------------------------------------- */
    async function loadPreview() {
        const list = $('#previewList');
        const sum  = $('#previewSummary');
        const { j } = await api('preview', { query: { project: PROJECT } });
        if (!j || !j.ok) return;
        const total = j.totals || 0;
        sum.textContent = total + ' file' + (total === 1 ? '' : 's') + ' out of sync with target';
        if (total === 0) {
            list.innerHTML = '<li class="muted">Deploy folder is in sync with project storage.</li>';
            return;
        }
        const html = [];
        (j.copy   || []).forEach(p => html.push(`<li class="add"><span class="tag">+</span>${esc(p)}</li>`));
        (j.update || []).forEach(p => html.push(`<li class="mod"><span class="tag">~</span>${esc(p)}</li>`));
        (j.remove || []).forEach(p => html.push(`<li class="del"><span class="tag">-</span>${esc(p)}</li>`));
        list.innerHTML = html.join('');
    }

    /* ---------- versions -------------------------------------------------- */
    async function loadVersions() {
        const list = $('#versionList');
        const { j } = await api('versions', { query: { project: PROJECT } });
        if (!j || !j.ok) return;
        const items = j.items || [];
        if (!items.length) {
            list.innerHTML = '<li class="muted">No versions yet. Deploy once to create the first backup.</li>';
            return;
        }
        list.innerHTML = items.map(v => `
            <li>
                <div class="vrow">
                    <div>
                        <div>${esc(v.label)}</div>
                        <div class="vmeta">${v.file_count} files · ${humanSize(v.size_bytes)} · ${timeAgo(v.created_at)}</div>
                    </div>
                    <div class="vacts">
                        <a class="row-btn" href="api.php?action=download&project=${PROJECT}&version_id=${v.id}">download</a>
                        <button class="row-btn" data-rollback="${v.id}">rollback</button>
                    </div>
                </div>
            </li>`).join('');
        list.querySelectorAll('[data-rollback]').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Roll back the deploy folder to this version? A safety snapshot is taken first.')) return;
                await run('rollback', { method: 'POST', body: { project: PROJECT, version_id: +btn.dataset.rollback } },
                    'Rolled back');
                refreshAll();
            });
        });
    }

    /* ---------- activity timeline ---------------------------------------- */
    async function loadActivity() {
        const list = $('#activityList');
        const { j } = await api('activity', { query: { project: PROJECT } });
        if (!j || !j.ok) return;
        const items = j.items || [];
        if (!items.length) {
            list.innerHTML = '<li class="muted">No activity yet.</li>';
            return;
        }
        list.innerHTML = items.map(a => `
            <li>
                <div class="t-act">${esc(a.action)}</div>
                <div class="t-det">${esc(a.detail || '')}</div>
                <div class="t-meta">${esc(a.actor)} · ${timeAgo(a.created_at)}</div>
            </li>`).join('');
    }

    /* ---------- files tree ----------------------------------------------- */
    let allFiles = [];
    async function loadFiles() {
        const { j } = await api('files', { query: { project: PROJECT } });
        if (!j || !j.ok) return;
        allFiles = j.items || [];
        renderFiles();
    }
    function renderFiles() {
        const tree = $('#fileTree');
        const q = ($('#fileSearch')?.value || '').toLowerCase().trim();
        let items = allFiles;
        if (q) items = items.filter(f => f.path.toLowerCase().includes(q));
        if (!items.length) {
            tree.innerHTML = '<li class="muted">No files yet — drop your codebase into the zone on the left.</li>';
            return;
        }
        const root = {};
        for (const f of items) {
            const parts = f.path.split('/');
            let node = root;
            for (let i = 0; i < parts.length; i++) {
                const name = parts[i];
                const isLast = i === parts.length - 1;
                if (isLast) {
                    node[name] = node[name] || { __leaf: true, file: f };
                } else {
                    node[name] = node[name] || { __dir: true, kids: {} };
                    node = node[name].kids;
                }
            }
        }
        tree.innerHTML = renderNode(root, '', 0);
        bindFileRowButtons();
    }
    function renderNode(node, prefix, depth) {
        const keys = Object.keys(node).sort();
        let html = '';
        for (const k of keys) {
            const child = node[k];
            const full = prefix ? prefix + '/' + k : k;
            const pad = 'padding-left:' + (8 + depth * 14) + 'px';
            if (child.__leaf && child.file) {
                html += `<li>
                    <span class="row" style="${pad}">
                        <span class="name" title="${esc(full)}">📄 ${esc(k)}</span>
                        <span class="size">${humanSize(child.file.size)}</span>
                        <span class="acts">
                            <button class="row-btn" data-edit="${esc(full)}">edit</button>
                            <button class="row-btn del" data-del="${esc(full)}">del</button>
                        </span>
                    </span>
                </li>`;
            } else if (child.__dir) {
                html += `<li class="dir"><span class="row" style="${pad}"><span class="name">📁 ${esc(k)}</span></span></li>`;
                html += renderNode(child.kids, full, depth + 1);
            }
        }
        return html;
    }
    function bindFileRowButtons() {
        $$('#fileTree [data-edit]').forEach(btn => btn.addEventListener('click', () => openEditor(btn.dataset.edit)));
        $$('#fileTree [data-del]').forEach(btn => btn.addEventListener('click', async () => {
            if (!confirm('Delete ' + btn.dataset.del + ' ?')) return;
            await run('file_delete', { method: 'POST', body: { project: PROJECT, path: btn.dataset.del } }, 'Deleted');
            refreshAll();
        }));
    }

    function wireFiles() {
        $('#fileSearch')?.addEventListener('input', renderFiles);
        $('#newFileBtn')?.addEventListener('click', () => {
            prompt2('New file path (relative)', 'newfile.txt', async (val) => {
                if (!val) return;
                await run('file_create', { method: 'POST', body: { project: PROJECT, path: val, content: '' } }, 'File created');
                refreshAll();
            });
        });
    }

    /* ======================================================================
     * DRAG & DROP  ->  upload -> diff modal
     * ==================================================================== */
    let pendingDropId = null;

    function wireDropzone() {
        const dz = $('#dropzone');
        const input = $('#uploadInput');
        if (!dz) return;

        ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, e => {
            e.preventDefault(); dz.classList.add('drag');
        }));
        ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, e => {
            e.preventDefault(); dz.classList.remove('drag');
        }));
        dz.addEventListener('drop', e => {
            const items = e.dataTransfer?.items;
            // Prefer the items API so we can read directory structure.
            if (items && items.length && items[0].webkitGetAsEntry) {
                const entries = [];
                for (const it of items) {
                    const ent = it.webkitGetAsEntry && it.webkitGetAsEntry();
                    if (ent) entries.push(ent);
                }
                if (entries.length) { readEntries(entries); return; }
            }
            // Fallback: flat file list
            if (e.dataTransfer?.files?.length) handleFiles(e.dataTransfer.files);
        });

        input?.addEventListener('change', () => {
            if (input.files.length) handleFiles(input.files);
            input.value = '';
        });
    }

    /**
     * Recursively read DataTransferItems (files + directories) into a flat
     * list of {file, rel}, then post them all to stage_upload.
     */
    function readEntries(entries) {
        const collected = [];
        const walk = (entry, path) => new Promise(resolve => {
            if (entry.isFile) {
                entry.file(file => {
                    collected.push({ file, rel: (path ? path + '/' : '') + entry.name });
                    resolve();
                }, () => resolve());
            } else if (entry.isDirectory) {
                const reader = entry.createReader();
                const dirPath = (path ? path + '/' : '') + entry.name;
                const all = [];
                const readBatch = () => reader.readEntries(batch => {
                    if (!batch.length) {
                        Promise.all(all.map(c => c())).then(() => resolve());
                    } else {
                        for (const child of batch) all.push(() => walk(child, dirPath));
                        readBatch(); // readEntries returns in pages of ~100
                    }
                }, () => resolve());
                readBatch();
            } else {
                resolve();
            }
        });

        Promise.all(entries.map(e => walk(e, ''))).then(() => {
            if (!collected.length) {
                toast('Nothing readable was dropped.', 'error');
                return;
            }
            uploadCollected(collected);
        });
    }

    /** Handle a plain FileList (no folder structure available). */
    function handleFiles(fileList) {
        const collected = [];
        for (const f of fileList) {
            // webkitRelativePath is set when using a folder <input webkitdirectory>
            const rel = f.webkitRelativePath && f.webkitRelativePath !== f.name
                ? f.webkitRelativePath
                : f.name;
            collected.push({ file: f, rel });
        }
        if (collected.length) uploadCollected(collected);
    }

    /** POST the collected files to stage_upload with relative paths. */
    async function uploadCollected(collected) {
        const dropId = uuid();
        const fd = new FormData();
        fd.append('project', PROJECT);
        fd.append('drop_id', dropId);

        const paths = [];
        collected.forEach(({ file, rel }) => {
            fd.append('files[]', file, file.name);
            paths.push(rel);
        });
        fd.append('paths', paths.join('\n'));

        toast('Uploading ' + collected.length + ' file(s)…');
        try {
            const res = await fetch('api.php?action=stage_upload', { method: 'POST', body: fd });
            const j = await res.json();
            if (!j.ok) throw new Error(j.error || 'upload failed');

            pendingDropId = j.drop_id;
            showDiff(j.diff || {});
        } catch (e) {
            toast(e.message, 'error');
        }
    }

    /* ---------- diff modal ----------------------------------------------- */
    function showDiff(diff) {
        const counts = diff.counts || {};
        const files  = diff.files  || {};
        const summary = $('#diffSummary');
        const list    = $('#diffList');

        const total = counts.total || 0;
        if (total === 0) {
            summary.textContent = 'No differences detected — every dropped file is identical to the current project.';
            list.innerHTML = '<li class="muted">Nothing to apply.</li>';
        } else {
            summary.textContent =
                `${counts.new || 0} added · ${counts.changed || 0} modified · ${counts.delete || 0} deleted` +
                ` — confirming will update the project and deploy.`;
            const html = [];
            (files.new || []).forEach(f => html.push(
                `<li class="add"><span class="tag">+</span><span class="name">${esc(f.path)}</span><span class="size">${humanSize(f.size)}</span></li>`));
            (files.changed || []).forEach(f => html.push(
                `<li class="mod"><span class="tag">~</span><span class="name">${esc(f.path)}</span><span class="size">${humanSize(f.size)}</span></li>`));
            (diff.summary?.delete || []).forEach(p => html.push(
                `<li class="del"><span class="tag">-</span><span class="name">${esc(p)}</span></li>`));
            list.innerHTML = html.join('') || '<li class="muted">No changes.</li>';
        }
        openModal('diffModal');
    }

    function wireDiffModal() {
        $('#diffApply')?.addEventListener('click', async () => {
            if (!pendingDropId) { closeModal('diffModal'); return; }
            const btn = $('#diffApply');
            btn.disabled = true; btn.textContent = 'Applying…';
            try {
                await run('stage_apply',
                    { method: 'POST', body: { project: PROJECT, drop_id: pendingDropId } },
                    'Applied & deployed');
                closeModal('diffModal');
                pendingDropId = null;
                refreshAll();
            } catch (e) {
                /* toast already shown */
            } finally {
                btn.disabled = false; btn.textContent = 'Confirm & deploy';
            }
        });
        $('#diffDiscard')?.addEventListener('click', async () => {
            if (!pendingDropId) { closeModal('diffModal'); return; }
            try {
                await run('stage_discard',
                    { method: 'POST', body: { project: PROJECT, drop_id: pendingDropId } },
                    'Drop discarded');
            } catch (e) { /* ignore */ }
            pendingDropId = null;
            closeModal('diffModal');
        });
    }

    /* ---------- editor ---------------------------------------------------- */
    function wireEditor() {
        $('#editorSave')?.addEventListener('click', saveEditor);
    }
    let editorPath = null;
    async function openEditor(path) {
        editorPath = path;
        $('#editorTitle').textContent = 'Edit: ' + path;
        const { j } = await api('file_get', { query: { project: PROJECT, path } });
        if (!j || !j.ok) return toast(j.error || 'cannot read', 'error');
        $('#editorBody').value = j.content || '';
        openModal('editorModal');
    }
    async function saveEditor() {
        if (!editorPath) return;
        await run('file_save', {
            method: 'POST',
            body: { project: PROJECT, path: editorPath, content: $('#editorBody').value }
        }, 'Saved & deployed');
        closeModal('editorModal');
        refreshAll();
    }

    /* ---------- settings -------------------------------------------------- */
    function wireSettings() {
        $('#saveSettingsBtn')?.addEventListener('click', async () => {
            await run('project_update', {
                method: 'POST',
                body: {
                    project: PROJECT,
                    name: $('#setName').value,
                    description: $('#setDesc').value,
                    deploy_folder: $('#setDeploy').value,
                    deploy_ignore: $('#setIgnore').value,
                }
            }, 'Settings saved');
            loadState();
        });
        $('#deleteProjectBtn')?.addEventListener('click', async () => {
            if (!confirm('Permanently delete this project, its stored files and version backups?')) return;
            const { j } = await api('project_delete', { method: 'POST', body: { project: PROJECT } });
            if (j.ok) location.href = 'index.php';
            else toast(j.error, 'error');
        });
    }

    /* ---------- top actions ---------------------------------------------- */
    function wireActions() {
        $('#deployBtn')?.addEventListener('click', async () => {
            if (!confirm('Re-deploy the current project storage to the target folder now?')) return;
            await run('deploy', { method: 'POST', body: { project: PROJECT } }, 'Deployed');
            refreshAll();
        });
        $('#downloadProject')?.addEventListener('click', () =>
            location.href = 'api.php?action=download&project=' + PROJECT + '&which=project');
        $('#downloadDeploy')?.addEventListener('click', () =>
            location.href = 'api.php?action=download&project=' + PROJECT + '&which=deploy');
    }

    /* ---------- share link ----------------------------------------------- */
    function wireShare() {
        $('#copyLinkBtn')?.addEventListener('click', () => {
            const inp = $('#shareLink');
            inp.select();
            navigator.clipboard?.writeText(inp.value).then(
                () => toast('Link copied — share it to collaborate', 'ok'),
                () => toast('Copy with Ctrl+C', 'ok')
            );
        });
    }

    /* ---------- tabs ------------------------------------------------------ */
    function wireTabs() {
        $$('.tab').forEach(tab => tab.addEventListener('click', () => {
            const name = tab.dataset.tab;
            $$('.tab').forEach(t => t.classList.toggle('active', t === tab));
            $$('.tab-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === name));
            if (name === 'activity') loadActivity();
            if (name === 'versions') loadVersions();
        }));
    }

    /* ---------- modals ---------------------------------------------------- */
    function wireModals() {
        $$('[data-close]').forEach(btn => btn.addEventListener('click', () => closeModal(btn.dataset.close)));
        $$('.modal-backdrop').forEach(b => b.addEventListener('click', e => {
            if (e.target === b) b.classList.remove('open');
        }));
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') $$('.modal-backdrop.open').forEach(b => b.classList.remove('open'));
        });
    }
    function openModal(id)  { document.getElementById(id)?.classList.add('open'); }
    function closeModal(id) { document.getElementById(id)?.classList.remove('open'); }

    /* ---------- prompt2 (modal-based replacement for prompt()) ----------- */
    let promptCb = null;
    function prompt2(title, placeholder, cb) {
        $('#promptTitle').textContent = title;
        const inp = $('#promptInput');
        inp.value = '';
        inp.placeholder = placeholder || '';
        promptCb = cb;
        openModal('promptModal');
        setTimeout(() => inp.focus(), 50);
    }
    document.addEventListener('DOMContentLoaded', () => {
        $('#promptOk')?.addEventListener('click', () => {
            const v = $('#promptInput').value.trim();
            closeModal('promptModal');
            const cb = promptCb; promptCb = null;
            if (cb) cb(v);
        });
        $('#promptInput')?.addEventListener('keydown', e => {
            if (e.key === 'Enter') $('#promptOk').click();
        });
    });

    /* ---------- boot ------------------------------------------------------ */
    document.addEventListener('DOMContentLoaded', () => {
        if ($('#projectRoot')) initProject();
        else if ($('#newProjectBtn')) initHome();
    });
})();
