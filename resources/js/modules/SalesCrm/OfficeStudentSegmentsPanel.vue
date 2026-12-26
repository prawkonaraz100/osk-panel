<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'

type SavedSegment = { id: string; subject_type: 'student'; name: string; filters: Record<string, unknown>; owner_membership_id: string; version: number; created_at: string; updated_at: string }
type StudentRow = { id: string; course_id: string; label: string; category: string; stage: string; started_at: string }
type StudentPageMeta = { page: number; per_page: number; total: number; last_page: number }
type OwnerOption = { id: string; label: string }
type BulkPreview = { action: string; preview_token: string; count: number; records: Array<{ id: string; course_id: string; label: string; stage: string; lead_instructor_id?: string; owner_membership_id?: string | null }>; selection: StudentPageMeta; expires_at: string }
type BulkReport = { batch_id: string; total_count: number; success_count: number; failure_count: number; conflict_count: number; denied_count: number; status: 'queued' | 'running' | 'paused' | 'completed'; processed_count: number; remaining_count: number; can_resume: boolean; stop_requested: boolean; results: Array<{ record_id: string; status: string; reason: string | null; effect: Record<string, unknown> | null }> }

const props = withDefaults(defineProps<{ active: boolean; canView: boolean; canManage: boolean; canFinance: boolean; canProgress: boolean; canCalendar: boolean; canStage: boolean; canAssignOwner: boolean; showBulkActions?: boolean }>(), { showBulkActions: true })
const saved = ref<SavedSegment[]>([])
const selectedId = ref('')
const rows = ref<StudentRow[]>([])
const pageMeta = ref<StudentPageMeta>({ page: 1, per_page: 50, total: 0, last_page: 1 })
const name = ref('')
const editName = ref('')
const editOverdue = ref<'' | 'true' | 'false'>('')
const editNoProgress = ref<'' | 'true' | 'false'>('')
const overdue = ref<'' | 'true' | 'false'>('')
const noProgress = ref<'' | 'true' | 'false'>('')
const status = ref<string[]>([])
const stage = ref('')
const courseId = ref('')
const category = ref('')
const nextDueBefore = ref('')
const editStatus = ref<string[]>([])
const editStage = ref('')
const editCourseId = ref('')
const editCategory = ref('')
const editNextDueBefore = ref('')
const busy = ref(false)
const error = ref('')
const notice = ref('')
const bulkTargetStage = ref('theory')
const bulkSelectionMode = ref<'current_page' | 'all_segment'>('current_page')
const bulkOwnerMembershipId = ref('')
const owners = ref<OwnerOption[]>([])
const ownersLoading = ref(false)
let ownersRequestSequence = 0
const bulkReason = ref('')
const bulkPreview = ref<BulkPreview | null>(null)
const bulkReport = ref<BulkReport | null>(null)
const bulkBusy = ref(false)
const bulkError = ref('')
const selected = computed(() => saved.value.find(item => item.id === selectedId.value) ?? null)
function buildFilters(
  overdueValue: '' | 'true' | 'false',
  noProgressValue: '' | 'true' | 'false',
  statuses: string[],
  stageValue: string,
  courseValue: string,
  categoryValue: string,
  dueValue: string,
) {
  return {
    ...(props.canFinance && overdueValue !== '' ? { overdue: overdueValue === 'true' } : {}),
    ...(props.canProgress && noProgressValue !== '' ? { no_progress: noProgressValue === 'true' } : {}),
    ...(statuses.length ? { status: statuses } : {}),
    ...(stageValue ? { stage: stageValue } : {}),
    ...(courseValue.trim() ? { course_id: courseValue.trim() } : {}),
    ...(categoryValue.trim() ? { category: categoryValue.trim().toUpperCase() } : {}),
    ...(props.canCalendar && dueValue ? { next_due_before: dueValue } : {}),
  }
}
const filters = computed(() => buildFilters(overdue.value, noProgress.value, status.value, stage.value, courseId.value, category.value, nextDueBefore.value))

