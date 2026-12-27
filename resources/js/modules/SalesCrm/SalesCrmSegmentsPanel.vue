<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'

type Segment = {
  id: string
  owner_membership_id: string
  owner_label: string
  can_manage: boolean
  can_execute: boolean
  name: string
  type: 'dynamic' | 'snapshot'
  criteria: Record<string, unknown> | null
  source_segment_id: string | null
  version: number
  member_count: number
}
type Lead = {
  id: string
  first_name: string
  last_name: string
  status: string
  assigned_membership_id: string | null
  version: number
  snapshot_version: number | null
  archived: boolean
  anonymized: boolean
  tags: Array<{ id: string; label: string }>
}
type Member = { id: string; label: string }
type PreviewItem = { id: string; name?: string; status?: string; version?: number; eligible: boolean; reason: string | null }
type Preview = {
  can_execute: boolean
  count: number
  eligible_count: number
  blocked: PreviewItem[]
  items: PreviewItem[]
  preview_token: string | null
  expires_in_seconds: number
}
type OfficePreview = { preview_token: string; count: number; selection: { page: number; per_page: number; total: number; last_page: number }; records: Array<{ id: string; label: string; status?: string }> }
type OfficeReport = { batch_id: string; total_count: number; success_count: number; failure_count: number; conflict_count: number; denied_count: number; status: string; processed_count: number; remaining_count: number; can_resume: boolean; stop_requested: boolean; results: Array<{ record_id: string; status: string; reason: string | null }> }
type Action = 'assign_owner' | 'create_task' | 'add_tag' | 'remove_tag' | 'append_note' | 'transition_stage'

const props = withDefaults(defineProps<{
  canManage: boolean
  canAssign: boolean
  canTask: boolean
  canTag: boolean
  canNote: boolean
  canTransition: boolean
  showOfficeBulkActions?: boolean
}>(), {
  showOfficeBulkActions: true,
})

