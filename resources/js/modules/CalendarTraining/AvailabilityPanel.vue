<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'
import { localMinute, zonedInstant } from './warsawTime'
import LearnerPublicationPanel from './LearnerPublicationPanel.vue'
import WeeklyTemplateEditor from './WeeklyTemplateEditor.vue'
import InstructorAbsenceEditor from './InstructorAbsenceEditor.vue'
import ResourceAvailabilityComparePanel from './ResourceAvailabilityComparePanel.vue'

type Slot = {
  id: string
  instructor_id: string | null
  vehicle_id: string | null
  location_id: string | null
  starts_at: string
  ends_at: string
  status: string
  booked_student_id: string | null
  training_session_id: string | null
  version: number
}
type Person = { id: string; first_name: string; last_name: string; archived_at: string | null }
type Staff = Person & { staff_type_codes: string[] }
type Vehicle = { id: string; make: string; model: string; registration_number: string; archived_at: string | null }
type Location = { id: string; name: string; archived_at: string | null }
type DrivingCategory = { id: string; code: string; label: string; active: boolean }
type BulkPublicationPreview = { slot_id: string; slot_version: number; driving_category_id: string; starts_at: string; ends_at: string }
type Course = { id: string; driving_category_code: string; training_type: string; started_at: string; cancelled_at: string | null; training_stage: string }
type Page<T> = { data: T[]; meta: { last_page: number } }
type SlotForm = { instructor_id: string; vehicle_id: string; location_id: string; starts_at: string; ends_at: string }

