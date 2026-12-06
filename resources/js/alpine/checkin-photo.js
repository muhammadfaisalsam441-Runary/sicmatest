const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const ALLOWED_EXTENSIONS_RE = /\.(jpe?g|png|webp)$/i;
const DEFAULT_MAX_PHOTO_BYTES = 5 * 1024 * 1024;
const DEFAULT_RAW_MAX_BYTES = 25 * 1024 * 1024;
const WEBP_QUALITIES = [0.8, 0.65, 0.5];

/**
 * Komponen Alpine untuk input foto check-in ruangan: validasi MIME & ukuran,
 * preview instan, dan kompresi sisi klien ke WebP via canvas.
 */
export function checkinPhotoInput(config = {}) {
    const maxBytes = Number.isFinite(config.maxBytes) && config.maxBytes > 0
        ? config.maxBytes
        : (Number.isFinite(config.maxKb) && config.maxKb > 0 ? config.maxKb * 1024 : DEFAULT_MAX_PHOTO_BYTES);
    const rawMaxBytes = Number.isFinite(config.rawMaxBytes) && config.rawMaxBytes > 0
        ? config.rawMaxBytes
        : Math.max(DEFAULT_RAW_MAX_BYTES, maxBytes);

    return {
        previewUrl: null,
        fileName: '',
        compressedLabel: '',
        compressing: false,
        submitting: false,
        errorMessage: '',
        compressionToken: 0,
        maxBytes,
        rawMaxBytes,

        formatBytes(bytes) {
            if (!Number.isFinite(bytes) || bytes <= 0) {
                return '0 KB';
            }
            if (bytes < 1024) {
                return `${bytes} B`;
            }
            if (bytes < 1024 * 1024) {
                return `${Math.round(bytes / 1024)} KB`;
            }
            return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
        },

        formatMaxSize(bytes) {
            if (bytes % (1024 * 1024) === 0) {
                return `${bytes / (1024 * 1024)} MB`;
            }
            return this.formatBytes(bytes);
        },

        isAllowedFile(file) {
            const mime = (file?.type || '').toLowerCase();
            if (mime !== '') {
                return ALLOWED_MIME_TYPES.includes(mime);
            }
            return ALLOWED_EXTENSIONS_RE.test(file?.name || '');
        },

        revokePreview() {
            if (this.previewUrl && this.previewUrl.startsWith('blob:')) {
                URL.revokeObjectURL(this.previewUrl);
            }
            this.previewUrl = null;
        },

        fail(message, input = null) {
            this.clear();
            if (input) {
                input.value = '';
            }
            this.errorMessage = message;
            window.dispatchEvent(new CustomEvent('sicma:toast', {
                detail: {
                    type: 'error',
                    title: 'Foto tidak valid',
                    message,
                },
            }));
        },

        encodeCanvas(img, targetWidth, targetHeight, mimeType, quality) {
            const canvas = document.createElement('canvas');
            canvas.width = targetWidth;
            canvas.height = targetHeight;

            const ctx = canvas.getContext('2d');
            if (!ctx) {
                throw new Error('Gagal memproses foto pada peramban ini.');
            }

            if (mimeType === 'image/jpeg') {
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, targetWidth, targetHeight);
            }

            ctx.drawImage(img, 0, 0, targetWidth, targetHeight);

            return new Promise((resolve) => {
                canvas.toBlob((result) => resolve(result), mimeType, quality);
            });
        },

        async compressImage(file, maxDim = 1280) {
            const sourceUrl = URL.createObjectURL(file);

            try {
                const img = await new Promise((resolve, reject) => {
                    const image = new window.Image();
                    image.onload = () => resolve(image);
                    image.onerror = () => reject(new Error('Foto tidak dapat dibaca. Pastikan file gambar JPG, PNG, atau WebP tidak rusak.'));
                    image.src = sourceUrl;
                });

                const width = img.naturalWidth || img.width;
                const height = img.naturalHeight || img.height;

                if (!width || !height) {
                    throw new Error('Dimensi foto tidak valid atau file gambar rusak.');
                }

                const scale = Math.min(1, maxDim / Math.max(width, height));
                const targetWidth = Math.max(1, Math.round(width * scale));
                const targetHeight = Math.max(1, Math.round(height * scale));

                const inputMime = (file.type || '').toLowerCase();
                const isAlreadyWebp = inputMime === 'image/webp' || (/\.webp$/i.test(file.name || '') && inputMime === '');
                const baseName = file.name.replace(/\.[^.]+$/, '') || 'checkin';

                let chosenBlob = null;
                let chosenMime = 'image/webp';
                let chosenExt = 'webp';

                for (const quality of WEBP_QUALITIES) {
                    const webpBlob = await this.encodeCanvas(img, targetWidth, targetHeight, 'image/webp', quality);

                    if (webpBlob && webpBlob.size > 0 && webpBlob.type === 'image/webp') {
                        chosenBlob = webpBlob;
                        chosenMime = 'image/webp';
                        chosenExt = 'webp';
                    } else {
                        const jpegBlob = await this.encodeCanvas(img, targetWidth, targetHeight, 'image/jpeg', quality);
                        if (!jpegBlob || jpegBlob.size === 0) {
                            throw new Error('Gagal mengonversi foto. Silakan pilih file foto lain.');
                        }
                        chosenBlob = jpegBlob;
                        chosenMime = 'image/jpeg';
                        chosenExt = 'jpg';
                    }

                    if (chosenBlob.size <= this.maxBytes) {
                        break;
                    }
                }

                if (!chosenBlob || chosenBlob.size === 0) {
                    throw new Error('Gagal mengonversi foto. Silakan pilih file foto lain.');
                }

                if (chosenBlob.size > this.maxBytes) {
                    throw new Error(`Ukuran foto setelah dikompresi masih melebihi batas maksimal ${this.formatMaxSize(this.maxBytes)}.`);
                }

                if (isAlreadyWebp && chosenMime === 'image/webp' && chosenBlob.size >= file.size && file.size <= this.maxBytes) {
                    return null;
                }

                if (chosenMime === 'image/jpeg' && chosenBlob.size >= file.size && file.size <= this.maxBytes) {
                    return null;
                }

                return new File([chosenBlob], `${baseName}.${chosenExt}`, {
                    type: chosenMime,
                    lastModified: Date.now(),
                });
            } finally {
                URL.revokeObjectURL(sourceUrl);
            }
        },

        async onFileChange(event) {
            const input = event.target;
            const file = input?.files?.[0];

            if (!file) {
                this.clear();
                return;
            }

            if (!this.isAllowedFile(file)) {
                this.fail('Format foto harus JPG, PNG, atau WebP.', input);
                return;
            }

            if (file.size > this.rawMaxBytes) {
                this.fail(`Ukuran foto mentah melebihi batas maksimal ${this.formatMaxSize(this.rawMaxBytes)}.`, input);
                return;
            }

            const token = ++this.compressionToken;
            this.errorMessage = '';
            this.submitting = false;
            this.revokePreview();
            this.fileName = file.name;
            this.compressedLabel = this.formatBytes(file.size);
            this.previewUrl = URL.createObjectURL(file);
            this.compressing = true;

            try {
                const compressed = await this.compressImage(file, 1280);

                if (token !== this.compressionToken) {
                    return;
                }

                if (compressed) {
                    if (typeof DataTransfer === 'undefined') {
                        if (file.size > this.maxBytes) {
                            this.fail(`Ukuran foto melebihi batas maksimal ${this.formatMaxSize(this.maxBytes)}.`, input);
                        }
                        return;
                    }

                    const transfer = new DataTransfer();
                    transfer.items.add(compressed);
                    input.files = transfer.files;

                    if (input.files?.[0]?.size === compressed.size) {
                        this.fileName = compressed.name;
                        this.compressedLabel = compressed.size < file.size
                            ? `${this.formatBytes(compressed.size)} (dikompresi dari ${this.formatBytes(file.size)})`
                            : this.formatBytes(compressed.size);
                        this.revokePreview();
                        this.previewUrl = URL.createObjectURL(compressed);
                    } else if (file.size > this.maxBytes) {
                        this.fail(`Ukuran foto melebihi batas maksimal ${this.formatMaxSize(this.maxBytes)}.`, input);
                    }
                } else if (file.size > this.maxBytes) {
                    this.fail(`Ukuran foto melebihi batas maksimal ${this.formatMaxSize(this.maxBytes)}.`, input);
                }
            } catch (error) {
                if (token !== this.compressionToken) {
                    return;
                }
                this.fail(error?.message || 'Foto tidak dapat diproses. Pilih foto JPG, PNG, atau WebP lain.', input);
            } finally {
                if (token === this.compressionToken) {
                    this.compressing = false;
                }
            }
        },

        onFormSubmit(event) {
            if (this.compressing || this.submitting) {
                event?.preventDefault?.();
                return;
            }
            if (event?.target && typeof event.target.checkValidity === 'function' && !event.target.checkValidity()) {
                event.preventDefault();
                return;
            }
            this.submitting = true;
        },

        clear() {
            this.compressionToken += 1;
            this.revokePreview();
            this.fileName = '';
            this.compressedLabel = '';
            this.compressing = false;
            this.submitting = false;
            this.errorMessage = '';

            if (this.$refs?.input) {
                this.$refs.input.value = '';
            }
        },

        destroy() {
            this.compressionToken += 1;
            this.revokePreview();
            this.compressing = false;
            this.submitting = false;
            this.errorMessage = '';
        },
    };
}
