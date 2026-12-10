<script setup lang="ts">
import { ref } from 'vue'
import { api } from '../ResourcesCore/api'

defineProps<{ staff: { id: string; first_name: string; last_name: string }[] }>()
defineEmits<{ close: [] }>()

const instructor = ref('')
const enabled = ref<boolean | null>(null)
const busy = ref(false)
const error = ref('')
const address = ref('')
const copied = ref(false)
const confirmAction = ref<'enable' | 'rotate' | 'disable' | null>(null)

function endpoint(): string {
  return '/api/v1/calendar/instructors/' + encodeURIComponent(instructor.value) + '/subscription'
}

async function load(): Promise<void> {
  enabled.value = null
  address.value = ''
  copied.value = false
  error.value = ''
  confirmAction.value = null
  if (!instructor.value) return
  busy.value = true
  try {
    const result = await api<{ enabled: boolean }>(endpoint())
    enabled.value = result.data.enabled
  } catch {
    error.value = 'Nie można odczytać subskrypcji. Sprawdź uprawnienia.'
  } finally {
    busy.value = false
  }
}

async function change(): Promise<void> {
  if (!confirmAction.value || busy.value || enabled.value === null) return
  const activate = confirmAction.value !== 'disable'
  confirmAction.value = null
  busy.value = true
  error.value = ''
  address.value = ''
  copied.value = false
  try {
    // Resolve the current organization before creating a new credential.
    const organization = await api<{ id: string }>('/api/v1/organization')
    const result = await api<{ enabled: boolean; token?: string }>(endpoint(), {
      method: 'PUT',
      body: JSON.stringify({ enabled: activate }),
    })
    enabled.value = result.data.enabled
    if (activate && result.data.token) {
      const url = new URL('/calendar/subscriptions/' + encodeURIComponent(organization.data.id) + '/' + encodeURIComponent(instructor.value) + '.ics', window.location.origin)
      url.searchParams.set('token', result.data.token)
      address.value = url.toString()
    }
  } catch {
    enabled.value = null
    error.value = 'Nie udało się potwierdzić operacji. Odczytaj status ponownie.'
  } finally {
    busy.value = false
  }
}

async function copyAddress(): Promise<void> {
  try {
    await navigator.clipboard.writeText(address.value)
    copied.value = true
  } catch {
    error.value = 'Skopiuj adres ręcznie z pola poniżej.'
  }
}
</script>

<template>
  <section
    class="subscription-panel"
    data-testid="calendar-subscription"
  >
    <h2>Subskrypcje kalendarza</h2>
    <p>Dodaj prywatny adres ICS jako kalendarz z adresu URL w Google Calendar, Outlook lub Apple Calendar. Aktualizacje zależą od aplikacji odbiorcy. Subskrypcja jest tylko do odczytu.</p>
    <p>Każdy posiadacz adresu może odczytać terminy tego pracownika. Nie udostępniaj go publicznie. Adres jest pokazywany tylko po utworzeniu lub odnowieniu.</p>
    <label>
      Pracownik subskrypcji
      <select
        v-model="instructor"
        :disabled="busy"
        @change="load"
      >
        <option value="">
          Wybierz pracownika
        </option>
        <option
          v-for="item in staff"
          :key="item.id"
          :value="item.id"
        >
          {{ item.first_name }} {{ item.last_name }}
        </option>
      </select>
    </label>
    <p
      v-if="enabled !== null"
      role="status"
    >
      {{ enabled ? 'Subskrypcja aktywna' : 'Subskrypcja nieaktywna' }}
    </p>
    <div class="subscription-actions">
      <button
        v-if="enabled === false"
        type="button"
        :disabled="busy"
        @click="confirmAction = 'enable'"
      >
        Włącz subskrypcję
      </button>
      <button
        v-if="enabled === true"
        type="button"
        :disabled="busy"
        @click="confirmAction = 'rotate'"
      >
        Odnów adres
      </button>
      <button
        v-if="enabled === true"
        type="button"
        :disabled="busy"
        @click="confirmAction = 'disable'"
      >
        Wyłącz subskrypcję
      </button>
      <button
        v-if="instructor && enabled === null"
        type="button"
        :disabled="busy"
        @click="load"
      >
        Odczytaj status
      </button>
      <button
        type="button"
        :disabled="busy"
        @click="$emit('close')"
      >
        Zamknij subskrypcje
      </button>
    </div>
    <div v-if="confirmAction">
      <p>{{ confirmAction === 'enable' ? 'Utworzyć prywatny adres kalendarza?' : 'Dotychczasowy adres przestanie działać. Kontynuować?' }}</p>
      <button
        type="button"
        :disabled="busy"
        @click="change"
      >
        Potwierdź zmianę subskrypcji
      </button>
      <button
        type="button"
        @click="confirmAction = null"
      >
        Anuluj
      </button>
    </div>
    <div v-if="address">
      <label>
        Prywatny adres ICS
        <input
          :value="address"
          readonly
          autocomplete="off"
          spellcheck="false"
        >
      </label>
      <button
        type="button"
        @click="copyAddress"
      >
        Kopiuj adres ICS
      </button>
      <p v-if="copied">
        Skopiowano adres.
      </p>
    </div>
    <p
      v-if="error"
      role="alert"
    >
      {{ error }}
    </p>
  </section>
</template>

<style scoped>
.subscription-panel { padding: 1rem; border: 1px solid #d1d5db; border-radius: 8px; margin-bottom: 1rem; }
.subscription-panel label { display: grid; gap: .35rem; margin: .75rem 0; }
.subscription-panel input, .subscription-panel select { width: 100%; max-width: 100%; }
.subscription-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
</style>
