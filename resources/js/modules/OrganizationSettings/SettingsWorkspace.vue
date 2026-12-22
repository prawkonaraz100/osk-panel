<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ApiError, api } from '../ResourcesCore/api'

type AcceptedTerm = {
  version: string
  accepted_at: string
  accepted_by_user_id: string
  document_url: string | null
}

type LearnerBookingSettings = {
  enabled: boolean
  effective_enabled: boolean
  global_enabled: boolean
  can_manage: boolean
  mode: 'office_approval' | 'instant'
  max_upcoming_bookings: number
  minimum_booking_notice_hours: number
  cancellation_cutoff_hours: number
  reschedule_cutoff_hours: number
}

type SettingsProjection = {
  version: number
  learner_booking: LearnerBookingSettings
  basic_data: {
    first_name: string
    last_name: string
    email: string
  }
  company_data: {
    company_name: string
    street: string | null
    house_number: string | null
    unit_number: string | null
    city: string | null
    postal_code: string | null
    phone: string | null
  }
  accepted_terms: AcceptedTerm[]
}

type SalesCrmAccess = { enabled: boolean; version: number; can_manage: boolean }

type SettingsForm = {
  first_name: string
  last_name: string
  company_name: string
  street: string
  house_number: string
  unit_number: string
  city: string
  postal_code: string
  phone: string
}

type NotificationPreferences = { booked: boolean; cancelled: boolean; reminder: boolean; schedule_changed: boolean }
const notificationPreferences = ref<NotificationPreferences | null>(null)
const preferenceError = ref('')
const preferenceSaving = ref(false)

async function loadNotificationPreferences(): Promise<void> {
  try {
    notificationPreferences.value = (await api<NotificationPreferences>('/api/v1/notifications/preferences')).data
  } catch (cause) {
    preferenceError.value = describeError(cause)
  }
}

async function saveNotificationPreferences(): Promise<void> {
  if (notificationPreferences.value === null || preferenceSaving.value) return
  preferenceSaving.value = true
  preferenceError.value = ''
  try {
    notificationPreferences.value = (await api<NotificationPreferences>('/api/v1/notifications/preferences', {
      method: 'PUT',
      body: JSON.stringify(notificationPreferences.value),
    })).data
    notice.value = 'Preferencje powiadomień zostały zapisane.'
  } catch (cause) {
    preferenceError.value = describeError(cause)
  } finally {
    preferenceSaving.value = false
  }
}

type FinanceReminderSettings = { version: number; enabled: boolean }
const financeReminders = ref<FinanceReminderSettings | null>(null)
const financeReminderError = ref('')
const financeReminderLoading = ref(false)

async function loadFinanceReminders(): Promise<void> {
  financeReminderLoading.value = true
  financeReminderError.value = ''
  financeReminders.value = null
  try {
    financeReminders.value = (await api<FinanceReminderSettings>('/api/v1/organization/settings/finance-reminders')).data
  } catch (cause) {
    if (!(cause instanceof ApiError && [401, 403, 404].includes(cause.status))) {
      financeReminderError.value = describeError(cause)
    }
  } finally {
    financeReminderLoading.value = false
  }
}

async function updateFinanceReminders(): Promise<void> {
  const current = financeReminders.value
  if (!current || saving.value || financeReminderLoading.value) return
  const enabled = !current.enabled
  if (!window.confirm(enabled
    ? 'Włączyć ustawienie przypomnień finansowych dla tej szkoły? Uprawnieni pracownicy otrzymają powiadomienia wewnętrzne o terminach płatności i zaległościach.'
    : 'Wyłączyć przypomnienia finansowe dla tej szkoły?')) return
  saving.value = true
  financeReminderError.value = ''
  notice.value = ''
  try {
    const response = await api<FinanceReminderSettings>('/api/v1/organization/settings/finance-reminders', {
      method: 'PUT',
      headers: { 'If-Match': `"v${current.version}"` },
      body: JSON.stringify({ enabled }),
    })
    financeReminders.value = response.data
    // Do not advance a stale profile form's version: only advance when both
    // projections originally described the same organization settings revision.
    if (version.value === current.version) version.value = response.data.version
    notice.value = enabled ? 'Ustawienie przypomnień finansowych zostało włączone.' : 'Przypomnienia finansowe zostały wyłączone.'
  } catch (cause) {
    financeReminderError.value = describeError(cause)
  } finally {
    saving.value = false
  }
}

