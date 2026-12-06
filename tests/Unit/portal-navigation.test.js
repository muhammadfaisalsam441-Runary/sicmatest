import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canBackgroundRefresh, captureFields, restoreFields, hasFormChanges, isEditingField, navigationState, formActionUrl, registerStatusPolling, notifyToast, clearToasts } from '../../resources/js/navigation.js';
import { morphNode, normalizeSignature, pageSignature, syncBodyDialogs, syncVolatileNodes } from '../../resources/js/navigation/dom-morph.js';
import { installRealtimePush, parseReverbConfig } from '../../resources/js/realtime.js';

function input(name, value = '', extra = {}) {
    return { tagName: 'INPUT', type: 'text', name, value, defaultValue: value, ...extra };
}

function select(name, options, multiple = false) {
    return {
        tagName: 'SELECT', type: multiple ? 'select-multiple' : 'select-one', name, multiple,
        options: options.map(([value, selected = false, defaultSelected = selected]) => ({ value, selected, defaultSelected })),
    };
}

test('field action pada formulir massal tidak menggantikan URL pengiriman', () => {
    const page = 'https://sicma.test/admin/dosen';
    const form = {
        action: input('action', 'set_target_sks', { type: 'hidden' }),
        getAttribute: (name) => name === 'action' ? '/admin/dosen/batch' : null,
        ownerDocument: { URL: page, baseURI: page },
    };

    assert.equal(formActionUrl(form).href, 'https://sicma.test/admin/dosen/batch');
    assert.equal(formActionUrl(form, { getAttribute: () => '/admin/dosen/preview' }).href, 'https://sicma.test/admin/dosen/preview');
    assert.equal(formActionUrl(form, { getAttribute: () => '' }).href, page);
});

test('isian edit dipulihkan tanpa menimpa token, password, dan field milik server', () => {
    const original = { elements: [
        input('name', 'Nama awal'), input('code', 'KELAS-C'),
        input('_token', 'csrf-lama', { type: 'hidden' }),
        input('password', 'rahasia', { type: 'password' }),
        input('proof', '', { type: 'file' }),
        input('server_status', 'lama', { readOnly: true }),
        input('otp', '123456', { autocomplete: 'one-time-code' }),
    ] };
    original.elements[0].value = 'Tekom C';
    const saved = captureFields(original);
    assert.equal(saved.length, 2);
    const returned = { elements: [
        input('name', 'Nama terbaru server'), input('code', 'KELAS-C'),
        input('_token', 'csrf-baru', { type: 'hidden' }),
        input('password', '', { type: 'password' }),
        input('proof', '', { type: 'file' }),
        input('server_status', 'baru', { readOnly: true }),
        input('otp', '', { autocomplete: 'one-time-code' }),
    ] };
    restoreFields(returned, saved);
    assert.equal(returned.elements[0].value, 'Tekom C');
    assert.equal(returned.elements[2].value, 'csrf-baru');
    assert.equal(returned.elements[3].value, '');
    assert.equal(returned.elements[5].value, 'baru');
    assert.equal(returned.elements[6].value, '');
});

test('nama field sama pada form berbeda tidak mencampurkan isian', () => {
    const first = { elements: [input('name', 'Dosen A')] };
    const second = { elements: [input('name', 'Dosen B')] };
    first.elements[0].value = 'Dosen A diedit';
    const saved = captureFields(first);
    restoreFields(first, saved);
    assert.equal(first.elements[0].value, 'Dosen A diedit');
    assert.equal(second.elements[0].value, 'Dosen B');
    assert.equal(hasFormChanges(second), false);
});

test('checkbox, radio, textarea, dan pilihan banyak tetap sesuai edit', () => {
    const form = { elements: [
        input('active', '1', { type: 'checkbox', checked: false, defaultChecked: true }),
        input('scope', 'kelas', { type: 'radio', checked: true, defaultChecked: false }),
        input('note', 'Catatan', { tagName: 'TEXTAREA', type: 'textarea' }),
        select('rooms[]', [['AE101', false, true], ['AE102', true, false], ['AE103', true, false]], true),
    ] };
    const saved = captureFields(form);
    form.elements[0].checked = true;
    form.elements[1].checked = false;
    form.elements[2].value = '';
    form.elements[3].options.forEach((option) => { option.selected = false; });
    restoreFields(form, saved);
    assert.equal(form.elements[0].checked, false);
    assert.equal(form.elements[1].checked, true);
    assert.equal(form.elements[2].value, 'Catatan');
    assert.deepEqual(form.elements[3].options.filter((option) => option.selected).map((option) => option.value), ['AE102', 'AE103']);
});

