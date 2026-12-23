<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type Course = { id: string; school_name: string; driving_category_code: string; training_type: string; started_at: string; timezone: string }
type CoursePage = { items: Course[]; next_cursor: string | null }
type TimeRange = { starts_at: string; ends_at: string; duration_minutes: number }
type Offer = TimeRange & { publication_id: string; slot_id: string; slot_version: number }
type Lesson = TimeRange & { id: string }
type Booking = TimeRange & { id: string; slot_id: string; course_enrollment_id: string; slot_version: number; status: string; created_at: string }
type BookingPage = { items: Booking[]; next_cursor: string | null }
type LearnerBookingPolicy = { mode: 'office_approval' | 'instant'; max_upcoming_bookings: number; minimum_booking_notice_hours: number; cancellation_cutoff_hours: number; reschedule_cutoff_hours: number }
type Page<T> = { items: T[]; truncated: boolean; policy?: LearnerBookingPolicy }
type Receipt = Offer & { course_enrollment_id: string; status: 'booked' }
type BookingRequest = { id: string; course_enrollment_id: string; slot_id: string; publication_id: string; slot_version: number; status: 'pending' | 'approved' | 'rejected' | 'withdrawn' | 'conflict'; version: number; decision_reason: string | null; starts_at: string | null; ends_at: string | null; created_at: string; decided_at: string | null }

const enabled = document.querySelector<HTMLMetaElement>('meta[name="learner-booking-enabled"]')?.content === 'true'
const courses = ref<Course[]>([])
const cursor = ref<string | null>(null)
const courseId = ref('')
const offers = ref<Offer[]>([])
const lessons = ref<Lesson[]>([])
const bookings = ref<Booking[]>([])
const requests = ref<BookingRequest[]>([])
const requestReceipt = ref<BookingRequest | null>(null)
const pendingRequest = ref<{ courseId: string; offer: Offer; key: string } | null>(null)
const pendingDirectBooking = ref<{ courseId: string; offer: Offer; key: string } | null>(null)
const pendingWithdrawal = ref<{ id: string; version: number; key: string } | null>(null)
const bookingCursor = ref<string | null>(null)
const truncated = ref(false)
const learnerPolicy = ref<LearnerBookingPolicy>({ mode: 'office_approval', max_upcoming_bookings: 4, minimum_booking_notice_hours: 12, cancellation_cutoff_hours: 24, reschedule_cutoff_hours: 24 })
const receipt = ref<Receipt | null>(null)
const loading = ref(false)
const booking = ref(false)
const signingOut = ref(false)
const error = ref('')
const blocked = ref(true)
const selected = computed(() => courses.value.find(course => course.id === courseId.value))
const pending = ref<{ courseId: string; offer: Offer; key: string } | null>(null)
const pendingCancel = ref<{ courseId: string; item: Booking; key: string } | null>(null)
const pendingReschedule = ref<{ courseId: string; item: Booking; offer: Offer; key: string } | null>(null)
const dateFormat = computed(() => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'full', timeStyle: 'short', timeZone: selected.value?.timezone ?? 'UTC' }))
const timeFormat = computed(() => new Intl.DateTimeFormat('pl-PL', { timeStyle: 'short', timeZone: selected.value?.timezone ?? 'UTC' }))

