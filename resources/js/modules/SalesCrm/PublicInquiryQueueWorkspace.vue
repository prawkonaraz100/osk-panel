<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api } from '../ResourcesCore/api'

type Settings = { enabled: boolean; token_configured: boolean }
type SettingsUpdate = Settings & { public_token: string | null }
type Inquiry = {
  id: string
  first_name: string
  last_name: string
  phone: string | null
  email: string | null
  message: string | null
  consent_at: string
  received_at: string
}
type QueueResponse = {
  data: Inquiry[]
  meta: { page: number; per_page: number; total: number; last_page: number }
}
type DecisionResponse = { id: string; status: string; lead_id?: string }

const settings = ref<Settings | null>(null)
const inquiries = ref<Inquiry[]>([])
const loading = ref(true)
const saving = ref(false)
const queueLoading = ref(false)
const error = ref('')
const notice = ref('')
const newPublicUrl = ref('')
const rejectId = ref('')
const rejectReason = ref('')
const salesCrmEnabled = document.querySelector<HTMLMetaElement>('meta[name="sales-crm-enabled"]')?.content === 'true'
const pendingCount = computed(() => inquiries.value.length)

function message(cause: unknown): string {
  return cause instanceof Error ? cause.message : 'Nie udało się wykonać operacji.'
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''
  try {
    const [settingsResponse, queueResponse] = await Promise.all([
      api<Settings>('/api/v1/organization/settings/public-inquiries'),
      api<QueueResponse>('/api/v1/public-inquiries'),
    ])
    settings.value = settingsResponse.data
    inquiries.value = queueResponse.data.data
  } catch (cause) {
    error.value = message(cause)
  } finally {
    loading.value = false
  }
}

async function refreshQueue(): Promise<void> {
  queueLoading.value = true
  try {
    const response = await api<QueueResponse>('/api/v1/public-inquiries')
    inquiries.value = response.data.data
  } catch (cause) {
    error.value = message(cause)
  } finally {
    queueLoading.value = false
  }
}

async function saveGate(enabled: boolean, rotateToken = false): Promise<void> {
  saving.value = true
  error.value = ''
  notice.value = ''
  newPublicUrl.value = ''
  try {
    const response = await api<SettingsUpdate>('/api/v1/organization/settings/public-inquiries', {
      method: 'PUT',
      body: JSON.stringify({ enabled, rotate_token: rotateToken }),
    })
    settings.value = { enabled: response.data.enabled, token_configured: response.data.token_configured }
    if (response.data.public_token) {
      newPublicUrl.value = window.location.origin + '/zapytanie#' + response.data.public_token
    }
    notice.value = enabled ? 'Publiczny formularz został włączony dla tego OSK.' : 'Publiczny formularz został wyłączony.'
  } catch (cause) {
    error.value = message(cause)
  } finally {
    saving.value = false
  }
}

async function accept(inquiry: Inquiry): Promise<void> {
  if (saving.value) return
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    const response = await api<DecisionResponse>('/api/v1/public-inquiries/' + inquiry.id + '/approve', { method: 'POST' })
    notice.value = 'Zgłoszenie zaakceptowane. Utworzono lead ' + response.data.lead_id + '.'
    await refreshQueue()
  } catch (cause) {
    error.value = message(cause)
  } finally {
    saving.value = false
  }
}

async function reject(inquiry: Inquiry): Promise<void> {
  if (saving.value || !rejectReason.value.trim()) return
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    await api<DecisionResponse>('/api/v1/public-inquiries/' + inquiry.id + '/reject', {
      method: 'POST',
      body: JSON.stringify({ reason: rejectReason.value.trim() }),
    })
    notice.value = 'Zgłoszenie zostało odrzucone. Nie utworzono leada.'
    rejectId.value = ''
    rejectReason.value = ''
    await refreshQueue()
  } catch (cause) {
    error.value = message(cause)
  } finally {
    saving.value = false
  }
}

function receivedAt(value: string): string {
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short' }).format(date)
}