const segments = ref<Segment[]>([])
const selectedSegmentId = ref('')
const rows = ref<Lead[]>([])
const members = ref<Member[]>([])
const selectedLeadIds = ref<string[]>([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')

const newSegmentName = ref('')
const criteriaSearch = ref('')
const criteriaStatus = ref('')
const criteriaSource = ref('')
const criteriaAssignee = ref('')
const criteriaOverdue = ref('all')
const criteriaCreatedFrom = ref('')
const criteriaCreatedTo = ref('')
const snapshotName = ref('')
const renameName = ref('')

const action = ref<Action>(props.showOfficeBulkActions ? 'assign_owner' : (props.canTag ? 'add_tag' : 'append_note'))
const bulkSelectionMode = ref<'selected' | 'all_segment'>('selected')
const supportsOfficeBulk = computed(() => props.showOfficeBulkActions && ['assign_owner', 'create_task', 'transition_stage'].includes(action.value))
const actionAssignee = ref('')
const taskTitle = ref('')
const taskDueAt = ref('')
const taskAssignee = ref('')
const tagLabel = ref('')
const removeTagId = ref('')
const noteBody = ref('')
const targetStatus = ref('contacted')
const preview = ref<Preview | null>(null)
const previewKey = ref('')
const confirmed = ref(false)
const officeMode = ref(false)
const officeOutcomeUnknown = ref(false)
const officeReport = ref<OfficeReport | null>(null)

const selectedSegment = computed(() => segments.value.find(segment => segment.id === selectedSegmentId.value) ?? null)
watch([selectedLeadIds, selectedSegmentId], () => {
  window.dispatchEvent(new CustomEvent('osk-office-segment-selection-updated', {
    detail: { subjectType: 'lead', segmentId: selectedSegmentId.value, ids: [...selectedLeadIds.value] },
  }))
}, { deep: true })
const selectedRows = computed(() => rows.value.filter(row => selectedLeadIds.value.includes(row.id)))
const actionOptions = computed(() => {
  const options: Array<{ value: Action; label: string }> = []
  if (props.showOfficeBulkActions && props.canAssign) options.push({ value: 'assign_owner', label: 'Przypisz właściciela leadów' })
  if (props.showOfficeBulkActions && props.canTask) options.push({ value: 'create_task', label: 'Utwórz zadanie follow-up' })
  if (props.canTag) {
    options.push({ value: 'add_tag', label: 'Dodaj tag' })
    options.push({ value: 'remove_tag', label: 'Usuń tag' })
  }
  if (props.canNote) options.push({ value: 'append_note', label: 'Dodaj notatkę' })
  if (props.showOfficeBulkActions && props.canTransition) options.push({ value: 'transition_stage', label: 'Zmień etap lejka' })
  return options
})
const availableTags = computed(() => {
  const tags = new Map<string, string>()
  for (const row of selectedRows.value) {
    for (const tag of row.tags) tags.set(tag.id, tag.label)
  }
  return [...tags.entries()].map(([id, label]) => ({ id, label }))
})
const criteria = computed(() => {
  const value: Record<string, unknown> = {}
  if (criteriaSearch.value.trim()) value.q = criteriaSearch.value.trim()
  if (criteriaStatus.value) value.statuses = [criteriaStatus.value]
  if (criteriaSource.value.trim()) value.source_code = criteriaSource.value.trim()
  if (criteriaAssignee.value) value.assigned_membership_id = criteriaAssignee.value
  if (criteriaOverdue.value !== 'all') value.overdue = criteriaOverdue.value === 'overdue'
  if (criteriaCreatedFrom.value) value.created_from = criteriaCreatedFrom.value
  if (criteriaCreatedTo.value) value.created_to = criteriaCreatedTo.value
  return value
})

async function loadSegments(keepSelection = true) {
  loading.value = true
  error.value = ''
  try {
    segments.value = (await api<{ data: Segment[] }>('/api/v1/sales/segments')).data.data
    window.dispatchEvent(new CustomEvent('osk-office-segments-updated', { detail: { subjectType: 'lead' } }))
    if (!keepSelection || !segments.value.some(segment => segment.id === selectedSegmentId.value)) {
      selectedSegmentId.value = segments.value[0]?.id ?? ''
    }
    if (selectedSegmentId.value) await loadLeads()
    else {
      rows.value = []
      selectedLeadIds.value = []
    }
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać segmentów.'
  } finally {
    loading.value = false
  }
}

async function loadLeads() {
  const segmentId = selectedSegmentId.value
  if (!segmentId) return
  loading.value = true
  error.value = ''
  clearPreview()
  try {
    const result = (await api<{ data: Lead[]; meta: { page: number; last_page: number; total: number } }>(
      '/api/v1/sales/segments/' + segmentId + '/leads?page=' + page.value + '&per_page=25',
    )).data
    rows.value = result.data
    lastPage.value = result.meta.last_page
    total.value = result.meta.total
    selectedLeadIds.value = selectedLeadIds.value.filter(id => rows.value.some(row => row.id === id))
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się pobrać członków segmentu.'
  } finally {
    loading.value = false
  }
}

async function loadMembers() {
  if (!props.showOfficeBulkActions || (!props.canAssign && !props.canTask)) return
  try {
    members.value = (await api<{ data: Member[] }>('/api/v1/sales/members')).data.data
  } catch {
    members.value = []
  }
}

async function createDynamicSegment() {
  if (!newSegmentName.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    const result = (await api<Segment>('/api/v1/sales/segments', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ name: newSegmentName.value.trim(), criteria: criteria.value }),
    })).data
    newSegmentName.value = ''
    notice.value = 'Zapisano dynamiczny segment.'
    await loadSegments(false)
    selectedSegmentId.value = result.id
    page.value = 1
    await loadLeads()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zapisać segmentu.'
  } finally {
    busy.value = false
  }
}

async function createSnapshot() {
  const segment = selectedSegment.value
  if (!segment || segment.type !== 'dynamic' || selectedLeadIds.value.length === 0 || selectedLeadIds.value.length > 50 || !snapshotName.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    const result = (await api<Segment>('/api/v1/sales/segments/' + segment.id + '/snapshots', {
      method: 'POST',
      headers: { 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ name: snapshotName.value.trim(), lead_ids: selectedLeadIds.value }),
    })).data
    snapshotName.value = ''
    notice.value = 'Utworzono niezmienną migawkę wybranych leadów.'
    await loadSegments(false)
    selectedSegmentId.value = result.id
    page.value = 1
    await loadLeads()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się utworzyć migawki.'
  } finally {
    busy.value = false
  }
}