async function logout(): Promise<void> {
  if (loading.value || booking.value || signingOut.value) return
  signingOut.value = true
  blocked.value = true
  try {
    await api<void>('/api/v1/auth/logout', { method: 'POST' })
    window.location.replace('/login?return_url=%2Fmoje-jazdy')
  } catch (caught: unknown) {
    if (!requireLogin(caught)) error.value = describeError(caught)
  } finally {
    signingOut.value = false
  }
}
function dateLabel(range: TimeRange): string {
  return dateFormat.value.format(new Date(range.starts_at)) + ' – ' + timeFormat.value.format(new Date(range.ends_at))
}
function coursePath(id: string): string {
  return '/api/v1/learner/courses/' + encodeURIComponent(id)
}
function requireLogin(caught: unknown): boolean {
  if (caught instanceof ApiError && caught.status === 401) {
    window.location.assign('/login?return_url=%2Fmoje-jazdy')
    return true
  }
  return false
}
function describeError(caught: unknown): string {
  if (caught instanceof ApiError) {
    if (caught.status === 403 || caught.status === 404) return 'Nie masz dostępu do tej funkcji lub kursu. Sprawdź konto i odśwież dane.'
    if (caught.status === 409 || caught.status === 428) return 'Termin uległ zmianie. Odśwież dostępne terminy.'
    if (caught.status === 422) return 'Tej operacji nie pozwalają wykonać aktualne zasady rezerwacji szkoły.'
    if (caught.status === 503) return 'Rezerwacje są chwilowo niedostępne.'
  }
  return 'Nie udało się potwierdzić danych. Spróbuj ponownie.'
}
async function loadCourses(more = false): Promise<void> {
  if (!enabled || loading.value || booking.value || pending.value) return
  loading.value = true
  error.value = ''
  if (!more) {
    blocked.value = true
    courses.value = []
    courseId.value = ''
    offers.value = []
    lessons.value = []
    bookings.value = []
    bookingCursor.value = null
    cursor.value = null
    receipt.value = null
  }
  try {
    const query = more && cursor.value ? '?after=' + encodeURIComponent(cursor.value) : ''
    const { data } = await api<CoursePage>('/api/v1/learner/courses' + query, { cache: 'no-store' })
    courses.value = [...courses.value, ...data.items]
    cursor.value = data.next_cursor
  } catch (caught: unknown) {
    if (!requireLogin(caught)) error.value = describeError(caught)
  } finally {
    loading.value = false
  }
  if (!more && courses.value.length === 1) {
    courseId.value = courses.value[0].id
    await loadSchedule()
  }
}
async function loadSchedule(): Promise<void> {
  if (!enabled || loading.value || booking.value || pending.value || pendingDirectBooking.value || !selected.value) return
  loading.value = true
  blocked.value = true
  error.value = ''
  offers.value = []
  lessons.value = []
  bookings.value = []
  bookingCursor.value = null
  truncated.value = false
  try {
    const path = coursePath(courseId.value)
    const [available, upcoming, history, requestHistory] = await Promise.all([
      api<Page<Offer>>(path + '/offers', { cache: 'no-store' }),
      api<Page<Lesson>>(path + '/upcoming', { cache: 'no-store' }),
      api<BookingPage>(path + '/bookings?limit=50', { cache: 'no-store' }),
      api<{ items: BookingRequest[] }>(path + '/booking-requests', { cache: 'no-store' }),
    ])
    offers.value = available.data.items
    if (available.data.policy) learnerPolicy.value = available.data.policy
    lessons.value = upcoming.data.items
    bookings.value = history.data.items
    requests.value = requestHistory.data.items
    bookingCursor.value = history.data.next_cursor
    truncated.value = available.data.truncated || upcoming.data.truncated
    blocked.value = false
  } catch (caught: unknown) {
    if (!requireLogin(caught)) error.value = describeError(caught)
  } finally {
    loading.value = false
  }
}
async function cancelBooking(item: Booking): Promise<void> {
  if (loading.value || booking.value || pendingCancel.value || item.status !== 'booked') return
  if (!window.confirm('Anulować rezerwację: ' + dateLabel(item) + '?')) return
  pendingCancel.value = { courseId: courseId.value, item, key: crypto.randomUUID() }
  await submitCancellation()
}
async function submitCancellation(): Promise<void> {
  const operation = pendingCancel.value
  if (!operation || booking.value) return
  booking.value = true
  blocked.value = true
  error.value = ''
  try {
    await api(coursePath(operation.courseId) + '/slots/' + encodeURIComponent(operation.item.slot_id) + '/cancel', {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.item.slot_version + '"', 'Idempotency-Key': operation.key },
    })
    pendingCancel.value = null
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [401, 403, 404, 409, 422, 428].includes(caught.status)) {
      pendingCancel.value = null
      if (!requireLogin(caught)) error.value = describeError(caught)
    } else {
      error.value = 'Nie potwierdzono anulowania. Ponów tę samą operację, aby bezpiecznie sprawdzić wynik.'
    }
  } finally {
    booking.value = false
  }
  if (!pendingCancel.value) await loadSchedule()
}

