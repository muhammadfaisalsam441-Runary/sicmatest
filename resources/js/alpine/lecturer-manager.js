import { bulkEditMethods, bulkSelectionMethods, cloneTableData, submitBatch } from './bulk-table.js';
import { notifyToast } from '../navigation/form-state.js';

function todayWitaDate() {
    try {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Makassar',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(new Date());
    } catch {
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }
}

export function lecturerManager(pageLecturerIds = [], initialLecturers = {}, hasActivePeriod = true) {
    const fillSks = (component, onlyEmpty) => {
        if (!component.hasActivePeriod) {
            notifyToast({
                type: 'warning',
                title: 'Belum ada semester aktif',
                message: 'Aktifkan semester terlebih dahulu sebelum mengatur target atau maksimum SKS.',
                scope: 'form',
            });
            return;
        }

        const hasTarget = component.fillTargetSks !== '' && component.fillTargetSks !== null && component.fillTargetSks !== undefined;
        const hasMax = component.fillMaxSks !== '' && component.fillMaxSks !== null && component.fillMaxSks !== undefined;

        if (!hasTarget && !hasMax) {
            notifyToast({
                type: 'warning',
                title: 'Nilai belum diisi',
                message: 'Masukkan target SKS atau maksimum SKS terlebih dahulu.',
                scope: 'form',
            });
            return;
        }

        const tVal = hasTarget ? Number(component.fillTargetSks) : null;
        const mVal = hasMax ? Number(component.fillMaxSks) : null;

        if ((tVal !== null && (!Number.isInteger(tVal) || tVal < 0 || tVal > 60))
            || (mVal !== null && (!Number.isInteger(mVal) || mVal < 0 || mVal > 60))) {
            notifyToast({
                type: 'warning',
                title: 'Nilai SKS belum valid',
                message: 'Target dan maksimum SKS harus berupa bilangan bulat antara 0 sampai 60.',
                scope: 'form',
            });
            return;
        }

        if (tVal !== null && mVal !== null && mVal < tVal) {
            notifyToast({
                type: 'warning',
                title: 'Nilai SKS belum valid',
                message: 'Maksimum SKS harus lebih besar atau sama dengan target SKS.',
                scope: 'form',
            });
            return;
        }

        component.targetIds().forEach((id) => {
            const lecturer = component.lecturersData[id];
            if (!lecturer) return;
            if (tVal !== null && (!onlyEmpty || lecturer.target_sks === '' || lecturer.target_sks === null || lecturer.target_sks === undefined)) {
                lecturer.target_sks = tVal;
            }
            if (mVal !== null && (!onlyEmpty || lecturer.max_sks === '' || lecturer.max_sks === null || lecturer.max_sks === undefined)) {
                lecturer.max_sks = mVal;
            }
        });
    };

    return {
        hasActivePeriod: Boolean(hasActivePeriod),
        selectedIds: [],
        editMode: false,
        fillTargetSks: 12,
        fillMaxSks: 16,
        originalLecturers: cloneTableData(initialLecturers),
        lecturersData: cloneTableData(initialLecturers),
        formModalOpen: false,
        batchTargetModalOpen: false,
        importModalOpen: false,
        batchAction: '',
        courseQuery: '',
        formLecturer: { course_ids: [] },

        get visibleIds() {
            return pageLecturerIds.map(Number);
        },

        ...bulkSelectionMethods(function () {
            return this.visibleIds;
        }),

        ...bulkEditMethods('lecturersData', 'originalLecturers', { renderIconsOnEnter: true }),

        applyFillEmptySks() {
            fillSks(this, true);
        },

        applyFillAllSks() {
            fillSks(this, false);
        },

        get selectedCourseIds() {
            return this.formLecturer.course_ids ?? [];
        },

        toggleCourse(id, checked) {
            const current = this.formLecturer.course_ids ?? [];
            this.formLecturer.course_ids = checked
                ? [...new Set([...current, id])]
                : current.filter((courseId) => courseId !== id);
        },

        openCreateModal() {
            this.openEditModal({
                homebase: 'ptik',
                profile_status: 'verified',
                is_leader: false,
                leadership_position: '',
                leadership_from: '',
                leadership_to: '',
                leadership_history: [],
                target_sks: this.hasActivePeriod ? '12' : '',
                max_sks: this.hasActivePeriod ? '16' : '',
                course_ids: [],
            });
        },

        openEditModal(data) {
            this.formLecturer = {
                ...data,
                is_leader: Boolean(data.is_leader ?? data.leadership_position),
                leadership_position: data.leadership_position ?? '',
                leadership_from: data.leadership_from ?? '',
                leadership_to: data.leadership_to ?? '',
                leadership_history: data.leadership_history ?? [],
            };
            this.courseQuery = '';
            this.formModalOpen = true;
            this.$nextTick(() => window.renderIcons());
        },

        toggleLeadership(checked) {
            this.formLecturer.is_leader = checked;
            if (checked) {
                if (!this.formLecturer.leadership_from) {
                    this.formLecturer.leadership_from = todayWitaDate();
                }
            } else {
                this.formLecturer.leadership_position = '';
                this.formLecturer.leadership_from = '';
                this.formLecturer.leadership_to = '';
            }
            this.$nextTick(() => window.renderIcons());
        },

        submitBatch(action) {
            submitBatch(this, () => {
                this.batchAction = action;
            });
        },
    };
}