test('form yang belum berubah tidak dianggap kotor; perubahan yang dibatalkan bersih lagi', () => {
    const form = { elements: [input('name', 'Awal'), select('status', [['active', true], ['inactive', false]])] };
    assert.equal(hasFormChanges(form), false);
    form.elements[0].value = 'Edit';
    assert.equal(hasFormChanges(form), true);
    form.elements[0].value = 'Awal';
    assert.equal(hasFormChanges(form), false);
    form.elements[1].options[0].selected = false;
    form.elements[1].options[1].selected = true;
    assert.equal(hasFormChanges(form), true);
});

test('pilihan default pertama tidak memblokir refresh otomatis tanpa alasan', () => {
    const form = { elements: [select('kind', [['all', true, false], ['available', false, false]])] };
    assert.equal(hasFormChanges(form), false);
});

test('perubahan struktur form tidak mengisi field yang namanya berbeda', () => {
    const saved = captureFields({ elements: [input('name', 'Data lama')] });
    const next = { elements: [input('new_field', 'Data baru server')] };
    assert.deepEqual(restoreFields(next, saved), []);
    assert.equal(next.elements[0].value, 'Data baru server');
});

test('menyimpan pada halaman yang sama mempertahankan posisi edit, tujuan baru mulai dari atas', () => {
    const previous = { scroll: [0, 1420], drafts: new Map() };
    assert.deepEqual(navigationState('https://sicma.test/admin/akademik?tab=kelas', 'https://sicma.test/admin/akademik?tab=kelas', { keepScroll: true }, previous).point, [0, 1420]);
    assert.deepEqual(navigationState('https://sicma.test/keti/ruangan/1', 'https://sicma.test/keti/reservasi/7', { keepScroll: true }, previous).point, [0, 0]);
});

test('kembali ke tab memulihkan posisi dan drafnya, tombol Back memakai posisi riwayat', () => {
    const stored = { scroll: [20, 800], drafts: new Map([['form', ['draf']]]) };
    const result = navigationState('https://sicma.test/admin/dosen', 'https://sicma.test/admin/akademik?tab=kelas', {}, { scroll: [0, 0] }, stored);
    assert.deepEqual(result.point, [20, 800]);
    assert.equal(result.state.drafts.get('form')[0], 'draf');
    assert.deepEqual(navigationState('https://sicma.test/admin/dosen', 'https://sicma.test/admin/akademik', { scroll: [0, 650] }, {}, stored).point, [0, 650]);
});

test('polling hanya memperbarui tampilan saat status berubah dan melepaskan timer ketika ditutup', async () => {
    const originals = { fetch: globalThis.fetch, document: globalThis.document, setInterval: globalThis.setInterval, clearInterval: globalThis.clearInterval };
    let factory;
    let refreshes = 0;
    let stopped;
    let status = { lock_version: 1, status: 'booked' };
    try {
        globalThis.document = { visibilityState: 'visible' };
        globalThis.fetch = async () => ({ ok: true, json: async () => status });
        globalThis.setInterval = () => 42;
        globalThis.clearInterval = (id) => { stopped = id; };
        registerStatusPolling({ data: (_, provider) => { factory = provider; } }, { refresh: () => { refreshes++; } });
        const component = factory({ url: '/status', interval: 1000, version: 1, status: 'booked' });
        component.init();
        await component.poll();
        assert.equal(refreshes, 0);
        status = { lock_version: 2, status: 'in_use' };
        await component.poll();
        assert.equal(refreshes, 1);
        const controller = new AbortController();
        component.controller = controller;
        component.destroy();
        assert.equal(stopped, 42);
        assert.equal(controller.signal.aborted, true);
    } finally {
        Object.assign(globalThis, originals);
    }
});