async function rescheduleBooking(item: Booking, offer: Offer): Promise<void> {
  if (loading.value || booking.value || pendingReschedule.value || item.status !== 'booked') return
  if (!window.confirm('Przenieść rezerwację z ' + dateLabel(item) + ' na ' + dateLabel(offer) + '?')) return
  pendingReschedule.value = { courseId: courseId.value, item, offer, key: crypto.randomUUID() }
  await submitReschedule()
}
async function submitReschedule(): Promise<void> {
  const operation = pendingReschedule.value
  if (!operation || booking.value) return
  booking.value = true
  blocked.value = true
  error.value = ''
  try {
    await api(coursePath(operation.courseId) + '/slots/' + encodeURIComponent(operation.item.slot_id) + '/reschedule', {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.item.slot_version + '"', 'Idempotency-Key': operation.key },
      body: JSON.stringify({
        publication_id: operation.offer.publication_id,
        new_slot_id: operation.offer.slot_id,
        new_slot_version: operation.offer.slot_version,
      }),
    })
    pendingReschedule.value = null
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [401, 403, 404, 409, 422, 428].includes(caught.status)) {
      pendingReschedule.value = null
      if (!requireLogin(caught)) error.value = describeError(caught)
    } else {
      error.value = 'Nie potwierdzono zmiany terminu. Ponów tę samą operację, aby bezpiecznie sprawdzić wynik.'
    }
  } finally {
    booking.value = false
  }
  if (!pendingReschedule.value) await loadSchedule()
}
async function loadMoreBookings(): Promise<void> {
  if (!bookingCursor.value || loading.value || booking.value || !selected.value) return
  loading.value = true
  try {
    const { data } = await api<BookingPage>(coursePath(courseId.value) + '/bookings?limit=50&after=' + encodeURIComponent(bookingCursor.value), { cache: 'no-store' })
    bookings.value = [...bookings.value, ...data.items]
    bookingCursor.value = data.next_cursor
  } catch (caught: unknown) {
    if (!requireLogin(caught)) error.value = describeError(caught)
  } finally {
    loading.value = false
  }
}
function selectCourse(): void {
  receipt.value = null
  void loadSchedule()
}
async function withdrawRequest(item: BookingRequest): Promise<void> {
  if (loading.value || booking.value || item.status !== 'pending') return
  let operation = pendingWithdrawal.value
  if (!operation || operation.id !== item.id || operation.version !== item.version) {
    if (!window.confirm('Wycofać ten wniosek?')) return
    operation = { id: item.id, version: item.version, key: crypto.randomUUID() }
    pendingWithdrawal.value = operation
  }
  booking.value = true
  error.value = ''
  try {
    await api(coursePath(courseId.value) + '/booking-requests/' + encodeURIComponent(item.id) + '/withdraw', {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.version + '"', 'Idempotency-Key': operation.key },
    })
    pendingWithdrawal.value = null
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [409, 412, 422, 428].includes(caught.status)) {
      pendingWithdrawal.value = null
    }
    if (!requireLogin(caught)) error.value = describeError(caught)
  } finally {
    booking.value = false
  }
  await loadSchedule()
}
async function book(offer: Offer): Promise<void> {
  if (blocked.value || loading.value || booking.value || pendingRequest.value || !selected.value) return
  const instant = learnerPolicy.value.mode === 'instant'
  if (!window.confirm((instant ? 'Zarezerwować termin' : 'Wysłać do biura OSK wniosek o termin') + ': ' + dateLabel(offer) + '?')) return
  if (instant) {
    pendingDirectBooking.value = { courseId: courseId.value, offer, key: crypto.randomUUID() }
    await submitInstantBooking()
    return
  }
  pendingRequest.value = { courseId: courseId.value, offer, key: crypto.randomUUID() }
  await submitBookingRequest()
}
async function submitInstantBooking(): Promise<void> {
  const operation = pendingDirectBooking.value
  if (!operation || booking.value) return
  let operationError = ''
  booking.value = true
  blocked.value = true
  error.value = ''
  try {
    const { data } = await api<Receipt>(coursePath(operation.courseId) + '/slots/' + encodeURIComponent(operation.offer.slot_id) + '/book', {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.offer.slot_version + '"', 'Idempotency-Key': operation.key },
      body: JSON.stringify({ publication_id: operation.offer.publication_id }),
    })
    receipt.value = data
    pendingDirectBooking.value = null
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [401, 403, 404, 409, 422, 428].includes(caught.status)) {
      pendingDirectBooking.value = null
      if (!requireLogin(caught)) operationError = describeError(caught)
    } else {
      operationError = 'Nie potwierdzono rezerwacji. Ponów tę samą operację, aby bezpiecznie sprawdzić wynik.'
    }
  } finally {
    booking.value = false
  }
  if (!pendingDirectBooking.value) {
    await loadSchedule()
    if (operationError) error.value = operationError
  }
}

