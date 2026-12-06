import {
    canBackgroundRefresh,
    captureFields,
    clearToasts,
    formActionUrl,
    hasFormChanges,
    isEditingField,
    navigationState,
    notifyToast,
    restoreFields,
} from './navigation/form-state.js';
import {
    assetKey,
    morphChildren,
    pageSignature,
    syncAttributes,
    syncBodyDialogs,
    syncVolatileNodes,
} from './navigation/dom-morph.js';
import { registerStatusPolling } from './navigation/status-polling.js';

export {
    canBackgroundRefresh,
    captureFields,
    clearToasts,
    formActionUrl,
    hasFormChanges,
    isEditingField,
    navigationState,
    notifyToast,
    registerStatusPolling,
    restoreFields,
};

export function installPortalNavigation(Alpine, renderIcons) {
    if (!document.body.dataset.portal) return null;

    const PUBLIC_ROUTE_ORDER = ['/', '/ruangan', '/panduan', '/bantuan'];
    const pages = new Map();
    const prefetched = new Map();
    let currentUrl = location.href;
    let request = null;
    let rendering = false;
    let scrollTimer = null;
    let pendingRealtimeRefresh = false;
    let realtimeTimer = null;
    history.scrollRestoration = 'manual';

    function resolveTransitionDirection(fromUrl, toUrl, options) {
        if (options.keepScroll || options.silent) return null;
        if (options.history === 'pop') return 'backward';
        try {
            const fromPath = new URL(fromUrl, location.href).pathname;
            const toPath = new URL(toUrl, location.href).pathname;
            const fromIdx = PUBLIC_ROUTE_ORDER.indexOf(fromPath);
            const toIdx = PUBLIC_ROUTE_ORDER.indexOf(toPath);
            if (fromIdx !== -1 && toIdx !== -1 && fromIdx !== toIdx) {
                return toIdx > fromIdx ? 'forward' : 'backward';
            }
        } catch {
            return null;
        }
        return 'forward';
    }

    function prefetchPage(rawHref) {
        if (!rawHref || navigator.connection?.saveData) return;
        let url;
        try {
            url = new URL(rawHref, location.href);
        } catch {
            return;
        }
        if (url.origin !== location.origin || !['http:', 'https:'].includes(url.protocol)) return;
        if (url.href === currentUrl) return;
        const cached = prefetched.get(url.href);
        if (cached && Date.now() - cached.time < 8000) return;

        const promise = fetch(url.href, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'text/html' },
        })
            .then(async (res) => {
                const type = res.headers.get('Content-Type') || '';
                if (!res.ok || !type.includes('text/html')) return null;
                return { html: await res.text(), finalUrl: res.url || url.href };
            })
            .catch(() => null);

        prefetched.delete(url.href);
        prefetched.set(url.href, { time: Date.now(), promise });
        if (prefetched.size > 8) prefetched.delete(prefetched.keys().next().value);
    }

    function formKey(form) {
        const action = formActionUrl(form).href;
        const peers = Array.from(document.forms).filter((other) => formActionUrl(other).href === action && other.method === form.method);
        return [action, form.querySelector('[name="_method"]')?.value || form.method,
            form.closest('[data-modal-name]')?.dataset.modalName || form.id || peers.indexOf(form)].join('|');
    }

    function rememberPage() {
        const drafts = new Map();
        for (const form of document.forms) {
            if (hasFormChanges(form)) drafts.set(formKey(form), captureFields(form));
        }
        const openModal = Array.from(document.querySelectorAll('[data-modal-name]'))
            .find((modal) => modal.getClientRects().length)?.dataset.modalName;
        const state = { scroll: [scrollX, scrollY], drafts, openModal };
        pages.delete(currentUrl);
        pages.set(currentUrl, state);
        if (pages.size > 20) pages.delete(pages.keys().next().value);
        return state;
    }

    function rememberHistory(scroll) {
        history.replaceState({ ...history.state, sicmaScroll: scroll }, '', currentUrl);
    }

    function notice(message, form = null, outcome = false, title = null) {
        const type = outcome === true ? 'success' : (outcome === 'warning' ? 'warning' : 'error');
        const resolvedTitle = title || (type === 'success'
            ? 'Berhasil'
            : (type === 'warning' ? 'Perhatian' : 'Permintaan belum berhasil'));

        if (document.querySelector('[data-toast-host]') && notifyToast({
            type,
            title: resolvedTitle,
            message,
            scope: form ? 'form' : 'navigation',
        })) {
            document.querySelectorAll('[data-client-notice]').forEach((el) => el.remove());
            return;
        }

        const target = form && !form.classList?.contains('hidden') ? form : null;
        const root = target || document.querySelector('main') || document.body;
        root.querySelector('[data-client-notice]')?.remove();
        const alert = document.createElement('p');
        alert.dataset.clientNotice = '';
        alert.setAttribute('role', type === 'success' ? 'status' : 'alert');
        alert.className = type === 'success'
            ? 'mb-4 rounded-control border border-success bg-success-soft px-4 py-3 text-sm text-success'
            : 'mb-4 rounded-control border border-danger bg-danger-soft px-4 py-3 text-sm text-danger';
        alert.textContent = message || resolvedTitle;
        root.prepend(alert);
    }

    function showErrors(form, data) {
        for (const previous of form.querySelectorAll('[data-client-error]')) previous.remove();
        for (const field of form.elements) {
            if (field.dataset?.clientInvalid !== undefined) {
                field.removeAttribute('aria-invalid');
                field.removeAttribute('data-client-invalid');
                field.classList.remove('border-danger');
            }
        }
        let firstInvalid = null;
        for (const [name, messages] of Object.entries(data.errors || {})) {
            const field = Array.from(form.elements).find((input) =>
                input.name.replace(/\[([^\]]+)\]/g, '.$1').replace(/\[\]$/, '') === name);
            if (!field) continue;
            if (!firstInvalid) firstInvalid = field;
            const error = document.createElement('p');
            error.dataset.clientError = '';
            error.className = 'text-xs font-medium text-danger';
            error.textContent = Array.isArray(messages) ? messages.join(' ') : String(messages);
            field.setAttribute('aria-invalid', 'true');
            field.dataset.clientInvalid = '';
            field.classList.add('border-danger');
            field.insertAdjacentElement('afterend', error);
        }
        firstInvalid?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' });
        notice(data.message || 'Periksa kembali isian yang ditandai.', form, false, 'Data belum sesuai');
    }

    let lastSignature = pageSignature(document);

    function httpErrorCopy(status, response, isForm) {
        switch (status) {
            case 403:
                return {
                    title: 'Akses ditolak',
                    message: isForm
                        ? 'Akunmu tidak memiliki izin untuk melakukan tindakan ini.'
                        : 'Akunmu tidak memiliki izin untuk membuka halaman ini.',
                };
            case 404:
                return {
                    title: 'Halaman tidak ditemukan',
                    message: isForm
                        ? 'Tujuan formulir tidak ditemukan atau data sudah dihapus.'
                        : 'Halaman atau data yang diminta tidak tersedia atau sudah dihapus.',
                };
            case 413:
                return {
                    title: 'Ukuran berkas terlalu besar',
                    message: 'Ukuran berkas atau data yang dikirim melebihi batas maksimal server. Perkecil berkas lalu coba lagi.',
                };
            case 419:
                return {
                    title: 'Sesi formulir kedaluwarsa',
                    message: 'Muat ulang halaman sebelum mencoba kembali.',
                };
            case 429: {
                const retryRaw = response?.headers?.get?.('Retry-After');
                const retrySeconds = retryRaw ? Number.parseInt(retryRaw, 10) : NaN;
                const retryNote = Number.isFinite(retrySeconds) && retrySeconds > 0
                    ? ` Tunggu ${retrySeconds} detik sebelum mencoba kembali.`
                    : ' Tunggu sebentar sebelum mencoba kembali.';
                return {
                    title: 'Terlalu banyak percobaan',
                    message: `Permintaan dikirim terlalu cepat.${retryNote}`,
                };
            }
            case 500:
            case 502:
            case 503:
            case 504:
                return {
                    title: 'Gangguan server',
                    message: isForm
                        ? 'Terjadi gangguan di server saat memproses permintaan. Isian formulirmu tetap tersedia; silakan coba lagi.'
                        : 'Server sedang mengalami gangguan atau pemeliharaan. Silakan coba beberapa saat lagi.',
                };
            default:
                return {
                    title: isForm ? 'Permintaan belum berhasil' : 'Halaman belum dapat dimuat',
                    message: isForm
                        ? 'Isian formulirmu tetap tersedia; silakan coba lagi.'
                        : 'Terjadi kendala saat memuat halaman. Silakan coba lagi.',
                };
        }
    }

    async function render(next, url, options, previous) {
        if (next.body.dataset.portal !== document.body.dataset.portal
            || next.body.dataset.portalUser !== document.body.dataset.portalUser
            || assetKey(next) !== assetKey(document)) {
            if (options.silent) return false;
            pages.clear();
            location.assign(url);
            return true;
        }

        const csrf = next.querySelector('meta[name="csrf-token"]');
        if (csrf) document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', csrf.content);

        renderIcons(next.body);
        const nextSignature = pageSignature(next);

        if (options.silent) {
            if (!canBackgroundRefresh(document)) return false;
            if (nextSignature === lastSignature) {
                syncVolatileNodes(document, next);
                return true;
            }
            const currentMain = document.querySelector('main');
            const nextMain = next.querySelector('main');
            const currentHeader = document.querySelector('header');
            const nextHeader = next.querySelector('header');

            if (currentMain && nextMain) {
                rendering = true;
                Alpine.mutateDom(() => {
                    if (currentHeader && nextHeader) morphChildren(currentHeader, nextHeader, true, Alpine);
                    morphChildren(currentMain, nextMain, true, Alpine);
                    syncBodyDialogs(document, next, Alpine, renderIcons);
                });
                lastSignature = nextSignature;
                document.title = next.title;
                rendering = false;
                document.dispatchEvent(new CustomEvent('sicma:refreshed'));
                return true;
            }
            return false;
        }

        const { state, point } = navigationState(currentUrl, url, options, previous, pages.get(url));
        const failed = next.body.dataset.validationErrors === 'true';
        if (options.submitted && !failed) previous.drafts.delete(options.submitted);

        const activeElement = document.activeElement;
        const activeSearch = activeElement instanceof HTMLInputElement && activeElement.matches('[data-table-search]')
            ? {
                id: activeElement.id || null,
                name: activeElement.name || null,
                start: activeElement.selectionStart,
                end: activeElement.selectionEnd,
                direction: activeElement.selectionDirection || 'none',
            }
            : null;
        let restoredSearchFocus = false;

        const applyDomUpdate = () => {
            rendering = true;
            Alpine.mutateDom(() => {
                syncAttributes(document.body, next.body);
                morphChildren(document.body, next.body, false, Alpine);
            });
            lastSignature = nextSignature;
            document.title = next.title;

            if (options.history !== 'pop') {
                history[options.history === 'replace' ? 'replaceState' : 'pushState']({ sicmaScroll: point }, '', url);
            }
            currentUrl = url;
            window.scrollTo({ left: point[0], top: point[1], behavior: 'instant' });
            if (state) {
                for (const form of document.forms) {
                    const saved = state.drafts.get(formKey(form));
                    if (!saved) continue;
                    for (const field of restoreFields(form, saved)) {
                        field.dispatchEvent(new Event('input', { bubbles: true }));
                        field.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                const modal = failed ? options.modal : (!options.submitted ? state.openModal : null);
                if (modal) window.dispatchEvent(new CustomEvent('open-modal', { detail: modal }));
            }
            if (activeSearch) {
                const searchInput = (activeSearch.id ? document.getElementById(activeSearch.id) : null)
                    || (activeSearch.name ? document.querySelector(`[data-table-search][name="${CSS.escape(activeSearch.name)}"]`) : null)
                    || document.querySelector('[data-table-search]');
                if (searchInput instanceof HTMLInputElement && searchInput.matches('[data-table-search]')) {
                    searchInput.focus({ preventScroll: true });
                    if (typeof activeSearch.start === 'number' && typeof activeSearch.end === 'number') {
                        try {
                            searchInput.setSelectionRange(activeSearch.start, activeSearch.end, activeSearch.direction);
                        } catch {
                            // Ignore selection range errors on unsupported input types.
                        }
                    }
                    restoredSearchFocus = true;
                }
            }
            rendering = false;
            rememberHistory(point);
            document.dispatchEvent(new CustomEvent('sicma:navigated', {
                detail: { failed, fromForm: Boolean(options.form) },
            }));
        };

        const focusViewTarget = () => {
            if (restoredSearchFocus || options.keepScroll || document.querySelector('dialog[open]')) return;
            const heading = document.querySelector('#main-content h1, #main-content');
            if (!heading) return;
            if (heading.tagName === 'H1' && !heading.hasAttribute('tabindex')) {
                heading.setAttribute('tabindex', '-1');
            }
            heading.focus({ preventScroll: true });
        };

        const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        if (typeof document.startViewTransition === 'function'
            && !reduceMotion
            && !document.querySelector('dialog[open], [data-table-fullscreen="true"]')) {
            const root = document.documentElement;
            const direction = resolveTransitionDirection(currentUrl, url, options);
            let transition;
            root.classList.add('sicma-vt-active');
            try {
                if (direction) {
                    try {
                        transition = document.startViewTransition({ update: applyDomUpdate, types: [direction] });
                    } catch {
                        transition = document.startViewTransition(applyDomUpdate);
                    }
                } else {
                    transition = document.startViewTransition(applyDomUpdate);
                }
                await transition.updateCallbackDone;
                void transition.finished.finally(() => {
                    root.classList.remove('sicma-vt-active');
                    focusViewTarget();
                });
            } catch (error) {
                root.classList.remove('sicma-vt-active');
                throw error;
            }
        } else {
            document.documentElement.classList.remove('sicma-vt-active');
            applyDomUpdate();
            focusViewTarget();
        }

        return true;
    }

    async function visit(url, options = {}) {
        const previous = rememberPage();
        if (options.history !== 'pop' && !options.silent) rememberHistory(previous.scroll);
        request?.controller.abort();
        const active = { controller: new AbortController(), method: options.method || 'GET', silent: Boolean(options.silent) };
        request = active;
        try {
            if (!options.silent && !options.form && active.method === 'GET') {
                const cached = prefetched.get(url);
                if (cached && Date.now() - cached.time < 8000) {
                    const resolved = await cached.promise;
                    if (request !== active) return false;
                    if (resolved) {
                        prefetched.delete(url);
                        const next = new DOMParser().parseFromString(resolved.html, 'text/html');
                        return await render(next, resolved.finalUrl, options, previous);
                    }
                }
            }

            const response = await fetch(url, {
                method: active.method, body: options.body,
                credentials: 'same-origin', signal: active.controller.signal,
                headers: { Accept: options.form ? 'text/html, application/json;q=0.9' : 'text/html' },
            });
            if (request !== active) return false;
            if (response.status === 401) {
                if (options.silent) return false;
                pages.clear();
                location.assign(document.body.dataset.loginUrl || '/masuk');
                return false;
            }
            const type = response.headers.get('Content-Type') || '';
            if (type.includes('application/json')) {
                const data = await response.json();
                if (!response.ok) {
                    if (options.form) {
                        if (response.status === 422 || data.errors) {
                            showErrors(options.form, data);
                        } else {
                            const copy = httpErrorCopy(response.status, response, true);
                            notice(data.message || copy.message, options.form, false, copy.title);
                        }
                        options.form.dispatchEvent(new CustomEvent('sicma:form-error', { bubbles: true, detail: data }));
                    } else if (!options.silent) {
                        const copy = httpErrorCopy(response.status, response, false);
                        notice(data.message || copy.message, null, false, copy.title);
                    }
                    return false;
                }
                request = null;
                const destination = new URL(data.redirect_url || currentUrl, location.href);
                if (destination.origin !== location.origin || !['http:', 'https:'].includes(destination.protocol)) {
                    notice('Tujuan halaman tidak dapat dibuka.', options.form, 'warning', 'Perubahan tersimpan');
                    return false;
                }
                const ok = await visit(destination.href, { history: 'replace', keepScroll: true, submitted: options.submitted });
                notice('', null, true, data.message || 'Perubahan berhasil disimpan.');
                return ok;
            }
            if (!response.ok) {
                if (!options.silent) {
                    const copy = httpErrorCopy(response.status, response, Boolean(options.form));
                    notice(copy.message, options.form, false, copy.title);
                }
                if (options.form) {
                    options.form.dispatchEvent(new CustomEvent('sicma:form-error', {
                        bubbles: true,
                        detail: { status: response.status },
                    }));
                }
                return false;
            }
            if (!type.includes('text/html') || response.headers.get('Content-Disposition')?.includes('attachment')) {
                if (!options.silent) {
                    location.assign(response.url || url);
                    return true;
                }
                return false;
            }
            const html = await response.text();
            if (request !== active) return false;
            const next = new DOMParser().parseFromString(html, 'text/html');
            return await render(next, response.url || url, options, previous);
        } catch (error) {
            if (error.name !== 'AbortError') {
                if (!options.silent) {
                    if (navigator?.onLine === false) {
                        notice(
                            options.form
                                ? 'Periksa koneksi internetmu lalu kirim ulang formulir.'
                                : 'Periksa koneksi internetmu lalu coba muat ulang halaman.',
                            options.form,
                            false,
                            'Koneksi internet terputus',
                        );
                    } else if (options.form) {
                        notice(
                            'Periksa koneksi dan data sebelum mencoba kembali.',
                            options.form,
                            false,
                            'Hasil penyimpanan belum dapat dipastikan',
                        );
                    } else {
                        notice(
                            'Tidak dapat terhubung ke server. Periksa koneksi lalu coba lagi.',
                            null,
                            false,
                            'Koneksi ke server gagal',
                        );
                    }
                }
                if (options.form) {
                    options.form.dispatchEvent(new CustomEvent('sicma:form-error', { bubbles: true }));
                }
            }
            return false;
        } finally {
            if (request === active) {
                request = null;
            }
        }
    }

    document.addEventListener('pointerenter', (event) => {
        const link = event.target.closest?.('a[data-prefetch][href]');
        if (link) prefetchPage(link.href);
    }, true);

    document.addEventListener('focusin', (event) => {
        const link = event.target.closest?.('a[data-prefetch][href]');
        if (link) prefetchPage(link.href);
    });

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
            || event.shiftKey || event.altKey || link.hasAttribute('download')
            || link.hasAttribute('data-native') || (link.target && link.target !== '_self')) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin || !['http:', 'https:'].includes(url.protocol)
            || (url.pathname === location.pathname && url.search === location.search && url.hash)) return;
        event.preventDefault();
        if (request !== null && !request.silent && request.method !== 'GET') return;
        void visit(url.href, url.href === currentUrl ? { history: 'replace', keepScroll: true } : {});
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.hasAttribute('data-native')
            || (form.target && form.target !== '_self') || form.method === 'dialog') return;
        const submitter = event.submitter;
        const method = (submitter?.getAttribute('formmethod') || form.method || 'GET').toUpperCase();
        const url = formActionUrl(form, submitter);
        if (url.origin !== location.origin || !['GET', 'POST'].includes(method)) return;
        event.preventDefault();
        if (request !== null && !request.silent) return;
        const data = new FormData(form, submitter);
        if (method === 'GET') {
            url.search = new URLSearchParams(Array.from(data, ([key, value]) => [key, value instanceof File ? value.name : value])).toString();
            try {
                const ok = await visit(url.href, {
                    keepScroll: url.pathname === location.pathname,
                    submitted: formKey(form),
                    modal: form.closest('[data-modal-name]')?.dataset.modalName,
                });
                if (!ok) {
                    form.dispatchEvent(new CustomEvent('sicma:form-error', { bubbles: true }));
                }
            } finally {
                form.dispatchEvent(new CustomEvent('sicma:form-complete', { bubbles: true }));
            }
            return;
        }
        const externalButtons = form.id
            ? Array.from(document.querySelectorAll(`button[form="${CSS.escape(form.id)}"], input[form="${CSS.escape(form.id)}"]`))
            : [];
        const buttons = Array.from(new Set([
            ...form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]'),
            ...externalButtons,
        ])).filter((button) => !button.disabled);
        for (const button of buttons) button.disabled = true;
        form.setAttribute('aria-busy', 'true');
        form.inert = true;
        clearToasts('form');
        clearToasts('navigation');
        try {
            await visit(url.href, {
                method, body: data, form, history: 'replace', keepScroll: true, submitted: formKey(form),
                modal: form.closest('[data-modal-name]')?.dataset.modalName,
            });
        } finally {
            form.removeAttribute('aria-busy');
            form.inert = false;
            for (const button of buttons) button.disabled = false;
            form.dispatchEvent(new CustomEvent('sicma:form-complete', { bubbles: true }));
        }
    });

    window.addEventListener('scroll', () => {
        clearTimeout(scrollTimer);
        scrollTimer = setTimeout(() => {
            if (!rendering && currentUrl === location.href) rememberHistory([scrollX, scrollY]);
        }, 150);
    }, { passive: true });

    if (history.state?.sicmaScroll) {
        Alpine.nextTick(() => window.scrollTo({ left: history.state.sicmaScroll[0], top: history.state.sicmaScroll[1], behavior: 'instant' }));
    }

    window.addEventListener('popstate', (event) => {
        if (request !== null && !request.silent && request.method !== 'GET') {
            location.reload();
            return;
        }
        void visit(location.href, { history: 'pop', scroll: pages.get(location.href)?.scroll || event.state?.sicmaScroll });
    });

    async function refresh() {
        if (request || rendering || !canBackgroundRefresh(document)) return false;
        pendingRealtimeRefresh = false;
        const ok = await visit(currentUrl, { history: 'replace', keepScroll: true, silent: true });
        if (pendingRealtimeRefresh && canBackgroundRefresh(document)) {
            void refresh();
        }
        return Boolean(ok);
    }

    function triggerRealtimeRefresh(delay = 80) {
        pendingRealtimeRefresh = true;
        clearTimeout(realtimeTimer);
        realtimeTimer = setTimeout(() => {
            realtimeTimer = null;
            if (canBackgroundRefresh(document)) void refresh();
        }, delay);
    }

    setInterval(() => {
        void refresh();
    }, 25000);

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') void refresh();
    });

    document.addEventListener('sicma:realtime-update', () => triggerRealtimeRefresh());

    document.addEventListener('focusout', () => {
        if (pendingRealtimeRefresh) triggerRealtimeRefresh(120);
    });

    document.addEventListener('close', () => {
        if (pendingRealtimeRefresh) triggerRealtimeRefresh(120);
    }, true);

    function navigate(url) {
        if (!url) return false;
        return visit(url, {});
    }

    return { refresh, triggerRealtimeRefresh, navigate };
}
