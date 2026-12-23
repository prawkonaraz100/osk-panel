<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { localMinute, zonedInstant } from './warsawTime'
import { ApiError, api } from '../ResourcesCore/api'

type Student = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Entry = {
  id: string
  student_id: string
  first_name: string
  last_name: string
  preferred_from: string | null
  preferred_until: string | null
  preferred_instructor_id: string | null
  preferred_vehicle_id: string | null
  offer_expires_at: string | null
  status: 'waiting' | 'offered' | 'accepted' | 'rejected' | 'expired' | 'fulfilled' | 'cancelled'
  position: number
  note: string | null
  assigned_slot_id: string | null
  cancelled_lesson_offer_id: string | null
  cancelled_lesson_offer_expires_at: string | null
}
type Slot = { id: string; starts_at: string; ends_at: string; version: number; instructor_id: string | null }

const props = defineProps<{ organizationTimezone: string }>()
const authorized = ref(true)
const entries = ref<Entry[]>([])
const students = ref<Student[]>([])
const slots = ref<Slot[]>([])
const loading = ref(false)
const saving = ref(false)
const suggestionsLoading = ref(false)
const error = ref('')
const notice = ref('')
const selectedEntry = ref<string | null>(null)
const selectedSlot = ref('')
const studentId = ref('')
const preferredFrom = ref('')
const preferredUntil = ref('')
const preferredInstructorId = ref('')
const preferredVehicleId = ref('')
const consentGiven = ref(false)
const consentEvidenceType = ref('signed_form')
const consentEvidenceReference = ref('')
const offerTtlMinutes = ref(120)
const note = ref('')
const editingId = ref<string | null>(null)

onMounted(async () => {
  await Promise.all([loadStudents(), loadEntries(), loadSettings()])
})

async function loadStudents(): Promise<void> {
  try {
    const result = await api<{ data: Student[] }>('/api/v1/students?per_page=100')
    students.value = result.data.data.filter((student) => !student.archived_at)
  } catch {
    // The list remains usable for existing entries; the form reports a missing reference.
  }
}

async function loadSettings(): Promise<void> {
  try {
    const result = await api<{ offer_ttl_minutes: number }>('/api/v1/calendar/waitlist/settings')
    offerTtlMinutes.value = result.data.offer_ttl_minutes
  } catch {
    // The default remains 120 minutes if the settings projection is unavailable.
  }
}

async function saveSettings(): Promise<void> {
  if (saving.value || offerTtlMinutes.value < 15 || offerTtlMinutes.value > 1440) return
  saving.value = true
  error.value = ''
  try {
    await api('/api/v1/calendar/waitlist/settings', {
      method: 'PUT',
      body: JSON.stringify({ offer_ttl_minutes: offerTtlMinutes.value }),
    })
    notice.value = 'Zapisano czas ważności ofert.'
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się zapisać ustawień kolejki.'
  } finally {
    saving.value = false
  }
}

async function loadEntries(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const result = await api<{ data: Entry[] }>('/api/v1/calendar/waitlist')
    entries.value = result.data.data
  } catch (caught) {
    if (caught instanceof ApiError && caught.status === 403) {
      authorized.value = false
      return
    }
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się pobrać kolejki.'
  } finally {
    loading.value = false
  }
}

function resetForm(): void {
  editingId.value = null
  studentId.value = ''
  preferredFrom.value = ''
  preferredUntil.value = ''
  preferredInstructorId.value = ''
  preferredVehicleId.value = ''
  consentGiven.value = false
  consentEvidenceReference.value = ''
  note.value = ''
}

function editEntry(entry: Entry): void {
  editingId.value = entry.id
  studentId.value = entry.student_id
  preferredFrom.value = toLocalInput(entry.preferred_from)
  preferredUntil.value = toLocalInput(entry.preferred_until)
  preferredInstructorId.value = entry.preferred_instructor_id ?? ''
  preferredVehicleId.value = entry.preferred_vehicle_id ?? ''
  note.value = entry.note ?? ''
}