async function loadOwners() {
  const request = ++ownersRequestSequence
  if (!props.active || !props.showBulkActions || !props.canAssignOwner) {
    owners.value = []
    ownersLoading.value = false
    return
  }

  ownersLoading.value = true
  bulkError.value = ''
  try {
    const result = await api<{ data: OwnerOption[] }>('/api/v1/course-owner-members')
    if (request !== ownersRequestSequence) return
    owners.value = result.data.data
    if (!owners.value.some(item => item.id === bulkOwnerMembershipId.value)) bulkOwnerMembershipId.value = ''
  } catch (caught) {
    if (request === ownersRequestSequence) {
      owners.value = []
      bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać aktywnych właścicieli kursantów.'
    }
  } finally {
    if (request === ownersRequestSequence) ownersLoading.value = false
  }
}
async function loadSaved() {
  const result = (await api<{ data: SavedSegment[] }>('/api/v1/sales/office-segments/saved?subject_type=student')).data
  saved.value = result.data
  window.dispatchEvent(new CustomEvent('osk-office-segments-updated', { detail: { subjectType: 'student' } }))
  if (!saved.value.some(item => item.id === selectedId.value)) selectedId.value = saved.value[0]?.id ?? ''
  if (selectedId.value) {
    syncEditor()
    await loadRows()
  } else {
    rows.value = []
    pageMeta.value = { page: 1, per_page: 50, total: 0, last_page: 1 }
    editName.value = ''
  }
}

function syncEditor() {
  const item = selected.value
  editName.value = item?.name ?? ''
  editOverdue.value = typeof item?.filters.overdue === 'boolean' ? String(item.filters.overdue) as 'true' | 'false' : ''
  editNoProgress.value = typeof item?.filters.no_progress === 'boolean' ? String(item.filters.no_progress) as 'true' | 'false' : ''
  editStatus.value = Array.isArray(item?.filters.status) ? item.filters.status.filter((value): value is string => typeof value === 'string') : []
  editStage.value = typeof item?.filters.stage === 'string' ? item.filters.stage : ''
  editCourseId.value = typeof item?.filters.course_id === 'string' ? item.filters.course_id : ''
  editCategory.value = typeof item?.filters.category === 'string' ? item.filters.category : ''
  editNextDueBefore.value = typeof item?.filters.next_due_before === 'string' ? item.filters.next_due_before : ''
}

async function selectSegment() {
  syncEditor()
  await loadRows()
}

async function loadRows(page = 1) {
  if (!selectedId.value) return
  const result = (await api<{ data: StudentRow[]; meta: StudentPageMeta }>(
    '/api/v1/sales/office-segments?subject_type=student&saved_segment_id=' + encodeURIComponent(selectedId.value) + '&page=' + page + '&per_page=50',
  )).data
  rows.value = result.data
  pageMeta.value = result.meta
}

async function createSegment() {
  if (!props.canManage || !name.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    const created = (await api<SavedSegment>('/api/v1/sales/office-segments', {
      method: 'POST',
      body: JSON.stringify({ subject_type: 'student', name: name.value.trim(), filters: filters.value }),
    })).data
    name.value = ''
    notice.value = 'Zapisano prywatny segment kursantów.'
    await loadSaved()
    selectedId.value = created.id
    await loadRows()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zapisać segmentu.'
  } finally {
    busy.value = false
  }
}

async function updateSegment() {
  const item = selected.value
  if (!item || !props.canManage || !editName.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/office-segments/' + item.id, {
      method: 'PATCH',
      headers: { 'If-Match': '"v' + item.version + '"' },
      body: JSON.stringify({
        name: editName.value.trim(),
        filters: buildFilters(editOverdue.value, editNoProgress.value, editStatus.value, editStage.value, editCourseId.value, editCategory.value, editNextDueBefore.value),
      }),
    })
    notice.value = 'Zapisano zmiany segmentu.'
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zmienić segmentu.'
  } finally {
    busy.value = false
  }
}

async function archiveSegment() {
  const item = selected.value
  if (!item || !props.canManage || !window.confirm('Zarchiwizować segment „' + item.name + '”? Dane kursantów pozostaną bez zmian.')) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/office-segments/' + item.id + '/archive', {
      method: 'POST',
      headers: { 'If-Match': '"v' + item.version + '"' },
    })
    notice.value = 'Zarchiwizowano segment.'
    selectedId.value = ''
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zarchiwizować segmentu.'
  } finally {
    busy.value = false
  }
}