async function renameSegment() {
  const segment = selectedSegment.value
  if (!segment || !segment.can_manage || !renameName.value.trim()) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/segments/' + segment.id, {
      method: 'PATCH',
      headers: { 'If-Match': '"v' + segment.version + '"', 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ name: renameName.value.trim() }),
    })
    renameName.value = ''
    notice.value = 'Zmieniono nazwę segmentu.'
    await loadSegments()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zmienić nazwy segmentu.'
  } finally {
    busy.value = false
  }
}

async function archiveSegment() {
  const segment = selectedSegment.value
  if (!segment || !segment.can_manage || !window.confirm('Zarchiwizować segment „' + segment.name + '”? Leadów nie zmienimy.')) return
  busy.value = true
  error.value = ''
  try {
    await api('/api/v1/sales/segments/' + segment.id + '/archive', {
      method: 'POST',
      headers: { 'If-Match': '"v' + segment.version + '"', 'Idempotency-Key': crypto.randomUUID() },
    })
    notice.value = 'Zarchiwizowano segment. Leadów nie usunięto ani nie zmieniono.'
    selectedSegmentId.value = ''
    page.value = 1
    await loadSegments(false)
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zarchiwizować segmentu.'
  } finally {
    busy.value = false
  }
}

function toggleLead(id: string, checked: boolean) {
  selectedLeadIds.value = checked
    ? [...selectedLeadIds.value, id].slice(0, 50)
    : selectedLeadIds.value.filter(value => value !== id)
  clearPreview()
}

function clearPreview() {
  preview.value = null
  previewKey.value = ''
  confirmed.value = false
  officeMode.value = false
  officeOutcomeUnknown.value = false
}

function actionPayload(): Record<string, unknown> {
  switch (action.value) {
    case 'assign_owner':
      return { assigned_membership_id: actionAssignee.value }
    case 'create_task':
      return { title: taskTitle.value.trim(), due_at: taskDueAt.value, assigned_membership_id: taskAssignee.value }
    case 'add_tag':
      return { label: tagLabel.value.trim() }
    case 'remove_tag':
      return { tag_id: removeTagId.value }
    case 'append_note':
      return { body: noteBody.value.trim() }
    case 'transition_stage':
      return { target_status: targetStatus.value }
  }
}

async function prepareAction() {
  const segment = selectedSegment.value
  if (!segment || !segment.can_execute || officeOutcomeUnknown.value) return
  if (bulkSelectionMode.value === 'selected' && (selectedLeadIds.value.length === 0 || selectedLeadIds.value.length > 50)) return
  if (bulkSelectionMode.value === 'all_segment' && !supportsOfficeBulk.value) return
  if (action.value === 'assign_owner' && !actionAssignee.value) return
  if (action.value === 'create_task' && (!taskTitle.value.trim() || !taskDueAt.value)) return
  busy.value = true
  error.value = ''
  clearPreview()
  const key = crypto.randomUUID()
  officeReport.value = null
  try {
    previewKey.value = key
    if (supportsOfficeBulk.value) {
      const officeAction = action.value === 'assign_owner'
        ? 'assign_lead_owner'
        : action.value === 'transition_stage'
          ? 'transition_lead_status'
          : 'create_follow_up_task'
      const officePayload = action.value === 'assign_owner'
        ? { assigned_membership_id: actionAssignee.value }
        : action.value === 'transition_stage'
          ? { target_status: targetStatus.value }
          : { title: taskTitle.value.trim(), due_at: taskDueAt.value, assigned_membership_id: taskAssignee.value || null }
      const selection = bulkSelectionMode.value === 'all_segment'
        ? { selection_mode: 'all_segment' }
        : { selection_ids: selectedLeadIds.value, selection_mode: 'current_page' }
      const result = (await api<OfficePreview>('/api/v1/sales/office-segments/' + segment.id + '/bulk-actions/preview', {
        method: 'POST',
        body: JSON.stringify({ action: officeAction, subject_type: 'lead', ...selection, ...officePayload }),
      })).data
      officeMode.value = true
      preview.value = {
        can_execute: true,
        count: result.count,
        eligible_count: result.count,
        blocked: [],
        items: result.records.slice(0, 50).map(record => ({ id: record.id, name: record.label, status: record.status, eligible: true, reason: null })),
        preview_token: result.preview_token,
        expires_in_seconds: 600,
      }
    } else {
      preview.value = (await api<Preview>('/api/v1/sales/segments/' + segment.id + '/bulk-actions/preview', {
        method: 'POST',
        headers: { 'Idempotency-Key': key },
        body: JSON.stringify({ action: action.value, lead_ids: selectedLeadIds.value, payload: actionPayload() }),
      })).data
    }
    if (preview.value.can_execute) notice.value = 'Podgląd gotowy. Sprawdź listę i potwierdź dokładną liczbę rekordów.'
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się przygotować podglądu.'
    clearPreview()
  } finally {
    busy.value = false
  }
}

