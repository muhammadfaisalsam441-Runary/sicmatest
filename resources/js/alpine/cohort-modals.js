function emitCohortToast(title, message) {
    window.dispatchEvent(new CustomEvent('sicma:toast', {
        detail: {
            type: 'error',
            title,
            message,
        },
    }));
}

async function fetchCohortPreviewJson(url) {
    const res = await fetch(url.toString(), {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (res.status === 401) {
        window.location.assign(document.body.dataset.loginUrl || '/masuk');
        const err = new Error('Sesi Anda telah berakhir. Mengalihkan ke halaman masuk...');
        err.handled = true;
        err.redirecting = true;
        throw err;
    }

    if (!res.ok) {
        const data = await res.json().catch(() => ({}));
        let title = 'Gagal memuat pratinjau';
        let message;

        if (res.status === 419) {
            title = 'Sesi kedaluwarsa';
            message = 'Sesi Anda telah kedaluwarsa. Muat ulang halaman lalu coba lagi.';
        } else if (res.status === 403) {
            title = 'Akses ditolak';
            message = 'Anda tidak memiliki izin untuk memuat pratinjau angkatan.';
        } else if (res.status >= 500) {
            title = 'Gangguan server';
            message = 'Terjadi gangguan pada server saat memuat pratinjau. Silakan coba lagi.';
        } else {
            const rawMsg = typeof data.message === 'string' ? data.message.trim() : '';
            const isEnglishDefault = /^(Unauthenticated|CSRF token mismatch)\.?$/i.test(rawMsg);
            message = rawMsg && !isEnglishDefault ? rawMsg : `Gagal memuat pratinjau angkatan (${res.status}).`;
        }

        emitCohortToast(title, message);
        const err = new Error(message);
        err.handled = true;
        throw err;
    }

    return res.json();
}

export function cohortArchiveModal(config = {}) {
    return {
        cohortYear: config.initialCohort || '',
        previewUrl: config.previewUrl || '',
        loading: false,
        error: null,
        preview: null,
        reason: config.initialReason || '',
        deactivateKetis: config.initialDeactivateKetis !== undefined ? Boolean(config.initialDeactivateKetis) : true,

        async init() {
            if (config.autoLoad && this.cohortYear) {
                await this.fetchPreview();
            }
        },

        async fetchPreview() {
            if (!this.cohortYear) {
                this.preview = null;
                return;
            }
            this.loading = true;
            this.error = null;
            try {
                const url = new URL(this.previewUrl, window.location.origin);
                url.searchParams.set('cohort_year', this.cohortYear);
                this.preview = await fetchCohortPreviewJson(url);
                if (!this.reason || this.reason.startsWith('Kelulusan Angkatan')) {
                    this.reason = `Kelulusan Angkatan ${this.cohortYear}`;
                }
            } catch (err) {
                if (!err?.handled) {
                    const message = 'Tidak dapat terhubung ke server. Periksa koneksi internet Anda lalu coba lagi.';
                    emitCohortToast('Koneksi terputus', message);
                    this.error = message;
                } else {
                    this.error = err.message || 'Terjadi kesalahan saat memuat pratinjau.';
                }
                this.preview = null;
            } finally {
                this.loading = false;
                this.$nextTick(() => window.renderIcons?.(this.$el));
            }
        },
    };
}

export function cohortGenerateModal(config = {}) {
    const initialClasses = Array.isArray(config.initialClasses)
        ? config.initialClasses.map((cls, idx) => ({
            source_id: cls.source_id ?? `old-${idx}`,
            source_name: cls.source_name ?? cls.target_name ?? cls.name ?? '',
            target_name: cls.target_name ?? cls.name ?? '',
            target_code: cls.target_code ?? '',
            study_program: cls.study_program ?? '',
            student_count: cls.student_count !== undefined && cls.student_count !== '' && cls.student_count !== null
                ? Number(cls.student_count)
                : '',
            already_exists: Boolean(cls.already_exists),
            selected: cls.selected !== undefined ? Boolean(cls.selected) : true,
        }))
        : [];

    return {
        sourceCohort: config.initialSource || '',
        targetCohort: config.initialTarget || (new Date().getFullYear() + 1),
        copyStudentCount: config.initialCopyStudentCount !== undefined ? Boolean(config.initialCopyStudentCount) : true,
        defaultStudentCount: config.initialDefaultStudentCount !== undefined && config.initialDefaultStudentCount !== ''
            ? Number(config.initialDefaultStudentCount)
            : 40,
        previewUrl: config.previewUrl || '',
        loading: false,
        error: null,
        classes: initialClasses,
        selectAll: initialClasses.length === 0 ? true : initialClasses.some((c) => !c.already_exists && c.selected),

        get selectedClasses() {
            return this.classes.filter((c) => c.selected && !c.already_exists);
        },

        get selectedCount() {
            return this.selectedClasses.length;
        },

        get isAllSelected() {
            const selectable = this.classes.filter((c) => !c.already_exists);
            return selectable.length > 0 && selectable.every((c) => c.selected);
        },

        toggleSelectAll(checked) {
            this.selectAll = checked;
            this.classes.forEach((c) => {
                if (!c.already_exists) {
                    c.selected = checked;
                }
            });
        },

        async init() {
            if (config.autoLoad && this.classes.length === 0 && this.sourceCohort && this.targetCohort) {
                await this.fetchPreview();
            }
        },

        async fetchPreview() {
            if (!this.sourceCohort || !this.targetCohort) {
                this.classes = [];
                return;
            }
            if (Number(this.sourceCohort) === Number(this.targetCohort)) {
                this.error = 'Tahun angkatan target tidak boleh sama dengan angkatan sumber.';
                this.classes = [];
                return;
            }
            this.loading = true;
            this.error = null;
            try {
                const url = new URL(this.previewUrl, window.location.origin);
                url.searchParams.set('source_cohort_year', this.sourceCohort);
                url.searchParams.set('target_cohort_year', this.targetCohort);
                url.searchParams.set('copy_student_count', this.copyStudentCount ? '1' : '0');
                if (this.defaultStudentCount) {
                    url.searchParams.set('default_student_count', this.defaultStudentCount);
                }
                const data = await fetchCohortPreviewJson(url);
                this.classes = (data.classes || []).map((cls) => ({
                    ...cls,
                    selected: !cls.already_exists,
                }));
                this.selectAll = this.classes.some((c) => !c.already_exists);
            } catch (err) {
                if (!err?.handled) {
                    const message = 'Tidak dapat terhubung ke server. Periksa koneksi internet Anda lalu coba lagi.';
                    emitCohortToast('Koneksi terputus', message);
                    this.error = message;
                } else {
                    this.error = err.message || 'Terjadi kesalahan saat memuat pratinjau.';
                }
                this.classes = [];
            } finally {
                this.loading = false;
                this.$nextTick(() => window.renderIcons?.(this.$el));
            }
        },
    };
}
