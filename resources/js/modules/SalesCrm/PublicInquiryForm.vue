<script setup lang="ts">
import { ref, watch } from 'vue'
import { api } from '../ResourcesCore/api'

const props = defineProps<{ publicToken: string }>()

const firstName = ref('')
const lastName = ref('')
const phone = ref('')
const email = ref('')
const message = ref('')
const consent = ref(false)
const busy = ref(false)
const submitted = ref(false)
const error = ref('')
const idempotencyKey = ref('')
const inquiryId = ref('')

watch([firstName, lastName, phone, email, message, consent], () => {
  idempotencyKey.value = ''
})

async function submit(): Promise<void> {
  if (busy.value) return
  error.value = ''
  if (!/^[A-Za-z0-9]{48}$/.test(props.publicToken)) {
    error.value = 'Ten link formularza jest nieprawidłowy lub niekompletny.'
    return
  }
  if (!phone.value.trim() && !email.value.trim()) {
    error.value = 'Podaj numer telefonu lub adres e-mail.'
    return
  }
  if (!consent.value) {
    error.value = 'Zaznacz zgodę na kontakt w sprawie tego zapytania.'
    return
  }

  busy.value = true
  if (!idempotencyKey.value) idempotencyKey.value = crypto.randomUUID()
  try {
    const response = await api<{ data: { id: string; status: string } }>(
      '/api/v1/public/inquiries',
      {
        method: 'POST',
        headers: {
          'Idempotency-Key': idempotencyKey.value,
          'X-Public-Inquiry-Token': props.publicToken,
        },
        body: JSON.stringify({
          first_name: firstName.value.trim(),
          last_name: lastName.value.trim(),
          phone: phone.value.trim() || null,
          email: email.value.trim() || null,
          message: message.value.trim() || null,
          consent: consent.value,
        }),
        redirectOnUnauthorized: false,
      },
    )
    inquiryId.value = response.data.data.id
    submitted.value = true
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : 'Nie udało się wysłać zapytania.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="public-inquiry-shell">
    <section class="public-inquiry-card">
      <a
        class="public-inquiry-brand"
        href="/"
      >
        OSK Panel
      </a>
      <template v-if="submitted">
        <div
          class="public-inquiry-success"
          role="status"
        >
          <h1>Dziękujemy za zapytanie</h1>
          <p>
            Przekazaliśmy je do weryfikacji biura OSK. Pracownik skontaktuje się z Tobą, jeśli szkoła podejmie obsługę zgłoszenia.
          </p>
          <p class="public-inquiry-reference">
            Numer zgłoszenia: <strong>{{ inquiryId }}</strong>
          </p>
          <p>
            Wysłanie formularza nie oznacza zapisu na kurs ani utworzenia konta kursanta.
          </p>
        </div>
      </template>
      <template v-else>
        <header>
          <p class="eyebrow">
            Kontakt z ośrodkiem szkolenia kierowców
          </p>
          <h1>Wyślij zapytanie</h1>
          <p>
            Podaj dane kontaktowe. Twoje zgłoszenie trafi do biura do sprawdzenia — nie utworzy automatycznie leada ani zapisu na kurs.
          </p>
        </header>

        <form
          class="public-inquiry-form"
          @submit.prevent="submit"
        >
          <div class="public-inquiry-fields">
            <label>
              Imię
              <input
                v-model="firstName"
                autocomplete="given-name"
                maxlength="80"
                required
              >
            </label>
            <label>
              Nazwisko
              <input
                v-model="lastName"
                autocomplete="family-name"
                maxlength="80"
                required
              >
            </label>
            <label>
              Telefon
              <input
                v-model="phone"
                autocomplete="tel"
                inputmode="tel"
                maxlength="40"
                type="tel"
              >
            </label>
            <label>
              E-mail
              <input
                v-model="email"
                autocomplete="email"
                maxlength="254"
                type="email"
              >
            </label>
            <label class="public-inquiry-wide">
              Wiadomość (opcjonalnie)
              <textarea
                v-model="message"
                maxlength="2000"
                rows="4"
              />
            </label>
          </div>

          <label class="public-inquiry-consent">
            <input
              v-model="consent"
              type="checkbox"
              required
            >
            <span>Wyrażam zgodę na kontakt w sprawie przesłanego zapytania.</span>
          </label>

          <p
            v-if="error"
            class="public-inquiry-error"
            role="alert"
          >
            {{ error }}
          </p>
          <button
            class="button primary"
            type="submit"
            :disabled="busy"
          >
            {{ busy ? 'Wysyłanie…' : 'Wyślij zapytanie do biura' }}
          </button>
          <p class="public-inquiry-footnote">
            Dane zostaną przekazane wyłącznie do obsługi tego zapytania. Formularz nie zapisuje Cię na kurs.
          </p>
        </form>
      </template>
    </section>
  </main>
</template>
<style scoped>
.public-inquiry-shell {
  min-height: 100vh;
  display: grid;
  place-items: center;
  padding: 32px 16px;
  background: #f5f6f7;
}
.public-inquiry-card {
  width: min(100%, 720px);
  padding: clamp(24px, 5vw, 48px);
  border: 1px solid #e1e4e8;
  border-radius: 20px;
  background: #fff;
  box-shadow: 0 16px 48px rgb(22 34 51 / 8%);
}
.public-inquiry-brand {
  display: inline-block;
  margin-bottom: 28px;
  color: #17212b;
  font-weight: 800;
  text-decoration: none;
}
.public-inquiry-card h1 {
  margin: 4px 0 12px;
  font-size: clamp(1.7rem, 4vw, 2.2rem);
}
.public-inquiry-card header > p:last-child,
.public-inquiry-success > p {
  color: #596574;
  line-height: 1.6;
}
.public-inquiry-form {
  display: grid;
  gap: 20px;
  margin-top: 28px;
}
.public-inquiry-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px;
}
.public-inquiry-fields label {
  display: grid;
  gap: 7px;
  color: #273443;
  font-weight: 600;
}
.public-inquiry-fields input,
.public-inquiry-fields textarea {
  width: 100%;
  min-width: 0;
  padding: 12px;
  border: 1px solid #cbd2da;
  border-radius: 9px;
  color: #17212b;
  font: inherit;
}
.public-inquiry-wide {
  grid-column: 1 / -1;
}
.public-inquiry-consent {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  color: #273443;
  line-height: 1.5;
}
.public-inquiry-consent input {
  margin-top: 4px;
}
.public-inquiry-error {
  color: #a32626;
}
.public-inquiry-footnote,
.public-inquiry-reference {
  color: #697586;
  font-size: .9rem;
  line-height: 1.5;
}
.public-inquiry-success {
  padding: 12px 0;
}
@media (max-width: 560px) {
  .public-inquiry-fields {
    grid-template-columns: 1fr;
  }
  .public-inquiry-wide {
    grid-column: auto;
  }
}
</style>