async function executeAction() {
  const segment = selectedSegment.value
  if (!segment || !preview.value?.can_execute || !preview.value.preview_token || !previewKey.value || !confirmed.value) return
  busy.value = true
  error.value = ''
  try {
    if (officeMode.value) {
      const officePayload = action.value === 'assign_owner'
        ? { assigned_membership_id: actionAssignee.value }
        : action.value === 'transition_stage'
          ? { target_status: targetStatus.value }
          : { title: taskTitle.value.trim(), due_at: taskDueAt.value, assigned_membership_id: taskAssignee.value || null }
      officeReport.value = (await api<OfficeReport>(
        '/api/v1/sales/office-segments/' + segment.id + '/bulk-actions',
        {
          method: 'POST',
          headers: { 'Idempotency-Key': previewKey.value },
          body: JSON.stringify({ preview_token: preview.value.preview_token, confirm_count: preview.value.count, ...officePayload }),
        },
      )).data
      notice.value = (officeReport.value.status === 'completed'
        ? 'Zakończono cały segment: '
        : 'Zapisano raport partii; wykonano ' + officeReport.value.processed_count + ', pozostało ' + officeReport.value.remaining_count + '. Wznów, aby kontynuować. ') +
        officeReport.value.total_count + ' leadów: sukces ' + officeReport.value.success_count + ', błędy ' + officeReport.value.failure_count + ', konflikty ' + officeReport.value.conflict_count + ', odmowy ' + officeReport.value.denied_count + '. Raport: ' + officeReport.value.batch_id
    } else {
      const result = (await api<{ batch_id: string; action: Action; count: number; atomic: boolean }>(
        '/api/v1/sales/segments/' + segment.id + '/bulk-actions/execute',
        {
          method: 'POST',
          headers: { 'Idempotency-Key': previewKey.value },
          body: JSON.stringify({ preview_token: preview.value.preview_token, confirm_count: preview.value.count }),
        },
      )).data
      notice.value = 'Wykonano atomowo operację „' + result.action + '” dla ' + result.count + ' leadów. Raport: ' + result.batch_id
    }
    selectedLeadIds.value = []
    clearPreview()
    await loadSegments()
    await loadLeads()
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Operacja nie została wykonana. Żaden lead nie został zmieniony.'
    if (officeMode.value) {
      officeOutcomeUnknown.value = true
      error.value = 'Nie można potwierdzić odpowiedzi serwera. Nie wysłano nowej operacji; ponowienie użyje tego samego klucza idempotencji i odczyta ten sam wynik.'
    } else {
      error.value = caught instanceof Error ? caught.message : 'Operacja nie została wykonana.'
      clearPreview()
      await loadLeads()
    }
  } finally {
    busy.value = false
  }
}

