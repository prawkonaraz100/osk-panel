<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type RequestItem = {
  id: string
  course_enrollment_id: string
  slot_id: string
  publication_id: string
  slot_version: number
  status: 'pending' | 'approved' | 'rejected' | 'withdrawn' | 'conflict'
  version: number
  decision_reason: string | null
  starts_at: string | null
  ends_at: string | null
  created_at: string
  decided_at: string | null
  history?: { sequence: number; from_status: string | null; to_status: string; version_before: number | null; version_after: number; actor_kind: 'learner' | 'organization_membership'; reason: string | null; occurred_at: string }[]
}
type QueueCounts = { pending: number; approved: number; rejected: number; withdrawn: number; conflict: number; total: number }
type QueueResponse = { items: RequestItem[]; counts: QueueCounts }

const props = defineProps<{ organizationTimezone: string }>()
const items = ref<RequestItem[]>([])
const counts = ref<QueueCounts>({ pending: 0, approved: 0, rejected: 0, withdrawn: 0, conflict: 0, total: 0 })
const statusFilter = ref<'pending' | 'approved' | 'rejected' | 'withdrawn' | 'conflict' | 'all'>('pending')
const loading = ref(false)
const savingId = ref('')
const error = ref('')
const stale = ref(false)
const visible = ref(true)
const conflictMessage = ref('')
const pendingDecision = ref<{ id: string; decision: 'approve' | 'reject'; version: number; key: string; reason: string } | null>(null)
const dateFormat = computed(() => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.organizationTimezone }))

function describe(caught: unknown): string {
  if (caught instanceof ApiError && caught.status === 403) return 'Brak jawnego uprawnienia do rozpatrywania wniosków.'
  if (caught instanceof ApiError && [409, 412, 428].includes(caught.status)) return 'Wniosek lub termin zmienił się. Odśwież kolejkę przed kolejną decyzją.'
  if (caught instanceof ApiError && caught.status === 404) return 'Funkcja jest wyłączona dla tej szkoły lub wniosek nie jest dostępny.'
  return 'Nie udało się pobrać lub zapisać danych. Spróbuj ponownie.'
}

function queuePath(): string {
  return '/api/v1/calendar/learner-booking-requests?status=' + encodeURIComponent(statusFilter.value)
}

async function load(): Promise<void> {
  if (loading.value || savingId.value) return
  loading.value = true
  error.value = ''
  stale.value = false
  try {
    const { data } = await api<QueueResponse>(queuePath(), { cache: 'no-store' })
    items.value = data.items
    counts.value = data.counts
    visible.value = true
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [403, 404].includes(caught.status)) {
      visible.value = false
      return
    }
    error.value = describe(caught)
  } finally {
    loading.value = false
  }
}

async function decide(item: RequestItem, decision: 'approve' | 'reject'): Promise<void> {
  if (loading.value || savingId.value || item.status !== 'pending') return
  if (decision === 'approve' && !window.confirm('Zatwierdzić wniosek i zarezerwować wskazany termin? Serwer ponownie sprawdzi dostępność wszystkich zasobów.')) return
  let operation = pendingDecision.value
  if (!operation || operation.id !== item.id || operation.decision !== decision || operation.version !== item.version) {
    const reason = decision === 'reject' ? window.prompt('Powód odrzucenia wniosku (wymagany):')?.trim() ?? '' : ''
    if (decision === 'reject' && !reason) return
    operation = { id: item.id, decision, version: item.version, key: crypto.randomUUID(), reason }
    pendingDecision.value = operation
  }
  savingId.value = item.id
  error.value = ''
  stale.value = false
  conflictMessage.value = ''
  try {
    const { data } = await api<RequestItem>('/api/v1/calendar/learner-booking-requests/' + encodeURIComponent(item.id) + '/' + decision, {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.version + '"', 'Idempotency-Key': operation.key },
      ...(decision === 'reject' ? { body: JSON.stringify({ reason: operation.reason }) } : {}),
    })
    pendingDecision.value = null
    if (data.status === 'conflict') {
      conflictMessage.value = 'Termin zmienił się przed akceptacją. Wniosek oznaczono jako konflikt; kursant musi wybrać nowy termin.'
    }
    await loadAfterDecision()
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [409, 412, 422, 428].includes(caught.status)) {
      stale.value = true
      pendingDecision.value = null
    }
    error.value = describe(caught)
  } finally {
    savingId.value = ''
  }
}

async function loadAfterDecision(): Promise<void> {
  const { data } = await api<QueueResponse>(queuePath(), { cache: 'no-store' })
  items.value = data.items
  counts.value = data.counts
}

onMounted(() => { void load() })
</script>

