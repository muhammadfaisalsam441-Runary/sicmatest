import { bulkEditMethods, bulkSelectionMethods, cloneTableData, submitBatch } from './bulk-table.js';

export function lecturerManager(pageLecturerIds = [], initialLecturers = {}) {
    const fillSks = (component, onlyEmpty) => {
        const tVal = component.fillTargetSks !== '' && component.fillTargetSks !== null ? Number(component.fillTargetSks) : null;
        const mVal = component.fillMaxSks !== '' && component.fillMaxSks !== null ? Number(component.fillMaxSks) : null;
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
                target_sks: '12',
                max_sks: '16',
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
                    this.formLecturer.leadership_from = new Date().toISOString().slice(0, 10);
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
