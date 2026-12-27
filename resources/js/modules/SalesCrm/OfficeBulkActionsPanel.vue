<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'

type SubjectType = 'lead' | 'student'
type ActionOption = { value: string; label: string }
type SegmentOption = { id: string; name: string; can_execute?: boolean; type?: string }
type MemberOption = { id: string; label: string }
type PreviewRecord = {
  id: string
  course_id?: string
  label?: string
  name?: string
  status?: string
  stage?: string
  version?: number
}
type BulkPreview = {
  preview_token: string
  count: number
  excluded_count?: number
  action?: string
  selection: { page: number; per_page: number; total: number; last_page: number }
  records: PreviewRecord[]
  expires_at?: string
}
type BulkReport = {
  batch_id: string
  total_count: number
  success_count: number
  failure_count: number
  conflict_count: number
  denied_count: number
  status: string
  processed_count: number
  remaining_count: number
  can_resume: boolean
  stop_requested: boolean
  results: Array<{ record_id: string; status: string; reason: string | null; effect?: Record<string, unknown> | null }>
}

const props = defineProps<{
  active: boolean
  canLeadView: boolean
  canLeadAssign: boolean
  canLeadTask: boolean
  canLeadTransition: boolean
  canStudentView: boolean
  canStudentTask: boolean
  canStudentStage: boolean
  canStudentOwner: boolean
  canStudentCancel: boolean
  canStudentRestore: boolean
  canStudentInterrupt: boolean
  canStudentResume: boolean
  canStudentRecordOwner: boolean
}>()

const subjectType = ref<SubjectType>(props.canStudentView && !props.canLeadView ? 'student' : 'lead')
const segments = ref<SegmentOption[]>([])
const selectedSegmentId = ref('')
const action = ref('')
const selectionMode = ref<'selected' | 'current_page' | 'all_segment'>('current_page')
const leadSelection = ref<{ segmentId: string; ids: string[] }>({ segmentId: '', ids: [] })
const members = ref<MemberOption[]>([])
const ownerMembershipId = ref('')
const taskTitle = ref('')
const taskDueAt = ref('')
const taskAssignee = ref('')
const targetLeadStatus = ref('contacted')
const targetCourseStage = ref('theory')
const reason = ref('')
const preview = ref<BulkPreview | null>(null)
const previewKey = ref('')
const confirmed = ref(false)
const report = ref<BulkReport | null>(null)
const busy = ref(false)
const loading = ref(false)
const error = ref('')
const notice = ref('')
let loadSequence = 0
let memberSequence = 0

const selectedSegment = computed(() => segments.value.find(segment => segment.id === selectedSegmentId.value) ?? null)
const hasSelectedLeadIds = computed(() => subjectType.value === 'lead'
  && leadSelection.value.segmentId === selectedSegmentId.value
  && leadSelection.value.ids.length > 0)