const props = defineProps<{
  initialMonth: string
  organizationTimezone: string
  initialInstructorId?: string | null
  initialSection?: 'weekly' | 'absence' | null
}>()
const emit = defineEmits<{ close: []; changed: [] }>()
const root = '/api/v1/availability-slots'
const month = ref(props.initialMonth)
const slots = ref<Slot[]>([])
const instructors = ref<Staff[]>([])
const students = ref<Person[]>([])
const vehicles = ref<Vehicle[]>([])
const locations = ref<Location[]>([])
const drivingCategories = ref<DrivingCategory[]>([])
const selectedPublicationIds = ref<string[]>([])
const publicationCategoryId = ref('')
const bulkPublicationPreview = ref<BulkPublicationPreview[] | null>(null)
const bulkPublicationPreviewKey = ref('')
const bulkPublicationBusy = ref(false)
const bulkPublicationError = ref('')
const bulkPublicationNotice = ref('')
const selected = ref<Slot | null>(null)
const mode = ref<'create' | 'edit' | 'detail' | ''>('')
const form = ref<SlotForm>(emptyForm())
const repeatWeeks = ref(1)
const studentId = ref('')
const courseId = ref('')
const courses = ref<Course[]>([])
const title = ref('')
const reason = ref('')
const loading = ref(false)
const referencesLoading = ref(true)
const coursesLoading = ref(false)
const slotBusy = ref(false)
const publicationBusy = ref(false)
const templateOpen = ref(props.initialSection === 'weekly')
const templateBusy = ref(false)
const absenceOpen = ref(props.initialSection === 'absence')
const absenceBusy = ref(false)
const busy = computed(() => slotBusy.value || publicationBusy.value || templateBusy.value || absenceBusy.value || bulkPublicationBusy.value)
const learnerBookingEnabled = document.querySelector<HTMLMetaElement>('meta[name="learner-booking-enabled"]')?.content === 'true'
const blocked = ref(false)
const error = ref('')
const notice = ref('')
const referenceError = ref('')
const courseError = ref('')
const studentFilter = ref('')
const statusFilter = ref('all')
const instructorFilter = ref('')
const vehicleFilter = ref('')
const locationFilter = ref('')
const dateFilter = ref('')
function monthEnd(value: string): string {
  const [year, monthNumber] = value.split('-').map(Number)
  return value + '-' + String(new Date(year, monthNumber, 0).getDate()).padStart(2, '0')
}
const rangeFrom = ref(month.value + '-01')
const rangeTo = ref(monthEnd(month.value))
const durationFilter = ref('all')
const searchBaseQueryKey = computed(() => [rangeFrom.value, rangeTo.value, studentFilter.value].join('|'))
const loadedBaseQuery = ref('')
const loadedResourceFilters = ref({ instructor: '', vehicle: '', location: '' })
const current = computed(() => {
  const hasServerResourceFilters = Object.values(loadedResourceFilters.value).some(Boolean)
  const resourceFiltersMatch = !hasServerResourceFilters
    || (loadedResourceFilters.value.instructor === instructorFilter.value
      && loadedResourceFilters.value.vehicle === vehicleFilter.value
      && loadedResourceFilters.value.location === locationFilter.value)

  return loadedBaseQuery.value === searchBaseQueryKey.value
    && resourceFiltersMatch && !loading.value && !blocked.value
})
function slotDateKey(value: string): string {
  return new Intl.DateTimeFormat('sv-SE', {
    timeZone: props.organizationTimezone, year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(value))
}
const visibleSlots = computed(() => slots.value.filter(slot =>
  (statusFilter.value === 'all' || statusFilter.value === slotStatus(slot))
  && (!instructorFilter.value || instructorFilter.value === slot.instructor_id)
  && (!vehicleFilter.value || vehicleFilter.value === slot.vehicle_id)
  && (!locationFilter.value || locationFilter.value === slot.location_id)
  && (!dateFilter.value || dateFilter.value === slotDateKey(slot.starts_at))
  && (durationFilter.value === 'all' || Math.round((new Date(slot.ends_at).getTime() - new Date(slot.starts_at).getTime()) / 60000) === Number(durationFilter.value)),
))
const selectedPublicationSlots = computed(() => selectedPublicationIds.value
  .map(id => slots.value.find(slot => slot.id === id))
  .filter((slot): slot is Slot => slot !== undefined && slotStatus(slot) === 'available'))
const bulkPublicationSelectionKey = computed(() => JSON.stringify({
  category: publicationCategoryId.value,
  items: selectedPublicationSlots.value
    .map(slot => ({ slot_id: slot.id, slot_version: slot.version, driving_category_id: publicationCategoryId.value }))
    .sort((left, right) => left.slot_id.localeCompare(right.slot_id)),
}))
const canPublishBulk = computed(() => current.value && bulkPublicationPreview.value !== null
  && bulkPublicationPreviewKey.value !== ''
  && bulkPublicationPreviewKey.value === bulkPublicationSelectionKey.value
  && selectedPublicationSlots.value.length === bulkPublicationPreview.value.length
  && selectedPublicationSlots.value.length > 0)

function clearBulkPublication(): void {
  selectedPublicationIds.value = []
  bulkPublicationPreview.value = null
  bulkPublicationPreviewKey.value = ''
  bulkPublicationError.value = ''
  bulkPublicationNotice.value = ''
}

async function previewBulkPublication(): Promise<void> {
  const selectedSlots = selectedPublicationSlots.value
  if (!learnerBookingEnabled || !current.value || busy.value || selectedSlots.length < 1 || selectedSlots.length > 25
    || selectedSlots.length !== selectedPublicationIds.value.length || !publicationCategoryId.value) return
  bulkPublicationBusy.value = true
  bulkPublicationError.value = ''
  bulkPublicationNotice.value = ''
  bulkPublicationPreview.value = null
  bulkPublicationPreviewKey.value = ''
  const items = selectedSlots.map(slot => ({
    slot_id: slot.id,
    slot_version: slot.version,
    driving_category_id: publicationCategoryId.value,
  }))
  try {
    const { data } = await api<{ count: number; items: BulkPublicationPreview[] }>(
      root + '/learner-publications/preview-bulk',
      { method: 'POST', body: JSON.stringify({ items }) },
    )
    if (data.count !== items.length || data.items.length !== items.length) {
      throw new Error('Niepełny wynik podglądu publikacji.')
    }
    bulkPublicationPreview.value = data.items
    bulkPublicationPreviewKey.value = bulkPublicationSelectionKey.value
    bulkPublicationNotice.value = 'Wszystkie wybrane terminy przeszły kontrolę. Zapis ponownie sprawdzi dostępność i wersje.'
  } catch (caught: unknown) {
    bulkPublicationError.value = caught instanceof ApiError
      ? Object.values(caught.fields).flat()[0] ?? caught.message
      : 'Nie udało się zweryfikować całego zestawu. Żaden termin nie został udostępniony.'
  } finally {
    bulkPublicationBusy.value = false
  }
}

async function publishBulk(): Promise<void> {
  const selectedSlots = selectedPublicationSlots.value
  if (!canPublishBulk.value || busy.value || selectedSlots.length !== selectedPublicationIds.value.length) return
  if (!window.confirm('Udostępnić kursantom wszystkie ' + selectedSlots.length + ' wybrane terminy? Zapis jest atomowy: błąd jednego terminu wycofa całą operację.')) return
  bulkPublicationBusy.value = true
  bulkPublicationError.value = ''
  bulkPublicationNotice.value = ''
  const items = selectedSlots.map(slot => ({
    slot_id: slot.id,
    slot_version: slot.version,
    driving_category_id: publicationCategoryId.value,
  }))
  try {
    const { data } = await api<{ count: number; publications: unknown[] }>(
      root + '/learner-publications/bulk',
      { method: 'POST', idempotent: true, body: JSON.stringify({ items }) },
    )
    if (data.count !== items.length || data.publications.length !== items.length) {
      throw new Error('Niepełny wynik publikacji zbiorczej.')
    }
    bulkPublicationBusy.value = false
    notice.value = 'Udostępniono kursantom ' + data.count + ' terminów.'
    clearBulkPublication()
    emit('changed')
    await refresh()
  } catch (caught: unknown) {
    bulkPublicationError.value = caught instanceof ApiError
      ? Object.values(caught.fields).flat()[0] ?? caught.message
      : 'Nie udało się potwierdzić publikacji. Odśwież terminy przed kolejną operacją.'
  } finally {
    bulkPublicationBusy.value = false
  }
}

const hasActiveFilters = computed(() => statusFilter.value !== 'all'
  || Boolean(studentFilter.value || instructorFilter.value || vehicleFilter.value || locationFilter.value || dateFilter.value)
  || durationFilter.value !== 'all' || rangeFrom.value !== month.value + '-01' || rangeTo.value !== monthEnd(month.value))
function resetFilters(): void {
  studentFilter.value = ''
  statusFilter.value = 'all'
  instructorFilter.value = ''
  vehicleFilter.value = ''
  locationFilter.value = ''
  dateFilter.value = ''
  durationFilter.value = 'all'
  rangeFrom.value = month.value + '-01'
  rangeTo.value = monthEnd(month.value)
  void refresh()
}
let courseRequest = 0

function emptyForm(): SlotForm {
  return { instructor_id: '', vehicle_id: '', location_id: '', starts_at: month.value + '-01T09:00', ends_at: month.value + '-01T10:00' }
}
function dateTime(value: string): string {
  return new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: props.organizationTimezone }).format(new Date(value))
}
function personLabel(person: Person): string {
  return person.first_name + ' ' + person.last_name
}
function personName(items: Person[], id: string | null): string {
  const match = items.find(item => item.id === id)
  return id ? (match ? personLabel(match) : 'Poza dostępną listą') : 'Nie przypisano'
}
function vehicleLabel(item: Vehicle): string {
  return item.make + ' ' + item.model + ' · ' + item.registration_number
}
function vehicleName(id: string | null): string {
  const match = vehicles.value.find(item => item.id === id)
  return id ? (match ? vehicleLabel(match) : 'Poza dostępną listą') : 'Bez pojazdu'
}
function locationName(id: string | null): string {
  return id ? (locations.value.find(item => item.id === id)?.name ?? 'Poza dostępną listą') : 'Bez lokalizacji'
}
function slotStatus(slot: Slot): string {
  return slot.training_session_id ? 'formalized' : slot.status
}
function label(slot: Slot): string {
  return ({ available: 'Wolny', booked: 'Zarezerwowany', cancelled: 'Anulowany', formalized: 'Przekazany do szkolenia' } as Record<string, string>)[slotStatus(slot)] ?? slot.status
}
function resetSelection(): void {
  if (busy.value) return
  ++courseRequest
  selected.value = null
  mode.value = ''
  studentId.value = ''
  courseId.value = ''
  courses.value = []
  coursesLoading.value = false
  title.value = ''
  reason.value = ''
  courseError.value = ''
}
async function allPages<T>(path: string): Promise<T[]> {
  const items: T[] = []
  let page = 1
  for (;;) {
    const { data } = await api<Page<T>>(path + '?per_page=100&page=' + page)
    items.push(...data.data)
    if (page >= data.meta.last_page) return items
    ++page
  }
}
async function loadReferences(): Promise<void> {
  referencesLoading.value = true
  const results = await Promise.allSettled([
    allPages<Staff>('/api/v1/staff'),
    allPages<Person>('/api/v1/students'),
    allPages<Vehicle>('/api/v1/vehicles'),
    api<Location[]>('/api/v1/locations'),
    api<DrivingCategory[]>('/api/v1/driving-categories'),
  ] as const)
  if (results[0].status === 'fulfilled') instructors.value = results[0].value.filter(item => item.staff_type_codes.includes('Instructor') && !item.archived_at)
  if (results[1].status === 'fulfilled') students.value = results[1].value.filter(item => !item.archived_at)
  if (results[2].status === 'fulfilled') vehicles.value = results[2].value.filter(item => !item.archived_at)
  if (results[3].status === 'fulfilled') locations.value = results[3].value.data.filter(item => !item.archived_at)
  if (results[4].status === 'fulfilled') drivingCategories.value = results[4].value.data.filter(item => item.active)
  referenceError.value = results.some(result => result.status === 'rejected') ? 'Nie wszystkie zasoby są dostępne w Twoim zakresie uprawnień. Nie wybieraj zastępczych zasobów.' : ''
  referencesLoading.value = false
}
async function refresh(): Promise<void> {
  if (loading.value || busy.value) return
  resetSelection()
  clearBulkPublication()
  error.value = ''
  slots.value = []
  blocked.value = true
  loading.value = true
  const requested = month.value
  const requestedBaseQuery = searchBaseQueryKey.value
  const requestedResourceFilters = {
    instructor: instructorFilter.value,
    vehicle: vehicleFilter.value,
    location: locationFilter.value,
  }
  try {
    if (!/^\d{4}-\d{2}$/.test(requested)
      || !/^\d{4}-\d{2}-\d{2}$/.test(rangeFrom.value)
      || !/^\d{4}-\d{2}-\d{2}$/.test(rangeTo.value)
      || rangeFrom.value > rangeTo.value) throw new Error('Niepoprawny zakres dat')
    const first = new Date(rangeFrom.value + 'T00:00:00Z')
    const last = new Date(rangeTo.value + 'T00:00:00Z')
    if (!Number.isFinite(first.getTime()) || !Number.isFinite(last.getTime())
      || first.toISOString().slice(0, 10) !== rangeFrom.value
      || last.toISOString().slice(0, 10) !== rangeTo.value) throw new Error('Niepoprawna data w zakresie wyszukiwania')
    if ((last.getTime() - first.getTime()) / 86400000 > 89) throw new Error('Zakres wyszukiwania nie może przekraczać 90 dni')
    last.setUTCDate(last.getUTCDate() + 1)
    const from = zonedInstant(rangeFrom.value + 'T00:00', props.organizationTimezone)
    const to = zonedInstant(last.toISOString().slice(0, 10) + 'T00:00', props.organizationTimezone)
    if (!from || !to) throw new Error('Niepoprawny zakres dat')
    const params = new URLSearchParams({ from, to })
    if (studentFilter.value) params.set('student_id', studentFilter.value)
    if (instructorFilter.value) params.set('staff_id', instructorFilter.value)
    if (vehicleFilter.value) params.set('vehicle_id', vehicleFilter.value)
    if (locationFilter.value) params.set('location_id', locationFilter.value)
    const { data } = await api<Slot[]>(root + '?' + params)
    slots.value = data
    loadedBaseQuery.value = requestedBaseQuery
    loadedResourceFilters.value = requestedResourceFilters
    blocked.value = false
  } catch (caught: unknown) {
    error.value = caught instanceof ApiError && caught.status === 403
      ? 'Brak uprawnienia do odczytu dostępności.'
      : 'Nie udało się odczytać terminów. Odśwież listę.'
  } finally {
    loading.value = false
  }
}
async function refreshAfterTemplateGeneration(): Promise<void> {
  emit('changed')
  await refresh()
}
function beginCreate(): void {
  if (busy.value) return
  resetSelection()
  notice.value = ''
  error.value = ''
  form.value = emptyForm()
  repeatWeeks.value = 1
  mode.value = 'create'
}
function selectSlot(slot: Slot): void {
  if (!current.value || busy.value) return
  resetSelection()
  selected.value = slot
  mode.value = 'detail'
  error.value = ''
  notice.value = ''
  if (slot.status === 'booked' && !slot.training_session_id && slot.booked_student_id) void loadCourses(slot)
}
async function loadCourses(slot: Slot): Promise<void> {
  const student = slot.booked_student_id
  if (!student) return
  const request = ++courseRequest
  coursesLoading.value = true
  try {
    const result = await api<Course[]>('/api/v1/students/' + encodeURIComponent(student) + '/course-enrollments')
    if (request === courseRequest) {
      courses.value = result.data.filter(course => !course.cancelled_at)
      courseId.value = courses.value.length === 1 ? courses.value[0].id : ''
    }
  } catch {
    if (request === courseRequest) courseError.value = 'Nie udało się odczytać kursów. Sprawdź uprawnienia i odśwież listę.'
  } finally {
    if (request === courseRequest) coursesLoading.value = false
  }
}
function beginEdit(): void {
  if (busy.value) return
  const slot = selected.value
  if (!slot || slot.status !== 'available' || slot.training_session_id) return
  form.value = {
    instructor_id: slot.instructor_id ?? '', vehicle_id: slot.vehicle_id ?? '', location_id: slot.location_id ?? '',
    starts_at: localMinute(slot.starts_at, props.organizationTimezone), ends_at: localMinute(slot.ends_at, props.organizationTimezone),
  }
  mode.value = 'edit'
}
function handleFailure(caught: unknown): void {
  if (caught instanceof ApiError) {
    if (caught.status === 409 || caught.status === 428) {
      blocked.value = true
      error.value = caught.code === 'CALENDAR_RESOURCE_CONFLICT'
        ? 'Kolizja zasobów. Termin nie został zarezerwowany. Odśwież listę i wybierz inny termin.'
        : 'Stan terminu uległ zmianie. Odśwież listę i ponownie zweryfikuj dane.'
    } else if (caught.status === 403 || caught.status === 404) {
      blocked.value = true
      error.value = 'Brak dostępu do tej operacji lub zasobu. Odśwież listę.'
    } else if (caught.status === 422) {
      error.value = Object.values(caught.fields).flat()[0] ?? caught.message
    } else {
      blocked.value = true
      error.value = 'Nie potwierdzono wyniku operacji. Odśwież listę przed kolejnym zapisem.'
    }
  } else {
    blocked.value = true
    error.value = 'Nie potwierdzono wyniku operacji. Odśwież listę przed kolejnym zapisem.'
  }
}
async function mutate(path: string, method: 'POST' | 'PATCH', payload: object, message: string, slot?: Slot): Promise<void> {
  if (!current.value || busy.value || referencesLoading.value) return
  slotBusy.value = true
  error.value = ''
  notice.value = ''
  let succeeded = false
  try {
    await api<unknown>(path, {
      method,
      idempotent: method === 'POST',
      headers: slot ? { 'If-Match': '"v' + slot.version + '"' } : {},
      body: JSON.stringify(payload),
    })
    notice.value = message
    succeeded = true
  } catch (caught: unknown) {
    handleFailure(caught)
  } finally {
    slotBusy.value = false
  }
  if (succeeded) {
    emit('changed')
    await refresh()
  }
}
async function saveSlot(): Promise<void> {
  if (mode.value !== 'create' && mode.value !== 'edit') return
  const slot = mode.value === 'edit' ? selected.value : null
  if (mode.value === 'edit' && (!slot || slotStatus(slot) !== 'available')) return
  const start = slot && form.value.starts_at === localMinute(slot.starts_at, props.organizationTimezone) ? slot.starts_at : zonedInstant(form.value.starts_at, props.organizationTimezone)
  const end = slot && form.value.ends_at === localMinute(slot.ends_at, props.organizationTimezone) ? slot.ends_at : zonedInstant(form.value.ends_at, props.organizationTimezone)
  if (!start || !end || new Date(end) <= new Date(start) || !form.value.instructor_id) {
    error.value = 'Wskaż instruktora i poprawny, jednoznaczny przedział czasu w strefie czasowej szkoły.'
    return
  }
  if (!slot && !form.value.starts_at.startsWith(month.value + '-')) {
    error.value = 'Początek nowego terminu musi należeć do wybranego miesiąca.'
    return
  }
  if (!instructors.value.some(item => item.id === form.value.instructor_id)
    || (form.value.vehicle_id && !vehicles.value.some(item => item.id === form.value.vehicle_id))
    || (form.value.location_id && !locations.value.some(item => item.id === form.value.location_id))) {
    error.value = 'Wybierz dostępne zasoby. Nie można zapisać nieznanych zasobów.'
    return
  }
  const payload = {
    instructor_id: form.value.instructor_id, vehicle_id: form.value.vehicle_id || null, location_id: form.value.location_id || null,
    starts_at: start, ends_at: end,
  }
  if (!slot && repeatWeeks.value !== 1) {
    if (!Number.isInteger(repeatWeeks.value) || repeatWeeks.value < 2 || repeatWeeks.value > 12
      || form.value.starts_at.slice(0, 10) !== form.value.ends_at.slice(0, 10)) {
      error.value = 'Wybierz od 2 do 12 tygodni oraz przedział w obrębie jednego dnia.'
      return
    }
    if (!current.value || busy.value || referencesLoading.value) return
    if (!window.confirm('Utworzyć serię tygodniowych terminów bez automatycznego udostępniania kursantom?')) return
    slotBusy.value = true
    error.value = ''
    notice.value = ''
    let succeeded = false
    try {
      const { data } = await api<{ created: Slot[]; skipped: number }>(root + '/generate-weekly', {
        method: 'POST',
        idempotent: true,
        body: JSON.stringify({ ...payload, weeks: repeatWeeks.value }),
      })
      notice.value = 'Utworzono: ' + data.created.length + '. Pominięto z powodu kolizji: ' + data.skipped + '.'
      succeeded = true
    } catch (caught: unknown) {
      handleFailure(caught)
    } finally {
      slotBusy.value = false
    }
    if (succeeded) {
      emit('changed')
      await refresh()
    }
    return
  }
  await mutate(slot ? root + '/' + slot.id : root, slot ? 'PATCH' : 'POST', payload, slot ? 'Termin zmieniony.' : 'Termin opublikowany.', slot ?? undefined)
}
function book(): void {
  const slot = selected.value
  if (!slot || slotStatus(slot) !== 'available' || !students.value.some(item => item.id === studentId.value)) return
  void mutate(root + '/' + slot.id + '/book', 'POST', { student_id: studentId.value }, 'Termin zarezerwowany.', slot)
}
function cancel(): void {
  const slot = selected.value
  if (!slot || !['available', 'booked'].includes(slotStatus(slot))) return
  if (!window.confirm('Anulować termin? Anulowanie jest ostateczne i nie publikuje ponownie wolnego terminu.')) return
  void mutate(root + '/' + slot.id + '/cancel', 'POST', { reason: reason.value.trim() || null }, 'Termin anulowany.', slot)
}
function formalize(): void {
  const slot = selected.value
  if (!slot || slotStatus(slot) !== 'booked' || !courses.value.some(item => item.id === courseId.value)) return
  void mutate(root + '/' + slot.id + '/formalize', 'POST', { course_enrollment_id: courseId.value, display_name: title.value.trim() || null }, 'Utworzono formalną jazdę.', slot)
}
watch(month, () => {
  notice.value = ''
  rangeFrom.value = month.value + '-01'
  rangeTo.value = monthEnd(month.value)
  void refresh()
})
watch(
  [selectedPublicationIds, publicationCategoryId],
  () => {
    bulkPublicationPreview.value = null
    bulkPublicationPreviewKey.value = ''
    bulkPublicationError.value = ''
    bulkPublicationNotice.value = ''
  },
  { deep: true },
)
watch(
  [statusFilter, instructorFilter, vehicleFilter, locationFilter, dateFilter, durationFilter, rangeFrom, rangeTo],
  clearBulkPublication,
)

