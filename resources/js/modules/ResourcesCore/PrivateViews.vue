<script setup lang="ts" generic="T extends object">
import { ref, shallowRef } from 'vue'
import { api, ApiError } from './api'

type View = { name: string; filters: T }
type Snapshot = { revision: string; items: View[] }
const props = defineProps<{ area: string; label: string; filters: T; busy: boolean; canViewTeam: boolean; canManageTeam: boolean }>()
const emit = defineEmits<{ apply: [filters: T] }>()
const snapshot = shallowRef<Snapshot>()
const pending = ref(false)
const message = ref('')
const selected = ref(-1)
const name = ref('')
const team = ref(false)

function choose(index: number) {
  selected.value = index
  name.value = snapshot.value?.items[index]?.name ?? ''
}

async function openScope(shared: boolean) {
  if (pending.value || props.busy) return
  team.value = shared
  snapshot.value = undefined
  selected.value = -1
  await run('open')
}

async function run(action: 'open' | 'apply' | 'create' | 'update' | 'delete') {
  if (pending.value || props.busy) return
  const previous = snapshot.value
  const index = selected.value
  if (action === 'delete' && !window.confirm('Usunąć wybrany widok?')) return
  pending.value = true
  message.value = ''
  try {
    const path = '/api/v1/private-views/' + props.area + (team.value ? '/team' : '')
    if (!previous || action === 'open' || action === 'apply') {
      const current = (await api<Snapshot>(path)).data
      snapshot.value = current
      choose(team.value && !props.canManageTeam && current.items.length > 0 ? 0 : -1)
      if (action === 'apply') {
        const view = current.items[index]
        if (previous?.revision !== current.revision || !view || props.busy) {
          message.value = 'Lista lub uprawnienia zmieniły się. Wybierz widok ponownie.'
          return
        }
        choose(index)
        emit('apply', view.filters)
      }
      return
    }
    const items = previous.items.slice()
    const item = { name: name.value.trim(), filters: props.filters }
    if (action === 'create') items.push(item)
    else if (action === 'delete') items.splice(index, 1)
    else items[index] = item
    snapshot.value = (await api<Snapshot>(path, {
      method: 'PUT', body: JSON.stringify({ revision: previous.revision, items }),
    })).data
    choose(action === 'create' ? items.length - 1 : action === 'delete' ? -1 : index)
    message.value = action === 'delete' ? 'Usunięto widok.' : 'Zapisano widok.'
  } catch (error: unknown) {
    if (error instanceof ApiError && error.status === 422) {
      message.value = 'Sprawdź filtry i unikalną nazwę. Limit to 32 widoki.'
    } else {
      snapshot.value = undefined
      choose(-1)
      message.value = error instanceof ApiError && error.status === 409
        ? 'Widoki lub szkoła zmieniły się. Otwórz listę ponownie.'
        : 'Nie udało się otworzyć lub zapisać widoków. Sprawdź dostęp.'
    }
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <section
    class="private-views"
    :aria-label="(team ? 'Widoki zespołowe · ' : 'Moje widoki · ') + label"
  >
    <div class="view-scope-actions">
      <button
        type="button"
        class="button ghost"
        :aria-pressed="!team"
        :disabled="busy || pending"
        @click="openScope(false)"
      >
        Moje widoki
      </button>
      <button
        v-if="canViewTeam"
        type="button"
        class="button ghost"
        :aria-pressed="team"
        :disabled="busy || pending"
        @click="openScope(true)"
      >
        Widoki zespołowe
      </button>
      <button
        v-if="snapshot"
        type="button"
        class="button ghost"
        :disabled="busy || pending"
        @click="snapshot = undefined"
      >
        Zamknij
      </button>
    </div>
    <fieldset
      v-if="snapshot"
      :disabled="busy || pending"
    >
      <legend>{{ team ? 'Współdzielone w tej szkole' : 'Widoczne tylko dla Ciebie w tej szkole' }}</legend>
      <label>Widok
        <select
          v-model="selected"
          @change="choose(selected)"
        >
          <option
            v-if="!team || canManageTeam"
            :value="-1"
          >Nowy widok</option>
          <option
            v-for="(item, index) in snapshot.items"
            :key="item.name"
            :value="index"
          >
            {{ item.name }}
          </option>
        </select>
      </label>
      <button
        type="button"
        class="button ghost"
        :disabled="selected < 0"
        @click="run('apply')"
      >
        Zastosuj widok
      </button>
      <label v-if="!team || canManageTeam">Nazwa widoku
        <input
          v-model="name"
          maxlength="60"
          autocomplete="off"
          placeholder="Bez danych osobowych"
        >
      </label>
      <button
        v-if="!team || canManageTeam"
        type="button"
        class="button primary"
        :disabled="!name.trim()"
        @click="run('create')"
      >
        Zapisz jako nowy
      </button>
      <button
        v-if="!team || canManageTeam"
        type="button"
        class="button ghost"
        :disabled="selected < 0 || !name.trim()"
        @click="run('update')"
      >
        Zastąp nazwę i filtry
      </button>
      <button
        v-if="!team || canManageTeam"
        type="button"
        class="button ghost"
        :disabled="selected < 0"
        @click="run('delete')"
      >
        Usuń widok
      </button>
      <small v-if="area === 'leads' || area === 'students'">
        Zastosowanie widoku czyści wyszukiwanie{{ area === 'leads' ? ' oraz kod źródła' : '' }}.
      </small>
    </fieldset>
    <span aria-live="polite">{{ message }}</span>
  </section>
</template>

<style scoped>
.private-views { margin-block: 0.75rem; }
.private-views .view-scope-actions { display: flex; flex-wrap: wrap; gap: 0.5rem; }
.private-views fieldset { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: end; border: 0; min-width: 0; }
.private-views label { display: grid; gap: 0.25rem; min-width: 0; }
.private-views select, .private-views input { max-width: 100%; padding: 0.5rem; }
.private-views small { flex-basis: 100%; }
</style>