const subjectOptions = computed(() => [
  ...(props.canLeadView ? [{ value: 'lead', label: 'Leady' }] : []),
  ...(props.canStudentView ? [{ value: 'student', label: 'Kursanci' }] : []),
])
const actionOptions = computed<ActionOption[]>(() => {
  if (subjectType.value === 'lead') {
    return [
      ...(props.canLeadAssign ? [{ value: 'assign_lead_owner', label: 'Przypisz opiekuna leadów' }] : []),
      ...(props.canLeadTask ? [{ value: 'create_follow_up_task', label: 'Utwórz zadanie follow-up' }] : []),
      ...(props.canLeadTransition ? [{ value: 'transition_lead_status', label: 'Zmień status leadów' }] : []),
    ]
  }

  return [
    ...(props.canStudentOwner ? [{ value: 'assign_student_owner', label: 'Przypisz właściciela zapisu' }] : []),
    ...(props.canStudentRecordOwner ? [{ value: 'assign_student_record_owner', label: 'Przypisz właściciela kursanta' }] : []),
    ...(props.canStudentStage ? [{ value: 'transition_course_stage', label: 'Zmień etap kursów' }] : []),
    ...(props.canStudentCancel ? [{ value: 'cancel_course', label: 'Anuluj kursy' }] : []),
    ...(props.canStudentRestore ? [{ value: 'restore_course', label: 'Przywróć anulowane kursy' }] : []),
    ...(props.canStudentInterrupt ? [{ value: 'interrupt_course', label: 'Przerwij kursy' }] : []),
    ...(props.canStudentResume ? [{ value: 'resume_course', label: 'Wznów kursy' }] : []),
    ...(props.canStudentTask ? [{ value: 'create_follow_up_task', label: 'Utwórz zadanie follow-up' }] : []),
  ]
})
const isOwnerAction = computed(() => action.value === 'assign_lead_owner' || action.value === 'assign_student_owner' || action.value === 'assign_student_record_owner')
const ownerSectionVisible = computed(() => Boolean(
  selectedSegment.value
  && (action.value === 'assign_lead_owner' && subjectType.value === 'lead' && props.canLeadAssign
    || action.value === 'assign_student_owner' && subjectType.value === 'student' && props.canStudentOwner
    || action.value === 'assign_student_record_owner' && subjectType.value === 'student' && props.canStudentRecordOwner),
))
const canPrepare = computed(() => Boolean(
  props.active
  && selectedSegment.value
  && actionOptions.value.some(option => option.value === action.value)
  && (selectionMode.value !== 'selected' || hasSelectedLeadIds.value)
  && (!isOwnerAction.value || ownerMembershipId.value)
  && (action.value !== 'create_follow_up_task' || (taskTitle.value.trim() && taskDueAt.value))
  && (!['cancel_course', 'interrupt_course', 'resume_course'].includes(action.value) || reason.value.trim().length > 0),
))

function clearPreview() {
  preview.value = null
  previewKey.value = ''
  confirmed.value = false
  notice.value = ''
}

async function loadSegments() {
  const request = ++loadSequence
  if (!props.active || subjectOptions.value.length === 0) {
    segments.value = []
    selectedSegmentId.value = ''
    return
  }

  loading.value = true
  error.value = ''
  clearPreview()
  try {
    const endpoint = subjectType.value === 'lead'
      ? '/api/v1/sales/segments'
      : '/api/v1/sales/office-segments/saved?subject_type=student'
    const result = (await api<{ data: SegmentOption[] }>(endpoint)).data
    if (request !== loadSequence) return
    segments.value = subjectType.value === 'lead'
      ? result.data.filter(segment => segment.can_execute === true)
      : result.data
    if (!segments.value.some(segment => segment.id === selectedSegmentId.value)) {
      selectedSegmentId.value = segments.value[0]?.id ?? ''
    }
  } catch (caught) {
    if (request === loadSequence) {
      segments.value = []
      selectedSegmentId.value = ''
      error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać segmentów do operacji biura.'
    }
  } finally {
    if (request === loadSequence) loading.value = false
  }
}

async function loadMembers() {
  const request = ++memberSequence
  members.value = []
  ownerMembershipId.value = ''
  const needsLeadMembers = subjectType.value === 'lead'
    && (action.value === 'assign_lead_owner' || action.value === 'create_follow_up_task')
  const needsStudentOwners = subjectType.value === 'student' && ['assign_student_owner', 'assign_student_record_owner'].includes(action.value)
  const needsStudentTaskMembers = subjectType.value === 'student' && action.value === 'create_follow_up_task'
  if (!needsLeadMembers && !needsStudentOwners && !needsStudentTaskMembers) return

  try {
    const endpoint = needsStudentOwners ? '/api/v1/course-owner-members' : '/api/v1/sales/members'
    const result = await api<{ data: MemberOption[] }>(endpoint)
    if (request === memberSequence) members.value = result.data.data
  } catch (caught) {
    if (request === memberSequence) {
      error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać aktywnych członków OSK.'
    }
  }
}

