<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { zonedInstant } from './warsawTime'

type Resource = { id: string; first_name?: string; last_name?: string; make?: string; model?: string; registration_number?: string; name?: string; archived_at?: string | null }
type Series = { id: string; student_name: string | null; driving_category_code: string | null; course_enrollment_id: string; weeks: number; timezone: string; local_start_time: string; duration_minutes: number; status: string; version: number; occurrence_count: number; planned_future_count: number }
type Occurrence = { training_session_id: string; occurrence_date: string; starts_at: string; ends_at: string; instructor_id: string; vehicle_id: string | null; location_id: string | null; status: string; version: number; editable: boolean; immutable_reason: string | null }
type Detail = Series & { occurrences: Occurrence[] }
type Draft = { starts_at: string; ends_at: string; instructor_id: string; vehicle_id: string; location_id: string }
type PreviewRow = { training_session_id: string; current_version: number; expected_version: number; eligible: boolean; conflicts: Array<{ resource: string; starts_at?: string; ends_at?: string }>; document_checks: { blocked: boolean; blockers: Array<{ message: string }>; warnings: Array<{ message: string }> }; reason: string | null; before: Record<string, unknown>; after?: Record<string, unknown> }
type Preview = { series_id: string; series_version: number; operation: 'reschedule' | 'cancel'; requested_count: number; eligible_count: number; blocked_count: number; can_confirm: boolean; results: PreviewRow[] }
type Props = { instructors: Resource[]; vehicles: Resource[]; locations: Resource[]; organizationTimezone: string }
const props = defineProps<Props>()
const emit = defineEmits<{ updated: [] }>()
const open = ref(false)
const series = ref<Series[]>([])
const detail = ref<Detail | null>(null)
const selectedSeriesId = ref('')
const selectedIds = ref<string[]>([])
const drafts = ref<Record<string, Draft>>({})
const operation = ref<'reschedule' | 'cancel'>('reschedule')
const reason = ref('')
const preview = ref<Preview | null>(null)
const previewSignature = ref('')
const resultRows = ref<Array<{ training_session_id: string; status: string; version: number; reason?: string }>>([])
const listBusy = ref(false)
const detailBusy = ref(false)
const previewBusy = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const selected = computed(() => (detail.value?.occurrences ?? []).filter(item => selectedIds.value.includes(item.training_session_id)))
const canConfirm = computed(() => !!preview.value?.can_confirm && previewSignature.value === signature())

