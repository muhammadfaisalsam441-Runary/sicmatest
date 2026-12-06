import { bulkSelectionMethods } from './bulk-table.js';

export function teachingManager(
    pageOfferingIds,
    lecturerOptionsByOffering,
    allLecturers = [],
    initialState = null,
    rekapLecturerNames = [],
) {
    return {
        selectedIds: [],
        quickModalOpen: false,
        quickLecturerId: '',
        quickPhase: 'full',
        quickSearch: '',
        editingAssignmentId: null,
        showQuickErrors: false,
        batchModalOpen: false,
        batchLecturerId: '',
        batchRole: 'lead',
        batchPhase: 'full',
        showBatchErrors: false,
        rekapModalOpen: false,
        lecturerSearch: '',
        activeOffering: { id: null, course: '', classGroup: '', sks: 0, role: 'lead', team: [] },

        ...bulkSelectionMethods(() => pageOfferingIds),

        init() {
            if (!initialState || typeof initialState !== 'object') {
                return;
            }

            if (initialState.form === 'quick_assign' && initialState.offering) {
                this.activeOffering = {
                    id: initialState.offering.id ?? null,
                    course: initialState.offering.course ?? '',
                    classGroup: initialState.offering.classGroup ?? '',
                    sks: initialState.offering.sks ?? 0,
                    role: initialState.offering.role ?? 'lead',
                    team: initialState.offering.team ?? [],
                };
                this.editingAssignmentId = initialState.editingAssignmentId ?? null;
                this.quickLecturerId = String(initialState.lecturerId ?? '');
                this.quickPhase = initialState.phase || 'full';
                this.quickSearch = '';
                this.showQuickErrors = true;
                this.quickModalOpen = true;
                this.$nextTick(() => window.renderIcons?.());
            } else if (initialState.form === 'batch_assign') {
                this.selectedIds = Array.isArray(initialState.selectedIds)
                    ? initialState.selectedIds.map(Number)
                    : [];
                this.batchLecturerId = String(initialState.lecturerId ?? '');
                this.batchRole = initialState.role || 'lead';
                this.batchPhase = initialState.phase || 'full';
                this.showBatchErrors = true;
                this.batchModalOpen = true;
                this.$nextTick(() => window.renderIcons?.());
            }
        },

        get isEditingLocked() {
            if (!this.editingAssignmentId) {
                return false;
            }
            return (this.activeOffering.team ?? []).some(
                (m) => Number(m.id) === Number(this.editingAssignmentId) && Boolean(m.is_locked),
            );
        },

        get currentUnlistedLecturer() {
            if (!this.editingAssignmentId || !this.quickLecturerId) {
                return null;
            }
            const id = Number(this.quickLecturerId);
            if (allLecturers.some((l) => Number(l.id) === id)) {
                return null;
            }
            const member = (this.activeOffering.team ?? []).find((m) => Number(m.lecturer_id) === id);
            if (!member) {
                return null;
            }
            return {
                id: member.lecturer_id,
                name: member.lecturer_name,
                is_active: Boolean(member.lecturer_is_active),
            };
        },

        get hasMatchingRekapRows() {
            const q = this.lecturerSearch.trim().toLowerCase();
            if (!q) {
                return true;
            }
            return rekapLecturerNames.some((name) => name.includes(q));
        },

        get quickLecturers() {
            const list = lecturerOptionsByOffering[this.activeOffering.id] ?? [];
            const q = this.quickSearch.trim().toLowerCase();
            return q ? list.filter((l) => l.name.toLowerCase().includes(q)) : list;
        },

        get otherLecturers() {
            const recommendedIds = new Set((lecturerOptionsByOffering[this.activeOffering.id] ?? []).map((l) => Number(l.id)));
            const list = allLecturers.filter((l) => !recommendedIds.has(Number(l.id)));
            const q = this.quickSearch.trim().toLowerCase();
            return q ? list.filter((l) => l.name.toLowerCase().includes(q)) : list;
        },

        openQuickAssign(id, course, classGroup, role = 'lead', sks = 0, team = [], phase = null) {
            this.editingAssignmentId = null;
            this.quickLecturerId = '';
            this.showQuickErrors = false;
            const hasBeforeUts = (team ?? []).some((m) => m.phase === 'before_uts');
            this.quickPhase = phase || (role === 'partner' && hasBeforeUts ? 'after_uts' : 'full');
            this.quickSearch = '';
            this.activeOffering = { id, course, classGroup, sks, role, team: team ?? [] };
            this.quickModalOpen = true;
            this.$nextTick(() => window.renderIcons?.());
        },

        openEditAssignment(offering, assignment) {
            this.editingAssignmentId = assignment.id;
            this.quickLecturerId = String(assignment.lecturer_id);
            this.quickPhase = assignment.phase || 'full';
            this.quickSearch = '';
            this.showQuickErrors = false;
            this.activeOffering = {
                id: offering.id,
                course: offering.course,
                classGroup: offering.classGroup,
                sks: offering.sks ?? 0,
                role: assignment.role || 'lead',
                team: offering.team ?? [],
            };
            this.quickModalOpen = true;
            this.$nextTick(() => window.renderIcons?.());
        },

        closeQuickModal() {
            this.quickModalOpen = false;
            this.showQuickErrors = false;
        },

        openBatchModal() {
            this.showBatchErrors = false;
            this.batchModalOpen = true;
            this.$nextTick(() => window.renderIcons?.());
        },

        closeBatchModal() {
            this.batchModalOpen = false;
            this.showBatchErrors = false;
        },

        handleOpenModalEvent(modalName) {
            if (modalName === 'quick-assign-modal' && this.activeOffering.id) {
                this.quickModalOpen = true;
                this.$nextTick(() => window.renderIcons?.());
            } else if (modalName === 'batch-assign-modal') {
                this.batchModalOpen = true;
                this.$nextTick(() => window.renderIcons?.());
            } else if (modalName === 'rekap-load-modal') {
                this.rekapModalOpen = true;
                this.$nextTick(() => window.renderIcons?.());
            }
        },

        switchToCreate(role = null) {
            this.editingAssignmentId = null;
            this.quickLecturerId = '';
            this.showQuickErrors = false;
            const team = this.activeOffering.team ?? [];
            const hasLead = team.some((m) => m.role === 'lead');
            const resolvedRole = role ?? (hasLead ? 'partner' : 'lead');
            const hasBeforeUts = team.some((m) => m.phase === 'before_uts');
            this.quickPhase = resolvedRole === 'partner' && hasBeforeUts ? 'after_uts' : 'full';
            this.activeOffering.role = resolvedRole;
        },
    };
}