onMounted(load)
</script>

<template>
  <div class="app-shell">
    <aside class="sidebar">
      <a
        class="brand"
        href="/"
      >
        OSK <strong>Panel</strong>
      </a>
      <nav
        class="main-nav"
        aria-label="Główna nawigacja"
      >
        <a href="/">Panel główny</a>
        <a href="/kursanci">Kursanci</a>
        <a
          class="active"
          href="/zapytania"
          aria-current="page"
        >
          Zapytania publiczne
        </a>
        <a href="/kalendarz">Kalendarz</a>
        <a href="/ustawienia">Ustawienia</a>
      </nav>
      <div class="sidebar-foot">
        Oddzielna kolejka zgłoszeń
      </div>
    </aside>

    <main class="workspace sales-workspace">
      <header class="workspace-header">
        <div>
          <p class="eyebrow">
            Kontakt z OSK
          </p>
          <h1>Publiczne zapytania</h1>
          <p>
            Każde zgłoszenie wymaga ręcznej weryfikacji. Sam formularz nie tworzy leada ani kursanta.
          </p>
        </div>
        <button
          class="button secondary"
          type="button"
          :disabled="loading || queueLoading"
          @click="load"
        >
          Odśwież
        </button>
      </header>

      <p
        v-if="error"
        class="notice error"
        role="alert"
      >
        {{ error }}
      </p>
      <p
        v-if="notice"
        class="notice success"
        role="status"
      >
        {{ notice }}
      </p>

      <section
        v-if="loading"
        class="sales-card"
      >
        Ładowanie kolejki…
      </section>
      <template v-else>
        <section
          class="sales-card public-inquiry-gate"
          data-testid="public-inquiry-gate"
        >
          <header class="workspace-header">
            <div>
              <p class="eyebrow">
                Niezależna bramka funkcji
              </p>
              <h2>Publiczny formularz OSK</h2>
            </div>
            <span
              class="status-pill"
              :class="settings?.enabled ? 'success' : 'muted'"
            >
              {{ settings?.enabled ? 'Włączony' : 'Wyłączony' }}
            </span>
          </header>
          <p>
            Ta bramka jest niezależna od Sales CRM. Jej włączenie nie aktywuje CRM ani nie nadaje uprawnień pracownikom.
          </p>
          <p v-if="!settings?.token_configured">
            Link formularza nie został jeszcze utworzony.
          </p>
          <div class="public-inquiry-gate-actions">
            <button
              class="button primary"
              type="button"
              :disabled="saving"
              @click="saveGate(!settings?.enabled)"
            >
              {{ settings?.enabled ? 'Wyłącz formularz' : 'Włącz formularz i utwórz link' }}
            </button>
            <button
              v-if="settings?.token_configured"
              class="button secondary"
              type="button"
              :disabled="saving"
              @click="saveGate(!!settings?.enabled, true)"
            >
              Zmień link formularza
            </button>
          </div>
          <div
            v-if="newPublicUrl"
            class="public-inquiry-token"
            data-testid="public-inquiry-token-panel"
          >
            <p>
              Nowy link jest widoczny tylko po utworzeniu lub rotacji. Poprzedni link przestał działać.
            </p>
            <label>
              Link do formularza
              <input
                data-testid="public-inquiry-token"
                :value="newPublicUrl"
                readonly
              >
            </label>
            <a
              :href="newPublicUrl"
              target="_blank"
              rel="noopener noreferrer"
            >
              Otwórz formularz
            </a>
          </div>
          <p class="settings-help">
            Limit publicznych zgłoszeń: 5 na minutę. Link można unieważnić przez rotację lub wyłączenie formularza.
          </p>
        </section>

        <section
          class="sales-card"
          data-testid="public-inquiry-queue"
        >
          <header class="workspace-header">
            <div>
              <p class="eyebrow">
                Weryfikacja biura
              </p>
              <h2>Oczekujące zgłoszenia</h2>
            </div>
            <span class="status-pill">
              {{ pendingCount }}
            </span>
          </header>
          <p
            v-if="!salesCrmEnabled"
            class="muted-copy"
            role="status"
          >
            Możesz przeglądać i odrzucać zgłoszenia. Utworzenie leada wymaga osobnego włączenia Sales CRM dla OSK oraz uprawnienia sales_leads.create.
          </p>
          <p
            v-if="inquiries.length === 0"
            class="muted-copy"
          >
            Brak zgłoszeń oczekujących na weryfikację.
          </p>
          <article
            v-for="inquiry in inquiries"
            :key="inquiry.id"
            class="public-inquiry-item"
            :data-testid="'public-inquiry-' + inquiry.id"
          >
            <header>
              <div>
                <h3>{{ inquiry.first_name }} {{ inquiry.last_name }}</h3>
                <small>Otrzymano: {{ receivedAt(inquiry.received_at) }}</small>
              </div>
              <span class="status-pill muted">
                Oczekuje
              </span>
            </header>
            <p v-if="inquiry.phone">
              Telefon: <a :href="'tel:' + inquiry.phone">{{ inquiry.phone }}</a>
            </p>
            <p v-if="inquiry.email">
              E-mail: <a :href="'mailto:' + inquiry.email">{{ inquiry.email }}</a>
            </p>
            <p
              v-if="inquiry.message"
              class="public-inquiry-message"
            >
              {{ inquiry.message }}
            </p>
            <small>Zgoda na kontakt: {{ receivedAt(inquiry.consent_at) }}</small>
            <div class="public-inquiry-actions">
              <button
                class="button primary"
                type="button"
                :disabled="saving || !salesCrmEnabled"
                @click="accept(inquiry)"
              >
                Zweryfikuj i utwórz lead
              </button>
              <button
                class="button secondary"
                type="button"
                :disabled="saving"
                @click="rejectId = rejectId === inquiry.id ? '' : inquiry.id"
              >
                Odrzuć
              </button>
            </div>
            <form
              v-if="rejectId === inquiry.id"
              class="public-inquiry-reject"
              @submit.prevent="reject(inquiry)"
            >
              <label>
                Powód odrzucenia
                <textarea
                  v-model="rejectReason"
                  maxlength="200"
                  required
                  rows="2"
                />
              </label>
              <button
                class="button secondary"
                type="submit"
                :disabled="saving || !rejectReason.trim()"
              >
                Potwierdź odrzucenie
              </button>
            </form>
          </article>
        </section>
      </template>
    </main>
  </div>
