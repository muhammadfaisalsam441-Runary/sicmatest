/**
 * UUID v4 untuk idempotency key reservasi. crypto.randomUUID hanya tersedia di konteks aman (HTTPS/localhost),
 * sedangkan getRandomValues tersedia juga di http://sicma-jtik.test.
 */
export function uuidV4() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

const BOOKING_ROOM_STORAGE_KEY = 'sicma.bookingModal.room';
const BOOKING_SUBMITTED_STORAGE_KEY = 'sicma.bookingModal.submitted';

// Modal "Pesan ruang" bersama Portal Keti. Setiap pembukaan memakai idempotency key baru agar
// pemesanan ruang lain tidak memakai ulang kunci pemesanan sebelumnya (B07).
export function bookingModal(config = {}) {
    return {
        open: false,
        submitting: false,
        room: config.initial ?? null,
        key: config.key || uuidV4(),
        purpose: config.purpose ?? '',

        hasValidationErrors() {
            return this.$el?.dataset?.validationErrors === 'true'
                || document.body?.dataset?.validationErrors === 'true';
        },

        readPersistedRoom() {
            try {
                const raw = window.sessionStorage.getItem(BOOKING_ROOM_STORAGE_KEY);
                if (!raw) return null;
                const parsed = JSON.parse(raw);
                return parsed && typeof parsed === 'object' ? parsed : null;
            } catch {
                return null;
            }
        },

        wasSubmitted() {
            try {
                return window.sessionStorage.getItem(BOOKING_SUBMITTED_STORAGE_KEY) === '1';
            } catch {
                return false;
            }
        },

        persistRoom(submitted = false) {
            if (!this.room) return;
            try {
                window.sessionStorage.setItem(BOOKING_ROOM_STORAGE_KEY, JSON.stringify(this.room));
                if (submitted) {
                    window.sessionStorage.setItem(BOOKING_SUBMITTED_STORAGE_KEY, '1');
                } else {
                    window.sessionStorage.removeItem(BOOKING_SUBMITTED_STORAGE_KEY);
                }
            } catch {
                // Abaikan jika sessionStorage tidak tersedia.
            }
        },

        clearPersistedRoom() {
            try {
                window.sessionStorage.removeItem(BOOKING_ROOM_STORAGE_KEY);
                window.sessionStorage.removeItem(BOOKING_SUBMITTED_STORAGE_KEY);
            } catch {
                // Abaikan jika sessionStorage tidak tersedia.
            }
        },

        init() {
            if (this.hasValidationErrors()) {
                if (!this.room) {
                    this.room = this.readPersistedRoom();
                }
                if (this.room && this.wasSubmitted()) {
                    this.open = true;
                }
            } else {
                this.clearPersistedRoom();
            }

            this._onFormError = () => {
                this.submitting = false;
            };
            this._onFormComplete = () => {
                this.submitting = false;
            };
            this._onNavigated = () => {
                if (!this.hasValidationErrors()) {
                    this.clearPersistedRoom();
                }
            };

            this.$el.addEventListener('sicma:form-error', this._onFormError);
            this.$el.addEventListener('sicma:form-complete', this._onFormComplete);
            document.addEventListener('sicma:navigated', this._onNavigated);
        },

        destroy() {
            if (this._onFormError) {
                this.$el.removeEventListener('sicma:form-error', this._onFormError);
            }
            if (this._onFormComplete) {
                this.$el.removeEventListener('sicma:form-complete', this._onFormComplete);
            }
            if (this._onNavigated) {
                document.removeEventListener('sicma:navigated', this._onNavigated);
            }
        },

        show(detail) {
            this.room = detail;
            this.key = uuidV4();
            this.submitting = false;
            this.persistRoom(false);
            this.open = true;
            this.$nextTick(() => this.$root.querySelector('select[name="purpose"]')?.focus());
        },

        onSubmit() {
            this.persistRoom(true);
            this.submitting = true;
        },

        close() {
            if (!this.submitting) {
                this.open = false;
                this.clearPersistedRoom();
            }
        },
    };
}