const loading = ref(true)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const version = ref(0)
const email = ref('')
const acceptedTerms = ref<AcceptedTerm[]>([])
const learnerBooking = ref<LearnerBookingSettings>({ enabled: false, effective_enabled: false, global_enabled: false, can_manage: false, mode: 'office_approval', max_upcoming_bookings: 4, minimum_booking_notice_hours: 12, cancellation_cutoff_hours: 24, reschedule_cutoff_hours: 24 })
const worktimeSetting = ref({ enabled: false, effective_enabled: false, global_enabled: false, can_manage: false, version: 0 })
const worktimeSettingError = ref('')
const salesCrmAccess = ref<SalesCrmAccess | null>(null)
const salesCrmAccessError = ref('')
const form = ref<SettingsForm>(emptyForm())
const loadedForm = ref<SettingsForm>(emptyForm())

function emptyForm(): SettingsForm {
  return {
    first_name: '',
    last_name: '',
    company_name: '',
    street: '',
    house_number: '',
    unit_number: '',
    city: '',
    postal_code: '',
    phone: '',
  }
}

function text(value: string | null): string {
  return value ?? ''
}

function applyProjection(data: SettingsProjection): void {
  version.value = data.version
  learnerBooking.value = data.learner_booking
  email.value = data.basic_data.email
  acceptedTerms.value = data.accepted_terms
  const next: SettingsForm = {
    first_name: data.basic_data.first_name,
    last_name: data.basic_data.last_name,
    company_name: data.company_data.company_name,
    street: text(data.company_data.street),
    house_number: text(data.company_data.house_number),
    unit_number: text(data.company_data.unit_number),
    city: text(data.company_data.city),
    postal_code: text(data.company_data.postal_code),
    phone: text(data.company_data.phone),
  }
  form.value = { ...next }
  loadedForm.value = { ...next }
}

function describeError(cause: unknown): string {
  if (cause instanceof ApiError) {
    if (cause.status === 409) {
      return 'Ustawienia zmieniły się od czasu ich wczytania. Wczytaj dane ponownie przed kolejnym zapisem.'
    }

    if (cause.status === 403) {
      return 'Nie masz uprawnień do wykonania tej operacji.'
    }

    const firstFieldError = Object.values(cause.fields).flat()[0]
    return firstFieldError ?? cause.message
  }

  return 'Nie udało się wykonać operacji. Spróbuj ponownie.'
}

async function loadSettings(): Promise<void> {
  loading.value = true
  error.value = ''
  notice.value = ''

  try {
    const response = await api<SettingsProjection>('/api/v1/organization/settings')
    applyProjection(response.data)
    await loadFinanceReminders()
    await loadWorktimeSetting()
    await loadSalesCrmAccess()
  } catch (cause) {
    error.value = describeError(cause)
  } finally {
    loading.value = false
  }
}

async function loadSalesCrmAccess(): Promise<void> {
  salesCrmAccessError.value = ''
  salesCrmAccess.value = null
  try {
    salesCrmAccess.value = (await api<SalesCrmAccess>('/api/v1/organization/settings/sales-crm-access')).data
  } catch (cause) {
    if (!(cause instanceof ApiError && [401, 403, 404].includes(cause.status))) {
      salesCrmAccessError.value = describeError(cause)
    }
  }
}

async function updateSalesCrmAccess(): Promise<void> {
  const current = salesCrmAccess.value
  if (!current || saving.value || !current.can_manage) return
  const enabled = !current.enabled
  const confirmation = enabled
    ? 'Jawnie dopuścić Sales CRM dla tej szkoły? To nie nadaje uprawnień pracownikom. Każdy grant pozostaje osobną decyzją w panelu pracownika.'
    : 'Wyłączyć Sales CRM dla tej szkoły? Wszystkie trasy CRM natychmiast odmówią dostępu, a indywidualne granty pozostaną zapisane.'
  if (!window.confirm(confirmation)) return

  saving.value = true
  salesCrmAccessError.value = ''
  try {
    const response = await api<SalesCrmAccess>('/api/v1/organization/settings/sales-crm-access', {
      method: 'PUT',
      idempotent: true,
      headers: { 'If-Match': `"v${current.version}"` },
      body: JSON.stringify({ enabled }),
    })
    salesCrmAccess.value = response.data
    notice.value = enabled
      ? 'Sales CRM został jawnie dopuszczony dla tej szkoły. Uprawnienia pracowników nie zostały zmienione.'
      : 'Sales CRM został wyłączony dla tej szkoły. Uprawnienia pracowników nie zostały zmienione.'
  } catch (cause) {
    salesCrmAccessError.value = describeError(cause)
    await loadSalesCrmAccess()
  } finally {
    saving.value = false
  }
}

