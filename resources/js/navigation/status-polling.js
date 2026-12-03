import { notifyToast } from './form-state.js';

export function registerStatusPolling(Alpine, navigation) {
    Alpine.data('statusPolling', (options) => ({
        elapsed: options.elapsed ?? 0,
        progress: options.progress ?? { stage: 'Menunggu antrean', total: 0, placed: 0 },
        finished: false,
        inspectUrl: null,
        draftVersionNo: null,
        timer: null,
        controller: null,
        realtimeHandler: null,
        consecutiveErrors: 0,
        errorNotified: false,
        init() {
            this.timer = setInterval(() => this.poll(), options.interval);
            this.realtimeHandler = () => {
                void this.poll();
            };
            globalThis.document?.addEventListener?.('sicma:realtime-update', this.realtimeHandler);
        },
        stopPolling() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
        async poll() {
            if (this.controller || document.visibilityState === 'hidden') return;
            const controller = new AbortController();
            this.controller = controller;
            try {
                const response = await fetch(options.url, {
                    headers: { Accept: 'application/json' }, signal: controller.signal,
                });
                if (!response.ok) {
                    if (response.status === 401) {
                        this.stopPolling();
                        const loginUrl = globalThis.document?.body?.dataset?.loginUrl || '/masuk';
                        globalThis.location?.assign?.(loginUrl);
                        return;
                    }
                    if (response.status === 403 || response.status === 404) {
                        this.stopPolling();
                        notifyToast({
                            type: 'error',
                            title: response.status === 403 ? 'Akses pemantauan ditolak' : 'Data tidak ditemukan',
                            message: response.status === 403
                                ? 'Kamu tidak lagi memiliki izin untuk memantau status ini.'
                                : 'Data yang dipantau tidak lagi tersedia.',
                            scope: 'navigation',
                        });
                        return;
                    }

                    this.consecutiveErrors += 1;
                    if (this.consecutiveErrors >= 2 && !this.errorNotified) {
                        this.errorNotified = true;
                        notifyToast({
                            type: response.status === 429 ? 'warning' : 'error',
                            title: response.status === 429 ? 'Pemantauan status melambat' : 'Gagal memeriksa pembaruan status',
                            message: response.status === 429
                                ? 'Terlalu banyak permintaan ke server. Pemantauan akan dilanjutkan otomatis.'
                                : 'Terjadi gangguan saat memeriksa pembaruan status. Mencoba ulang otomatis…',
                            scope: 'navigation',
                        });
                    }
                    return;
                }

                this.consecutiveErrors = 0;
                this.errorNotified = false;
                const data = await response.json();
                this.elapsed = data.elapsed ?? this.elapsed;
                this.progress = data.progress ?? this.progress;
                const changed = options.job
                    ? !['queued', 'running'].includes(data.status)
                    : data.lock_version !== options.version || data.status !== options.status;
                if (changed && !controller.signal.aborted) {
                    if (options.job) {
                        this.stopPolling();
                        this.finished = true;
                        this.inspectUrl = data.inspect_url ?? null;
                        this.draftVersionNo = data.draft_version_no ?? null;
                        if (data.inspect_url) {
                            if (typeof navigation?.navigate === 'function') {
                                await navigation.navigate(data.inspect_url);
                            } else {
                                globalThis.location?.assign?.(data.inspect_url);
                            }
                        } else {
                            const ok = navigation ? await navigation.refresh() : false;
                            if (!ok) {
                                globalThis.location?.reload?.();
                            }
                        }
                    } else {
                        options.version = data.lock_version ?? options.version;
                        options.status = data.status ?? options.status;
                        if (navigation) {
                            const ok = await navigation.refresh();
                            if (ok === false) {
                                globalThis.location?.reload?.();
                            }
                        } else {
                            globalThis.location?.reload?.();
                        }
                    }
                }
            } catch (error) {
                if (error?.name === 'AbortError' || controller.signal.aborted) return;
                this.consecutiveErrors += 1;
                if (this.consecutiveErrors >= 2 && !this.errorNotified) {
                    this.errorNotified = true;
                    notifyToast({
                        type: 'warning',
                        title: 'Koneksi pemantauan terganggu',
                        message: 'Tidak dapat menghubungi server untuk memperbarui status. Mencoba ulang otomatis…',
                        scope: 'navigation',
                    });
                }
            } finally {
                this.controller = null;
            }
        },
        destroy() {
            this.stopPolling();
            this.controller?.abort();
            if (this.realtimeHandler) {
                globalThis.document?.removeEventListener?.('sicma:realtime-update', this.realtimeHandler);
                this.realtimeHandler = null;
            }
        },
    }));
}
