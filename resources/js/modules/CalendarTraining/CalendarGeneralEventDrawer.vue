<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type GeneralEvent = {
  id: string
  source_kind: 'calendar_event'
  source_id: string
  course_enrollment_id: null
  event_type: 'general_event'
  name: string | null
  starts_at: string
  ends_at: string
  student_id: string | null
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  custom_meeting_place: string | null
  status: 'scheduled' | 'completed' | 'cancelled'
  version: number
}
type Resource = { id: string; first_name?: string; last_name?: string; make?: string; model?: string; registration_number?: string; name?: string; street_and_number?: string; archived_at?: string | null }
const props = defineProps<{
  eventId: string
  organizationTimezone: string
  students: Resource[]
  staff: Resource[]
  vehicles: Resource[]
  locations: Resource[]
}>()
const emit = defineEmits<{ close: []; edit: [event: GeneralEvent]; changed: [] }>()
const event = ref<GeneralEvent | null>(null)
const etag = ref('')
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const path = '/api/v1/calendar/events/' + encodeURIComponent(props.eventId)
const studentName = computed(() => props.students.find(item => item.id === event.value?.student_id))
const instructorName = computed(() => props.staff.find(item => item.id === event.value?.instructor_id))
const vehicleName = computed(() => props.vehicles.find(item => item.id === event.value?.vehicle_id))
const locationName = computed(() => props.locations.find(item => item.id === event.value?.location_id))

function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', {
    dateStyle: 'full', timeStyle: 'short', timeZone: props.organizationTimezone,
  }).format(new Date(value))
}
function statusLabel(status: GeneralEvent['status']): string {
  return status === 'scheduled' ? 'Zaplanowane' : status === 'completed' ? 'Zakończone' : 'Odwołane'
}
function describe(caught: unknown): string {
  if (caught instanceof ApiError) {
    if (caught.status === 401) return 'Sesja wygasła. Zaloguj się ponownie, aby kontynuować.'
    if (caught.status === 403 || caught.status === 404) return 'Wydarzenie jest niedostępne lub nie masz uprawnienia do tej operacji.'
    if (caught.status === 409 || caught.status === 412 || caught.status === 428) return 'Wydarzenie zmieniło się od czasu otwarcia. Odśwież szczegóły przed kolejną próbą.'
    return Object.values(caught.fields).flat()[0] ?? caught.message
  }
  return 'Nie udało się odczytać lub zapisać wydarzenia. Spróbuj ponownie.'
}
async function load(): Promise<void> {
  if (loading.value || busy.value) return
  loading.value = true
  error.value = ''
  try {
    const result = await api<GeneralEvent>(path, { cache: 'no-store' })
    event.value = result.data
    etag.value = result.etag
  } catch (caught: unknown) {
    error.value = describe(caught)
  } finally {
    loading.value = false
  }
}
async function finish(action: 'complete' | 'cancel'): Promise<void> {
  const current = event.value
  if (!current || busy.value || loading.value || current.status !== 'scheduled' || !etag.value) return
  let reason: string | null = null
  if (action === 'complete') {
    if (!window.confirm('Oznaczyć wydarzenie jako zakończone? Zasoby zostaną zwolnione, a historia zachowana.')) return
  } else {
    reason = window.prompt('Powód odwołania (opcjonalnie):')?.trim() ?? ''
    if (!window.confirm('Odwołać to wydarzenie? Zasoby zostaną zwolnione, a historia zachowana.')) return
  }
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api<GeneralEvent>(path + '/' + action, {
      method: 'POST',
      headers: { 'If-Match': etag.value, 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify(action === 'cancel' ? { reason } : {}),
    })
    event.value = result.data
    etag.value = result.etag
    notice.value = action === 'complete' ? 'Wydarzenie oznaczono jako zakończone.' : 'Wydarzenie zostało odwołane.'
    emit('changed')
  } catch (caught: unknown) {
    error.value = describe(caught)
    if (caught instanceof ApiError && [409, 412, 428].includes(caught.status)) etag.value = ''
  } finally {
    busy.value = false
  }
}
function edit(): void {
  if (!event.value || busy.value || event.value.status !== 'scheduled') return
  emit('edit', event.value)
}
onMounted(() => { void load() })
</script>