async function saveEntry(): Promise<void> {
  if (!studentId.value || saving.value) return
  if (!editingId.value && (!consentGiven.value || !consentEvidenceReference.value.trim())) {
    error.value = 'Przed dodaniem wpisu potwierdź zgodę kandydata i podaj identyfikator dowodu.'
    return
  }
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const payload = {
      student_id: studentId.value,
      preferred_from: preferredFrom.value ? zonedInstant(preferredFrom.value, props.organizationTimezone) : null,
      preferred_until: preferredUntil.value ? zonedInstant(preferredUntil.value, props.organizationTimezone) : null,
      preferred_instructor_id: preferredInstructorId.value || null,
      preferred_vehicle_id: preferredVehicleId.value || null,
      ...(editingId.value ? {} : {
        consent_given: true,
        consent_evidence_type: consentEvidenceType.value,
        consent_evidence_reference: consentEvidenceReference.value.trim(),
        consent_text_version: 'waitlist-v1',
        consented_at: new Date().toISOString(),
      }),
      note: note.value.trim() || null,
    }
    if ((preferredFrom.value && !payload.preferred_from) || (preferredUntil.value && !payload.preferred_until)) {
      error.value = 'Wybierz jednoznaczną godzinę w strefie czasowej szkoły.'
      return
    }
    await api(editingId.value ? `/api/v1/calendar/waitlist/${editingId.value}` : '/api/v1/calendar/waitlist', {
      method: editingId.value ? 'PUT' : 'POST',
      idempotent: !editingId.value,
      body: JSON.stringify(payload),
    })
    notice.value = editingId.value ? 'Zgłoszenie zostało zaktualizowane.' : 'Dodano kursanta do kolejki.'
    resetForm()
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się zapisać zgłoszenia.'
  } finally {
    saving.value = false
  }
}

async function findSuggestions(entry: Entry): Promise<void> {
  selectedEntry.value = entry.id
  selectedSlot.value = ''
  await loadSuggestions(entry.id)
}

async function loadSuggestions(entryId: string): Promise<void> {
  suggestionsLoading.value = true
  slots.value = []
  error.value = ''
  notice.value = ''
  try {
    const result = await api<{ data: Slot[] }>(`/api/v1/calendar/waitlist/${entryId}/suggestions`)
    slots.value = result.data.data
    if (slots.value.length === 0) notice.value = 'Brak wolnych terminów pasujących do preferencji.'
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się znaleźć wolnych terminów.'
  } finally {
    suggestionsLoading.value = false
  }
}

async function propose(): Promise<void> {
  if (!selectedEntry.value || !selectedSlot.value || saving.value) return
  saving.value = true
  error.value = ''
  try {
    await api(`/api/v1/calendar/waitlist/${selectedEntry.value}/offer`, {
      method: 'POST',
      idempotent: true,
      body: JSON.stringify({ slot_id: selectedSlot.value }),
    })
    notice.value = 'Przedstawiono propozycję terminu. Rezerwacja nie została jeszcze utworzona.'
    selectedEntry.value = null
    slots.value = []
    selectedSlot.value = ''
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Termin nie jest już dostępny.'
  } finally {
    saving.value = false
  }
}

async function accept(entry: Entry): Promise<void> {
  if (saving.value || !window.confirm('Potwierdzić ofertę i utworzyć jazdę dla kursanta?')) return
  saving.value = true
  error.value = ''
  try {
    await api(entry.cancelled_lesson_offer_id
      ? `/api/v1/calendar/waitlist/cancelled-lesson-offers/${entry.cancelled_lesson_offer_id}/accept`
      : `/api/v1/calendar/waitlist/${entry.id}/accept`, {
      method: 'POST',
      idempotent: true,
    })
    notice.value = 'Propozycja została zaakceptowana, a jazda zaplanowana.'
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się zaakceptować propozycji. Sprawdź dostępność i uprawnienia.'
  } finally {
    saving.value = false
  }
}


async function rejectOffer(entry: Entry): Promise<void> {
  if (saving.value || !window.confirm('Odrzucić ofertę terminu?')) return
  saving.value = true
  error.value = ''
  try {
    await api(`/api/v1/calendar/waitlist/${entry.id}/reject`, { method: 'POST', idempotent: true })
    notice.value = 'Oferta została odrzucona, a zgłoszenie zamknięte.'
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się odrzucić oferty.'
  } finally {
    saving.value = false
  }
}

async function rejectCancelledOffer(entry: Entry): Promise<void> {
  if (!entry.cancelled_lesson_offer_id || saving.value || !window.confirm('Odrzucić ofertę zwolnionej jazdy?')) return
  saving.value = true
  error.value = ''
  try {
    const result = await api<{ status: 'rejected' | 'expired' }>(`/api/v1/calendar/waitlist/cancelled-lesson-offers/${entry.cancelled_lesson_offer_id}/reject`, {
      method: 'POST',
      idempotent: true,
    })
    notice.value = result.data.status === 'expired'
      ? 'Oferta wygasła. Zgłoszenie wróciło do kolejki.'
      : 'Oferta została odrzucona, a zgłoszenie zamknięte.'
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się odrzucić oferty.'
  } finally {
    saving.value = false
  }
}