test('refresh latar belakang ditahan saat modal terbuka, tab tersembunyi, atau pengguna sedang mengetik', () => {
    const cleanForm = { elements: [input('q', '')] };
    assert.equal(canBackgroundRefresh({
        visibilityState: 'visible',
        activeElement: { tagName: 'BODY' },
        forms: [cleanForm],
        querySelectorAll: () => [],
    }), true);

    assert.equal(canBackgroundRefresh({
        visibilityState: 'hidden',
        activeElement: { tagName: 'BODY' },
        forms: [cleanForm],
        querySelectorAll: () => [],
    }), false);

    assert.equal(canBackgroundRefresh({
        visibilityState: 'visible',
        activeElement: input('q', ''),
        forms: [cleanForm],
        querySelectorAll: () => [],
    }), false);

    assert.equal(canBackgroundRefresh({
        visibilityState: 'visible',
        activeElement: { tagName: 'INPUT', type: 'submit' },
        forms: [cleanForm],
        querySelectorAll: () => [{ getClientRects: () => [{ width: 400 }] }],
    }), false);

    assert.equal(isEditingField(input('q', 'AE 107')), true);
    assert.equal(isEditingField({ tagName: 'INPUT', type: 'submit' }), false);
});

test('parseReverbConfig membaca meta reverb-config, fallback ke location.hostname, dan mengabaikan konfigurasi kosong', () => {
    const docWithHost = {
        querySelector: (selector) => selector === 'meta[name="reverb-config"]'
            ? {
                getAttribute: (name) => name === 'content'
                    ? JSON.stringify({
                        key: 'sicma-key',
                        wsHost: 'ws.sicma.test',
                        wsPort: 6001,
                        wssPort: 443,
                        forceTLS: true,
                        channel: 'sicma.availability',
                        event: 'availability.updated',
                    })
                    : null,
            }
            : null,
    };

    assert.deepEqual(
        parseReverbConfig(docWithHost, {}, { location: { hostname: 'ignored.test' } }),
        {
            key: 'sicma-key',
            wsHost: 'ws.sicma.test',
            wsPort: 6001,
            wssPort: 443,
            forceTLS: true,
            channel: 'sicma.availability',
            event: 'availability.updated',
        },
    );

    const docEmptyHost = {
        querySelector: () => ({
            content: JSON.stringify({
                key: 'sicma-key',
                wsHost: null,
                wsPort: 8080,
                wssPort: 8080,
                forceTLS: false,
                channel: 'sicma.availability',
                event: 'availability.updated',
            }),
        }),
    };

    assert.equal(
        parseReverbConfig(docEmptyHost, {}, { location: { hostname: 'portal.sicma.test' } }).wsHost,
        'portal.sicma.test',
    );
    assert.equal(parseReverbConfig(docEmptyHost, {}, undefined).wsHost, '127.0.0.1');

    const emptyDoc = { querySelector: () => null };
    assert.equal(parseReverbConfig(emptyDoc, {}, { location: { hostname: 'sicma.test' } }), null);
    assert.deepEqual(
        parseReverbConfig(
            emptyDoc,
            { VITE_REVERB_APP_KEY: 'env-key', VITE_REVERB_PORT: '9090', VITE_REVERB_SCHEME: 'https' },
            { location: { hostname: 'env.sicma.test' } },
        ),
        {
            key: 'env-key',
            wsHost: 'env.sicma.test',
            wsPort: 9090,
            wssPort: 9090,
            forceTLS: true,
            channel: 'sicma.availability',
            event: 'availability.updated',
        },
    );

    const docMissingChannel = {
        querySelector: () => ({ content: JSON.stringify({ key: 'sicma-key', channel: '' }) }),
    };
    assert.equal(parseReverbConfig(docMissingChannel, {}, { location: { hostname: 'sicma.test' } }), null);

    assert.equal(installRealtimePush(null, emptyDoc, {}), null);
    assert.equal(installRealtimePush(null, emptyDoc, { WebSocket: class {} }), null);
});