watch(action, (nextAction) => {
  if (!['assign_owner', 'create_task', 'transition_stage'].includes(nextAction)) bulkSelectionMode.value = 'selected'
  clearPreview()
})
watch([criteriaSearch, criteriaStatus, criteriaSource, criteriaAssignee, criteriaOverdue, criteriaCreatedFrom, criteriaCreatedTo], clearPreview)

async function pauseOfficeBatch() {
  if (!officeReport.value?.can_resume || officeReport.value.stop_requested || busy.value) return
  busy.value = true
  try {
    officeReport.value = (await api<OfficeReport>('/api/v1/sales/office-segments/bulk-action-reports/' + officeReport.value.batch_id + '/pause', { method: 'POST' })).data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się zatrzymać partii.'
  } finally {
    busy.value = false
  }
}

async function resumeOfficeBatch() {
  if (!officeReport.value?.can_resume || busy.value) return
  busy.value = true
  try {
    officeReport.value = (await api<OfficeReport>('/api/v1/sales/office-segments/bulk-action-reports/' + officeReport.value.batch_id + '/resume', { method: 'POST' })).data
  } catch (caught) {
    error.value = caught instanceof Error ? caught.message : 'Nie udało się wznowić partii.'
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  await Promise.all([loadSegments(false), loadMembers()])
})
</script>