onMounted(() => {
  void loadReferences()
  void refresh()
})
</script>

<template>
  <section
    class="availability-panel"
    data-testid="availability-panel"
  >
    <header class="availability-heading">
      <div>
        <h2>Dostępność i rezerwacje</h2>
        <p>Terminy instruktora · czas lokalny szkoły ({{ props.organizationTimezone }})</p>
      </div>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || loading"
        @click="emit('close')"
      >
        Zamknij dostępność
      </button>
    </header>
    <ResourceAvailabilityComparePanel
      :organization-timezone="props.organizationTimezone"
      :initial-month="month"
      :instructors="instructors"
      :students="students"
      :vehicles="vehicles"
      :locations="locations"
    />
    <button
      class="button ghost"
      type="button"
      :disabled="busy || referencesLoading || !instructors.length"
      @click="templateOpen = !templateOpen"
    >
      {{ templateOpen ? 'Zamknij grafiki tygodniowe' : 'Grafiki tygodniowe instruktorów' }}
    </button>
    <WeeklyTemplateEditor
      v-if="templateOpen"
      :organization-timezone="props.organizationTimezone"
      :instructors="instructors"
      :vehicles="vehicles"
      :locations="locations"
      :initial-instructor-id="props.initialInstructorId"
      @busy="templateBusy = $event"
      @changed="refreshAfterTemplateGeneration"
    />
    <button
      class="button ghost"
      type="button"
      :disabled="busy || referencesLoading || !instructors.length"
      @click="absenceOpen = !absenceOpen"
    >
      {{ absenceOpen ? 'Zamknij nieobecności' : 'Urlopy i nieobecności instruktorów' }}
    </button>
    <InstructorAbsenceEditor
      v-if="absenceOpen"
      :organization-timezone="props.organizationTimezone"
      :instructors="instructors"
      :vehicles="vehicles"
      :locations="locations"
      :initial-instructor-id="props.initialInstructorId"
      :disabled="slotBusy || publicationBusy || templateBusy"
      @busy="absenceBusy = $event"
    />
    <p class="availability-note">
      Publikacja nie blokuje zasobów. Kolizje są sprawdzane przy rezerwacji. Anulowany termin nie wraca automatycznie do puli.
    </p>
    <div class="availability-filters">
      <label>
        Miesiąc
        <input
          v-model="month"
          type="month"
          :disabled="busy || loading"
        >
      </label>
      <label>
        Od dnia
        <input
          v-model="rangeFrom"
          type="date"
          :disabled="busy || loading"
        >
      </label>
      <label>
        Do dnia
        <input
          v-model="rangeTo"
          type="date"
          :min="rangeFrom"
          :disabled="busy || loading"
        >
      </label>
      <label>
        Czas terminu
        <select v-model="durationFilter">
          <option value="all">Dowolny</option>
          <option value="30">30 minut</option>
          <option value="45">45 minut</option>
          <option value="60">60 minut</option>
          <option value="90">90 minut</option>
          <option value="120">120 minut</option>
        </select>
      </label>
      <label>
        Sprawdź kursanta
        <select
          v-model="studentFilter"
          :disabled="referencesLoading || loading || busy"
          @change="refresh"
        >
          <option value="">Wszyscy kursanci</option>
          <option
            v-for="item in students"
            :key="item.id"
            :value="item.id"
          >
            {{ personLabel(item) }}
          </option>
        </select>
      </label>
      <label>
        Status
        <select v-model="statusFilter">
          <option value="all">
            Wszystkie
          </option>
          <option value="available">
            Wolne
          </option>
          <option value="booked">
            Zarezerwowane
          </option>
          <option value="formalized">
            Przekazane do szkolenia
          </option>
          <option value="cancelled">
            Anulowane
          </option>
        </select>
      </label>
      <label>
        Dzień
        <input
          v-model="dateFilter"
          type="date"
          :min="rangeFrom"
          :max="rangeTo"
        >
      </label>
      <label>
        Filtr instruktora
        <select v-model="instructorFilter">
          <option value="">
            Wszyscy
          </option>
          <option
            v-for="item in instructors"
            :key="item.id"
            :value="item.id"
          >
            {{ personLabel(item) }}
          </option>
        </select>
      </label>
      <label>
        Filtr pojazdu
        <select v-model="vehicleFilter">
          <option value="">Wszystkie pojazdy</option>
          <option
            v-for="item in vehicles"
            :key="item.id"
            :value="item.id"
          >
            {{ vehicleLabel(item) }}
          </option>
        </select>
      </label>
      <label>
        Filtr lokalizacji
        <select v-model="locationFilter">
          <option value="">Wszystkie lokalizacje</option>
          <option
            v-for="item in locations"
            :key="item.id"
            :value="item.id"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <button
        class="button primary"
        type="button"
        :disabled="loading || busy || !rangeFrom || !rangeTo || rangeFrom > rangeTo"
        data-testid="search-availability"
        @click="refresh"
      >
        Szukaj wolnych terminów
      </button>
      <button
        class="button ghost"
        type="button"
        :disabled="!hasActiveFilters || loading || busy"
        @click="resetFilters"
      >
        Wyczyść filtry
      </button>
      <button
        class="button ghost"
        type="button"
        :disabled="loading || busy"
        @click="refresh"
      >
        Odśwież terminy
      </button>
      <button
        class="button primary"
        type="button"
        :disabled="!current || busy || referencesLoading || !instructors.length"
        @click="beginCreate"
      >
        Publikuj termin
      </button>
    </div>
    <p
      v-if="studentFilter && current"
      class="availability-note"
      data-testid="availability-student-filter-note"
    >
      Pokazano terminy bez aktualnych kolizji kursanta i przypisanych zasobów. To podgląd, nie rezerwacja — zapis ponownie sprawdza konflikty.
    </p>
    <p
      v-if="current"
      class="availability-result-count"
      role="status"
      data-testid="availability-result-count"
    >
      Wyświetlono {{ visibleSlots.length }} z {{ slots.length }} terminów
    </p>
    <section
      v-if="learnerBookingEnabled && selectedPublicationIds.length"
      class="bulk-publication-toolbar"
      data-testid="bulk-learner-publication"
      aria-label="Zbiorcze udostępnianie terminów kursantom"
    >
      <p>Wybrano {{ selectedPublicationIds.length }} z maksymalnie 25 terminów. Publikacja nie rezerwuje zasobów.</p>
      <label>
        Kategoria prawa jazdy dla wybranych terminów
        <select
          v-model="publicationCategoryId"
          :disabled="busy"
        >
          <option value="">Wybierz kategorię</option>
          <option
            v-for="category in drivingCategories"
            :key="category.id"
            :value="category.id"
          >
            {{ category.code }} · {{ category.label }}
          </option>
        </select>
      </label>
      <button
        type="button"
        class="button ghost"
        :disabled="busy || !publicationCategoryId || selectedPublicationSlots.length !== selectedPublicationIds.length"
        data-testid="preview-bulk-publication"
        @click="previewBulkPublication"
      >
        Sprawdź wszystkie terminy
      </button>
      <button
        type="button"
        class="button ghost"
        :disabled="busy"
        @click="clearBulkPublication"
      >
        Wyczyść wybór
      </button>
      <p
        v-if="bulkPublicationPreview"
        role="status"
        data-testid="bulk-publication-preview"
      >
        Zweryfikowano {{ bulkPublicationPreview.length }} terminów. Zmiany wersji lub dostępności unieważnią publikację.
      </p>
      <button
        v-if="bulkPublicationPreview"
        type="button"
        class="button primary"
        :disabled="!canPublishBulk || busy"
        data-testid="publish-bulk-publication"
        @click="publishBulk"
      >
        Udostępnij {{ bulkPublicationPreview.length }} terminów kursantom
      </button>
      <p
        v-if="bulkPublicationError"
        class="flash error"
        role="alert"
      >
        {{ bulkPublicationError }}
      </p>
      <p
        v-if="bulkPublicationNotice"
        class="flash success"
        role="status"
      >
        {{ bulkPublicationNotice }}
      </p>
    </section>
    <p
      v-if="error"
      class="flash error"
      role="alert"
    >
      {{ error }}
    </p>
    <p
      v-if="notice"
      class="flash success"
      role="status"
    >
      {{ notice }}
    </p>
    <p v-if="referenceError">
      {{ referenceError }}
    </p>
    <p v-if="loading || referencesLoading">
      Wczytywanie danych…
    </p>
    <p v-if="!current && !loading">
      Zmień kryteria i wybierz „Szukaj wolnych terminów”, aby odświeżyć wyniki.
    </p>
    <p v-if="current && !visibleSlots.length">
      Brak terminów w wybranym zakresie.
    </p>
    <div
      v-if="current"
      class="availability-list"
    >
      <article
        v-for="slot in visibleSlots"
        :key="slot.id"
        class="availability-row"
        data-testid="availability-slot"
        :data-slot-id="slot.id"
      >
        <label
          v-if="learnerBookingEnabled && slotStatus(slot) === 'available'"
          class="availability-bulk-select"
        >
          <input
            v-model="selectedPublicationIds"
            type="checkbox"
            :value="slot.id"
            data-testid="bulk-publication-slot-select"
            :disabled="!current || busy || (selectedPublicationIds.length >= 25 && !selectedPublicationIds.includes(slot.id))"
            :aria-label="'Wybierz termin ' + dateTime(slot.starts_at) + ' do zbiorczego udostępnienia'"
          >
          <span>Wybierz</span>
        </label>
        <div>
          <strong>{{ dateTime(slot.starts_at) }} – {{ dateTime(slot.ends_at) }}</strong>
          <span data-testid="availability-status">
            {{ label(slot) }}
          </span>
          <span>{{ personName(instructors, slot.instructor_id) }} · {{ vehicleName(slot.vehicle_id) }} · {{ locationName(slot.location_id) }}</span>
          <span v-if="slot.booked_student_id">
            Kursant: {{ personName(students, slot.booked_student_id) }}
          </span>
        </div>
        <button
          type="button"
          class="button ghost"
          :disabled="!current || busy"
          @click="selectSlot(slot)"
        >
          Szczegóły terminu
        </button>
      </article>
    </div>
    <section
      v-if="mode"
      class="availability-detail"
      data-testid="availability-detail"
    >
      <h3>{{ mode === 'create' ? 'Publikacja terminu' : mode === 'edit' ? 'Edycja terminu' : 'Szczegóły terminu' }}</h3>
      <form
        v-if="mode === 'create' || mode === 'edit'"
        @submit.prevent="saveSlot"
      >
        <fieldset :disabled="!current || busy || referencesLoading">
          <label>
            Instruktor terminu
            <select
              v-model="form.instructor_id"
              required
            >
              <option value="">
                Wybierz
              </option>
              <option
                v-for="item in instructors"
                :key="item.id"
                :value="item.id"
              >
                {{ personLabel(item) }}
              </option>
            </select>
          </label>
          <label>
            Pojazd terminu
            <select v-model="form.vehicle_id">
              <option value="">
                Bez pojazdu
              </option>
              <option
                v-for="item in vehicles"
                :key="item.id"
                :value="item.id"
              >
                {{ vehicleLabel(item) }}
              </option>
            </select>
          </label>
          <label>
            Lokalizacja terminu
            <select v-model="form.location_id">
              <option value="">
                Bez lokalizacji
              </option>
              <option
                v-for="item in locations"
                :key="item.id"
                :value="item.id"
              >
                {{ item.name }}
              </option>
            </select>
          </label>
          <label>
            Początek terminu
            <input
              v-model="form.starts_at"
              type="datetime-local"
              required
            >
          </label>
          <label>
            Koniec terminu
            <input
              v-model="form.ends_at"
              type="datetime-local"
              required
            >
          </label>
          <label v-if="mode === 'create'">
            Liczba tygodni (co tydzień)
            <input
              v-model.number="repeatWeeks"
              type="number"
              min="1"
              max="12"
              step="1"
              required
            >
          </label>
          <p v-if="mode === 'create' && repeatWeeks > 1">
            Seria obejmuje ten sam dzień tygodnia i godziny. Terminy kolidujące zostaną pominięte.
            Nowe terminy nie będą automatycznie udostępnione kursantom.
          </p>
          <button
            class="button primary"
            type="submit"
          >
            {{ mode === 'create' && repeatWeeks > 1 ? 'Generuj terminy tygodniowe' : 'Zapisz termin' }}
          </button>
        </fieldset>
      </form>
      <template v-else-if="selected">
        <p>{{ dateTime(selected.starts_at) }} – {{ dateTime(selected.ends_at) }} · {{ label(selected) }}</p>
        <fieldset :disabled="!current || busy || referencesLoading">
          <template v-if="slotStatus(selected) === 'available'">
            <button
              type="button"
              class="button ghost"
              @click="beginEdit"
            >
              Edytuj termin
            </button>
            <label>
              Kursant rezerwacji
              <select v-model="studentId">
                <option value="">
                  Wybierz
                </option>
                <option
                  v-for="item in students"
                  :key="item.id"
                  :value="item.id"
                >
                  {{ personLabel(item) }}
                </option>
              </select>
            </label>
            <button
              class="button primary"
              type="button"
              :disabled="!studentId"
              @click="book"
            >
              Zarezerwuj termin
            </button>
          </template>
          <template v-if="slotStatus(selected) === 'booked'">
            <p>Kursant: {{ personName(students, selected.booked_student_id) }}</p>
            <p v-if="coursesLoading">
              Wczytywanie kursów…
            </p>
            <p v-if="courseError">
              {{ courseError }}
            </p>
            <label>
              Kurs do formalnej jazdy
              <select
                v-model="courseId"
                :disabled="coursesLoading"
              >
                <option value="">
                  Wybierz kurs
                </option>
                <option
                  v-for="course in courses"
                  :key="course.id"
                  :value="course.id"
                >
                  {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'Podstawowe' : 'Uzupełniające' }} · {{ dateTime(course.started_at) }} · {{ course.training_stage }}
                </option>
              </select>
            </label>
            <label>
              Nazwa formalnej jazdy
              <input
                v-model="title"
                maxlength="255"
              >
            </label>
            <button
              class="button primary"
              type="button"
              :disabled="!courseId || coursesLoading"
              @click="formalize"
            >
              Utwórz formalną jazdę
            </button>
          </template>
          <template v-if="['available', 'booked'].includes(slotStatus(selected))">
            <label>
              Powód anulowania (opcjonalnie)
              <input
                v-model="reason"
                maxlength="1000"
              >
            </label>
            <button
              type="button"
              class="button ghost"
              @click="cancel"
            >
              Anuluj termin
            </button>
          </template>
          <p v-if="slotStatus(selected) === 'formalized'">
            Zarządzaj formalną jazdą w kalendarzu. Ten termin zachowuje historię rezerwacji.
          </p>
        </fieldset>
        <LearnerPublicationPanel
          v-if="learnerBookingEnabled"
          :key="selected.id + ':' + selected.version"
          :slot-id="selected.id"
          :version="selected.version"
          :available="slotStatus(selected) === 'available'"
          :disabled="!current || slotBusy || referencesLoading"
          @busy="publicationBusy = $event"
          @changed="emit('changed')"
        />
      </template>
      <button
        type="button"
        class="button ghost"
        :disabled="busy"
        @click="resetSelection"
      >
        Zamknij szczegóły
      </button>
    </section>
  </section>