test('statusPolling segera memanggil poll saat sicma:realtime-update diterima dan melepas listener saat destroy', async () => {
    const originals = {
        fetch: globalThis.fetch,
        document: globalThis.document,
        setInterval: globalThis.setInterval,
        clearInterval: globalThis.clearInterval,
    };
    const listeners = new Map();
    let factory;
    let refreshes = 0;
    let fetchCalls = 0;

    try {
        globalThis.document = {
            visibilityState: 'visible',
            addEventListener: (event, handler) => listeners.set(event, handler),
            removeEventListener: (event, handler) => {
                if (listeners.get(event) === handler) {
                    listeners.delete(event);
                }
            },
        };
        globalThis.fetch = async () => {
            fetchCalls++;
            return {
                ok: true,
                json: async () => ({ lock_version: 2, status: 'completed' }),
            };
        };
        globalThis.setInterval = () => 77;
        globalThis.clearInterval = () => {};

        registerStatusPolling(
            { data: (_, provider) => { factory = provider; } },
            { refresh: async () => { refreshes++; } },
        );

        const component = factory({ url: '/status', interval: 5000, version: 1, status: 'running' });
        component.init();

        const handler = listeners.get('sicma:realtime-update');
        assert.equal(typeof handler, 'function');

        handler();
        await new Promise((resolve) => setTimeout(resolve, 0));

        assert.equal(fetchCalls, 1);
        assert.equal(refreshes, 1);

        component.destroy();
        assert.equal(listeners.has('sicma:realtime-update'), false);
    } finally {
        Object.assign(globalThis, originals);
    }
});

test('notifyToast dan clearToasts mengirim event sicma:toast dan sicma:toast-clear', () => {
    const dispatched = [];
    const fakeWindow = {
        dispatchEvent: (event) => {
            dispatched.push({ type: event.type, detail: event.detail });
            return true;
        },
    };

    assert.equal(
        notifyToast({ type: 'error', title: 'Halaman belum dapat dimuat', message: 'Silakan coba lagi.', scope: 'navigation' }, fakeWindow),
        true,
    );
    assert.equal(clearToasts('form', fakeWindow), true);
    assert.deepEqual(dispatched, [
        {
            type: 'sicma:toast',
            detail: { type: 'error', title: 'Halaman belum dapat dimuat', message: 'Silakan coba lagi.', scope: 'navigation' },
        },
        {
            type: 'sicma:toast-clear',
            detail: { scope: 'form' },
        },
    ]);
    assert.equal(notifyToast({ title: 'Tanpa window' }, null), false);
});

test('morphNode mempertahankan backdrop ambient yang memiliki varian sama agar animasi latar tidak terputus', () => {
    let replaced = false;
    const current = {
        nodeType: 1,
        tagName: 'DIV',
        id: '',
        dataset: {},
        hasAttribute: (name) => name === 'data-ambient-backdrop',
        getAttribute: (name) => (name === 'data-ambient-backdrop' ? 'public' : null),
        replaceWith: () => { replaced = true; },
    };
    const next = {
        nodeType: 1,
        tagName: 'DIV',
        id: '',
        dataset: {},
        hasAttribute: (name) => name === 'data-ambient-backdrop',
        getAttribute: (name) => (name === 'data-ambient-backdrop' ? 'public' : null),
    };

    morphNode(current, next, false, null);
    assert.equal(replaced, false);
});

test('statusPolling job otomatis menavigasi ke inspect_url saat selesai dan fallback reload jika refresh gagal tanpa draf', async () => {
    const originals = {
        fetch: globalThis.fetch,
        document: globalThis.document,
        setInterval: globalThis.setInterval,
        clearInterval: globalThis.clearInterval,
        location: globalThis.location,
    };
    const listeners = new Map();
    let factory;
    const cleared = [];
    const navigated = [];
    let reloads = 0;

    try {
        globalThis.document = {
            visibilityState: 'visible',
            addEventListener: (event, handler) => listeners.set(event, handler),
            removeEventListener: (event, handler) => {
                if (listeners.get(event) === handler) listeners.delete(event);
            },
        };
        globalThis.setInterval = () => 88;
        globalThis.clearInterval = (id) => cleared.push(id);
        globalThis.location = { reload: () => { reloads++; } };

        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({
                status: 'finished',
                draft_version_id: 14,
                draft_version_no: 14,
                inspect_url: '/admin/draf/14/pemeriksaan',
                progress: { stage: 'Selesai', total: 10, placed: 10 },
            }),
        });

        registerStatusPolling(
            { data: (_, provider) => { factory = provider; } },
            {
                refresh: async () => false,
                navigate: async (url) => { navigated.push(url); },
            },
        );

        const jobWithDraft = factory({ url: '/status', interval: 3000, job: true });
        jobWithDraft.init();
        await jobWithDraft.poll();

        assert.deepEqual(cleared, [88]);
        assert.equal(jobWithDraft.finished, true);
        assert.equal(jobWithDraft.inspectUrl, '/admin/draf/14/pemeriksaan');
        assert.equal(jobWithDraft.draftVersionNo, 14);
        assert.deepEqual(navigated, ['/admin/draf/14/pemeriksaan']);
        assert.equal(reloads, 0);

        globalThis.fetch = async () => ({
            ok: true,
            json: async () => ({
                status: 'failed',
                draft_version_id: null,
                inspect_url: null,
                progress: { stage: 'Gagal', total: 10, placed: 0 },
            }),
        });

        const failedJob = factory({ url: '/status', interval: 3000, job: true });
        failedJob.init();
        await failedJob.poll();

        assert.equal(failedJob.finished, true);
        assert.equal(failedJob.inspectUrl, null);
        assert.equal(reloads, 1);
    } finally {
        Object.assign(globalThis, originals);
    }
});