</template>
<style scoped>
.public-inquiry-gate,
.public-inquiry-queue {
  margin-bottom: 20px;
}
.public-inquiry-gate-actions,
.public-inquiry-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 14px;
}
.public-inquiry-token {
  display: grid;
  gap: 8px;
  margin-top: 16px;
  padding: 16px;
  border: 1px solid #e0c15a;
  border-radius: 12px;
  background: #fffaf0;
}
.public-inquiry-token label,
.public-inquiry-reject label {
  display: grid;
  gap: 6px;
}
.public-inquiry-token input,
.public-inquiry-reject textarea {
  width: 100%;
  padding: 10px;
  border: 1px solid #cbd2da;
  border-radius: 8px;
}
.public-inquiry-item {
  display: grid;
  gap: 10px;
  padding: 18px 0;
  border-top: 1px solid #e5e8ec;
}
.public-inquiry-item header {
  display: flex;
  justify-content: space-between;
  gap: 16px;
}
.public-inquiry-item h3 {
  margin: 0;
}
.public-inquiry-item p {
  margin: 0;
}
.public-inquiry-message {
  white-space: pre-wrap;
}
.public-inquiry-reject {
  display: grid;
  gap: 10px;
  max-width: 520px;
  padding: 12px;
  border-radius: 10px;
  background: #f5f6f7;
}
@media (max-width: 640px) {
  .public-inquiry-item header {
    align-items: flex-start;
    flex-direction: column;
  }
}
</style>