<template>
  <section
    v-if="visible"
    class="learner-request-panel"
    data-testid="office-booking-request-panel"
    aria-labelledby="learner-request-heading"
  >
    <header>
      <div>
        <h2 id="learner-request-heading">
          Wnioski kursantów o jazdy
        </h2>
        <p>
          Wnioski oczekujące na decyzję biura. Sam wniosek nie blokuje terminu.
        </p>
      </div>
      <div class="queue-controls">
        <label>
          Status wniosków
          <select
            v-model="statusFilter"
            :disabled="loading || !!savingId"
            @change="load"
          >
            <option value="pending">Oczekujące ({{ counts.pending }})</option>
            <option value="approved">Zatwierdzone ({{ counts.approved }})</option>
            <option value="rejected">Odrzucone ({{ counts.rejected }})</option>
            <option value="withdrawn">Wycofane ({{ counts.withdrawn }})</option>
            <option value="conflict">Konflikty ({{ counts.conflict }})</option>
            <option value="all">Wszystkie ({{ counts.total }})</option>
          </select>
        </label>
        <button
          type="button"
          :disabled="loading || !!savingId"
          @click="load"
        >
          Odśwież kolejkę
        </button>
      </div>
    </header>
    <p
      v-if="loading"
      role="status"
    >
      Wczytywanie wniosków…
    </p>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="conflictMessage"
      role="alert"
    >
      {{ conflictMessage }}
    </p>
    <p
      v-if="stale"
      role="status"
    >
      Dane są nieaktualne. Odśwież kolejkę przed kolejną decyzją.
    </p>
    <p v-if="!loading && !error && !items.length">
      Brak wniosków dla wybranego statusu.
    </p>
    <article
      v-for="item in items"
      :key="item.id"
      :data-testid="'office-booking-request-' + item.id"
    >
      <strong>Termin: {{ item.starts_at ? dateFormat.format(new Date(item.starts_at)) : 'Termin niedostępny' }}</strong>
      <small>
        Status: {{ item.status }} · Wersja: {{ item.version }} · Zgłoszono: {{ dateFormat.format(new Date(item.created_at)) }}
        <template v-if="item.decided_at">
          · Decyzja: {{ dateFormat.format(new Date(item.decided_at)) }}
        </template>
      </small>
      <p
        v-if="item.decision_reason"
        class="decision-reason"
      >
        Powód decyzji: {{ item.decision_reason }}
      </p>
      <details
        v-if="item.history?.length"
        class="request-history"
      >
        <summary>Historia wniosku ({{ item.history.length }})</summary>
        <ol>
          <li
            v-for="entry in item.history"
            :key="entry.sequence"
          >
            <strong>{{ entry.from_status ?? 'Utworzono' }} → {{ entry.to_status }}</strong>
            <span>{{ dateFormat.format(new Date(entry.occurred_at)) }} · {{ entry.actor_kind === 'learner' ? 'Kursant' : 'Biuro OSK' }} · wersja {{ entry.version_after }}</span>
            <span v-if="entry.reason">Powód: {{ entry.reason }}</span>
          </li>
        </ol>
      </details>
      <p
        v-if="item.status === 'conflict'"
        role="alert"
      >
        Termin nieaktualny — wymagane ponowne zgłoszenie.
      </p>
      <div class="actions">
        <button
          type="button"
          :disabled="loading || !!savingId"
          @click="decide(item, 'approve')"
        >
          {{ savingId === item.id ? 'Zapisywanie…' : 'Zatwierdź i zarezerwuj' }}
        </button>
        <button
          type="button"
          :disabled="loading || !!savingId"
          @click="decide(item, 'reject')"
        >
          Odrzuć
        </button>
      </div>
    </article>
  </section>
</template>

<style scoped>
.learner-request-panel { margin: 16px 0; padding: 16px; border: 1px solid #dfe3e8; border-radius: 6px; background: white; }
.learner-request-panel header, .learner-request-panel .actions, .learner-request-panel .queue-controls { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.learner-request-panel .queue-controls label { display: grid; gap: 5px; font-size: 13px; font-weight: 600; }
.learner-request-panel select { min-height: 40px; padding: 8px 10px; border: 1px solid #dfe3e8; border-radius: 6px; background: #fff; }
.learner-request-panel .request-history { padding: 8px 10px; border: 1px solid #e5e7eb; border-radius: 6px; }
.learner-request-panel .request-history ol { margin: 8px 0 0; padding-left: 22px; display: grid; gap: 8px; }
.learner-request-panel .request-history li { display: grid; gap: 3px; }
.learner-request-panel .request-history span, .learner-request-panel .decision-reason { font-size: 13px; color: #4b5563; }
.learner-request-panel article { padding: 12px 0; border-top: 1px solid #dfe3e8; display: grid; gap: 8px; }
.learner-request-panel button { min-height: 40px; padding: 8px 12px; }
</style>