function createMockDialog(name, innerHtml, { open = false, modalOpenAttr = 'false' } = {}) {
    const attrs = new Map([['data-modal-name', name]]);
    if (open) attrs.set('open', '');
    if (modalOpenAttr !== null) attrs.set('data-modal-open', modalOpenAttr);

    const dialog = {
        nodeType: 1,
        tagName: 'DIALOG',
        open,
        dataset: { modalName: name },
        parentNode: null,
        hasAttribute: (attr) => attrs.has(attr),
        getAttribute: (attr) => attrs.get(attr) ?? null,
        get outerHTML() {
            const attrText = Array.from(attrs.entries())
                .map(([key, val]) => (val === '' ? key : `${key}="${val}"`))
                .join(' ');
            return `<dialog ${attrText}>${innerHtml}</dialog>`;
        },
        remove() {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) this.parentNode.children.splice(idx, 1);
            this.parentNode = null;
        },
        replaceWith(nextNode) {
            if (!this.parentNode) return;
            const idx = this.parentNode.children.indexOf(this);
            if (idx !== -1) {
                this.parentNode.children.splice(idx, 1, nextNode);
                nextNode.parentNode = this.parentNode;
            }
            this.parentNode = null;
        },
    };
    return dialog;
}

function createMockDoc({ bodyChildren = [], headerHtml = '', mainHtml = '' } = {}) {
    const body = {
        children: bodyChildren,
        querySelector: (selector) => (selector === '[data-toast-host]'
            ? body.children.find((child) => child.hasAttribute?.('data-toast-host')) ?? null
            : null),
        insertBefore(node, ref) {
            node.parentNode = body;
            const idx = body.children.indexOf(ref);
            if (idx === -1) body.children.push(node);
            else body.children.splice(idx, 0, node);
        },
        appendChild(node) {
            node.parentNode = body;
            body.children.push(node);
        },
    };
    for (const child of bodyChildren) child.parentNode = body;

    return {
        body,
        importNode: (node) => ({ ...node, parentNode: null }),
        querySelector: (selector) => {
            if (selector === 'header') return { innerHTML: headerHtml };
            if (selector === 'main') return { innerHTML: mainHtml };
            return null;
        },
    };
}