async function submitBookingRequest(): Promise<void> {
  const operation = pendingRequest.value
  if (!operation || booking.value) return
  let operationError = ''
  booking.value = true
  blocked.value = true
  error.value = ''
  try {
    const { data } = await api<BookingRequest>(coursePath(operation.courseId) + '/slots/' + encodeURIComponent(operation.offer.slot_id) + '/booking-requests', {
      method: 'POST',
      headers: { 'If-Match': '"v' + operation.offer.slot_version + '"', 'Idempotency-Key': operation.key },
      body: JSON.stringify({ publication_id: operation.offer.publication_id }),
    })
    requestReceipt.value = data
    pendingRequest.value = null
  } catch (caught: unknown) {
    if (caught instanceof ApiError && [401, 403, 404, 409, 422, 428].includes(caught.status)) {
      pendingRequest.value = null
      operationError = describeError(caught)
    } else {
      operationError = 'Nie potwierdzono wysłania wniosku. Ponów tę samą operację, aby bezpiecznie sprawdzić wynik.'
    }
  } finally {
    booking.value = false
  }
  if (!pendingRequest.value) {
    await loadSchedule()
    if (operationError) error.value = operationError
  }
}
onMounted(() => {
  if (enabled && 'serviceWorker' in navigator) {
    void navigator.serviceWorker.register('/learner-sw.js', { scope: '/' }).catch(() => {
      // Booking remains fully usable when installation support is unavailable.
    })
  }
  void loadCourses()
})
</script>

