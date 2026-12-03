let toastCounter = 0;

export function sicmaToast(initialToast = null) {
    return {
        items: [],
        supportsPopover: false,

        init() {
            window.__sicmaToastMounted = true;
            this.supportsPopover = typeof this.$el.showPopover === 'function';
            if (!this.supportsPopover) {
                this.applyFallbackStyles();
            }

            if (initialToast && (initialToast.title || initialToast.message)) {
                this.push(initialToast);
            }

            this._onToast = (event) => {
                if (event?.detail) {
                    this.push(event.detail);
                }
            };
            this._onClear = (event) => {
                this.clear(event?.detail?.scope ?? null);
            };
            this._onOpenModal = () => {
                this.$nextTick(() => this.showHost());
            };

            window.addEventListener('sicma:toast', this._onToast);
            window.addEventListener('sicma:toast-clear', this._onClear);
            window.addEventListener('open-modal', this._onOpenModal);

            if (typeof MutationObserver === 'function' && document.body) {
                this._dialogObserver = new MutationObserver((mutations) => {
                    for (const mutation of mutations) {
                        const target = mutation.target;
                        if (target?.tagName === 'DIALOG' && target.hasAttribute('open')) {
                            this.showHost();
                            break;
                        }
                    }
                });
                this._dialogObserver.observe(document.body, {
                    attributes: true,
                    attributeFilter: ['open'],
                    subtree: true,
                });
            }
        },

        destroy() {
            window.__sicmaToastMounted = false;
            for (const item of this.items) {
                if (item.timer) {
                    clearTimeout(item.timer);
                }
            }
            if (this._onToast) {
                window.removeEventListener('sicma:toast', this._onToast);
            }
            if (this._onClear) {
                window.removeEventListener('sicma:toast-clear', this._onClear);
            }
            if (this._onOpenModal) {
                window.removeEventListener('open-modal', this._onOpenModal);
            }
            if (this._dialogObserver) {
                this._dialogObserver.disconnect();
                this._dialogObserver = null;
            }
            this.hideHost();
        },

        isError(type) {
            return type === 'error' || type === 'danger';
        },

        applyFallbackStyles() {
            this.supportsPopover = false;
            this.$el.removeAttribute('popover');
            this.$el.style.position = 'fixed';
            this.$el.style.zIndex = '9999';
        },

        showHost() {
            if (this.items.length === 0) return;
            if (!this.supportsPopover) {
                this.applyFallbackStyles();
                return;
            }
            if (!this.$el.isConnected) return;
            try {
                if (this.$el.matches?.(':popover-open')) {
                    this.$el.hidePopover();
                }
                this.$el.showPopover();
            } catch {
                this.applyFallbackStyles();
            }
        },

        hideHost() {
            if (!this.supportsPopover) return;
            try {
                if (this.$el.matches?.(':popover-open')) {
                    this.$el.hidePopover();
                }
            } catch {
                this.applyFallbackStyles();
            }
        },

        push(raw) {
            const type = raw?.type || 'success';
            const title = raw?.title ? String(raw.title) : '';
            const message = raw?.message ? String(raw.message) : '';
            if (!title && !message) return;

            const existingIndex = this.items.findIndex((entry) =>
                entry.type === type && entry.title === title && entry.message === message);
            if (existingIndex !== -1) {
                const [existing] = this.items.splice(existingIndex, 1);
                this.pauseTimer(existing.id, existing);
                this.items.push(existing);
                this.startTimer(existing.id);
                this.$nextTick(() => this.showHost());
                return;
            }

            while (this.items.length >= 3) {
                const dropped = this.items.shift();
                if (dropped?.timer) clearTimeout(dropped.timer);
            }

            const item = {
                id: ++toastCounter,
                type,
                title,
                message,
                scope: raw?.scope || 'server',
                autoHide: !this.isError(type),
                timer: null,
            };
            this.items.push(item);
            this.startTimer(item.id);
            this.$nextTick(() => {
                window.renderIcons?.(this.$el);
                this.showHost();
            });
        },

        startTimer(id) {
            const item = this.items.find((entry) => entry.id === id);
            if (!item || !item.autoHide || item.timer) return;
            item.timer = setTimeout(() => {
                this.dismiss(id);
            }, 5000);
        },

        pauseTimer(id, target = null) {
            const item = target || this.items.find((entry) => entry.id === id);
            if (item?.timer) {
                clearTimeout(item.timer);
                item.timer = null;
            }
        },

        dismiss(id) {
            const index = this.items.findIndex((entry) => entry.id === id);
            if (index === -1) return;
            const [removed] = this.items.splice(index, 1);
            this.pauseTimer(id, removed);
            if (this.items.length === 0) {
                this.hideHost();
            }
        },

        clear(scope = null) {
            const kept = [];
            for (const item of this.items) {
                if (scope === null || item.scope === scope) {
                    this.pauseTimer(item.id, item);
                } else {
                    kept.push(item);
                }
            }
            this.items = kept;
            if (this.items.length === 0) {
                this.hideHost();
            }
        },
    };
}