async function loadWorktimeSetting(): Promise<void> {
  worktimeSettingError.value = ''
  try {
    worktimeSetting.value = (await api<typeof worktimeSetting.value>('/api/v1/organization/settings/calendar-worktime')).data
  } catch (cause) {
    worktimeSettingError.value = describeError(cause)
  }
}

async function updateWorktimeSetting(): Promise<void> {
  saving.value = true
  worktimeSettingError.value = ''
  try {
    const nextEnabled = !worktimeSetting.value.enabled
    worktimeSetting.value = (await api<typeof worktimeSetting.value>('/api/v1/organization/settings/calendar-worktime', {
      method: 'PUT',
      headers: { 'If-Match': `"v${worktimeSetting.value.version}"` },
      body: JSON.stringify({ enabled: nextEnabled }),
    })).data
    notice.value = nextEnabled ? 'Ewidencja czasu pracy została włączona dla tej szkoły.' : 'Ewidencja czasu pracy została wyłączona dla tej szkoły.'
  } catch (cause) {
    worktimeSettingError.value = describeError(cause)
    await loadWorktimeSetting()
  } finally {
    saving.value = false
  }
}

function trimmed(field: keyof SettingsForm): string {
  return form.value[field].trim()
}

function nullable(field: 'unit_number' | 'phone'): string | null {
  const value = trimmed(field)
  return value === '' ? null : value
}

function buildChanges(): {
  basic_data?: Record<string, string>
  company_data?: Record<string, string | null>
} {
  const basic: Record<string, string> = {}
  const company: Record<string, string | null> = {}

  for (const field of ['first_name', 'last_name'] as const) {
    const value = trimmed(field)
    if (value !== loadedForm.value[field]) {
      basic[field] = value
    }
  }

  for (const field of ['company_name', 'street', 'house_number', 'city', 'postal_code'] as const) {
    const value = trimmed(field)
    if (value !== loadedForm.value[field]) {
      company[field] = value
    }
  }

  for (const field of ['unit_number', 'phone'] as const) {
    const value = nullable(field)
    const previous = loadedForm.value[field].trim() === '' ? null : loadedForm.value[field].trim()
    if (value !== previous) {
      company[field] = value
    }
  }

  return {
    ...(Object.keys(basic).length > 0 ? { basic_data: basic } : {}),
    ...(Object.keys(company).length > 0 ? { company_data: company } : {}),
  }
}

async function saveSettings(): Promise<void> {
  error.value = ''
  notice.value = ''

  const payload = buildChanges()
  if (Object.keys(payload).length === 0) {
    notice.value = 'Nie ma zmian do zapisania.'
    return
  }

  saving.value = true

  try {
    const response = await api<SettingsProjection>('/api/v1/organization/settings', {
      method: 'PATCH',
      idempotent: true,
      headers: {
        'If-Match': `"v${version.value}"`,
      },
      body: JSON.stringify(payload),
    })
    applyProjection(response.data)
    await loadFinanceReminders()
    notice.value = 'Ustawienia zostały zapisane.'
  } catch (cause) {
    error.value = describeError(cause)
  } finally {
    saving.value = false
  }
}

async function updateLearnerBooking(): Promise<void> {
  if (!learnerBooking.value.can_manage || !learnerBooking.value.global_enabled || saving.value) {
    return
  }

  const nextEnabled = !learnerBooking.value.enabled
  if (nextEnabled && !window.confirm('Włączyć rezerwację jazd przez kursantów dla tej szkoły? Kursanci będą mogli rezerwować opublikowane wolne terminy.')) {
    return
  }

  error.value = ''
  notice.value = ''
  saving.value = true
  try {
    const response = await api<{ version: number; learner_booking: LearnerBookingSettings }>('/api/v1/organization/settings', {
      method: 'PATCH',
      idempotent: true,
      headers: { 'If-Match': `"v${version.value}"` },
      body: JSON.stringify({ learner_booking_enabled: nextEnabled }),
    })
    version.value = response.data.version
    learnerBooking.value = response.data.learner_booking
    await loadFinanceReminders()
    notice.value = nextEnabled
      ? 'Rezerwacje kursantów zostały włączone dla tej szkoły.'
      : 'Rezerwacje kursantów zostały wyłączone dla tej szkoły.'
  } catch (cause) {
    error.value = describeError(cause)
    await loadSettings()
  } finally {
    saving.value = false
  }
}