<template>
  <main class="learner-workspace">
    <header>
      <span class="brand">PrawkoNaRaz</span>
      <h1>Moje jazdy</h1>
      <p>Rezerwacje i harmonogram · czas polski</p>
      <button
        v-if="enabled"
        type="button"
        :disabled="loading || booking || signingOut"
        @click="logout"
      >
        Wyloguj się
      </button>
    </header>
    <p v-if="!enabled">
      Samodzielne rezerwacje nie są jeszcze dostępne.
    </p>
    <template v-else>
      <p
        v-if="error"
        role="alert"
        class="message error"
      >
        {{ error }}
      </p>
      <p
        v-if="loading || booking"
        role="status"
      >
        {{ booking ? 'Rezerwowanie…' : 'Wczytywanie…' }}
      </p>
      <button
        v-if="pendingDirectBooking"
        type="button"
        :disabled="booking"
        @click="submitInstantBooking"
      >
        Ponów potwierdzenie tej samej rezerwacji
      </button>
      <button
        v-if="pendingRequest"
        type="button"
        :disabled="booking"
        @click="submitBookingRequest"
      >
        Ponów wysłanie tego samego wniosku
      </button>
      <template v-else>
        <section>
          <h2>Mój kurs</h2>
          <label>
            Wybierz kurs
            <select
              v-model="courseId"
              :disabled="loading || booking"
              @change="selectCourse"
            >
              <option value="">
                Wybierz
              </option>
              <option
                v-for="course in courses"
                :key="course.id"
                :value="course.id"
              >
                {{ course.school_name }} · {{ course.driving_category_code }} · {{ course.training_type === 'basic' ? 'podstawowy' : 'uzupełniający' }}
              </option>
            </select>
          </label>
          <p v-if="!courses.length && !loading && !error">
            Brak aktywnych kursów przypisanych do tego konta.
          </p>
          <button
            v-if="cursor"
            type="button"
            :disabled="loading"
            @click="loadCourses(true)"
          >
            Pokaż więcej kursów
          </button>
          <button
            type="button"
            :disabled="loading"
            @click="loadCourses()"
          >
            Odśwież kursy
          </button>
        </section>
        <section
          v-if="receipt"
          class="message success"
          role="status"
          data-testid="learner-booking-receipt"
        >
          <h2>Jazda zarezerwowana</h2>
          <p>{{ dateLabel(receipt) }}</p>
        </section>
        <section
          v-if="requestReceipt"
          class="message success"
          role="status"
          data-testid="learner-booking-request-receipt"
        >
          <h2>Wniosek wysłany do biura OSK</h2>
          <p>Wniosek oczekuje na decyzję biura. Termin nie jest jeszcze zarezerwowany.</p>
        </section>
        <template v-if="selected">
          <section>
            <h2>Dostępne terminy</h2>
            <p class="policy-summary">
              Limit: {{ learnerPolicy.max_upcoming_bookings }} przyszłych rezerwacji ·
              rezerwacja najpóźniej {{ learnerPolicy.minimum_booking_notice_hours }} h przed jazdą ·
              anulowanie do {{ learnerPolicy.cancellation_cutoff_hours }} h przed jazdą ·
              zmiana terminu do {{ learnerPolicy.reschedule_cutoff_hours }} h przed jazdą.
            </p>
            <button
              type="button"
              :disabled="loading || booking"
              @click="loadSchedule"
            >
              Odśwież terminy
            </button>
            <p v-if="!blocked && !offers.length">
              Brak dostępnych terminów w najbliższych 30 dniach.
            </p>
            <article
              v-for="offer in offers"
              :key="offer.publication_id"
              data-testid="learner-offer"
            >
              <strong>{{ dateLabel(offer) }}</strong>
              <span>{{ offer.duration_minutes }} min</span>
              <button
                type="button"
                class="primary"
                :disabled="blocked || loading || booking"
                @click="book(offer)"
              >
                {{ learnerPolicy.mode === 'instant' ? 'Zarezerwuj termin' : 'Wyślij wniosek do OSK' }}
              </button>
              <button
                v-for="item in bookings.filter((entry) => entry.status === 'booked' && new Date(entry.starts_at).getTime() > Date.now())"
                :key="item.slot_id"
                type="button"
                :disabled="blocked || loading || booking || new Date(offer.starts_at).getTime() <= Date.now()"
                @click="rescheduleBooking(item, offer)"
              >
                Zmień termin rezerwacji {{ dateLabel(item) }}
              </button>
            </article>
          </section>
          <section>
            <h2>Moje wnioski do OSK</h2>
            <p v-if="!requests.length && !blocked">
              Nie masz jeszcze wniosków o terminy jazd.
            </p>
            <article
              v-for="item in requests"
              :key="item.id"
              data-testid="learner-booking-request"
            >
              <strong>{{ item.starts_at ? dateLabel({ starts_at: item.starts_at, ends_at: item.ends_at ?? item.starts_at } as Offer) : 'Termin niedostępny' }}</strong>
              <span>{{ item.status === 'pending' ? 'Oczekuje na decyzję biura' : item.status === 'approved' ? 'Zaakceptowany' : item.status === 'rejected' ? 'Odrzucony' : item.status === 'withdrawn' ? 'Wycofany' : 'Termin nieaktualny — konflikt' }}</span>
              <small v-if="item.decision_reason">{{ item.decision_reason }}</small>
              <button
                v-if="item.status === 'pending'"
                type="button"
                :disabled="loading || booking"
                @click="withdrawRequest(item)"
              >
                {{ pendingWithdrawal?.id === item.id ? 'Ponów wycofanie' : 'Wycofaj wniosek' }}
              </button>
            </article>
          </section>
          <section>
            <h2>Moje rezerwacje</h2>
            <p v-if="!bookings.length && !blocked">
              Nie masz jeszcze rezerwacji dla tego kursu.
            </p>
            <article
              v-for="item in bookings"
              :key="item.id"
              data-testid="learner-booking-history-item"
            >
              <strong>{{ dateLabel(item) }}</strong>
              <span>{{ item.duration_minutes }} min · {{ item.status === 'booked' ? 'Zarezerwowana' : item.status }}</span>
              <small>Rezerwacja: {{ dateFormat.format(new Date(item.created_at)) }}</small>
              <button
                v-if="item.status === 'booked' && new Date(item.starts_at).getTime() > Date.now()"
                type="button"
                :disabled="loading || booking"
                @click="cancelBooking(item)"
              >
                Anuluj rezerwację
              </button>
            </article>
            <button
              v-if="bookingCursor"
              type="button"
              :disabled="loading"
              @click="loadMoreBookings"
            >
              Pokaż starsze rezerwacje
            </button>
          </section>
          <section>
            <h2>Zaplanowane jazdy</h2>
            <p>Formalne jazdy w najbliższych 30 dniach.</p>
            <p v-if="!blocked && !lessons.length">
              Brak zaplanowanych formalnych jazd.
            </p>
            <article
              v-for="lesson in lessons"
              :key="lesson.id"
            >
              <strong>{{ dateLabel(lesson) }}</strong>
              <span>{{ lesson.duration_minutes }} min</span>
            </article>
            <p v-if="truncated">
              Lista ograniczona do pierwszych 100 wyników.
            </p>
          </section>
        </template>
      </template>
    </template>
  </main>