async function previewCourseStageBatch() {
  if (!selectedId.value || !props.canStage || rows.value.length === 0) return
  bulkBusy.value = true
  bulkError.value = ''
  bulkReport.value = null
  try {
    const result = (await api<BulkPreview>('/api/v1/sales/office-segments/' + selectedId.value + '/bulk-actions/preview', {
      method: 'POST',
      body: JSON.stringify({
        action: 'transition_course_stage',
        subject_type: 'student',
        target_stage: bulkTargetStage.value,
        reason: bulkReason.value.trim() || null,
        selection_mode: bulkSelectionMode.value,
        selection_page: bulkSelectionMode.value === 'all_segment' ? 1 : pageMeta.value.page,
        selection_per_page: pageMeta.value.per_page,
      }),
    })).data
    bulkPreview.value = result
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się przygotować podglądu zmiany etapu.'
  } finally {
    bulkBusy.value = false
  }
}

async function previewStudentOwnerBatch() {
  if (!selectedId.value || !props.canAssignOwner || !bulkOwnerMembershipId.value.trim() || rows.value.length === 0) return
  bulkBusy.value = true
  bulkError.value = ''
  bulkReport.value = null
  try {
    const result = (await api<BulkPreview>('/api/v1/sales/office-segments/' + selectedId.value + '/bulk-actions/preview', {
      method: 'POST',
      body: JSON.stringify({ action: 'assign_student_owner', subject_type: 'student', assigned_membership_id: bulkOwnerMembershipId.value.trim(), selection_mode: bulkSelectionMode.value, selection_page: bulkSelectionMode.value === 'all_segment' ? 1 : pageMeta.value.page, selection_per_page: pageMeta.value.per_page }),
    })).data
    bulkPreview.value = result
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się przygotować podglądu zmiany właściciela kursanta.'
  } finally {
    bulkBusy.value = false
  }
}

async function executeStudentOwnerBatch() {
  const preview = bulkPreview.value
  if (!preview || !selectedId.value || !props.canAssignOwner) return
  if (!window.confirm('Przypisać właściciela kursanta dla dokładnie ' + preview.count + ' kursów z bieżącej partii?')) return
  bulkBusy.value = true
  bulkError.value = ''
  try {
    const result = (await api<BulkReport>('/api/v1/sales/office-segments/' + selectedId.value + '/bulk-actions', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ preview_token: preview.preview_token, confirm_count: preview.count, assigned_membership_id: bulkOwnerMembershipId.value.trim() }),
    })).data
    bulkReport.value = result
    bulkPreview.value = null
    await loadRows(pageMeta.value.page)
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się wykonać zmiany opiekuna.'
  } finally {
    bulkBusy.value = false
  }
}
async function pauseBulkBatch() {
  if (!bulkReport.value?.can_resume || bulkBusy.value || bulkReport.value.stop_requested) return
  bulkBusy.value = true
  bulkError.value = ''
  try {
    bulkReport.value = (await api<BulkReport>('/api/v1/sales/office-segments/bulk-action-reports/' + bulkReport.value.batch_id + '/pause', {
      method: 'POST',
    })).data
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się zatrzymać masowej operacji.'
  } finally {
    bulkBusy.value = false
  }
}

async function resumeBulkBatch() {
  if (!bulkReport.value?.can_resume || bulkBusy.value) return
  bulkBusy.value = true
  bulkError.value = ''
  try {
    bulkReport.value = (await api<BulkReport>('/api/v1/sales/office-segments/bulk-action-reports/' + bulkReport.value.batch_id + '/resume', {
      method: 'POST',
    })).data
    await loadRows(pageMeta.value.page)
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się wznowić masowej operacji.'
  } finally {
    bulkBusy.value = false
  }
}

async function executeCourseStageBatch() {
  const preview = bulkPreview.value
  if (!preview || !selectedId.value || !props.canStage) return
  if (!window.confirm('Zmienić etap dla dokładnie ' + preview.count + ' kursów z bieżącej partii?')) return
  bulkBusy.value = true
  bulkError.value = ''
  try {
    const result = (await api<BulkReport>('/api/v1/sales/office-segments/' + selectedId.value + '/bulk-actions', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({
        preview_token: preview.preview_token,
        confirm_count: preview.count,
        target_stage: bulkTargetStage.value,
        reason: bulkReason.value.trim() || null,
      }),
    })).data
    bulkReport.value = result
    bulkPreview.value = null
    await loadRows(pageMeta.value.page)
  } catch (caught) {
    bulkError.value = caught instanceof Error ? caught.message : 'Nie udało się wykonać zmiany etapu.'
  } finally {
    bulkBusy.value = false
  }
}