test('syncBodyDialogs menambah modal baru sebelum toast host, memperbarui modal tertutup, dan tidak menyentuh modal terbuka', () => {
    const destroyed = [];
    const initialized = [];
    const iconRendered = [];
    const alpineMock = {
        destroyTree: (el) => destroyed.push(el.dataset.modalName),
        initTree: (el) => initialized.push(el.dataset.modalName),
    };

    const unchangedClosed = createMockDialog('modal-unchanged', '<p>Tetap</p>', { open: false, modalOpenAttr: 'false' });
    const changedClosed = createMockDialog('modal-changed', '<p>Status lama</p>', { open: false, modalOpenAttr: 'false' });
    const openDialog = createMockDialog('modal-open', '<p>Sedang dibuka</p>', { open: true, modalOpenAttr: 'true' });
    const removedClosed = createMockDialog('modal-removed', '<p>Sudah tidak ada</p>', { open: false, modalOpenAttr: 'false' });
    const toastHost = {
        nodeType: 1,
        tagName: 'DIV',
        hasAttribute: (attr) => attr === 'data-toast-host',
        getAttribute: () => '',
    };

    const currentDoc = createMockDoc({
        bodyChildren: [unchangedClosed, changedClosed, openDialog, removedClosed, toastHost],
    });

    const nextUnchanged = createMockDialog('modal-unchanged', '<p>Tetap</p>', { open: false, modalOpenAttr: null });
    const nextChanged = createMockDialog('modal-changed', '<p>Status baru</p>', { open: false, modalOpenAttr: null });
    const nextOpenUpdated = createMockDialog('modal-open', '<p>Update ditahan saat terbuka</p>', { open: true, modalOpenAttr: null });
    const nextAdded = createMockDialog('modal-added', '<p>Modal baru</p>', { open: false, modalOpenAttr: null });

    const nextDoc = createMockDoc({
        bodyChildren: [nextUnchanged, nextChanged, nextOpenUpdated, nextAdded],
    });

    syncBodyDialogs(currentDoc, nextDoc, alpineMock, (el) => iconRendered.push(el.dataset.modalName));

    assert.deepEqual(destroyed.sort(), ['modal-changed', 'modal-removed']);
    assert.deepEqual(initialized.sort(), ['modal-added', 'modal-changed']);
    assert.deepEqual(iconRendered.sort(), ['modal-added', 'modal-changed']);

    const names = currentDoc.body.children.map((el) => el.dataset?.modalName || 'toast-host');
    assert.deepEqual(names, ['modal-unchanged', 'modal-changed', 'modal-open', 'modal-added', 'toast-host']);
    assert.equal(currentDoc.body.children[2], openDialog);
    assert.match(currentDoc.body.children[1].outerHTML, /Status baru/);
});

test('data-morph-volatile mengabaikan perubahan menit Diperbarui di pageSignature dan memperbarui teks in-place tanpa merusak x-data', () => {
    const currentVolatile = { tagName: 'SPAN', textContent: 'Diperbarui 01:52 WITA' };
    const nextVolatile = { tagName: 'SPAN', textContent: 'Diperbarui 01:53 WITA' };

    const doc1 = createMockDoc({
        mainHtml: '<h1>Monitoring</h1><span data-morph-volatile>Diperbarui 01:52 WITA</span><div>Konten</div>',
    });
    const doc2 = createMockDoc({
        mainHtml: '<h1>Monitoring</h1><span data-morph-volatile>Diperbarui 01:53 WITA</span><div>Konten</div>',
    });

    assert.equal(pageSignature(doc1), pageSignature(doc2));
    assert.equal(
        normalizeSignature('<p>Sabtu, 7 Des • Diperbarui 01:52 WITA</p>'),
        normalizeSignature('<p>Sabtu, 7 Des • Diperbarui 01:53 WITA</p>'),
    );

    syncVolatileNodes(
        { querySelectorAll: () => [currentVolatile] },
        { querySelectorAll: () => [nextVolatile] },
    );
    assert.equal(currentVolatile.textContent, 'Diperbarui 01:53 WITA');

    let destroyed = false;
    let replaced = false;
    const volatileChildCurrent = { tagName: 'SPAN', textContent: 'Diperbarui 01:52 WITA' };
    const volatileChildNext = { tagName: 'SPAN', textContent: 'Diperbarui 01:53 WITA' };

    const currentAlpine = {
        nodeType: 1,
        tagName: 'DIV',
        id: 'header-box',
        dataset: {},
        outerHTML: '<div id="header-box" x-data="box"><span data-morph-volatile>Diperbarui 01:52 WITA</span></div>',
        hasAttribute: (name) => name === 'x-data',
        getAttribute: () => null,
        querySelectorAll: (sel) => (sel === '[data-morph-volatile]' ? [volatileChildCurrent] : []),
        replaceWith: () => { replaced = true; },
    };
    const nextAlpine = {
        nodeType: 1,
        tagName: 'DIV',
        id: 'header-box',
        dataset: {},
        outerHTML: '<div id="header-box" x-data="box"><span data-morph-volatile>Diperbarui 01:53 WITA</span></div>',
        hasAttribute: (name) => name === 'x-data',
        getAttribute: () => null,
        querySelectorAll: (sel) => (sel === '[data-morph-volatile]' ? [volatileChildNext] : []),
    };

    morphNode(currentAlpine, nextAlpine, true, {
        destroyTree: () => { destroyed = true; },
        initTree: () => {},
    });

    assert.equal(destroyed, false);
    assert.equal(replaced, false);
    assert.equal(volatileChildCurrent.textContent, 'Diperbarui 01:53 WITA');
});