</template>

<style scoped>
.learner-workspace { max-width: 720px; margin: auto; padding: 20px; color: #17212b; }
.learner-workspace header { padding: 12px 0; }
.brand { font-weight: 700; }
.learner-workspace h1 { font-size: 28px; margin: 8px 0; }
.learner-workspace h2 { font-size: 20px; margin: 0 0 12px; }
.learner-workspace section { padding: 16px; border: 1px solid #dfe3e8; background: white; margin-bottom: 16px; border-radius: 6px; }
.learner-workspace label { display: grid; min-width: 0; gap: 6px; }
.learner-workspace select { width: 100%; min-width: 0; box-sizing: border-box; }
.learner-workspace select, .learner-workspace button { min-height: 44px; padding: 10px; max-width: 100%; border: 1px solid #aeb8c2; background: white; border-radius: 4px; color: inherit; }
.learner-workspace button { cursor: pointer; margin-top: 8px; }
.learner-workspace button.primary { background: #efc54f; border-color: #efc54f; font-weight: 600; }
.learner-workspace button:disabled { opacity: .55; cursor: not-allowed; }
.learner-workspace article { display: grid; gap: 6px; border-top: 1px solid #dfe3e8; padding: 12px 0; }
.message { padding: 12px; border-left: 4px solid #546170; }
.message.error { border-color: #b42318; }
.message.success { border-color: #008554; }
@media (max-width: 480px) { .learner-workspace { padding: 12px; } .learner-workspace button { width: 100%; } }
</style>