<template>
  <div
    class="calendar-general-event-backdrop"
    @click.self="emit('close')"
  >
    <section
      class="calendar-general-event-drawer"
      role="dialog"
      aria-modal="true"
      aria-labelledby="calendar-general-event-title"
      tabindex="-1"
      data-testid="calendar-general-event-detail"
    >
      <header>
        <div>
          <span>Kalendarz · Wydarzenie</span>
          <h2 id="calendar-general-event-title">
            {{ event?.name || 'Wydarzenie' }}
          </h2>
        </div>
        <button
          type="button"
          aria-label="Zamknij"
          @click="emit('close')"
        >
          ×
        </button>
      </header>
      <p
        v-if="loading"
        role="status"
      >
        Wczytywanie szczegółów wydarzenia…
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
      <button
        v-if="error"
        type="button"
        :disabled="loading || busy"
        @click="load"
      >
        Ponów odczyt szczegółów
      </button>
      <template v-if="event">
        <dl>
          <div>
            <dt>Termin</dt>
            <dd>
              {{ dateTime(event.starts_at) }} – {{ dateTime(event.ends_at) }}
            </dd>
          </div>
          <div>
            <dt>Status</dt>
            <dd>{{ statusLabel(event.status) }}</dd>
          </div>
          <div v-if="event.student_id">
            <dt>Kursant</dt>
            <dd>
              {{ studentName ? studentName.first_name + ' ' + studentName.last_name : 'Przypisany kursant' }}
            </dd>
          </div>
          <div v-if="event.instructor_id">
            <dt>Instruktor</dt>
            <dd>
              {{ instructorName ? instructorName.first_name + ' ' + instructorName.last_name : 'Przypisany instruktor' }}
            </dd>
          </div>
          <div v-if="event.vehicle_id">
            <dt>Pojazd</dt>
            <dd>
              {{ vehicleName ? vehicleName.make + ' ' + vehicleName.model + ' · ' + vehicleName.registration_number : 'Przypisany pojazd' }}
            </dd>
          </div>
          <div v-if="event.location_id">
            <dt>Miejsce spotkania</dt>
            <dd>
              {{ locationName ? locationName.name + ' · ' + locationName.street_and_number : 'Zapisana lokalizacja' }}
            </dd>
          </div>
          <div v-else-if="event.custom_meeting_place">
            <dt>Miejsce spotkania</dt>
            <dd>{{ event.custom_meeting_place }}</dd>
          </div>
          <div>
            <dt>Wersja</dt>
            <dd>{{ event.version }}</dd>
          </div>
        </dl>
        <div class="actions">
          <button
            type="button"
            :disabled="busy || loading"
            @click="load"
          >
            Odśwież szczegóły
          </button>
          <template v-if="event.status === 'scheduled'">
            <button
              type="button"
              :disabled="busy || loading"
              @click="edit"
            >
              Edytuj
            </button>
            <button
              type="button"
              :disabled="busy || loading"
              @click="finish('complete')"
            >
              Oznacz jako zakończone
            </button>
            <button
              type="button"
              :disabled="busy || loading"
              @click="finish('cancel')"
            >
              Odwołaj wydarzenie
            </button>
          </template>
        </div>
      </template>
    </section>
  </div>
</template>
        </div>
      </template>
    </section>
  </div>
</template>

<style scoped>
.calendar-general-event-backdrop{position:fixed;inset:0;z-index:90;display:flex;justify-content:flex-end;background:#11182766}
.calendar-general-event-drawer{width:min(520px,100%);height:100%;overflow:auto;background:white;padding:22px;box-shadow:-12px 0 32px #0002;display:grid;align-content:start;gap:18px;color:#172033}
.calendar-general-event-drawer header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px}
.calendar-general-event-drawer h2{margin:4px 0;font-size:22px;overflow-wrap:anywhere}
.calendar-general-event-drawer dl{display:grid;gap:12px;margin:0}
.calendar-general-event-drawer dl div{display:grid;gap:3px}
.calendar-general-event-drawer dt{font-size:12px;color:#667085}
.calendar-general-event-drawer dd{margin:0;overflow-wrap:anywhere}
.calendar-general-event-drawer .actions{display:flex;flex-wrap:wrap;gap:8px}
.calendar-general-event-drawer button{min-height:40px;padding:8px 12px;border:1px solid #cbd5e1;border-radius:6px;background:white;color:#172033}
.calendar-general-event-drawer button:disabled{opacity:.55}
</style>