async function saveLearnerBookingPolicy(): Promise<void> {
  if (!learnerBooking.value.can_manage || !learnerBooking.value.global_enabled || saving.value) return
  error.value = ''
  notice.value = ''
  saving.value = true
  try {
    const current = learnerBooking.value
    const response = await api<{ version: number; learner_booking: LearnerBookingSettings }>('/api/v1/organization/settings', {
      method: 'PATCH',
      idempotent: true,
      headers: { 'If-Match': `"v${version.value}"` },
      body: JSON.stringify({
        learner_booking_enabled: current.enabled,
        learner_booking_mode: current.mode,
        learner_booking_max_upcoming_bookings: current.max_upcoming_bookings,
        learner_booking_minimum_booking_notice_hours: current.minimum_booking_notice_hours,
        learner_booking_cancellation_cutoff_hours: current.cancellation_cutoff_hours,
        learner_booking_reschedule_cutoff_hours: current.reschedule_cutoff_hours,
      }),
    })
    version.value = response.data.version
    learnerBooking.value = response.data.learner_booking
    notice.value = 'Reguły rezerwacji kursantów zostały zapisane.'
  } catch (cause) {
    error.value = describeError(cause)
    await loadSettings()
  } finally {
    saving.value = false
  }
}

function safeDocumentUrl(value: string | null): string | null {
  if (value === null || !value.startsWith('/') || value.startsWith('//')) {
    return null
  }

  return value
}

