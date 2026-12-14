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
}

const props = defineProps<{ organizationTimezone: string }>()
const items = ref<RequestItem[]>([])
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

async function load(): Promise<void> {
  if (loading.value || savingId.value) return
  loading.value = true
  error.value = ''
  stale.value = false
  try {
    const { data } = await api<{ items: RequestItem[] }>('/api/v1/calendar/learner-booking-requests?status=pending', { cache: 'no-store' })
    items.value = data.items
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
  const { data } = await api<{ items: RequestItem[] }>('/api/v1/calendar/learner-booking-requests?status=pending', { cache: 'no-store' })
  items.value = data.items
}

onMounted(() => { void load() })
</script>

<template>
  <section
    v-if="visible"
    class="learner-request-panel"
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
      <button
        type="button"
        :disabled="loading || !!savingId"
        @click="load"
      >
        Odśwież kolejkę
      </button>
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
      Brak wniosków oczekujących na decyzję.
    </p>
    <article
      v-for="item in items"
      :key="item.id"
      :data-testid="'office-booking-request-' + item.id"
    >
      <strong>Termin: {{ item.starts_at ? dateFormat.value.format(new Date(item.starts_at)) : 'Termin niedostępny' }}</strong>
      <small>Wersja wniosku: {{ item.version }} · Zgłoszono: {{ dateFormat.format(new Date(item.created_at)) }}</small>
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
.learner-request-panel header, .learner-request-panel .actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.learner-request-panel article { padding: 12px 0; border-top: 1px solid #dfe3e8; display: grid; gap: 8px; }
.learner-request-panel button { min-height: 40px; padding: 8px 12px; }
</style>