function localInput(value: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: props.organizationTimezone, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(value))
  const get = (type: string) => parts.find(part => part.type === type)?.value ?? ''
  return get('year') + '-' + get('month') + '-' + get('day') + 'T' + get('hour') + ':' + get('minute')
}
function localInstant(value: string): string | null {
  return value ? zonedInstant(value, props.organizationTimezone) : null
}
function draftFor(item: Occurrence): Draft {
  return drafts.value[item.training_session_id] ?? {
    starts_at: localInput(item.starts_at), ends_at: localInput(item.ends_at),
    instructor_id: item.instructor_id, vehicle_id: item.vehicle_id ?? '', location_id: item.location_id ?? '',
  }
}
function dateTimeLabel(value: unknown): string {
  return typeof value === 'string' ? localInput(value).replace('T', ' ') : '—'
}
function instructorLabel(value: unknown): string {
  if (typeof value !== 'string') return '—'
  const item = props.instructors.find(resource => resource.id === value)
  return item ? (item.first_name + ' ' + item.last_name).trim() : value.slice(0, 8)
}
function vehicleLabel(value: unknown): string {
  if (typeof value !== 'string') return 'Bez pojazdu'
  const item = props.vehicles.find(resource => resource.id === value)
  return item ? [item.registration_number, item.make, item.model].filter(Boolean).join(' ') : value.slice(0, 8)
}
function locationLabel(value: unknown): string {
  if (typeof value !== 'string') return 'Bez lokalizacji'
  const item = props.locations.find(resource => resource.id === value)
  return item?.name ?? value.slice(0, 8)
}
function signature(): string {
  return JSON.stringify([operation.value, reason.value, selectedIds.value.slice().sort(), selected.value.map(item => {
    const draft = draftFor(item)
    return [item.training_session_id, item.version, draft.starts_at, draft.ends_at, draft.instructor_id, draft.vehicle_id, draft.location_id]
  })])
}
function invalidatePreview(): void {
  preview.value = null
  previewSignature.value = ''
  resultRows.value = []
}
function openManager(): void {
  open.value = true
  void loadSeries()
}
async function loadSeries(): Promise<void> {
  listBusy.value = true
  error.value = ''
  try {
    const response = await api<Series[]>('/api/v1/calendar/driving-lesson-series')
    series.value = response.data
    if (selectedSeriesId.value && !series.value.some(item => item.id === selectedSeriesId.value)) selectedSeriesId.value = ''
  } catch (cause) {
    error.value = cause instanceof ApiError ? cause.message : 'Nie udało się pobrać serii jazd.'
  } finally {
    listBusy.value = false
  }
}
async function loadDetail(id: string): Promise<void> {
  selectedSeriesId.value = id
  detail.value = null
  selectedIds.value = []
  drafts.value = {}
  invalidatePreview()
  if (!id) return
  detailBusy.value = true
  error.value = ''
  try {
    const response = await api<Detail>('/api/v1/calendar/driving-lesson-series/' + encodeURIComponent(id))
    detail.value = response.data
    const next: Record<string, Draft> = {}
    for (const item of response.data.occurrences) {
      next[item.training_session_id] = {
        starts_at: localInput(item.starts_at), ends_at: localInput(item.ends_at),
        instructor_id: item.instructor_id, vehicle_id: item.vehicle_id ?? '', location_id: item.location_id ?? '',
      }
    }
    drafts.value = next
  } catch (cause) {
    error.value = cause instanceof ApiError ? cause.message : 'Nie udało się pobrać wystąpień serii.'
  } finally {
    detailBusy.value = false
  }
}
function updateDraft(id: string, field: keyof Draft, value: string): void {
  drafts.value = { ...drafts.value, [id]: { ...drafts.value[id], [field]: value } }
  invalidatePreview()
}
function buildUpdates(): Array<Record<string, unknown>> {
  return selected.value.map(item => {
    const draft = draftFor(item)
    if (operation.value === 'cancel') return { training_session_id: item.training_session_id, version: item.version }
    const startsAt = localInstant(draft.starts_at)
    const endsAt = localInstant(draft.ends_at)
    if (!startsAt || !endsAt) throw new Error('Nie można rozpoznać lokalnej godziny wystąpienia.')
    return {
      training_session_id: item.training_session_id, version: item.version, starts_at: startsAt, ends_at: endsAt,
      instructor_id: draft.instructor_id, vehicle_id: draft.vehicle_id || null, location_id: draft.location_id || null,
    }
  })
}
async function previewChanges(): Promise<void> {
  if (!detail.value || selected.value.length === 0 || previewBusy.value || saving.value) return
  error.value = ''
  notice.value = ''
  invalidatePreview()
  if (operation.value === 'cancel' && !reason.value.trim()) {
    error.value = 'Podaj powód anulowania wybranych terminów.'
    return
  }
  previewBusy.value = true
  try {
    const updates = buildUpdates()
    const response = await api<Preview>('/api/v1/calendar/driving-lesson-series/' + detail.value.id + '/changes/preview', {
      method: 'POST', body: JSON.stringify({ operation: operation.value, reason: reason.value || undefined, updates }),
    })
    preview.value = response.data
    previewSignature.value = signature()
    notice.value = response.data.can_confirm
      ? 'Podgląd aktualny. Zapis nadal ponownie sprawdzi wszystkie wersje i konflikty.'
      : 'Co najmniej jedno wystąpienie jest zablokowane. Cała operacja pozostaje niezapisana.'
  } catch (cause) {
    error.value = cause instanceof ApiError ? cause.message : cause instanceof Error ? cause.message : 'Nie udało się przygotować podglądu.'
  } finally {
    previewBusy.value = false
  }
}
async function confirmChanges(): Promise<void> {
  if (!detail.value || !preview.value || !canConfirm.value || saving.value) return
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const seriesId = detail.value.id
    const updates = buildUpdates()
    const path = operation.value === 'reschedule'
      ? '/api/v1/calendar/driving-lesson-series/' + seriesId + '/changes'
      : '/api/v1/calendar/driving-lesson-series/' + seriesId + '/cancellations'
    const body = operation.value === 'reschedule'
      ? { expected_series_version: preview.value.series_version, updates }
      : { expected_series_version: preview.value.series_version, reason: reason.value.trim(), updates }
    const response = await api<{ updated?: Array<{ id: string; status: string; version: number }>; cancelled?: Array<{ id: string; status: string; version: number }>; series_version: number }>(path, {
      method: 'POST', idempotent: true, body: JSON.stringify(body),
    })
    const items = response.data.updated ?? response.data.cancelled ?? []
    resultRows.value = items.map(item => ({ training_session_id: item.id, status: item.status, version: item.version }))
    notice.value = operation.value === 'reschedule'
      ? 'Zmieniono ' + items.length + ' wystąpień serii.'
      : 'Anulowano ' + items.length + ' wystąpień serii.'
    preview.value = null
    previewSignature.value = ''
    selectedIds.value = []
    await loadDetail(seriesId)
    await loadSeries()
    resultRows.value = items.map(item => ({ training_session_id: item.id, status: item.status, version: item.version }))
    emit('updated')
  } catch (cause) {
    const message = cause instanceof ApiError ? cause.message : 'Operacja nie została wykonana. Odśwież serię i przygotuj nowy podgląd.'
    const conflictResults = cause instanceof ApiError ? cause.payload.results : undefined
    const seriesId = detail.value?.id
    invalidatePreview()
    if (seriesId) await loadDetail(seriesId)
    if (conflictResults?.length) {
      resultRows.value = conflictResults.map((item) => ({
        training_session_id: item.training_session_id,
        status: item.eligible ? 'Gotowe' : 'Konflikt',
        version: item.current_version,
        reason: item.message ?? item.reason,
      }))
    }
    error.value = message
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="recurring-series-manager">
    <button
      type="button"
      class="button secondary"
      data-testid="open-recurring-series-manager"
      @click="openManager"
    >
      Zarządzaj seriami jazd
    </button>
    <div
      v-if="open"
      class="series-manager-backdrop"
      role="presentation"
    >
      <section
        class="series-manager-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="series-manager-title"
        data-testid="recurring-series-manager"
      >
        <header class="series-manager-header">
          <div>
            <h2 id="series-manager-title">
              Zarządzanie seriami jazd
            </h2>
            <p>
              Zmiany dotyczą wyłącznie przyszłych, zaplanowanych wystąpień bez zapisanej obecności.
            </p>
          </div>
          <button
            type="button"
            aria-label="Zamknij zarządzanie seriami"
            :disabled="saving || previewBusy"
            @click="open = false"
          >
            ×
          </button>
        </header>
        <p
          v-if="listBusy"
          role="status"
        >
          Ładowanie serii…
        </p>
        <p
          v-else-if="series.length === 0"
          class="series-manager-empty"
        >
          Brak zapisanych serii jazd.
        </p>
        <label
          v-else
          class="series-manager-picker"
        >
          Wybierz serię
          <select
            :value="selectedSeriesId"
            @change="loadDetail(($event.target as HTMLSelectElement).value)"
          >
            <option value="">
              Wybierz serię
            </option>
            <option
              v-for="item in series"
              :key="item.id"
              :value="item.id"
            >
              {{ item.student_name ?? item.id.slice(0, 8) }} · kat. {{ item.driving_category_code ?? '—' }} · {{ item.occurrence_count }} terminów · {{ item.planned_future_count }} przyszłych do zmiany
            </option>
          </select>
        </label>
        <p
          v-if="detailBusy"
          role="status"
        >
          Ładowanie wystąpień…
        </p>
        <template v-if="detail">
          <div class="series-manager-meta">
            <span>{{ detail.weeks }} tyg.</span>
            <span>{{ detail.duration_minutes }} min</span>
            <span>{{ detail.timezone }}</span>
            <span>Wersja {{ detail.version }}</span>
          </div>
          <div class="series-manager-operations">
            <label>
              Operacja
              <select
                v-model="operation"
                :disabled="saving || previewBusy"
                @change="invalidatePreview"
              >
                <option value="reschedule">
                  Zmień harmonogram
                </option>
                <option value="cancel">
                  Anuluj wybrane terminy
                </option>
              </select>
            </label>
            <label
              v-if="operation === 'cancel'"
              class="series-manager-reason"
            >
              Powód anulowania
              <textarea
                v-model="reason"
                maxlength="1000"
                rows="2"
                placeholder="Wymagany powód"
                @input="invalidatePreview"
              />
            </label>
          </div>
          <div class="series-manager-occurrences">
            <article
              v-for="item in detail.occurrences"
              :key="item.training_session_id"
              class="series-manager-occurrence"
              :data-testid="'series-manager-occurrence-' + item.training_session_id"
            >
              <label class="series-manager-select">
                <input
                  v-model="selectedIds"
                  type="checkbox"
                  :data-testid="'series-manager-select-' + item.training_session_id"
                  :value="item.training_session_id"
                  :disabled="!item.editable || saving || previewBusy"
                  @change="invalidatePreview"
                >
                <span>
                  <strong>{{ item.occurrence_date }}</strong> · {{ item.status }} · v{{ item.version }}
                </span>
              </label>
              <p
                v-if="!item.editable"
                class="series-manager-immutable"
              >
                Historia bez zmian: {{ item.immutable_reason }}
              </p>
              <div
                v-else
                class="series-manager-draft"
              >
                <label>
                  Od
                  <input
                    :value="draftFor(item).starts_at"
                    type="datetime-local"
                    :disabled="operation === 'cancel' || saving || previewBusy"
                    @input="updateDraft(item.training_session_id, 'starts_at', ($event.target as HTMLInputElement).value)"
                  >
                </label>
                <label>
                  Do
                  <input
                    :value="draftFor(item).ends_at"
                    type="datetime-local"
                    :disabled="operation === 'cancel' || saving || previewBusy"
                    @input="updateDraft(item.training_session_id, 'ends_at', ($event.target as HTMLInputElement).value)"
                  >
                </label>
                <label>
                  Instruktor
                  <select
                    :value="draftFor(item).instructor_id"
                    :disabled="operation === 'cancel' || saving || previewBusy"
                    @change="updateDraft(item.training_session_id, 'instructor_id', ($event.target as HTMLSelectElement).value)"
                  >
                    <option
                      v-for="resource in props.instructors.filter(value => !value.archived_at)"
                      :key="resource.id"
                      :value="resource.id"
                    >
                      {{ resource.first_name }} {{ resource.last_name }}
                    </option>
                  </select>
                </label>
                <label>
                  Pojazd
                  <select
                    :value="draftFor(item).vehicle_id"
                    :disabled="operation === 'cancel' || saving || previewBusy"
                    @change="updateDraft(item.training_session_id, 'vehicle_id', ($event.target as HTMLSelectElement).value)"
                  >
                    <option value="">
                      Bez pojazdu
                    </option>
                    <option
                      v-for="resource in props.vehicles.filter(value => !value.archived_at)"
                      :key="resource.id"
                      :value="resource.id"
                    >
                      {{ resource.registration_number }} · {{ resource.make }} {{ resource.model }}
                    </option>
                  </select>
                </label>
                <label>
                  Lokalizacja
                  <select
                    :value="draftFor(item).location_id"
                    :disabled="operation === 'cancel' || saving || previewBusy"
                    @change="updateDraft(item.training_session_id, 'location_id', ($event.target as HTMLSelectElement).value)"
                  >
                    <option value="">
                      Bez zapisanej lokalizacji
                    </option>
                    <option
                      v-for="resource in props.locations.filter(value => !value.archived_at)"
                      :key="resource.id"
                      :value="resource.id"
                    >
                      {{ resource.name }}
                    </option>
                  </select>
                </label>
              </div>
            </article>
          </div>
          <div
            v-if="preview"
            class="series-manager-preview"
            data-testid="recurring-series-change-preview"
          >
            <h3>
              Podgląd przed zapisem
            </h3>
            <p>
              {{ preview.eligible_count }} możliwych · {{ preview.blocked_count }} zablokowanych · {{ preview.requested_count }} wybranych
            </p>
            <article
              v-for="row in preview.results"
              :key="row.training_session_id"
              class="series-manager-preview-row"
            >
              <strong>{{ row.training_session_id.slice(0, 8) }}</strong>
              <span>{{ row.eligible ? 'Gotowe' : (row.reason ?? 'Konflikt') }}</span>
              <div
                v-if="preview.operation === 'reschedule' && row.after"
                class="series-manager-diff"
              >
                <p><strong>Termin:</strong> {{ dateTimeLabel(row.before.starts_at) }}–{{ dateTimeLabel(row.before.ends_at) }} → {{ dateTimeLabel(row.after.starts_at) }}–{{ dateTimeLabel(row.after.ends_at) }}</p>
                <p><strong>Instruktor:</strong> {{ instructorLabel(row.before.instructor_id) }} → {{ instructorLabel(row.after.instructor_id) }}</p>
                <p><strong>Pojazd:</strong> {{ vehicleLabel(row.before.vehicle_id) }} → {{ vehicleLabel(row.after.vehicle_id) }}</p>
                <p><strong>Lokalizacja:</strong> {{ locationLabel(row.before.location_id) }} → {{ locationLabel(row.after.location_id) }}</p>
              </div>
              <div
                v-else-if="preview.operation === 'cancel'"
                class="series-manager-diff"
              >
                <p><strong>Status:</strong> {{ row.before.status }} → cancelled</p>
                <p><strong>Powód:</strong> {{ reason }}</p>
              </div>
              <ul v-if="row.conflicts.length || row.document_checks.blockers.length">
                <li
                  v-for="(conflict, index) in row.conflicts"
                  :key="index"
                >
                  {{ conflict.resource }} · {{ conflict.starts_at }}–{{ conflict.ends_at }}
                </li>
                <li
                  v-for="(blocker, index) in row.document_checks.blockers"
                  :key="'doc-' + index"
                >
                  {{ blocker.message }}
                </li>
              </ul>
              <ul v-if="row.document_checks.warnings.length">
                <li
                  v-for="(warning, index) in row.document_checks.warnings"
                  :key="'warn-' + index"
                >
                  Ostrzeżenie: {{ warning.message }}
                </li>
              </ul>
            </article>
          </div>
          <div
            v-if="resultRows.length"
            class="series-manager-results"
            role="status"
            data-testid="recurring-series-change-results"
          >
            <h3>
              Wynik wykonania
            </h3>
            <p
              v-for="item in resultRows"
              :key="item.training_session_id"
            >
              {{ item.training_session_id.slice(0, 8) }} · {{ item.reason ?? item.status }} · v{{ item.version }}
            </p>
          </div>
        </template>
        <p
          v-if="error"
          class="series-manager-error"
          role="alert"
        >
          {{ error }}
        </p>
        <p
          v-if="notice"
          class="series-manager-notice"
          role="status"
        >
          {{ notice }}
        </p>
        <footer>
          <button
            type="button"
            class="button secondary"
            :disabled="!detail || selected.length === 0 || previewBusy || saving"
            @click="previewChanges"
          >
            {{ previewBusy ? 'Sprawdzanie…' : 'Sprawdź wybrane terminy' }}
          </button>
          <button
            type="button"
            class="button"
            data-testid="confirm-recurring-series-change"
            :disabled="!canConfirm || saving || previewBusy"
            @click="confirmChanges"
          >
            {{ saving ? 'Zapisywanie…' : 'Potwierdź i wykonaj' }}
          </button>
          <button
            type="button"
            class="button secondary"
            :disabled="saving || previewBusy"
            @click="open = false"
          >
            Zamknij
          </button>
        </footer>
      </section>
    </div>
  </section>
</template>

<style scoped>
.recurring-series-manager { display: inline-flex; }
.series-manager-backdrop { position: fixed; inset: 0; z-index: 90; display: grid; place-items: center; padding: 1rem; background: rgb(15 23 42 / 48%); }
.series-manager-dialog { width: min(1040px, 100%); max-height: min(92vh, 980px); overflow: auto; padding: 1.25rem; border: 1px solid var(--border, #cbd5e1); border-radius: 14px; background: var(--surface, #fff); color: var(--text, #172033); box-shadow: 0 18px 60px rgb(15 23 42 / 24%); }
.series-manager-header, .series-manager-dialog footer { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
.series-manager-header h2 { margin: 0; }
.series-manager-header p { margin: .35rem 0 1rem; color: var(--muted, #64748b); }
.series-manager-meta, .series-manager-operations { display: flex; flex-wrap: wrap; gap: .75rem; margin: .8rem 0; }
.series-manager-meta span { padding: .3rem .55rem; border-radius: 6px; background: var(--surface-muted, #f1f5f9); }
.series-manager-picker, .series-manager-operations label, .series-manager-draft label { display: grid; gap: .3rem; min-width: 10rem; }
.series-manager-reason { flex: 1; }
.series-manager-occurrences { display: grid; gap: .6rem; }
.series-manager-occurrence { padding: .75rem; border: 1px solid var(--border, #cbd5e1); border-radius: 9px; }
.series-manager-select { display: flex; gap: .55rem; align-items: center; }
.series-manager-immutable, .series-manager-empty { color: var(--muted, #64748b); }
.series-manager-draft { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .6rem; margin-top: .65rem; }
.series-manager-preview, .series-manager-results { margin-top: 1rem; padding: .8rem; border: 1px solid var(--border, #cbd5e1); border-radius: 9px; }
.series-manager-preview h3, .series-manager-results h3 { margin: 0 0 .45rem; }
.series-manager-preview-row { display: grid; grid-template-columns: 7rem 1fr; gap: .4rem; padding: .45rem 0; border-top: 1px solid var(--border, #e2e8f0); }
.series-manager-diff { grid-column: 1 / -1; display: grid; gap: .2rem; padding: .35rem .5rem; border-left: 3px solid var(--border, #94a3b8); background: var(--surface-muted, #f8fafc); }
.series-manager-diff p { margin: 0; overflow-wrap: anywhere; }
.series-manager-error { color: #b42318; }
.series-manager-notice { color: var(--muted, #475569); }
.series-manager-dialog input, .series-manager-dialog select, .series-manager-dialog textarea { min-width: 0; max-width: 100%; }
@media (max-width: 760px) {
  .series-manager-backdrop { padding: .35rem; align-items: end; }
  .series-manager-dialog { max-height: 96vh; padding: .85rem; border-radius: 12px 12px 0 0; }
  .series-manager-draft { grid-template-columns: 1fr 1fr; }
  .series-manager-dialog footer { flex-wrap: wrap; }
  .series-manager-dialog footer button { flex: 1 1 100%; min-height: 44px; }
}
</style>