</template>

<style scoped>
.availability-panel { background: white; border: 1px solid #dfe3e8; padding: 18px; margin-bottom: 20px; border-radius: 6px; color: #17212b; }
.availability-heading, .availability-filters, .availability-row { display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
.availability-heading h2, .availability-detail h3 { margin: 0 0 6px; }
.availability-heading p, .availability-note { color: #526170; margin: 0 0 10px; }
.availability-filters { justify-content: flex-start; align-items: end; margin: 14px 0; }
.availability-panel label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
.availability-panel input, .availability-panel select { min-width: 0; max-width: 100%; padding: 9px; border: 1px solid #b7c1cc; border-radius: 4px; background: white; color: inherit; }
.availability-row { border-top: 1px solid #e5e7eb; padding: 12px 0; }
.availability-row > div { display: grid; gap: 4px; }
.availability-bulk-select { display: flex !important; align-items: center; gap: 6px !important; white-space: nowrap; }
.availability-bulk-select input { width: 18px; height: 18px; }
.bulk-publication-toolbar { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; padding: 12px; margin: 12px 0; border: 1px solid #dfe3e8; border-radius: 6px; background: #f7f8fa; }
.bulk-publication-toolbar p { flex: 1 1 100%; margin: 0; }
.bulk-publication-toolbar label { min-width: 220px; }
.availability-row span { font-size: 13px; color: #526170; }
.availability-detail { background: #f7f8fa; border: 1px solid #dfe3e8; padding: 14px; margin-top: 12px; }
.availability-detail fieldset { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; border: 0; padding: 8px 0 16px; }
.availability-panel button { cursor: pointer; padding: 8px 12px; border: 1px solid #aeb8c2; border-radius: 4px; background: white; color: #17212b; font-weight: 600; }
.availability-panel button.primary { background: #efc54f; border-color: #efc54f; }
.availability-panel button:disabled { opacity: .55; cursor: not-allowed; }
@media (max-width: 640px) {
  .availability-detail fieldset { display: grid; }
  .availability-filters > label { flex: 1 1 100%; }
}
</style>