function actionPayload(): Record<string, unknown> {
  if (action.value === 'assign_lead_owner' || action.value === 'assign_student_owner' || action.value === 'assign_student_record_owner') {
    return { assigned_membership_id: ownerMembershipId.value }
  }
  if (action.value === 'create_follow_up_task') {
    return {
      title: taskTitle.value.trim(),
      due_at: taskDueAt.value,
      priority: 2,
      assigned_membership_id: taskAssignee.value || null,
    }
  }
  if (action.value === 'transition_lead_status') {
    return { target_status: targetLeadStatus.value, reason_code: reason.value || null }
  }
  if (action.value === 'transition_course_stage') {
    return { target_stage: targetCourseStage.value, reason: reason.value.trim() || null }
  }
  if (['cancel_course', 'interrupt_course', 'resume_course'].includes(action.value)) {
    return { reason: reason.value.trim() }
  }
  return {}
}

async function preparePreview() {
  if (!canPrepare.value || !selectedSegment.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  clearPreview()
  const key = crypto.randomUUID()
  try {
    const result = (await api<BulkPreview>(
      '/api/v1/sales/office-segments/' + selectedSegment.value.id + '/bulk-actions/preview',
      {
        method: 'POST',
        body: JSON.stringify({
          action: action.value,
          subject_type: subjectType.value,
          selection_mode: selectionMode.value,
          selection_page: 1,
          selection_per_page: 50,
          ...(selectionMode.value === 'selected' ? { selection_ids: leadSelection.value.ids } : {}),
          ...actionPayload(),
        }),
      },
    )).data
    previewKey.value = key
    preview.value = result
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się przygotować podglądu operacji.'
  } finally {
    busy.value = false
  }
}

async function executeAction() {
  if (!selectedSegment.value || !preview.value || !previewKey.value || !confirmed.value) return
  busy.value = true
  error.value = ''
  try {
    report.value = (await api<BulkReport>(
      '/api/v1/sales/office-segments/' + selectedSegment.value.id + '/bulk-actions',
      {
        method: 'POST',
        headers: { 'Idempotency-Key': previewKey.value },
        body: JSON.stringify({
          preview_token: preview.value.preview_token,
          confirm_count: preview.value.count,
          ...actionPayload(),
        }),
      },
    )).data
    preview.value = null
    confirmed.value = false
    notice.value = report.value.status === 'completed'
      ? 'Zakończono operację dla całego wskazanego zakresu.'
      : 'Zapisano trwały raport partii. Wykonano ' + report.value.processed_count + ', pozostało ' + report.value.remaining_count + '. Możesz wznowić wykonanie.'
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się wykonać operacji. Zachowano ten sam klucz idempotencji do sprawdzenia wyniku.'
  } finally {
    busy.value = false
  }
}

async function pauseBatch() {
  if (!report.value?.can_resume || report.value.stop_requested || busy.value) return
  busy.value = true
  error.value = ''
  try {
    report.value = (await api<BulkReport>(
      '/api/v1/sales/office-segments/bulk-action-reports/' + report.value.batch_id + '/pause',
      { method: 'POST' },
    )).data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zatrzymać partii.'
  } finally {
    busy.value = false
  }
}

async function resumeBatch() {
  if (!report.value?.can_resume || busy.value) return
  busy.value = true
  error.value = ''
  try {
    report.value = (await api<BulkReport>(
      '/api/v1/sales/office-segments/bulk-action-reports/' + report.value.batch_id + '/resume',
      { method: 'POST' },
    )).data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się wznowić partii.'
  } finally {
    busy.value = false
  }
}

watch(subjectType, async () => {
  action.value = ''
  selectedSegmentId.value = ''
  ownerMembershipId.value = ''
  taskAssignee.value = ''
  clearPreview()
  await loadSegments()
})
watch(actionOptions, options => {
  if (!options.some(option => option.value === action.value)) action.value = options[0]?.value ?? ''
}, { immediate: true })
watch(action, async () => {
  clearPreview()
  await loadMembers()
})
watch(selectedSegmentId, clearPreview)
watch(hasSelectedLeadIds, available => {
  if (!available && selectionMode.value === 'selected') selectionMode.value = 'current_page'
})
watch([selectionMode, ownerMembershipId, taskTitle, taskDueAt, taskAssignee, targetLeadStatus, targetCourseStage, reason], clearPreview)
watch(() => props.active, async active => {
  if (active) await loadSegments()
  else clearPreview()
})

function handleOfficeSegmentsUpdated(event: Event) {
  const detail = (event as CustomEvent<{ subjectType?: SubjectType }>).detail
  if (props.active && (!detail?.subjectType || detail.subjectType === subjectType.value)) {
    void loadSegments()
  }
}

function handleOfficeSelectionUpdated(event: Event) {
  const detail = (event as CustomEvent<{ subjectType?: SubjectType; segmentId?: string; ids?: string[] }>).detail
  if (detail?.subjectType === 'lead' && detail.segmentId) {
    leadSelection.value = { segmentId: detail.segmentId, ids: Array.isArray(detail.ids) ? detail.ids : [] }
    clearPreview()
  }
}

onMounted(async () => {
  window.addEventListener('osk-office-segments-updated', handleOfficeSegmentsUpdated)
  window.addEventListener('osk-office-segment-selection-updated', handleOfficeSelectionUpdated)
  if (props.active) {
    await loadSegments()
    await loadMembers()
  }
})

onBeforeUnmount(() => {
  window.removeEventListener('osk-office-segments-updated', handleOfficeSegmentsUpdated)
  window.removeEventListener('osk-office-segment-selection-updated', handleOfficeSelectionUpdated)
})
</script>

<template>
  <section
    v-if="active"
    class="sales-card office-bulk-actions-panel"
    aria-label="Operacje masowe biura"
    data-testid="office-bulk-actions"
  >
    <h3>
      Wspólne operacje masowe biura
    </h3>
    <p>
      Wybierz typ segmentu, zakres i akcję. Każde wykonanie przechodzi przez podgląd, jawne potwierdzenie i jeden trwały raport zbiorczy.
    </p>

    <div class="sales-form-grid">
      <label v-if="subjectOptions.length > 1">
        Typ segmentu
        <select v-model="subjectType">
          <option
            v-for="option in subjectOptions"
            :key="option.value"
            :value="option.value"
          >
            {{ option.label }}
          </option>
        </select>
      </label>
      <p
        v-else-if="subjectOptions.length === 1"
      >
        Typ segmentu: {{ subjectOptions[0].label }}
      </p>

      <label for="office-bulk-actions-segment">
        Segment
        <select
          id="office-bulk-actions-segment"
          v-model="selectedSegmentId"
          aria-label="Segment"
          :disabled="loading || !segments.length"
        >
          <option
            value=""
          >
            Wybierz segment
          </option>
          <option
            v-for="segment in segments"
            :key="segment.id"
            :value="segment.id"
          >
            {{ segment.name }}
          </option>
        </select>
      </label>
      <button
        type="button"
        class="button ghost"
        :disabled="loading || busy"
        @click="loadSegments"
      >
        Odśwież segmenty
      </button>

      <label v-if="selectedSegment && actionOptions.length">
        Operacja
        <select
          v-model="action"
          :disabled="busy"
        >
          <option
            v-for="option in actionOptions"
            :key="option.value"
            :value="option.value"
          >
            {{ option.label }}
          </option>
        </select>
      </label>

      <label v-if="selectedSegment && actionOptions.length">
        Zakres operacji
        <select
          v-model="selectionMode"
          :disabled="busy"
        >
          <option
            v-if="hasSelectedLeadIds"
            value="selected"
          >
            Zaznaczone rekordy ({{ leadSelection.ids.length }})
          </option>
          <option
            value="current_page"
          >
            Pierwsze 50 rekordów segmentu
          </option>
          <option
            value="all_segment"
          >
            Cały segment — partie serwerowe po 50
          </option>
        </select>
      </label>
    </div>

    <section
      v-if="ownerSectionVisible"
      class="sales-form-grid"
      :aria-label="action === 'assign_student_record_owner' ? 'Masowe przypisanie właściciela kursanta' : action === 'assign_student_owner' ? 'Masowe przypisanie właściciela zapisu' : 'Masowe przypisanie opiekuna leada'"
    >
      <label>
        {{ action === 'assign_student_record_owner' ? 'Właściciel kursanta (aktywny członek OSK)' : action === 'assign_student_owner' ? 'Właściciel zapisu (aktywny członek OSK)' : 'Nowy właściciel' }}
        <select
          v-model="ownerMembershipId"
          :disabled="busy || !members.length"
        >
          <option
            value=""
          >
            Wybierz członka OSK
          </option>
          <option
            v-for="member in members"
            :key="member.id"
            :value="member.id"
          >
            {{ member.label }}
          </option>
        </select>
      </label>
    </section>

    <section
      v-if="selectedSegment && action === 'create_follow_up_task'"
      class="sales-form-grid"
      aria-label="Zadanie follow-up"
    >
      <label>
        Tytuł zadania
        <input
          v-model="taskTitle"
          maxlength="160"
          :disabled="busy"
        >
      </label>
      <label>
        Termin follow-up (czas OSK)
        <input
          v-model="taskDueAt"
          type="datetime-local"
          :disabled="busy"
        >
      </label>
      <label>
        Przypisz zadanie
        <select
          v-model="taskAssignee"
          :disabled="busy"
        >
          <option
            value=""
          >
            Bez przypisanego wykonawcy
          </option>
          <option
            v-for="member in members"
            :key="member.id"
            :value="member.id"
          >
            {{ member.label }}
          </option>
        </select>
      </label>
    </section>

    <section
      v-if="selectedSegment && action === 'transition_lead_status'"
      class="sales-form-grid"
      aria-label="Masowa zmiana statusu leadów"
    >
      <label>
        Nowy status
        <select
          v-model="targetLeadStatus"
          :disabled="busy"
        >
          <option
            value="new"
          >
            Nowy
          </option>
          <option
            value="contacted"
          >
            Kontakt
          </option>
          <option
            value="qualified"
          >
            Zakwalifikowany
          </option>
          <option
            value="offer_sent"
          >
            Oferta wysłana
          </option>
          <option
            value="lost"
          >
            Utracony
          </option>
          <option
            value="withdrawn"
          >
            Wycofany
          </option>
        </select>
      </label>
      <label>
        Powód (opcjonalnie)
        <input
          v-model="reason"
          maxlength="500"
          :disabled="busy"
        >
      </label>
    </section>

    <section
      v-if="selectedSegment && action === 'transition_course_stage'"
      class="sales-form-grid"
      aria-label="Masowa zmiana etapu kursów"
    >
      <label>
        Docelowy etap
        <select
          v-model="targetCourseStage"
          :disabled="busy"
        >
          <option
            value="unassigned"
          >
            Nieprzypisany
          </option>
          <option
            value="theory"
          >
            Teoria
          </option>
          <option
            value="practice"
          >
            Praktyka
          </option>
          <option
            value="documentation"
          >
            Dokumentacja
          </option>
          <option
            value="word_exam"
          >
            Egzamin WORD
          </option>
          <option
            value="supplementary_training"
          >
            Szkolenie uzupełniające
          </option>
          <option
            value="training_completed"
          >
            Szkolenie zakończone
          </option>
        </select>
      </label>
      <label>
        Powód / kontekst (opcjonalnie)
        <input
          v-model="reason"
          maxlength="500"
          :disabled="busy"
        >
      </label>
    </section>

    <section
      v-if="selectedSegment && ['cancel_course', 'interrupt_course', 'resume_course'].includes(action)"
      class="sales-form-grid"
      aria-label="Masowa zmiana statusu kursów"
    >
      <label>
        Powód zmiany statusu kursu (wymagany)
        <input
          v-model="reason"
          maxlength="500"
          :disabled="busy"
        >
      </label>
    </section>

    <p
      v-if="subjectType === 'lead' && hasSelectedLeadIds"
    >
      Zaznaczono {{ leadSelection.ids.length }} leadów w panelu segmentu. Możesz wykonać akcję na zaznaczeniu albo na całym segmencie.
    </p>

    <button
      v-if="selectedSegment && actionOptions.length"
      type="button"
      class="button primary"
      :disabled="busy || !canPrepare"
      @click="preparePreview"
    >
      Przygotuj podgląd operacji
    </button>

    <p
      v-if="loading"
      role="status"
    >
      Ładowanie segmentów…
    </p>
    <p
      v-else-if="!segments.length && !error"
    >
      Brak segmentów dostępnych do operacji dla tej roli.
    </p>
    <p
      v-else-if="selectedSegment && !actionOptions.length"
    >
      Brak grantów do wykonania operacji dla wybranego typu segmentu.
    </p>
    <p
      v-if="selectionMode === 'selected' && !hasSelectedLeadIds"
      role="alert"
    >
      Zaznaczenie wygasło lub dotyczy innego segmentu. Wybierz bieżącą partię albo zaznacz rekordy ponownie.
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

    <section
      v-if="preview"
      class="sales-card"
      role="dialog"
      aria-modal="true"
      aria-label="Podgląd operacji masowej"
    >
      <h4>
        Podgląd: {{ preview.count }} {{ subjectType === 'student' ? 'kursów' : 'leadów' }}
      </h4>
      <p>
        Dokładny zakres: {{ preview.count }} rekordów · strona {{ preview.selection.page }} z {{ preview.selection.last_page }}. Serwer wykona całość w partiach po 50 rekordów.
      </p>
      <p v-if="(preview.excluded_count ?? 0) > 0">
        Pominięto {{ preview.excluded_count }} kursantów bez zapisu na kurs. Ta operacja obejmuje wyłącznie istniejące zapisy.
      </p>
      <ul>
        <li
          v-for="record in preview.records.slice(0, 50)"
          :key="record.course_id ?? record.id"
        >
          {{ record.label ?? record.name ?? record.id }} · {{ record.status ?? record.stage ?? 'rekord segmentu' }}
        </li>
      </ul>
      <p v-if="preview.count > 50">
        Lista pokazuje pierwsze 50 rekordów; raport obejmuje pełny segment.
      </p>
      <div class="segments-confirm">
        <label>
          <input
            v-model="confirmed"
            type="checkbox"
          >
          Potwierdzam operację dla dokładnie {{ preview.count }} rekordów.
        </label>
        <button
          type="button"
          class="button primary"
          :disabled="busy || !confirmed"
          @click="executeAction"
        >
          Potwierdź i wykonaj
        </button>
        <button
          type="button"
          class="button ghost"
          :disabled="busy"
          @click="clearPreview"
        >
          Anuluj
        </button>
      </div>
    </section>

    <section
      v-if="report"
      class="sales-card"
      role="status"
      aria-label="Trwały raport masowej akcji"
    >
      <h4>
        Trwały raport masowej akcji
      </h4>
      <p>
        Łącznie: {{ report.total_count }} · sukces: {{ report.success_count }} · błędy: {{ report.failure_count }} · konflikty: {{ report.conflict_count }} · odmowy: {{ report.denied_count }}
      </p>
      <p>
        Stan: {{ report.status }} · wykonano: {{ report.processed_count }} · pozostało: {{ report.remaining_count }} · Raport: {{ report.batch_id }}
      </p>
      <button
        v-if="report.can_resume && !report.stop_requested"
        type="button"
        class="button secondary"
        :disabled="busy"
        @click="pauseBatch"
      >
        Zatrzymaj przed kolejną partią
      </button>
      <button
        v-if="report.can_resume"
        type="button"
        class="button primary"
        :disabled="busy"
        @click="resumeBatch"
      >
        Wznów następne 50 rekordów
      </button>
      <ul>
        <li
          v-for="result in report.results"
          :key="result.record_id"
        >
          {{ result.record_id }} — {{ result.status }}<span v-if="result.reason">: {{ result.reason }}</span>
        </li>
      </ul>
    </section>
  </section>
</template>

<style scoped>
.office-bulk-actions-panel {
  display: grid;
  gap: 1rem;
}
</style>