function acceptedAt(value: string): string {
  const parsed = new Date(value)
  if (Number.isNaN(parsed.getTime())) {
    return value
  }

  return new Intl.DateTimeFormat('pl-PL', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(parsed)
}

onMounted(loadSettings)
onMounted(loadNotificationPreferences)
</script>

<template>
  <div class="app-shell">
    <aside class="sidebar">
      <a
        class="brand"
        href="/"
      >
        OSK
        <strong>Panel</strong>
      </a>

      <nav
        class="main-nav"
        aria-label="Główna nawigacja"
      >
        <a href="/">Panel główny</a>
        <a href="/kursanci">Kursanci</a>
        <a href="/kalendarz">Kalendarz</a>
        <a href="/zapytania">Zapytania publiczne</a>
        <a href="/historia-zakupow">Historia zakupów</a>
        <a
          class="active"
          href="/ustawienia"
        >
          Ustawienia
        </a>
      </nav>

      <div class="sidebar-foot">
        Stage 5 · Core v1
      </div>
    </aside>

    <main class="workspace settings-workspace">
      <header class="workspace-header">
        <div>
          <div class="eyebrow">
            Konto OSK
          </div>
          <h1>Ustawienia konta</h1>
          <p>
            Dane podstawowe i firmowe działają niezależnie od opcjonalnej integracji PKK.
          </p>
        </div>

        <div class="header-actions">
          <button
            class="button ghost"
            type="button"
            :disabled="loading || saving"
            @click="loadSettings"
          >
            Wczytaj ponownie
          </button>
          <button
            class="button primary"
            type="button"
            :disabled="loading || saving"
            @click="saveSettings"
          >
            {{ saving ? 'Zapisywanie…' : 'Zapisz' }}
          </button>
        </div>
      </header>

      <div
        v-if="notice"
        class="notice success"
        role="status"
      >
        {{ notice }}
      </div>

      <div
        v-if="error"
        class="notice error"
        role="alert"
      >
        {{ error }}
      </div>

      <div
        v-if="loading"
        class="loading-card"
      >
        Ładowanie ustawień…
      </div>

      <div
        v-else
        class="settings-grid"
      >
        <section
          v-if="notificationPreferences"
          class="settings-card"
        >
          <h2>Moje powiadomienia o jazdach</h2>
          <p>Preferencje dotyczą wyłącznie bieżącego OSK i nowych powiadomień.</p>
          <fieldset :disabled="preferenceSaving">
            <label><input
              v-model="notificationPreferences.booked"
              type="checkbox"
            > Nowe rezerwacje</label>
            <label><input
              v-model="notificationPreferences.cancelled"
              type="checkbox"
            > Anulowane rezerwacje</label>
            <label><input
              v-model="notificationPreferences.reminder"
              type="checkbox"
            > Przypomnienia</label>
            <label>
              <input
                v-model="notificationPreferences.schedule_changed"
                type="checkbox"
                data-testid="calendar-schedule-notification-preference"
              >
              Zmiany terminów, przypisań i odwołań jazd (tylko w aplikacji)
            </label>
            <p class="settings-help">
              Preferencja jest domyślnie wyłączona; powiadomienia wymagają też włączenia globalnego przełącznika systemowego.
            </p>
          </fieldset>
          <p
            v-if="preferenceError"
            role="alert"
          >
            {{ preferenceError }}
          </p>
          <button
            class="button primary"
            type="button"
            :disabled="preferenceSaving"
            @click="saveNotificationPreferences"
          >
            Zapisz preferencje
          </button>
        </section>
        <section
          v-if="financeReminders || financeReminderError"
          class="settings-card"
          data-testid="finance-reminder-settings"
        >
          <header class="settings-card-head">
            <div>
              <span>Finanse OSK</span>
              <h2>Przypomnienia o płatnościach</h2>
            </div>
            <span
              v-if="financeReminders"
              class="status-pill"
              :class="financeReminders.enabled ? 'success' : 'muted'"
            >
              {{ financeReminders.enabled ? 'Włączone' : 'Wyłączone' }}
            </span>
          </header>
          <p class="settings-explanation">
            Ustawienie dotyczy tylko tej szkoły i domyślnie jest wyłączone.
            Powiadomienia wewnętrzne dotyczą należności z terminem w ciągu najbliższych trzech dni oraz zaległości.
            Nie są wysyłane wiadomości SMS ani e-mail.
          </p>
          <p
            v-if="financeReminderError"
            role="alert"
          >
            {{ financeReminderError }}
          </p>
          <button
            v-if="financeReminders"
            class="button"
            :class="financeReminders.enabled ? 'ghost' : 'primary'"
            type="button"
            :disabled="saving || financeReminderLoading || !!financeReminderError"
            @click="updateFinanceReminders"
          >
            {{ financeReminders.enabled ? 'Wyłącz przypomnienia finansowe' : 'Włącz przypomnienia finansowe' }}
          </button>
          <button
            v-if="financeReminderError"
            class="button ghost"
            type="button"
            :disabled="saving || financeReminderLoading"
            @click="loadFinanceReminders"
          >
            Wczytaj ustawienie przypomnień ponownie
          </button>
        </section>

        <section class="settings-card settings-booking-card">
          <header class="settings-card-head">
            <div>
              <span>Rezerwacje online</span>
              <h2>Rezerwacja jazd przez kursantów</h2>
            </div>
            <span
              class="status-pill"
              :class="learnerBooking.effective_enabled ? 'success' : 'muted'"
            >
              {{ learnerBooking.effective_enabled ? 'Włączone' : 'Wyłączone' }}
            </span>
          </header>

          <p class="settings-explanation">
            Pozwala kursantom zalogowanym do swojego konta przeglądać opublikowane przez OSK wolne terminy
            i samodzielnie rezerwować, przekładać oraz anulować przyszłe jazdy. Ustawienie dotyczy tylko tej szkoły.
            Domyślnie jest wyłączone.
          </p>

          <p
            v-if="!learnerBooking.global_enabled"
            class="muted-copy"
            role="status"
          >
            Globalny wyłącznik awaryjny jest aktywny: rezerwacje są zablokowane na poziomie całej aplikacji,
            niezależnie od ustawienia tej szkoły.
          </p>
          <p
            v-else-if="!learnerBooking.can_manage"
            class="muted-copy"
          >
            Zmiany może wprowadzać wyłącznie właściciel lub administrator OSK.
          </p>

          <button
            class="button"
            :class="learnerBooking.enabled ? 'ghost' : 'primary'"
            type="button"
            :disabled="saving || !learnerBooking.can_manage || !learnerBooking.global_enabled"
            @click="updateLearnerBooking"
          >
            {{ saving ? 'Zapisywanie…' : (learnerBooking.enabled ? 'Wyłącz rezerwacje kursantów' : 'Włącz rezerwacje kursantów') }}
          </button>
          <div class="settings-booking-policy">
            <label>
              Tryb rezerwacji
              <select
                v-model="learnerBooking.mode"
                :disabled="saving || !learnerBooking.can_manage"
              >
                <option value="office_approval">Wniosek do biura — zatwierdzenie przez OSK</option>
                <option value="instant">Automatyczna rezerwacja — natychmiastowe potwierdzenie</option>
              </select>
            </label>
            <label>
              Maksymalna liczba przyszłych rezerwacji kursanta
              <input
                v-model.number="learnerBooking.max_upcoming_bookings"
                type="number"
                min="1"
                max="12"
                :disabled="saving || !learnerBooking.can_manage"
              >
            </label>
            <label>
              Minimalne wyprzedzenie rezerwacji (godziny)
              <input
                v-model.number="learnerBooking.minimum_booking_notice_hours"
                type="number"
                min="0"
                max="168"
                :disabled="saving || !learnerBooking.can_manage"
              >
            </label>
            <label>
              Granica anulowania przed jazdą (godziny)
              <input
                v-model.number="learnerBooking.cancellation_cutoff_hours"
                type="number"
                min="0"
                max="168"
                :disabled="saving || !learnerBooking.can_manage"
              >
            </label>
            <label>
              Granica zmiany terminu przed jazdą (godziny)
              <input
                v-model.number="learnerBooking.reschedule_cutoff_hours"
                type="number"
                min="0"
                max="168"
                :disabled="saving || !learnerBooking.can_manage"
              >
            </label>
            <button
              class="button secondary"
              type="button"
              :disabled="saving || !learnerBooking.can_manage || !learnerBooking.global_enabled"
              @click="saveLearnerBookingPolicy"
            >
              Zapisz reguły rezerwacji
            </button>
          </div>
        </section>

        <section class="settings-card settings-booking-card">
          <header class="settings-card-head">
            <div>
              <span>Personel</span>
              <h2>Ewidencja czasu pracy</h2>
            </div>
            <span
              class="status-pill"
              :class="worktimeSetting.effective_enabled ? 'success' : 'muted'"
            >
              {{ worktimeSetting.effective_enabled ? 'Włączona' : 'Wyłączona' }}
            </span>
          </header>
          <p class="settings-explanation">
            Operacyjny rejestr zakończonych przedziałów pracy, przerw, tygodniowych sum i korekt z historią audytową.
            Nie jest modułem płacowym ani deklaracją zgodności ustawowej.
          </p>
          <p
            v-if="!worktimeSetting.global_enabled"
            class="muted-copy"
            role="status"
          >
            Globalny wyłącznik jest wyłączony. Włączenie funkcji dla szkoły nie aktywuje jej bez globalnej zgody.
          </p>
          <p
            v-if="worktimeSettingError"
            class="muted-copy"
            role="alert"
          >
            {{ worktimeSettingError }}
          </p>
          <button
            class="button"
            :class="worktimeSetting.enabled ? 'ghost' : 'primary'"
            type="button"
            :disabled="saving || !worktimeSetting.can_manage"
            @click="updateWorktimeSetting"
          >
            {{ saving ? 'Zapisywanie…' : (worktimeSetting.enabled ? 'Wyłącz ewidencję czasu pracy' : 'Włącz ewidencję czasu pracy') }}
          </button>
        </section>

        <section
          v-if="salesCrmAccess"
          class="settings-card settings-booking-card"
          aria-label="Dostęp do Sales CRM"
        >
          <header class="settings-card-head">
            <div>
              <span>Sprzedaż</span>
              <h2>Dostęp do Sales CRM</h2>
            </div>
            <span
              class="status-pill"
              :class="salesCrmAccess.enabled ? 'success' : 'muted'"
            >
              {{ salesCrmAccess.enabled ? 'Dopuszczony' : 'Wyłączony' }}
            </span>
          </header>
          <p class="settings-explanation">
            CRM jest domyślnie wyłączony dla każdej szkoły. Jawne dopuszczenie tej organizacji nie nadaje żadnych uprawnień użytkownikom.
            Właściciel lub administrator nadal nadaje i odbiera każdą zgodę osobno w ustawieniach konta pracownika.
          </p>
          <p
            v-if="salesCrmAccessError"
            class="muted-copy"
            role="alert"
          >
            {{ salesCrmAccessError }}
          </p>
          <button
            class="button"
            :class="salesCrmAccess.enabled ? 'ghost' : 'primary'"
            type="button"
            :disabled="saving || !salesCrmAccess.can_manage"
            @click="updateSalesCrmAccess"
          >
            {{ saving ? 'Zapisywanie…' : (salesCrmAccess.enabled ? 'Wyłącz Sales CRM dla tej szkoły' : 'Jawnie dopuść Sales CRM dla tej szkoły') }}
          </button>
        </section>

        <section class="settings-card">
          <header class="settings-card-head">
            <div>
              <span>Dane podstawowe</span>
              <h2>Właściciel konta</h2>
            </div>
            <span class="settings-version">wersja {{ version }}</span>
          </header>

          <div class="settings-fields two-columns">
            <label>
              Imię
              <input
                v-model="form.first_name"
                autocomplete="given-name"
                maxlength="120"
                type="text"
              >
            </label>

            <label>
              Nazwisko
              <input
                v-model="form.last_name"
                autocomplete="family-name"
                maxlength="120"
                type="text"
              >
            </label>

            <label class="settings-field-wide">
              Email
              <input
                :value="email"
                autocomplete="email"
                readonly
                type="email"
              >
              <small>
                Adres e-mail jest tylko do odczytu. Zmiana wymaga osobnego, zweryfikowanego procesu tożsamości.
              </small>
            </label>
          </div>
        </section>

        <section class="settings-card">
          <header class="settings-card-head">
            <div>
              <span>Dane firmy</span>
              <h2>Profil OSK</h2>
            </div>
          </header>

          <div class="settings-fields two-columns">
            <label class="settings-field-wide">
              Nazwa firmy
              <input
                v-model="form.company_name"
                maxlength="255"
                type="text"
              >
            </label>

            <label>
              Ulica
              <input
                v-model="form.street"
                autocomplete="address-line1"
                maxlength="255"
                type="text"
              >
            </label>

            <label>
              Nr domu
              <input
                v-model="form.house_number"
                maxlength="32"
                type="text"
              >
            </label>

            <label>
              Nr lokalu
              <input
                v-model="form.unit_number"
                autocomplete="address-line2"
                maxlength="32"
                type="text"
              >
            </label>

            <label>
              Miejscowość
              <input
                v-model="form.city"
                autocomplete="address-level2"
                maxlength="160"
                type="text"
              >
            </label>

            <label>
              Kod pocztowy
              <input
                v-model="form.postal_code"
                autocomplete="postal-code"
                maxlength="20"
                type="text"
              >
            </label>

            <label>
              Telefon
              <input
                v-model="form.phone"
                autocomplete="tel"
                maxlength="40"
                type="tel"
              >
            </label>
          </div>
        </section>

        <section class="settings-card settings-pkk-card">
          <header class="settings-card-head">
            <div>
              <span>Integracje</span>
              <h2>Dane API PKK</h2>
            </div>
            <span class="status-pill muted">Zamrożone</span>
          </header>

          <p class="settings-explanation">
            PKK/PWPW jest opcjonalnym bounded contextem i nie jest wymagane do działania panelu.
            Ten ekran nie odczytuje ani nie zapisuje konfiguracji PKK, dopóki integracja nie zostanie jawnie odblokowana.
          </p>
        </section>

        <section class="settings-card">
          <header class="settings-card-head">
            <div>
              <span>Regulamin</span>
              <h2>Zaakceptowane wersje</h2>
            </div>
          </header>

          <p
            v-if="acceptedTerms.length === 0"
            class="muted-copy"
          >
            Brak zapisanej historii zaakceptowanego regulaminu.
          </p>

          <div
            v-else
            class="settings-terms"
          >
            <article
              v-for="term in acceptedTerms"
              :key="`${term.version}-${term.accepted_at}`"
              class="settings-term-row"
            >
              <div>
                <strong>{{ term.version }}</strong>
                <span>Zaakceptowano {{ acceptedAt(term.accepted_at) }}</span>
              </div>

              <a
                v-if="safeDocumentUrl(term.document_url)"
                class="button ghost small"
                :href="safeDocumentUrl(term.document_url) ?? undefined"
              >
                Zobacz mój regulamin
              </a>
              <span
                v-else
                class="settings-document-unavailable"
              >
                Treść tej wersji nie jest jeszcze dostępna online
              </span>
            </article>
          </div>
        </section>
      </div>
    </main>
  </div>
</template>