async function cancel(entry: Entry): Promise<void> {
  if (saving.value || !window.confirm('Anulować zgłoszenie oczekujące?')) return
  saving.value = true
  error.value = ''
  try {
    await api(`/api/v1/calendar/waitlist/${entry.id}/close`, { method: 'POST', idempotent: true })
    notice.value = 'Zgłoszenie zostało anulowane.'
    await loadEntries()
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Nie udało się anulować zgłoszenia.'
  } finally {
    saving.value = false
  }
}

function toLocalInput(value: string | null): string {
  if (!value) return ''
  return localMinute(value, props.organizationTimezone)
}

function formatDate(value: string | null): string {
  if (!value) return 'Dowolny termin'
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(value))
}

function statusLabel(status: Entry['status']): string {
  return ({ waiting: 'Oczekuje', offered: 'Propozycja', accepted: 'Zaakceptowano', rejected: 'Odrzucono', expired: 'Wygasła', fulfilled: 'Zrealizowano', cancelled: 'Anulowano' })[status]
}
</script>

<template>
  <section
    v-if="authorized"
    class="waitlist-panel"
    aria-labelledby="calendar-waitlist-title"
    data-testid="calendar-waitlist"
  >
    <header class="waitlist-header">
      <div>
        <span class="waitlist-kicker">
          Obsługa biura
        </span>
        <h2 id="calendar-waitlist-title">
          Kolejka oczekujących
        </h2>
        <p>
          FIFO · propozycja terminu nie tworzy rezerwacji bez potwierdzenia biura.
        </p>
        <div class="waitlist-settings">
          <label for="waitlist-offer-ttl">
            Ważność ręcznej oferty (min, 15–1440)
          </label>
          <input
            id="waitlist-offer-ttl"
            v-model.number="offerTtlMinutes"
            type="number"
            min="15"
            max="1440"
            :disabled="saving"
          >
          <button
            class="waitlist-button"
            type="button"
            :disabled="saving || offerTtlMinutes < 15 || offerTtlMinutes > 1440"
            @click="saveSettings"
          >
            Zapisz TTL
          </button>
        </div>
      </div>
      <button
        class="waitlist-button"
        type="button"
        :disabled="loading"
        @click="loadEntries"
      >
        Odśwież
      </button>
    </header>

    <p
      v-if="error"
      class="waitlist-error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      class="waitlist-notice"
      role="status"
    >
      {{ notice }}
    </p>

    <form
      class="waitlist-form"
      @submit.prevent="saveEntry"
    >
      <label>
        Kursant
        <select
          v-model="studentId"
          required
          :disabled="saving || students.length === 0"
        >
          <option value="">
            Wybierz kursanta
          </option>
          <option
            v-for="student in students"
            :key="student.id"
            :value="student.id"
          >
            {{ student.first_name }} {{ student.last_name }}
          </option>
        </select>
      </label>
      <label>
        Preferowany termin od
        <input
          v-model="preferredFrom"
          type="datetime-local"
          :disabled="saving"
        >
      </label>
      <label>
        Preferowany termin do
        <input
          v-model="preferredUntil"
          type="datetime-local"
          :disabled="saving"
        >
      </label>
      <label>
        Preferowany instruktor — UUID (opcjonalnie)
        <input
          v-model="preferredInstructorId"
          type="text"
          :disabled="saving"
          placeholder="UUID instruktora"
        >
      </label>
      <label>
        Preferowany pojazd — UUID (opcjonalnie)
        <input
          v-model="preferredVehicleId"
          type="text"
          :disabled="saving"
          placeholder="UUID pojazdu"
        >
      </label>
      <template v-if="!editingId">
        <label class="waitlist-consent">
          <input
            v-model="consentGiven"
            type="checkbox"
            :disabled="saving"
          >
          Kandydat wyraził zgodę na wpisanie do kolejki
        </label>
        <label>
          Rodzaj dowodu zgody
          <select
            v-model="consentEvidenceType"
            :disabled="saving"
          >
            <option value="signed_form">Podpisany formularz</option>
            <option value="paper_form">Formularz papierowy</option>
            <option value="recorded_verbal">Zgoda ustna z odnotowaniem</option>
            <option value="other">Inny dowód</option>
          </select>
        </label>
        <label>
          Identyfikator dowodu zgody
          <input
            v-model="consentEvidenceReference"
            type="text"
            maxlength="255"
            required
            :disabled="saving"
            placeholder="np. numer dokumentu / wpisu"
          >
        </label>
      </template>
      <label class="waitlist-note">
        Notatka
        <input
          v-model="note"
          type="text"
          maxlength="1000"
          :disabled="saving"
          placeholder="Opcjonalna informacja dla biura"
        >
      </label>
      <div class="waitlist-form-actions">
        <button
          class="waitlist-button primary"
          type="submit"
          :disabled="saving || !studentId"
        >
          {{ editingId ? 'Zapisz zmiany' : 'Dodaj do kolejki' }}
        </button>
        <button
          v-if="editingId"
          class="waitlist-button"
          type="button"
          :disabled="saving"
          @click="resetForm"
        >
          Anuluj edycję
        </button>
      </div>
    </form>

    <div
      v-if="loading"
      class="waitlist-state"
      role="status"
    >
      Ładowanie kolejki…
    </div>
    <div
      v-else-if="entries.length === 0"
      class="waitlist-state"
    >
      Kolejka jest pusta.
    </div>
    <ol
      v-else
      class="waitlist-list"
    >
      <li
        v-for="entry in entries"
        :key="entry.id"
        class="waitlist-entry"
      >
        <div class="waitlist-entry-main">
          <strong>
            {{ entry.position }}. {{ entry.first_name }} {{ entry.last_name }}
          </strong>
          <span
            class="waitlist-status"
            :class="'status-' + entry.status"
          >
            {{ entry.cancelled_lesson_offer_id ? 'Oferta zwolnionej jazdy' : statusLabel(entry.status) }}
          </span>
          <small>
            {{ formatDate(entry.preferred_from) }} – {{ formatDate(entry.preferred_until) }}
          </small>
          <small v-if="entry.offer_expires_at || entry.cancelled_lesson_offer_expires_at">
            Oferta wygasa: {{ formatDate(entry.offer_expires_at ?? entry.cancelled_lesson_offer_expires_at) }}
          </small>
          <small v-if="entry.note">
            {{ entry.note }}
          </small>
        </div>
        <div class="waitlist-entry-actions">
          <button
            v-if="entry.status === 'waiting' && !entry.cancelled_lesson_offer_id"
            class="waitlist-button"
            type="button"
            :disabled="saving"
            @click="editEntry(entry)"
          >
            Edytuj
          </button>
          <button
            v-if="entry.status === 'waiting'"
            class="waitlist-button"
            type="button"
            :disabled="saving"
            @click="findSuggestions(entry)"
          >
            Znajdź termin
          </button>
          <button
            v-if="entry.cancelled_lesson_offer_id"
            class="waitlist-button primary"
            type="button"
            :disabled="saving"
            @click="accept(entry)"
          >
            Akceptuj zwolnioną jazdę
          </button>
          <button
            v-if="entry.cancelled_lesson_offer_id"
            class="waitlist-button danger"
            type="button"
            :disabled="saving"
            @click="rejectCancelledOffer(entry)"
          >
            Odrzuć ofertę
          </button>
          <button
            v-if="entry.status === 'offered'"
            class="waitlist-button danger"
            type="button"
            :disabled="saving"
            @click="rejectOffer(entry)"
          >
            Odrzuć ofertę
          </button>
          <button
            v-if="entry.status === 'offered'"
            class="waitlist-button primary"
            type="button"
            :disabled="saving"
            @click="accept(entry)"
          >
            Akceptuj i zarezerwuj
          </button>
          <button
            v-if="['waiting', 'offered'].includes(entry.status) && !entry.cancelled_lesson_offer_id"
            class="waitlist-button danger"
            type="button"
            :disabled="saving"
            @click="cancel(entry)"
          >
            Anuluj
          </button>
        </div>
      </li>
    </ol>

    <section
      v-if="selectedEntry"
      class="waitlist-suggestions"
      aria-label="Dostępne terminy"
    >
      <h3>
        Wolne terminy dla wybranego kursanta
      </h3>
      <p
        v-if="suggestionsLoading"
        role="status"
      >
        Wyszukiwanie wolnych terminów…
      </p>
      <p v-else-if="slots.length === 0">
        Nie znaleziono pasujących terminów. Możesz ponowić wyszukiwanie.
      </p>
      <button
        v-if="slots.length === 0"
        class="waitlist-button"
        type="button"
        :disabled="saving || suggestionsLoading"
        @click="loadSuggestions(selectedEntry)"
      >
        Ponów wyszukiwanie
      </button>
      <label
        v-for="slot in slots"
        :key="slot.id"
        class="waitlist-slot"
      >
        <input
          v-model="selectedSlot"
          type="radio"
          name="waitlist-slot"
          :value="slot.id"
        >
        <span>
          {{ formatDate(slot.starts_at) }} – {{ formatDate(slot.ends_at) }}
        </span>
      </label>
      <div class="waitlist-form-actions">
        <button
          class="waitlist-button primary"
          type="button"
          :disabled="saving || !selectedSlot"
          @click="propose"
        >
          Przedstaw propozycję
        </button>
        <button
          class="waitlist-button"
          type="button"
          :disabled="saving"
          @click="selectedEntry = null; slots = []; selectedSlot = ''"
        >
          Zamknij
        </button>
      </div>
    </section>
  </section>
