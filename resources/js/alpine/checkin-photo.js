const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
const DEFAULT_MAX_PHOTO_BYTES = 5 * 1024 * 1024;

/**
 * Komponen Alpine untuk input foto check-in ruangan: validasi MIME & ukuran, preview instan, dan kompresi sisi klien via canvas.
 */
export function checkinPhotoInput(config = {}) {
    const maxBytes = Number.isFinite(config.maxBytes) && config.maxBytes > 0
        ? config.maxBytes
        : (Number.isFinite(config.maxKb) && config.maxKb > 0 ? config.maxKb * 1024 : DEFAULT_MAX_PHOTO_BYTES);

    return {
        previewUrl: null,
        fileName: '',
        compressedLabel: '',
        compressing: false,
        errorMessage: '',
        maxBytes,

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

        async compressImage(file, maxDim = 1280, quality = 0.8) {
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

                const canvas = document.createElement('canvas');
                canvas.width = targetWidth;
                canvas.height = targetHeight;

                const ctx = canvas.getContext('2d');
                if (!ctx) {
                    throw new Error('Gagal memproses foto pada peramban ini.');
                }

                ctx.drawImage(img, 0, 0, targetWidth, targetHeight);

                const blob = await new Promise((resolve) => {
                    canvas.toBlob((result) => resolve(result), 'image/jpeg', quality);
                });

                if (!blob || blob.size === 0) {
                    throw new Error('Gagal mengonversi foto. Silakan pilih file foto lain.');
                }

                if (blob.size >= file.size) {
                    return null;
                }

                const baseName = file.name.replace(/\.[^.]+$/, '') || 'checkin';

                return new File([blob], `${baseName}.jpg`, {
                    type: 'image/jpeg',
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

            if (!ALLOWED_MIME_TYPES.includes((file.type || '').toLowerCase())) {
                this.fail('Format foto harus JPG, PNG, atau WebP.', input);
                return;
            }

            if (file.size > this.maxBytes) {
                this.fail(`Ukuran foto melebihi batas maksimal ${this.formatMaxSize(this.maxBytes)}.`, input);
                return;
            }

            this.errorMessage = '';
            this.revokePreview();
            this.fileName = file.name;
            this.compressedLabel = this.formatBytes(file.size);
            this.previewUrl = URL.createObjectURL(file);
            this.compressing = true;

            try {
                const compressed = await this.compressImage(file, 1280, 0.8);

                if (compressed && typeof DataTransfer !== 'undefined') {
                    const transfer = new DataTransfer();
                    transfer.items.add(compressed);
                    input.files = transfer.files;

                    if (input.files?.[0]?.size === compressed.size) {
                        this.fileName = compressed.name;
                        this.compressedLabel = `${this.formatBytes(compressed.size)} (dikompresi dari ${this.formatBytes(file.size)})`;
                        this.revokePreview();
                        this.previewUrl = URL.createObjectURL(compressed);
                    }
                }
            } catch (error) {
                this.fail(error?.message || 'Foto tidak dapat diproses. Pilih foto JPG, PNG, atau WebP lain.', input);
            } finally {
                this.compressing = false;
            }
        },

        clear() {
            this.revokePreview();
            this.fileName = '';
            this.compressedLabel = '';
            this.compressing = false;
            this.errorMessage = '';

            if (this.$refs?.input) {
                this.$refs.input.value = '';
            }
        },
    };
}