watch(() => props.active, active => {
  if (active) {
    void loadOwners()
  } else {
    // Invalidate any in-flight request so a late response from the previous
    // office context cannot repopulate the picker after the panel is closed.
    ownersRequestSequence++
    owners.value = []
    ownersLoading.value = false
    bulkOwnerMembershipId.value = ''
  }
})

onMounted(async () => {
  if (!props.canView) return
  try {
    await loadSaved()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać segmentów kursantów.'
  }
})
</script>

<template>
  <section
    class="sales-card"
    aria-labelledby="office-student-segments-title"
  >
    <h2 id="office-student-segments-title">
      Segmenty kursantów biura
    </h2>
    <p>
      Segmenty są prywatne dla autora. Filtry korzystają z uprawnień i zakresów danych kursantów, kursów, finansów i postępu.
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <div
      v-if="canManage"
      class="sales-form-grid"
    >
      <label>
        Nazwa segmentu
        <input
          v-model="name"
          maxlength="80"
          placeholder="np. Kursanci bez postępu"
          :disabled="busy"
        >
      </label>
      <label v-if="canFinance">
        Zaległość finansowa
        <select
          v-model="overdue"
          :disabled="busy"
        >
          <option value="">Dowolna</option>
          <option value="true">Zaległość</option>
          <option value="false">Bez zaległości</option>
        </select>
      </label>
      <label v-if="canProgress">
        Postęp szkolenia
        <select
          v-model="noProgress"
          :disabled="busy"
        >
          <option value="">Dowolny</option>
          <option value="true">Brak postępu</option>
          <option value="false">Ma postęp</option>
        </select>
      </label>
      <label>
        Statusy kursu
        <select
          v-model="status"
          multiple
          :disabled="busy"
          aria-label="Statusy kursu"
        >
          <option value="active">Aktywny</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
          <option value="cancelled">Anulowany</option>
        </select>
      </label>
      <label>
        Etap kursu
        <select
          v-model="stage"
          :disabled="busy"
        >
          <option value="">Dowolny etap</option>
          <option value="unassigned">Nieprzypisany</option>
          <option value="theory">Teoria</option>
          <option value="practice">Praktyka</option>
          <option value="documentation">Dokumentacja</option>
          <option value="word_exam">Egzamin WORD</option>
          <option value="supplementary_training">Szkolenie uzupełniające</option>
          <option value="training_completed">Szkolenie zakończone</option>
        </select>
      </label>
      <label>
        Kategoria prawa jazdy
        <input
          v-model="category"
          maxlength="16"
          placeholder="np. B"
          :disabled="busy"
        >
      </label>
      <label>
        ID kursu
        <input
          v-model="courseId"
          placeholder="UUID kursu"
          :disabled="busy"
        >
      </label>
      <label v-if="canCalendar">
        Termin jazdy do (ISO 8601)
        <input
          v-model="nextDueBefore"
          placeholder="2027-01-31T23:59:59Z"
          :disabled="busy"
        >
      </label>
      <button
        type="button"
        class="button primary"
        :disabled="busy || !name.trim()"
        @click="createSegment"
      >
        Zapisz segment
      </button>
    </div>
    <div class="sales-form-grid">
      <label>
        Zapisane segmenty
        <select
          v-model="selectedId"
          :disabled="busy"
          @change="selectSegment"
        >
          <option value="">
            Wybierz segment
          </option>
          <option
            v-for="item in saved"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <button
        v-if="selected && canManage"
        type="button"
        class="button secondary"
        :disabled="busy"
        @click="archiveSegment"
      >
        Archiwizuj segment
      </button>
    </div>
    <div
      v-if="selected && canManage"
      class="sales-form-grid"
    >
      <label>
        Edytuj nazwę segmentu
        <input
          v-model="editName"
          maxlength="80"
          :disabled="busy"
        >
      </label>
      <label v-if="canFinance">
        Zaległość finansowa
        <select
          v-model="editOverdue"
          :disabled="busy"
        >
          <option value="">Dowolna</option>
          <option value="true">Zaległość</option>
          <option value="false">Bez zaległości</option>
        </select>
      </label>
      <label v-if="canProgress">
        Postęp szkolenia
        <select
          v-model="editNoProgress"
          :disabled="busy"
        >
          <option value="">Dowolny</option>
          <option value="true">Brak postępu</option>
          <option value="false">Ma postęp</option>
        </select>
      </label>
      <label>
        Statusy kursu
        <select
          v-model="editStatus"
          multiple
          :disabled="busy"
          aria-label="Statusy kursu"
        >
          <option value="active">Aktywny</option>
          <option value="completed">Ukończony</option>
          <option value="interrupted">Przerwany</option>
          <option value="cancelled">Anulowany</option>
        </select>
      </label>
      <label>
        Etap kursu
        <select
          v-model="editStage"
          :disabled="busy"
        >
          <option value="">Dowolny etap</option>
          <option value="unassigned">Nieprzypisany</option>
          <option value="theory">Teoria</option>
          <option value="practice">Praktyka</option>
          <option value="documentation">Dokumentacja</option>
          <option value="word_exam">Egzamin WORD</option>
          <option value="supplementary_training">Szkolenie uzupełniające</option>
          <option value="training_completed">Szkolenie zakończone</option>
        </select>
      </label>
      <label>
        Kategoria prawa jazdy
        <input
          v-model="editCategory"
          maxlength="16"
          placeholder="np. B"
          :disabled="busy"
        >
      </label>
      <label>
        ID kursu
        <input
          v-model="editCourseId"
          placeholder="UUID kursu"
          :disabled="busy"
        >
      </label>
      <label v-if="canCalendar">
        Termin jazdy do (ISO 8601)
        <input
          v-model="editNextDueBefore"
          placeholder="2027-01-31T23:59:59Z"
          :disabled="busy"
        >
      </label>
      <button
        type="button"
        class="button secondary"
        :disabled="busy || !editName.trim()"
        @click="updateSegment"
      >
        Zapisz zmiany
      </button>
    </div>
    <p v-if="selected">
      Wybrano: {{ selected.name }} · wersja {{ selected.version }}
    </p>
    <p v-if="selected">
      Wyniki: {{ pageMeta.total }} · strona {{ pageMeta.page }} z {{ pageMeta.last_page }} · jawne partie po {{ pageMeta.per_page }} rekordów.
    </p>
    <section
      v-if="props.showBulkActions && selected && canStage"
      class="sales-form-grid"
      aria-label="Masowa zmiana etapu kursów"
    >
      <label>
        Zakres operacji
        <select
          v-model="bulkSelectionMode"
          :disabled="bulkBusy"
        >
          <option value="current_page">Bieżąca partia (maks. 50)</option>
          <option value="all_segment">Cały segment — jawne partie po 50</option>
        </select>
      </label>
      <label>
        Docelowy etap
        <select
          v-model="bulkTargetStage"
          :disabled="bulkBusy"
        >
          <option value="unassigned">Nieprzypisany</option>
          <option value="theory">Teoria</option>
          <option value="practice">Praktyka</option>
          <option value="documentation">Dokumentacja</option>
          <option value="word_exam">Egzamin WORD</option>
          <option value="supplementary_training">Szkolenie uzupełniające</option>
          <option value="training_completed">Szkolenie zakończone</option>
        </select>
      </label>
      <label>
        Powód / kontekst (opcjonalnie)
        <input
          v-model="bulkReason"
          maxlength="500"
          :disabled="bulkBusy"
        >
      </label>
      <button
        type="button"
        class="button secondary"
        :disabled="bulkBusy || !rows.length"
        @click="previewCourseStageBatch"
      >
        {{ bulkSelectionMode === 'all_segment' ? 'Podgląd zmiany etapu całego segmentu' : 'Podgląd zmiany etapu bieżącej partii' }}
      </button>
    </section>
    <section
      v-if="props.showBulkActions && selected && canAssignOwner"
      class="sales-form-grid"
      aria-label="Masowe przypisanie właściciela kursanta"
    >
      <label>
        Zakres operacji
        <select
          v-model="bulkSelectionMode"
          :disabled="bulkBusy"
        >
          <option value="current_page">Bieżąca partia (maks. 50)</option>
          <option value="all_segment">Cały segment — jawne partie po 50</option>
        </select>
      </label>
      <label>
        Właściciel kursanta (aktywny członek OSK)
        <span
          v-if="ownersLoading"
          role="status"
        >Odświeżanie aktywnych członków OSK…</span>
        <select
          v-model="bulkOwnerMembershipId"
          :disabled="bulkBusy || ownersLoading"
          :aria-busy="ownersLoading"
        >
          <option value="">Wybierz właściciela</option>
          <option
            v-for="owner in owners"
            :key="owner.id"
            :value="owner.id"
          >{{ owner.label }}</option>
        </select>
      </label>
      <button
        type="button"
        class="button secondary"
        :disabled="bulkBusy || !rows.length || !bulkOwnerMembershipId.trim()"
        @click="previewStudentOwnerBatch"
      >
        {{ bulkSelectionMode === 'all_segment' ? 'Podgląd przypisania właściciela całego segmentu' : 'Podgląd przypisania właściciela bieżącej partii' }}
      </button>
    </section>
    <p
      v-if="props.showBulkActions && bulkError"
      role="alert"
    >
      {{ bulkError }}
    </p>
    <section
      v-if="props.showBulkActions && bulkPreview"
      class="sales-card"
      role="dialog"
      aria-modal="true"
      aria-labelledby="student-bulk-preview-title"
    >
      <h3 id="student-bulk-preview-title">
        Potwierdzenie operacji na kursach
      </h3>
      <p>
        Dokładny zakres: {{ bulkPreview.count }} kursów · strona {{ bulkPreview.selection.page }} z {{ bulkPreview.selection.last_page }}.
      </p>
      <ul>
        <li
          v-for="record in bulkPreview.records"
          :key="record.course_id"
        >
          <template v-if="bulkPreview.action === 'assign_student_owner'">
            {{ record.label }} — {{ owners.find(item => item.id === record.owner_membership_id)?.label ?? 'Brak właściciela' }} → {{ owners.find(item => item.id === bulkOwnerMembershipId)?.label ?? bulkOwnerMembershipId }}
          </template>
          <template v-else>
            {{ record.label }} — {{ record.stage }} → {{ bulkTargetStage }}
          </template>
        </li>
      </ul>
      <button
        type="button"
        class="button primary"
        :disabled="bulkBusy"
        @click="bulkPreview.action === 'assign_student_owner' ? executeStudentOwnerBatch() : executeCourseStageBatch()"
      >
        Potwierdź i wykonaj
      </button>
      <button
        type="button"
        class="button ghost"
        :disabled="bulkBusy"
        @click="bulkPreview = null"
      >
        Anuluj
      </button>
    </section>
    <section
      v-if="props.showBulkActions && bulkReport"
      class="sales-card"
      role="status"
    >
      <h3>Raport masowej zmiany etapu</h3>
      <p>
        Łącznie: {{ bulkReport.total_count }} · sukces: {{ bulkReport.success_count }} · błędy: {{ bulkReport.failure_count }} · konflikty: {{ bulkReport.conflict_count }} · odmowy: {{ bulkReport.denied_count }}
      </p>
      <p>
        Stan: {{ bulkReport.status }} · wykonano: {{ bulkReport.processed_count }} · pozostało: {{ bulkReport.remaining_count }}
      </p>
      <button
        v-if="bulkReport.can_resume && !bulkReport.stop_requested"
        type="button"
        class="button secondary"
        :disabled="bulkBusy"
        @click="pauseBulkBatch"
      >
        Zatrzymaj przed kolejną partią
      </button>
      <button
        v-if="bulkReport.can_resume"
        type="button"
        class="button primary"
        :disabled="bulkBusy"
        @click="resumeBulkBatch"
      >
        Wznów następne 50 rekordów
      </button>
      <ul>
        <li
          v-for="result in bulkReport.results"
          :key="result.record_id"
        >
          {{ result.record_id }} — {{ result.status }}<span v-if="result.reason">: {{ result.reason }}</span>
        </li>
      </ul>
    </section>
    <p v-if="!rows.length && selected">
      Brak kursantów spełniających zapisane kryteria.
    </p>
    <ul v-else>
      <li
        v-for="row in rows"
        :key="row.id + ':' + row.course_id"
      >
        {{ row.label }} — {{ row.category }} — {{ row.stage }}
      </li>
    </ul>
    <div
      v-if="selected && pageMeta.last_page > 1"
      class="view-scope-actions"
      aria-label="Stronicowanie segmentu"
    >
      <button
        type="button"
        class="button ghost"
        :disabled="busy || pageMeta.page <= 1"
        @click="loadRows(pageMeta.page - 1)"
      >
        Poprzednia partia
      </button>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || pageMeta.page >= pageMeta.last_page"
        @click="loadRows(pageMeta.page + 1)"
      >
        Następna partia
      </button>
    </div>
  </section>
</template>