<template>
  <section
    class="sales-card crm-segments"
    aria-label="Prywatne segmenty CRM"
    data-testid="crm-private-segments"
  >
    <header class="segments-header">
      <div>
        <h2>
          Segmenty CRM
        </h2>
        <p>
          Segmenty są prywatne dla członka OSK. Dostęp innych ról wymaga jawnego uprawnienia w tej samej szkole.
        </p>
      </div>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || loading"
        @click="loadSegments()"
      >
        Odśwież
      </button>
    </header>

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
      v-if="officeReport"
      class="segments-preview"
      aria-label="Trwały raport masowej akcji"
    >
      <h3>
        Raport masowej akcji
      </h3>
      <p>
        Łącznie: {{ officeReport.total_count }} · sukces: {{ officeReport.success_count }} · błędy: {{ officeReport.failure_count }} · konflikty: {{ officeReport.conflict_count }} · odmowy: {{ officeReport.denied_count }}
      </p>
      <p>
        Stan: {{ officeReport.status }} · wykonano: {{ officeReport.processed_count }} · pozostało: {{ officeReport.remaining_count }}
      </p>
      <div
        v-if="officeReport.can_resume"
        class="segments-inline"
      >
        <button
          v-if="!officeReport.stop_requested"
          type="button"
          class="button ghost"
          :disabled="busy"
          @click="pauseOfficeBatch"
        >
          Zatrzymaj partię
        </button>
        <button
          type="button"
          class="button primary"
          :disabled="busy"
          @click="resumeOfficeBatch"
        >
          Wznów partię
        </button>
      </div>
      <ul>
        <li
          v-for="result in officeReport.results"
          :key="result.record_id"
        >
          {{ result.record_id }} — {{ result.status }}<span v-if="result.reason">: {{ result.reason }}</span>
        </li>
      </ul>
    </section>
    <p
      v-if="loading"
    >
      Wczytywanie segmentów…
    </p>

    <div
      v-if="props.canManage"
      class="segments-create"
    >
      <h3>
        Zapisz dynamiczny segment
      </h3>
      <p>
        Kryteria są ponownie obliczane przy każdym odczycie. Zapis nie zmienia leadów.
      </p>
      <label>
        Nazwa segmentu
        <input
          v-model="newSegmentName"
          maxlength="80"
          required
        >
      </label>
      <div class="segments-filters">
        <label>
          Szukaj kontaktu
          <input
            v-model="criteriaSearch"
            maxlength="120"
          >
        </label>
        <label>
          Etap
          <select v-model="criteriaStatus">
            <option
              value=""
            >
              Wszystkie etapy
            </option>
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
              value="enrolled"
            >
              Zapisany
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
          Źródło
          <input
            v-model="criteriaSource"
            maxlength="40"
          >
        </label>
        <label v-if="members.length">
          Właściciel leadów
          <select v-model="criteriaAssignee">
            <option
              value=""
            >
              Wszyscy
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
        <label>
          Follow-up
          <select v-model="criteriaOverdue">
            <option
              value="all"
            >
              Dowolny
            </option>
            <option
              value="overdue"
            >
              Zaległy
            </option>
            <option
              value="upcoming"
            >
              Niezaległy / bez terminu
            </option>
          </select>
        </label>
        <label>
          Utworzone od
          <input
            v-model="criteriaCreatedFrom"
            type="date"
          >
        </label>
        <label>
          Utworzone do
          <input
            v-model="criteriaCreatedTo"
            type="date"
          >
        </label>
      </div>
      <button
        type="button"
        class="button primary"
        :disabled="busy || !newSegmentName.trim()"
        @click="createDynamicSegment"
      >
        Zapisz kryteria
      </button>
    </div>

    <div class="segments-layout">
      <aside
        class="segments-list"
        aria-label="Lista segmentów"
      >
        <h3>
          Zapisane segmenty
        </h3>
        <p
          v-if="segments.length === 0"
        >
          Brak zapisanych segmentów.
        </p>
        <button
          v-for="segment in segments"
          :key="segment.id"
          type="button"
          class="segment-choice"
          :aria-pressed="selectedSegmentId === segment.id"
          @click="selectedSegmentId = segment.id; page = 1; selectedLeadIds = []; clearPreview(); loadLeads()"
        >
          <strong>
            {{ segment.name }}
          </strong>
          <span>
            {{ segment.type === 'dynamic' ? 'Dynamiczny' : 'Migawka' }} · {{ segment.member_count }} leadów
          </span>
          <small>
            {{ segment.owner_label }}
          </small>
        </button>
      </aside>

      <div
        v-if="selectedSegment"
        class="segments-detail"
      >
        <header>
          <div>
            <h3>
              {{ selectedSegment.name }}
            </h3>
            <p>
              {{ selectedSegment.type === 'dynamic' ? 'Wyniki są obliczane na bieżąco.' : 'Migawka zachowuje niezmienną listę ID i wersji z chwili utworzenia.' }}
            </p>
          </div>
          <div
            v-if="selectedSegment.can_manage"
            class="segments-inline"
          >
            <input
              v-model="renameName"
              aria-label="Nowa nazwa segmentu"
              maxlength="80"
            >
            <button
              type="button"
              class="button ghost"
              :disabled="busy || !renameName.trim()"
              @click="renameSegment"
            >
              Zmień nazwę
            </button>
            <button
              type="button"
              class="button ghost"
              :disabled="busy"
              @click="archiveSegment"
            >
              Archiwizuj segment
            </button>
          </div>
        </header>

        <div class="segments-inline">
          <span>
            Wybrano: {{ selectedLeadIds.length }} / 50
          </span>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || selectedLeadIds.length === 0"
            @click="selectedLeadIds = []; clearPreview()"
          >
            Wyczyść wybór
          </button>
          <button
            v-if="selectedSegment.type === 'dynamic' && selectedLeadIds.length > 0"
            type="button"
            class="button secondary"
            :disabled="busy || selectedLeadIds.length > 50"
            @click="createSnapshot"
          >
            Zapisz migawkę zaznaczonych
          </button>
          <input
            v-if="selectedSegment.type === 'dynamic' && selectedLeadIds.length > 0"
            v-model="snapshotName"
            aria-label="Nazwa migawki"
            maxlength="80"
            placeholder="Nazwa migawki"
          >
        </div>

        <div class="segments-table-wrap">
          <table>
            <thead>
              <tr><th>Wybór</th><th>Lead</th><th>Etap</th><th>Właściciel</th><th>Wersja</th><th>Tagi</th></tr>
            </thead>
            <tbody>
              <tr
                v-for="lead in rows"
                :key="lead.id"
              >
                <td>
                  <input
                    type="checkbox"
                    :checked="selectedLeadIds.includes(lead.id)"
                    :disabled="busy || lead.archived || lead.anonymized || (!selectedLeadIds.includes(lead.id) && selectedLeadIds.length >= 50)"
                    :aria-label="'Wybierz ' + lead.first_name + ' ' + lead.last_name"
                    @change="toggleLead(lead.id, ($event.target as HTMLInputElement).checked)"
                  >
                </td>
                <td>
                  {{ lead.first_name }} {{ lead.last_name }}
                </td>
                <td>
                  {{ lead.status }}
                </td>
                <td>
                  {{ lead.assigned_membership_id ?? 'Nieprzypisany' }}
                </td>
                <td>v{{ lead.version }}<small v-if="lead.snapshot_version"> · migawka v{{ lead.snapshot_version }}</small></td>
                <td>
                  {{ lead.tags.map(tag => tag.label).join(', ') || '—' }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="segments-inline">
          <span>
            {{ total }} leadów · strona {{ page }} z {{ lastPage }}
          </span>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page <= 1"
            @click="page--; selectedLeadIds = []; loadLeads()"
          >
            Poprzednia
          </button>
          <button
            type="button"
            class="button ghost"
            :disabled="busy || page >= lastPage"
            @click="page++; selectedLeadIds = []; loadLeads()"
          >
            Następna
          </button>
        </div>

        <section
          v-if="selectedSegment.can_execute && actionOptions.length > 0"
          class="segments-actions"
          aria-label="Operacje zbiorcze"
        >
          <h3>
            {{ props.showOfficeBulkActions ? 'Bezpieczna operacja zbiorcza' : 'Operacje atomowe leadów' }}
          </h3>
          <p>
            {{ props.showOfficeBulkActions ? 'Wspólny panel biura obsługuje podgląd, potwierdzenie i trwałe partie dla leadów oraz kursantów. Tagi i notatki pozostają atomowe.' : 'Tagi i notatki pozostają atomowe. Operacje statusów, właścicieli i zadań wykonuje wspólny panel biura poniżej.' }}
          </p>
          <label>
            Operacja
            <select v-model="action">
              <option
                v-for="option in actionOptions"
                :key="option.value"
                :value="option.value"
              >
                {{ option.label }}
              </option>
            </select>
          </label>
          <label v-if="supportsOfficeBulk">
            Zakres operacji
            <select
              v-model="bulkSelectionMode"
              :disabled="busy"
            >
              <option value="selected">
                Zaznaczone leady na bieżącej stronie
              </option>
              <option value="all_segment">
                Cały segment — partie serwerowe po 50
              </option>
            </select>
          </label>
          <label v-if="action === 'assign_owner'">
            Nowy właściciel
            <select v-model="actionAssignee">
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
          <template v-if="action === 'create_task'">
            <label>
              Tytuł zadania
              <input
                v-model="taskTitle"
                maxlength="160"
              >
            </label>
            <label>
              Termin follow-up (czas OSK)
              <input
                v-model="taskDueAt"
                type="datetime-local"
              >
            </label>
            <label>
              Przypisz zadanie
              <select v-model="taskAssignee">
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
          </template>
          <label v-if="action === 'add_tag'">
            Tag
            <input
              v-model="tagLabel"
              maxlength="40"
            >
          </label>
          <label v-if="action === 'remove_tag'">
            Tag do usunięcia
            <select v-model="removeTagId">
              <option value="">Wybierz tag przypisany do zaznaczonych leadów</option>
              <option
                v-for="tag in availableTags"
                :key="tag.id"
                :value="tag.id"
              >
                {{ tag.label }}
              </option>
            </select>
          </label>
          <label v-if="action === 'append_note'">
            Notatka do dopisania
            <textarea
              v-model="noteBody"
              maxlength="5000"
              rows="3"
            />
          </label>
          <label v-if="action === 'transition_stage'">
            Nowy etap
            <select v-model="targetStatus">
              <option value="new">Nowy</option>
              <option value="contacted">Kontakt</option>
              <option value="qualified">Zakwalifikowany</option>
              <option value="offer_sent">Oferta wysłana</option>
              <option value="lost">Utracony</option>
              <option value="withdrawn">Wycofany</option>
            </select>
          </label>
          <button
            type="button"
            class="button primary"
            :disabled="busy || officeOutcomeUnknown || !actionOptions.some(option => option.value === action) || (bulkSelectionMode === 'selected' && (selectedLeadIds.length === 0 || selectedLeadIds.length > 50)) || (action === 'assign_owner' && !actionAssignee) || (action === 'create_task' && (!taskTitle.trim() || !taskDueAt))"
            @click="prepareAction"
          >
            Przygotuj podgląd operacji
          </button>

          <div
            v-if="preview"
            class="segments-preview"
            aria-live="polite"
          >
            <h4>Podgląd: {{ preview.count }} leadów</h4>
            <p v-if="officeMode && bulkSelectionMode === 'all_segment'">
              Cały segment został zapisany w podglądzie. Serwer wykona go w partiach do 50 rekordów; lista poniżej pokazuje maksymalnie pierwsze 50 pozycji.
            </p>
            <p
              v-if="!preview.can_execute"
              role="alert"
            >
              {{ preview.blocked.length }} rekordów jest niekwalifikowanych. Zmień zaznaczenie i przygotuj nowy podgląd.
            </p>
            <ul>
              <li
                v-for="item in preview.items"
                :key="item.id"
              >
                {{ item.name ?? item.id }} · {{ item.status ?? 'brak dostępu' }} ·
                {{ item.eligible ? 'gotowy' : 'blokada: ' + item.reason }}
              </li>
            </ul>
            <div
              v-if="preview.can_execute && preview.preview_token"
              class="segments-confirm"
            >
              <label>
                <input
                  v-model="confirmed"
                  type="checkbox"
                >
                Potwierdzam operację dla dokładnie {{ preview.count }} leadów.
              </label>
              <button
                type="button"
                class="button primary"
                :disabled="busy || !confirmed"
                @click="executeAction"
              >
                {{ officeOutcomeUnknown ? 'Sprawdź ten sam wynik ponownie' : officeMode ? 'Potwierdź i wykonaj' : 'Potwierdź i wykonaj atomowo' }}
              </button>
              <small>Podgląd wygasa za {{ preview.expires_in_seconds }} sekund. Zmiana wersji lub kryteriów unieważni zapis.</small>
            </div>
          </div>
        </section>
        <p v-else>
          Operacje zbiorcze są niedostępne dla tej roli lub właściciela segmentu.
        </p>
      </div>
      <p v-else-if="!loading">
        Wybierz segment albo utwórz nowy.
      </p>
    </div>
  </section>
</template>

<style scoped>
.crm-segments {
  display: grid;
  gap: 1rem;
}
.segments-header, .segments-detail > header, .segments-inline {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: .65rem;
}
.segments-create, .segments-actions, .segments-preview {
  display: grid;
  gap: .7rem;
  padding: .8rem;
  border: 1px solid var(--border, #d7dce2);
  border-radius: .6rem;
}
.segments-create label, .segments-actions label {
  display: grid;
  gap: .25rem;
}
.segments-filters {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
  gap: .65rem;
}
.segments-layout {
  display: grid;
  grid-template-columns: minmax(13rem, 1fr) minmax(0, 3fr);
  gap: 1rem;
}
.segments-list, .segments-detail {
  min-width: 0;
}
.segments-list {
  display: grid;
  align-content: start;
  gap: .5rem;
}
.segment-choice {
  display: grid;
  gap: .2rem;
  text-align: left;
  padding: .65rem;
  border: 1px solid var(--border, #d7dce2);
  border-radius: .5rem;
  background: transparent;
  color: inherit;
}
.segment-choice[aria-pressed="true"] {
  outline: 2px solid currentColor;
}
.segment-choice span, .segment-choice small {
  font-size: .85rem;
}
.segments-detail {
  display: grid;
  gap: .8rem;
}
.segments-table-wrap {
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
}
th, td {
  padding: .45rem;
  text-align: left;
  border-bottom: 1px solid var(--border, #d7dce2);
}
td small {
  display: block;
}
.segments-confirm {
  display: grid;
  gap: .65rem;
}
@media (max-width: 760px) {
  .segments-layout {
    grid-template-columns: 1fr;
  }
}
</style>