</template>

<style scoped>
.waitlist-panel{margin:0 0 18px;padding:18px;border:1px solid #e5e7eb;border-radius:16px;background:#fff;box-shadow:0 8px 28px rgb(15 23 42 / 5%)}
.waitlist-header{display:flex;justify-content:space-between;align-items:flex-start;gap:12px}
.waitlist-header h2{margin:0;font-size:20px}
.waitlist-header p{margin:5px 0 0;color:#6b7280;font-size:12px}
.waitlist-kicker{color:#8a6a11;font-size:11px;font-weight:800;letter-spacing:.08em;text-transform:uppercase}
.waitlist-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin:16px 0;padding:14px;border:1px solid #eef0f2;border-radius:12px;background:#fafafa}
.waitlist-form label{display:grid;gap:5px;color:#4b5563;font-size:12px;font-weight:700}
.waitlist-form input,.waitlist-form select{min-width:0;min-height:40px;padding:7px 9px;border:1px solid #dfe2e6;border-radius:8px;background:#fff;color:#1f2937;font:inherit}
.waitlist-note{grid-column:span 2}
.waitlist-form-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:end}
.waitlist-button{min-height:38px;padding:7px 11px;border:1px solid #d1d5db;border-radius:8px;background:#fff;color:#374151;font:inherit;font-size:12px;font-weight:700;cursor:pointer}
.waitlist-button.primary{border-color:#efc54f;background:#efc54f;color:#2b2515}
.waitlist-button.danger{border-color:#fecaca;color:#991b1b}
.waitlist-button:disabled{opacity:.55;cursor:wait}
.waitlist-list{display:grid;gap:8px;margin:0;padding:0;list-style:none}
.waitlist-entry{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:12px;border:1px solid #eef0f2;border-radius:10px}
.waitlist-entry-main{display:grid;gap:4px;min-width:0}
.waitlist-entry-main small{color:#6b7280;overflow-wrap:anywhere}
.waitlist-status{width:max-content;padding:3px 7px;border-radius:999px;background:#f3f4f6;color:#4b5563;font-size:11px}
.status-offered{background:#fff7df;color:#785b0a}
.status-fulfilled{background:#ecfdf3;color:#166534}
.status-cancelled{background:#fef2f2;color:#991b1b}
.waitlist-entry-actions{display:flex;flex-wrap:wrap;gap:6px;justify-content:flex-end}
.waitlist-suggestions{margin-top:14px;padding:14px;border:1px solid #e5e7eb;border-radius:10px}
.waitlist-suggestions h3{margin:0 0 8px;font-size:15px}
.waitlist-slot{display:flex;align-items:center;gap:9px;min-height:38px}
.waitlist-state{padding:18px;color:#6b7280;text-align:center}
.waitlist-error,.waitlist-notice{margin:10px 0;padding:10px 12px;border-radius:8px;font-size:12px}
.waitlist-error{background:#fff1f1;color:#9b2c2c}
.waitlist-notice{background:#f5f5ef;color:#50622a}
@media(max-width:760px){.waitlist-form{grid-template-columns:1fr}.waitlist-note{grid-column:auto}.waitlist-entry{align-items:flex-start;flex-direction:column}.waitlist-entry-actions{justify-content:flex-start}}
</style>
