import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'

const root = new URL('../../..', import.meta.url).pathname

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function registerOwner(page, name) {
  const email = 'browser-' + name + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK ' + name)
  await page.getByRole('checkbox').check()
  const registered = responseFor(page, '/api/v1/auth/register', 'POST')
  await page.getByRole('button', { name: 'Utwórz konto' }).click()
  expect((await registered).status()).toBe(201)
  await expect(page.getByRole('status')).toContainText('Konto i organizacja zostały utworzone')
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Licencje' })).toBeVisible()
  const fixture = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(fixture.trim()).toBe('BROWSER_FINANCE_GRANTS=PASS')
  return email
}

function watchProviderCalls(page) {
  const calls = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname.startsWith('/api/v1/pkk') || /pwpw/i.test(url.hostname)) calls.push(url.pathname)
  })
  return calls
}

async function instructorFixture(page, name) {
  // Setup through the real authenticated API, not direct DB writes or mocked responses.
  // Instructor CRUD through UI is a separate BROWSER-E2E-003 scenario.
  const result = await page.evaluate(async (email) => {
    const response = await fetch('/api/v1/staff', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'X-Request-Id': crypto.randomUUID(),
        'Idempotency-Key': crypto.randomUUID(),
      },
      body: JSON.stringify({
        email, first_name: 'Jan', last_name: 'Instruktor',
        staff_type_codes: ['Instructor'], category_ids: [], location_ids: [],
      }),
    })
    return { status: response.status, data: await response.json() }
  }, 'instructor-' + name + '@example.test')
  expect(result.status).toBe(201)
  expect(result.data.id).toBeTruthy()
  return result.data.id
}

async function locationFixture(page, name) {
  const result = await page.evaluate(async (locationName) => {
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
      'X-Request-Id': crypto.randomUUID(),
      'Idempotency-Key': crypto.randomUUID(),
    }
    const typesResponse = await fetch('/api/v1/location-types', { headers: { Accept: 'application/json' } })
    const typesBody = await typesResponse.json()
    const types = Array.isArray(typesBody) ? typesBody : (typesBody.data ?? [])
    const type = types.find(item => item.active !== false)
    if (!typesResponse.ok || !type) return { status: typesResponse.status, error: 'No active location type' }
    const response = await fetch('/api/v1/locations', {
      method: 'POST',
      headers,
      body: JSON.stringify({
        type_code: type.code,
        name: locationName,
        street_and_number: '1 Testowa',
        postal_code: '05-800',
        city_reference: 'Pruszkow',
      }),
    })
    return { status: response.status, data: await response.json() }
  }, name)
  expect(result.status).toBe(201)
  expect(result.data.id).toBeTruthy()
  return result.data
}

async function studentFields(dialog, surname) {
  await dialog.getByLabel('Imię *', { exact: true }).fill('Maria')
  await dialog.getByLabel('Nazwisko *', { exact: true }).fill(surname)
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await expect(dialog.getByLabel('PESEL', { exact: true })).toBeDisabled()
  await dialog.getByLabel('Data urodzenia *').fill('1999-05-17')
}

async function courseFields(dialog, instructorId, pkk) {
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill(pkk)
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-11T10:00')
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructorId)
}

function assertCourse(course, studentId, instructorId, pkk) {
  expect(course).toMatchObject({
    student_id: studentId,
    training_type: 'basic',
    driving_category_code: 'B',
    lead_instructor_id: instructorId,
    declared_theory_minutes: 1350,
    declared_practical_minutes: 1800,
    pkk_reference_masked: '*'.repeat(pkk.length - 4) + pkk.slice(-4),
  })
  expect(JSON.stringify(course)).not.toContain(pkk)
}

test('organization settings persist, reject stale version and keep PKK provider frozen', async ({ page, context }) => {
  const email = await registerOwner(page, 'settings')
  const providerCalls = watchProviderCalls(page)
  const read = responseFor(page, '/api/v1/organization/settings')
  await page.getByRole('link', { name: 'Ustawienia', exact: true }).click()
  const original = await read
  expect(original.status()).toBe(200)
  const initial = await original.json()
  expect(initial.version).toBe(1)
  expect(initial).not.toHaveProperty('pkk_api_data')
  await expect(page.getByRole('heading', { name: 'Ustawienia konta' })).toBeVisible()
  const emailInput = page.locator('input[autocomplete="email"][type="email"]')
  await expect(emailInput).toHaveValue(email)
  await expect(emailInput).not.toBeEditable()
  await expect(page.getByText('Zamrożone', { exact: true })).toBeVisible()
  await expect(page.getByText('sample-terms-v1', { exact: true })).toBeVisible()

  const stale = await context.newPage()
  const staleCalls = watchProviderCalls(stale)
  await stale.goto('/ustawienia')
  await expect(stale.getByLabel('Nazwa firmy')).toHaveValue('OSK settings')

  await page.getByLabel('Nazwa firmy').fill('OSK settings updated')
  const patch = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const saved = await patch
  expect(saved.status()).toBe(200)
  expect(saved.request().headers()['if-match']).toBe('"v1"')
  expect(saved.request().headers()['idempotency-key']).toBeTruthy()
  expect(saved.request().postDataJSON()).toEqual({ company_data: { company_name: 'OSK settings updated' } })
  expect(await saved.json()).toMatchObject({ version: 2, company_data: { company_name: 'OSK settings updated' } })
  await expect(page.getByRole('status').filter({ hasText: 'Ustawienia zostały zapisane' })).toBeVisible()

  await stale.getByLabel('Nazwa firmy').fill('Stale value must not persist')
  const conflict = responseFor(stale, '/api/v1/organization/settings', 'PATCH')
  await stale.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await conflict).status()).toBe(409)
  await expect(stale.getByRole('alert')).toContainText('Wczytaj dane ponownie')
  await stale.getByRole('button', { name: 'Wczytaj ponownie' }).click()
  await expect(stale.getByLabel('Nazwa firmy')).toHaveValue('OSK settings updated')
  await page.reload()
  await expect(page.getByLabel('Nazwa firmy')).toHaveValue('OSK settings updated')
  expect([...providerCalls, ...staleCalls]).toEqual([])
  await stale.close()
})

test('create student without PESEL, add manual PKK course and verify masked persisted projection', async ({ page }) => {
  await registerOwner(page, 'manual-course')
  const instructor = await instructorFixture(page, 'manual-course')
  const providerCalls = watchProviderCalls(page)
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Wyszukano 0 kursantów' })).toBeVisible()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Manualna')
  const create = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const studentResponse = await create
  expect(studentResponse.status()).toBe(201)
  expect(studentResponse.request().headers()['idempotency-key']).toBeTruthy()
  await expect(page).toHaveURL(url => {
    const parts = url.pathname.split('/').filter(Boolean)
    return parts.length === 2 && parts[0] === 'kursanci' && /^[0-9a-f-]{36}$/.test(parts[1])
  })
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const persistedStudent = await page.request.get('/api/v1/students/' + studentId, { headers: { Accept: 'application/json' } })
  expect(persistedStudent.status()).toBe(200)
  const student = await persistedStudent.json()
  expect(student).toMatchObject({ id: studentId, first_name: 'Maria', last_name: 'Manualna', no_pesel: true, birth_date: '1999-05-17' })
  await expect(page.getByText('Brak przypisanego kursu.', { exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  const pkk = 'BROWSER-MANUAL-PKK-7812'
  await courseFields(dialog, instructor, pkk)
  const path = '/api/v1/students/' + student.id + '/course-enrollments'
  const created = responseFor(page, path, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseResponse = await created
  expect(courseResponse.status()).toBe(201)
  expect(courseResponse.request().headers()['idempotency-key']).toBeTruthy()
  const course = await courseResponse.json()
  assertCourse(course, student.id, instructor, pkk)
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Kurs został dodany.', { exact: true })).toBeVisible()
  await page.reload()
  const row = page.locator('.course-row')
  await expect(row).toHaveCount(1)
  await expect(row).toContainText(course.pkk_reference_masked)
  await expect(row).not.toContainText(pkk)
  const detail = await page.request.get('/api/v1/course-enrollments/' + course.id, { headers: { Accept: 'application/json' } })
  expect(detail.status()).toBe(200)
  assertCourse(await detail.json(), student.id, instructor, pkk)
  await row.getByRole('button', { name: 'Edytuj', exact: true }).click()
  await expect(dialog.getByLabel(/^PKK \*/)).toHaveValue('')
  expect(providerCalls).toEqual([])
})

test('formal student identity can switch PESEL branches without losing birth date or course binding', async ({ page }) => {
  await registerOwner(page, 'formal-identity')
  const instructor = await instructorFixture(page, 'formal-identity')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Tozsamosc')
  const created = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await created).status()).toBe(201)
  await expect(page).toHaveURL(url => {
    const parts = url.pathname.split('/').filter(Boolean)
    return parts.length === 2 && parts[0] === 'kursanci' && /^[0-9a-f-]{36}$/.test(parts[1])
  })
  const studentId = new URL(page.url()).pathname.split('/').pop()

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-IDENTITY-PKK-7812')
  const courseCreated = responseFor(page, '/api/v1/students/' + studentId + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  expect((await courseCreated).status()).toBe(201)

  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  await expect(dialog.getByLabel('Data urodzenia *')).toHaveValue('1999-05-17')
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).uncheck()
  await dialog.getByLabel('PESEL', { exact: true }).fill('44051401458')
  const toPesel = responseFor(page, '/api/v1/students/' + studentId, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const toPeselResponse = await toPesel
  expect(toPeselResponse.status()).toBe(200)
  expect(toPeselResponse.request().postDataJSON()).not.toHaveProperty('birth_date')
  expect(await toPeselResponse.json()).toMatchObject({ no_pesel: false, pesel_masked: '***********', birth_date: '1999-05-17' })
  await expect(page.getByText('***********', { exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  await expect(dialog.getByText(/PESEL jest zapisany i zamaskowany/)).toBeVisible()
  await dialog.getByLabel('Telefon', { exact: true }).fill('500600700')
  const contactEdit = responseFor(page, '/api/v1/students/' + studentId, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const contactResponse = await contactEdit
  expect(contactResponse.status()).toBe(200)
  expect(contactResponse.request().postDataJSON()).not.toHaveProperty('birth_date')
  expect((await contactResponse.json()).birth_date).toBe('1999-05-17')

  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await expect(dialog.getByLabel('Data urodzenia *')).toHaveValue('1999-05-17')
  const toNoPesel = responseFor(page, '/api/v1/students/' + studentId, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const toNoPeselResponse = await toNoPesel
  expect(toNoPeselResponse.status()).toBe(200)
  expect(toNoPeselResponse.request().postDataJSON()).toMatchObject({ no_pesel: true, birth_date: '1999-05-17' })
  expect(await toNoPeselResponse.json()).toMatchObject({ no_pesel: true, pesel_masked: null, birth_date: '1999-05-17' })

  const persistedCourses = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments', { headers: { Accept: 'application/json' } })
  expect(persistedCourses.status()).toBe(200)
  expect(await persistedCourses.json()).toHaveLength(1)
  await expect(page.locator('.course-row')).toHaveCount(1)
})

test('A06 contact and default branch edits preserve the existing course and its own branch', async ({ page }) => {
  await registerOwner(page, 'a06-profile-branch')
  const instructor = await instructorFixture(page, 'a06-profile-branch')
  const initialLocation = await locationFixture(page, 'Oddzial poczatkowy A06')
  const courseLocation = await locationFixture(page, 'Oddzial kursu A06')
  const nextLocation = await locationFixture(page, 'Oddzial docelowy A06')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'A06Oddzial')
  await dialog.getByLabel('E-mail do kontaktu').fill('initial@example.test')
  await dialog.getByLabel('Lokalizacja').selectOption(initialLocation.id)
  const studentCreated = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const studentResponse = await studentCreated
  expect(studentResponse.status()).toBe(201)
  // The UI navigates immediately after the create response. Read the persisted
  // resource through a fresh request instead of consuming a response body after
  // navigation has replaced the browser's network resource.
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const persistedStudent = await page.request.get('/api/v1/students/' + studentId, { headers: { Accept: 'application/json' } })
  expect(persistedStudent.status()).toBe(200)
  const student = await persistedStudent.json()
  expect(student.id).toBe(studentId)

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-A06-COURSE-PKK-7811')
  await dialog.getByLabel('Lokalizacja').selectOption(courseLocation.id)
  const courseCreated = responseFor(page, '/api/v1/students/' + student.id + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseResponse = await courseCreated
  expect(courseResponse.status()).toBe(201)
  const course = await courseResponse.json()

  // Move the existing student to the PESEL branch first. The profile edit
  // below must then omit birth_date while preserving the persisted value.
  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).uncheck()
  await dialog.getByLabel('PESEL', { exact: true }).fill('44051401458')
  const identityUpdate = responseFor(page, '/api/v1/students/' + student.id, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const identityResponse = await identityUpdate
  expect(identityResponse.status()).toBe(200)
  expect(identityResponse.request().postDataJSON()).not.toHaveProperty('birth_date')
  expect(await identityResponse.json()).toMatchObject({ no_pesel: false, birth_date: '1999-05-17' })

  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  await dialog.getByLabel('Telefon', { exact: true }).fill('+48 501 602 703')
  await dialog.getByLabel('E-mail do kontaktu').fill('UPDATED.Contact@Example.Test')
  await dialog.getByLabel('Lokalizacja').selectOption(nextLocation.id)
  const profileUpdate = responseFor(page, '/api/v1/students/' + student.id, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const updatedResponse = await profileUpdate
  expect(updatedResponse.status()).toBe(200)
  expect(updatedResponse.request().postDataJSON()).not.toHaveProperty('birth_date')
  expect(await updatedResponse.json()).toMatchObject({
    id: student.id,
    phone: '+48 501 602 703',
    contact_email: 'updated.contact@example.test',
    default_location_id: nextLocation.id,
  })
  await expect(page.getByText(nextLocation.name, { exact: true })).toBeVisible()

  const persistedCourses = await page.request.get('/api/v1/students/' + student.id + '/course-enrollments', { headers: { Accept: 'application/json' } })
  expect(persistedCourses.status()).toBe(200)
  const courseRows = await persistedCourses.json()
  expect(courseRows).toHaveLength(1)
  expect(courseRows).toMatchObject([{
    id: course.id,
    student_id: student.id,
    location_id: courseLocation.id,
  }])
})
test('create student and first course together through the atomic initial-course form', async ({ page }) => {
  await registerOwner(page, 'initial-course')
  const instructor = await instructorFixture(page, 'initial-course')
  const providerCalls = watchProviderCalls(page)
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Wyszukano 0 kursantów' })).toBeVisible()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Poczatkowa')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  const pkk = 'BROWSER-INITIAL-PKK-6193'
  await courseFields(dialog, instructor, pkk)
  const created = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await created
  expect(response.status()).toBe(201)
  expect(response.request().postDataJSON().initial_course.pkk_number).toBe(pkk)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const persistedStudent = await page.request.get('/api/v1/students/' + studentId, { headers: { Accept: 'application/json' } })
  expect(persistedStudent.status()).toBe(200)
  const student = await persistedStudent.json()
  expect(student).toMatchObject({ id: studentId, first_name: 'Maria', last_name: 'Poczatkowa', no_pesel: true, birth_date: '1999-05-17' })
  await expect(page.locator('.course-row')).toHaveCount(1)
  const courses = await page.request.get('/api/v1/students/' + student.id + '/course-enrollments', { headers: { Accept: 'application/json' } })
  expect(courses.status()).toBe(200)
  const data = await courses.json()
  expect(data).toHaveLength(1)
  assertCourse(data[0], student.id, instructor, pkk)
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Filtry', exact: true }).click()
  const missing = page.getByRole('checkbox', { name: 'Brak zaliczenia wymaganej części egzaminu wewnętrznego' })
  await missing.check()
  const views = page.getByRole('region', { name: 'Moje widoki · kursanci' })
  await views.getByRole('button', { name: 'Moje widoki' }).click()
  await views.getByLabel('Nazwa widoku').fill('Do zaliczenia')
  await views.getByRole('button', { name: 'Zapisz jako nowy' }).click()
  await expect(views).toContainText('Zapisano widok.')
  await page.getByRole('button', { name: 'Zastosuj', exact: true }).click()
  await expect(page.locator('.student-table tbody tr').filter({ hasText: 'Poczatkowa' })).toContainText('Wymaga zaliczenia')
  await missing.uncheck()
  await views.getByRole('button', { name: 'Moje widoki' }).click()
  await views.getByRole('combobox').selectOption({ label: 'Do zaliczenia' })
  const filtered = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/students' && url.searchParams.get('internal_exam_not_passed') === 'true'
  })
  await views.getByRole('button', { name: 'Zastosuj widok' }).click()
  expect((await filtered).status()).toBe(200)
  await expect(missing).toBeChecked()
  const row = page.locator('.student-table tbody tr').filter({ hasText: 'Poczatkowa' })
  await expect(row).toContainText('Wymaga zaliczenia')
  await missing.uncheck()
  await page.getByRole('button', { name: 'Zastosuj', exact: true }).click()
  await expect(row).toContainText('Poczatkowa')
  await expect(row).not.toContainText('Wymaga zaliczenia')
  await row.getByRole('button', { name: 'Podgląd' }).click()
  await page.getByRole('button', { name: 'Wymagania kursu B', exact: true }).click()
  const assessment = page.getByRole('region', { name: 'Realizacja kursu' })
  await expect(assessment).toContainText('Brakuje godzin teorii')
  await expect(assessment).toContainText('Brakuje godzin praktyki')
  await expect(assessment).toContainText('Brak zaliczenia egzaminu teoretycznego')
  await expect(assessment).toContainText('Brak zaliczenia egzaminu praktycznego')
  expect(providerCalls).toEqual([])
})


test('finance reminder switch is explicit, persistent and rejects stale settings', async ({ page, context }) => {
  await registerOwner(page, 'finance-reminders-' + randomBytes(6).toString('hex'))
  const providerCalls = watchProviderCalls(page)
  const path = '/api/v1/organization/settings/finance-reminders'
  await page.goto('/ustawienia')
  const card = page.getByTestId('finance-reminder-settings')
  await expect(card.getByText('Wyłączone', { exact: true })).toBeVisible()
  const stale = await context.newPage()
  await stale.goto('/ustawienia')
  const staleCard = stale.getByTestId('finance-reminder-settings')
  await expect(staleCard.getByText('Wyłączone', { exact: true })).toBeVisible()
  page.once('dialog', dialog => dialog.dismiss())
  await card.getByRole('button', { name: 'Włącz przypomnienia finansowe' }).click()
  const unchanged = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(await unchanged.json()).toMatchObject({ enabled: false, version: 1 })
  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, path, 'PUT')
  await card.getByRole('button', { name: 'Włącz przypomnienia finansowe' }).click()
  const saved = await enabled
  expect(saved.status()).toBe(200)
  expect(saved.request().headers()['if-match']).toBe('"v1"')
  await expect(card.getByText('Włączone', { exact: true })).toBeVisible()
  stale.once('dialog', dialog => dialog.accept())
  const conflict = responseFor(stale, path, 'PUT')
  await staleCard.getByRole('button', { name: 'Włącz przypomnienia finansowe' }).click()
  expect((await conflict).status()).toBe(409)
  await expect(staleCard.getByRole('alert')).toContainText('Wczytaj dane ponownie')
  await staleCard.getByRole('button', { name: 'Wczytaj ustawienie przypomnień ponownie' }).click()
  await expect(staleCard.getByText('Włączone', { exact: true })).toBeVisible()
  await stale.close()
  await page.reload()
  await expect(card.getByText('Włączone', { exact: true })).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
  const disabled = responseFor(page, path, 'PUT')
  await card.getByRole('button', { name: 'Wyłącz przypomnienia finansowe' }).click()
  expect((await disabled).status()).toBe(200)
  await page.reload()
  await expect(card.getByText('Wyłączone', { exact: true })).toBeVisible()
  expect(providerCalls).toEqual([])
})


test('student finance golden path records a charge, partial payment and immutable payment history', async ({ page }) => {
  await registerOwner(page, 'finance-golden-path')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Finanse')
  const created = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await created).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  await expect(page.getByRole('heading', { name: 'Finanse kursanta' })).toBeVisible()

  await page.getByRole('button', { name: 'Dodaj należność' }).click()
  const chargeDialog = page.getByRole('dialog')
  await chargeDialog.getByLabel('Tytuł *').fill('Kurs kat. B')
  await chargeDialog.getByLabel('Kwota *').fill('2500,00')
  await chargeDialog.getByLabel('Termin płatności').fill('2099-12-31')
  const chargeResponse = responseFor(page, `/api/v1/students/${studentId}/charges`, 'POST')
  await chargeDialog.getByRole('button', { name: 'Dodaj należność' }).click()
  expect((await chargeResponse).status()).toBe(201)
  await expect(page.getByRole('row').filter({ hasText: 'Kurs kat. B' })).toContainText('2500,00 zł')
  await expect(page.locator('.finance-summary-grid')).toContainText('2500,00 zł')

  await page.getByRole('row').filter({ hasText: 'Kurs kat. B' }).getByRole('button', { name: 'Dodaj wpłatę' }).click()
  const paymentDialog = page.getByRole('dialog')
  await paymentDialog.getByLabel('Kwota wpłaty *').fill('750,00')
  await paymentDialog.getByLabel('Metoda płatności').selectOption('bank_transfer')
  await paymentDialog.getByLabel('Notatka').fill('Wpłata testowa')
  const paymentResponse = responseFor(page, `/api/v1/students/${studentId}/payments`, 'POST')
  await paymentDialog.getByRole('button', { name: 'Zapisz wpłatę' }).click()
  expect((await paymentResponse).status()).toBe(201)
  await expect(page.getByRole('row').filter({ hasText: 'Kurs kat. B' })).toContainText('Częściowo opłacona')
  const timeline = page.getByRole('region', { name: 'Oś sprawy' })
  await timeline.getByRole('button', { name: 'Pokaż oś sprawy' }).click()
  await expect(timeline).toContainText('otwarte należności: 1')
  await expect(timeline).toContainText('Finanse · Wpłata')
  await expect(timeline).not.toContainText('Wpłata testowa')
  await expect(page.locator('.finance-summary-grid')).toContainText('750,00 zł')
  await expect(page.locator('.finance-summary-grid')).toContainText('1750,00 zł')

  await page.getByRole('button', { name: 'Historia wpłat' }).click()
  await expect(page.getByRole('dialog')).toContainText('Wpłata testowa')
  await expect(page.getByRole('dialog')).toContainText('Przelew')
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Finanse kursanta' })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'Kurs kat. B' })).toContainText('Częściowo opłacona')
  await expect(page.locator('.finance-summary-grid')).toContainText('1750,00 zł')
  await page.getByRole('button', { name: 'Historia wpłat' }).click()
  await expect(page.getByRole('dialog')).toContainText('Wpłata testowa')
  await expect(page.getByRole('dialog')).toContainText('Przelew')
})


test('course installment schedule is linked to enrollment and shows overdue balance in the student panel', async ({ page }) => {
  const email = await registerOwner(page, 'finance-course-installments')
  const fixture = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], {
    cwd: root,
    env: { ...process.env, BROWSER_FINANCE_INCLUDE_COURSE_ID: '1' },
    encoding: 'utf8',
  })
  const studentId = fixture.match(/BROWSER_FINANCE_STUDENT_ID=([0-9a-f-]{36})/)?.[1]
  const courseId = fixture.match(/BROWSER_FINANCE_COURSE_ID=([0-9a-f-]{36})/)?.[1]
  expect(studentId).toBeTruthy()
  expect(courseId).toBeTruthy()

  await page.goto('/kursanci/' + studentId)
  await expect(page.getByRole('heading', { name: 'Finanse kursanta' })).toBeVisible()
  await page.getByRole('button', { name: 'Dodaj należność' }).click()
  const chargeDialog = page.getByRole('dialog')
  await chargeDialog.getByLabel('Tytuł *').fill('Kurs kat. B — czesne')
  await chargeDialog.getByLabel('Kwota *').fill('2500,00')
  await chargeDialog.getByLabel('Termin płatności').fill('2000-01-01')
  await chargeDialog.getByLabel('Powiązany kurs').selectOption(courseId)
  const chargeResponse = responseFor(page, '/api/v1/students/' + studentId + '/charges', 'POST')
  await chargeDialog.getByRole('button', { name: 'Dodaj należność' }).click()
  const chargeResult = await chargeResponse
  expect(chargeResult.status()).toBe(201)
  const charge = await chargeResult.json()

  const originalRow = page.getByRole('row').filter({ hasText: 'Kurs kat. B — czesne' })
  await expect(originalRow).toContainText('Kurs kat. B')
  await originalRow.getByRole('button', { name: 'Rozłóż na raty' }).click()
  const scheduleDialog = page.getByRole('dialog')
  await scheduleDialog.getByLabel('Kwota raty 1').fill('1250,00')
  await scheduleDialog.getByLabel('Termin raty 1').fill('2000-02-01')
  await scheduleDialog.getByLabel('Kwota raty 2').fill('1250,00')
  await scheduleDialog.getByLabel('Termin raty 2').fill('2000-03-01')
  await scheduleDialog.getByRole('checkbox', { name: 'Potwierdzam zastąpienie pierwotnej należności ratami.' }).check()
  const splitResponse = responseFor(page, '/api/v1/students/' + studentId + '/charges/' + charge.id + '/split', 'POST')
  await scheduleDialog.getByRole('button', { name: 'Zapisz harmonogram rat' }).click()
  expect((await splitResponse).status()).toBe(201)

  const firstInstallment = page.getByRole('row').filter({ hasText: 'rata 1/2' })
  const secondInstallment = page.getByRole('row').filter({ hasText: 'rata 2/2' })
  await expect(firstInstallment).toContainText('Zaległa')
  await expect(secondInstallment).toContainText('Zaległa')
  await expect(firstInstallment).toContainText('Kurs kat. B')
  await expect(page.getByTestId('finance-overdue-summary')).toContainText('2500,00 zł')
  await expect(page.getByTestId('finance-course-summary')).toContainText('2500,00 zł')

  await firstInstallment.getByRole('button', { name: 'Dodaj wpłatę' }).click()
  const paymentDialog = page.getByRole('dialog')
  await paymentDialog.getByLabel('Kwota wpłaty *').fill('500,00')
  await paymentDialog.getByLabel('Data wpłaty *').fill('2026-12-25T12:00')
  const paymentResponse = responseFor(page, '/api/v1/students/' + studentId + '/payments', 'POST')
  await paymentDialog.getByRole('button', { name: 'Zapisz wpłatę' }).click()
  expect((await paymentResponse).status()).toBe(201)
  await expect(page.getByTestId('finance-overdue-summary')).toContainText('2000,00 zł')
  await expect(page.getByTestId('finance-course-summary')).toContainText('2000,00 zł')
  await expect(firstInstallment).toContainText('Częściowo opłacona')
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Finanse kursanta' })).toBeVisible()
  await expect(page.getByTestId('finance-overdue-summary')).toContainText('2000,00 zł')
  await expect(page.getByTestId('finance-course-summary')).toContainText('2000,00 zł')
})

test('student course training lifecycle records attendance and credits practical hours', async ({ page }) => {
  await registerOwner(page, 'course-training-lifecycle')
  const instructor = await instructorFixture(page, 'course-training-lifecycle')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'PelnyProces')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  const pkk = 'BROWSER-TRAINING-PKK-4271'
  await courseFields(dialog, instructor, pkk)
  const pending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const studentResponse = await pending
  expect(studentResponse.status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const coursesResponse = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments')
  expect(coursesResponse.status()).toBe(200)
  const courses = await coursesResponse.json()
  expect(courses).toHaveLength(1)
  const courseId = courses[0].id
  const created = await page.evaluate(async ({ courseId, instructorId }) => {
    const response = await fetch('/api/v1/course-enrollments/' + courseId + '/training-sessions', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'X-Request-Id': crypto.randomUUID(), 'Idempotency-Key': crypto.randomUUID() },
      body: JSON.stringify({ session_type: 'practical', starts_at: '2026-09-12T10:00:00+02:00',
        ends_at: '2026-09-12T11:00:00+02:00', instructor_id: instructorId, display_name: 'Jazda szkoleniowa E2E' }),
    })
    return { status: response.status, data: await response.json() }
  }, { courseId, instructorId: instructor })
  expect(created.status).toBe(201)
  expect(created.data).toMatchObject({ course_enrollment_id: courseId, session_type: 'practical', status: 'planned', duration_minutes: 60, version: 1 })
  const sessionId = created.data.id
  const attendance = await page.evaluate(async ({ sessionId }) => {
    const response = await fetch('/api/v1/training-sessions/' + sessionId + '/attendance', {
      method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'X-Request-Id': crypto.randomUUID(), 'If-Match': '"v1"' },
      body: JSON.stringify({ status: 'present' }),
    })
    return { status: response.status, data: await response.json() }
  }, { sessionId })
  expect(attendance.status).toBe(200)
  expect(attendance.data).toMatchObject({ status: 'present', session_version: 2 })
  const completionKey = crypto.randomUUID()
  const completed = await page.evaluate(async ({ sessionId, completionKey }) => {
    const response = await fetch('/api/v1/training-sessions/' + sessionId + '/complete', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'X-Request-Id': crypto.randomUUID(), 'Idempotency-Key': completionKey, 'If-Match': '"v2"' },
      body: JSON.stringify({}),
    })
    return { status: response.status, data: await response.json() }
  }, { sessionId, completionKey })
  expect(completed.status).toBe(200)
  expect(completed.data).toMatchObject({ id: sessionId, status: 'completed', version: 3 })
  const hoursResponse = await page.request.get('/api/v1/course-enrollments/' + courseId + '/training-hours')
  expect(hoursResponse.status()).toBe(200)
  const hours = await hoursResponse.json()
  expect(hours.current_osk.practical_minutes).toBe(60)
  expect(hours.current_osk.theory_minutes).toBe(0)
  expect(hours.totals.practical_minutes).toBe(60)
  const repeatedCompletion = await page.evaluate(async ({ sessionId, completionKey }) => {
    const response = await fetch('/api/v1/training-sessions/' + sessionId + '/complete', {
      method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        'X-Request-Id': crypto.randomUUID(), 'Idempotency-Key': completionKey, 'If-Match': '"v2"' },
      body: JSON.stringify({}),
    })
    return { status: response.status, data: await response.json() }
  }, { sessionId, completionKey })
  expect(repeatedCompletion.status).toBe(200)
  expect(repeatedCompletion.data).toMatchObject({ id: sessionId, status: 'completed', version: 3 })
  const afterRetry = await page.request.get('/api/v1/course-enrollments/' + courseId + '/training-hours')
  expect(afterRetry.status()).toBe(200)
  expect((await afterRetry.json()).current_osk.practical_minutes).toBe(60)
  await page.goto('/kursanci/' + studentId + '?progress_course=' + courseId)
  const caseTimeline = page.getByRole('region', { name: 'Oś sprawy' })
  await caseTimeline.getByRole('button', { name: 'Pokaż oś sprawy' }).click()
  await expect(caseTimeline).toContainText('Szkolenie · Zaplanowano zajęcia')
  await expect(caseTimeline).toContainText('Szkolenie · Potwierdzenie obecności')
  await expect(caseTimeline).toContainText('Szkolenie · Zakończono zajęcia')
  await expect(caseTimeline).toContainText('Jazda praktyczna · 60 min')
  const sessionsResponse = await page.request.get('/api/v1/course-enrollments/' + courseId + '/training-sessions')
  expect(sessionsResponse.status()).toBe(200)
  expect(await sessionsResponse.json()).toMatchObject([{ id: sessionId, session_type: 'practical', status: 'completed', duration_minutes: 60 }])
  await page.reload()
  // progress_course intentionally reopens the course-detail drawer on reload.
  // Close that restored drawer before exercising the list-row reopen path below.
  const restoredCourseDrawer = page.getByRole('dialog')
  await expect(restoredCourseDrawer).toBeVisible()
  await restoredCourseDrawer.getByRole('button', { name: 'Zamknij' }).click()
  const persisted = await page.request.get('/api/v1/course-enrollments/' + courseId + '/training-hours')
  expect(persisted.status()).toBe(200)
  expect((await persisted.json()).current_osk.practical_minutes).toBe(60)
  const hoursPath = '/api/v1/course-enrollments/' + courseId + '/training-hours'
  const attemptsPath = '/api/v1/course-enrollments/' + courseId + '/internal-exam-attempts'
  await page.route(url => url.pathname === hoursPath, route => route.abort('failed'), { times: 1 })
  let examRows = [
    { exam_part: 'theory', status: 'failed' },
    { exam_part: 'theory', status: 'passed', has_passing_evidence: true },
    { exam_part: 'practical', status: 'failed' },
  ]
  const matchAttempts = url => url.pathname === attemptsPath
  await page.route(matchAttempts, route => route.fulfill({ json: examRows }))
  await page.locator('.course-row').getByRole('button', { name: 'Szczegóły', exact: true }).click()
  const summary = page.getByRole('region', { name: 'Realizacja kursu' })
  await expect(summary).toContainText('Nie udało się pobrać godzin szkolenia.')
  await expect(summary).toContainText('Próby: 2 · Zdane: 1 · Niezdane: 1')
  await expect(summary).toContainText('Próby: 1 · Zdane: 0 · Niezdane: 1')
  await summary.getByRole('button', { name: 'Ponów pobieranie godzin' }).click()
  await expect(summary).toContainText('W tej szkole: 1 godz. 0 min')
  await expect(summary).toContainText('Pozostało: 29 godz. 0 min')
  await expect(summary).toContainText('Pozostało: 22 godz. 30 min')
  await expect(summary.getByRole('alert')).toHaveCount(0)
  await expect(summary).toContainText('Teoria — Zdany · Próby: 2')
  await expect(summary).toContainText('Ostatnia próba: Niezdany')
  await expect(summary).toContainText('Praktyka — Niezdany')
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: Praktyka')

  async function reopenWith(rows) {
    examRows = rows
    await page.reload()
    // The progress_course query restores the detail drawer on every reload.
    // Close it before reopening from the course row so the click is not blocked.
    const restoredDrawer = page.getByRole('dialog')
    await expect(restoredDrawer).toBeVisible()
    await restoredDrawer.getByRole('button', { name: 'Zamknij' }).click()
    await page.locator('.course-row').getByRole('button', { name: 'Szczegóły', exact: true }).click()
  }

  await reopenWith([
    { exam_part: 'theory', status: 'invalidated' },
    { exam_part: 'practical', status: 'in_progress' },
    { exam_part: 'practical', status: 'failed' },
  ])
  await expect(summary).toContainText('Teoria — Unieważniony · Próby: 1 · Zdane: 0 · Niezdane: 0')
  await expect(summary).toContainText('Praktyka — W toku · Próby: 2 · Zdane: 0 · Niezdane: 1')
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: Teoria, Praktyka')
  await reopenWith([
    { exam_part: 'theory', status: 'passed', has_passing_evidence: false },
    { exam_part: 'practical', status: 'passed' },
  ])
  await expect(summary).toContainText('Teoria — Brak potwierdzenia wyniku · Próby: 1 · Zdane: 0')
  await expect(summary).toContainText('Praktyka — Brak potwierdzenia wyniku')
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: Teoria, Praktyka')
  await reopenWith([{ exam_part: 'practical', status: 'technical_abort' }])
  await expect(summary).toContainText('Teoria — Brak podejścia · Próby: 0')
  await expect(summary).toContainText('Praktyka — Przerwany technicznie')
  await reopenWith([
    { exam_part: 'theory', status: 'passed', has_passing_evidence: true },
    { exam_part: 'practical', status: 'passed', has_passing_evidence: true },
    { exam_part: 'practical', status: 'failed' },
  ])
  await expect(summary).toContainText('Praktyka — Zdany · Próby: 2 · Zdane: 1 · Niezdane: 1')
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: brak')

  await page.unroute(matchAttempts)
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Raport postępów' }).click()
  const report = page.getByRole('region', { name: 'Raport postępów' })
  await expect(report).toContainText('Praktyka · 1 godz. 0 min')
  await expect(report).toContainText('pozostało 29 godz. 0 min')
  await expect(report).toContainText('Ostatnia obecność: 12')
  await expect(report).toContainText('Brak zaplanowanej jazdy')
  const resultFilter = report.getByLabel('Wynik egzaminu wewnętrznego')
  const balanceFilter = report.getByLabel('Saldo kursu')
  const dateFilter = report.getByLabel('Planowany kontakt z zapytania')
  await resultFilter.selectOption('theory_failed')
  await balanceFilter.selectOption('outstanding')
  await dateFilter.fill('2026-09-12')
  const segment = page.waitForRequest(request => {
    const url = new URL(request.url())
    return url.pathname === '/api/v1/students' && url.searchParams.get('course_progress') === 'true'
  })
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  const params = new URL((await segment).url()).searchParams
  expect(params.get('exam_result')).toBe('theory_failed')
  expect(params.get('course_balance')).toBe('outstanding')
  expect(params.get('contact_on')).toBe('2026-09-12')
  await resultFilter.selectOption('')
  await balanceFilter.selectOption('')
  await dateFilter.fill('')
  await report.getByLabel('Stan kursu').selectOption('no_attendance')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report).toContainText('Brak aktywnych kursów dla wybranych filtrów.')
  await report.getByLabel('Stan kursu').selectOption('interrupted')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report).toContainText('Brak przerwanych kursów dla wybranych filtrów.')
  const progressViews = report.getByRole('region', { name: 'Moje widoki · postępy' })
  await progressViews.getByRole('button', { name: 'Moje widoki' }).click()
  await progressViews.getByLabel('Nazwa widoku').fill('Przerwane')
  await progressViews.getByRole('button', { name: 'Zapisz jako nowy' }).click()
  await expect(progressViews).toContainText('Zapisano widok.')
  await report.getByLabel('Stan kursu').selectOption('')
  await progressViews.getByRole('button', { name: 'Zastosuj widok' }).click()
  await expect(report.getByLabel('Stan kursu')).toHaveValue('interrupted')
  await expect(report).toContainText('Brak przerwanych kursów dla wybranych filtrów.')
  await report.getByLabel('Stan kursu').selectOption('')
  await report.getByLabel('Bez potwierdzonej obecności od').fill('2026-09-13')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report).toContainText('Ostatnia obecność: 12')
  await report.getByLabel('Bez potwierdzonej obecności od').fill('')
  await report.getByLabel('Etap').selectOption('practice')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report).toContainText('Brak aktywnych kursów dla wybranych filtrów.')
  await report.getByLabel('Etap').selectOption('unassigned')
  await report.getByLabel('Kategoria').selectOption('B')
  await report.getByLabel('Instruktor prowadzący').selectOption(instructor)
  await report.getByLabel('Bez zaplanowanej jazdy').check()
  await expect(report.getByLabel('Następna jazda do')).toBeDisabled()
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await report.getByRole('link', { name: /PelnyProces/ }).click()
  await expect(page).toHaveURL(new RegExp(studentId + '\\?progress_course=' + courseId + '$'))
  await expect(summary).toContainText('Brakuje godzin praktyki')
  const timeline = page.getByRole('region', { name: 'Oś sprawy' })
  await timeline.getByRole('button', { name: 'Pokaż oś sprawy' }).click()
  await expect(timeline).toContainText('Szkolenie · Nieprzypisany · Aktywny')
  await expect(timeline).toContainText('Zaplanuj brakujące jazdy')
  await expect(timeline).toContainText('Kurs · Utworzenie')
  await expect(timeline).toContainText('Historia sprzedaży niedostępna.')
})


test('progress report bulk assignment updates only selected courses with optimistic versions', async ({ page }) => {
  const email = await registerOwner(page, 'bulk-course-assignment')
  const originalInstructor = await instructorFixture(page, 'bulk-course-original')
  const targetInstructor = await instructorFixture(page, 'bulk-course-target')
  const fixture = execFileSync('php', ['tests/Browser/owner-course-assignment-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(fixture.trim()).toBe('BROWSER_COURSE_ASSIGNMENT_GRANT=PASS')

  const courses = []
  for (const surname of ['Bulk Kurs A', 'Bulk Kurs B', 'Bulk Kurs C']) {
    await page.goto('/kursanci')
    await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
    const dialog = page.getByRole('dialog')
    await studentFields(dialog, surname)
    await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
    await courseFields(dialog, originalInstructor, 'BULK-PKK-' + surname.replace(/[^A-Z]/g, ''))
    const createdResponse = responseFor(page, '/api/v1/students', 'POST')
    await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
    expect((await createdResponse).status()).toBe(201)
    await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
    const studentId = new URL(page.url()).pathname.split('/').pop()
    const courseResponse = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments')
    expect(courseResponse.status()).toBe(200)
    const studentCourses = await courseResponse.json()
    expect(studentCourses).toHaveLength(1)
    courses.push({ id: studentCourses[0].id, studentId, surname })
  }

  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Raport postępów' }).click()
  const report = page.getByRole('region', { name: 'Raport postępów' })
  await expect(report.getByLabel('Zaznacz kurs Maria Bulk Kurs A')).toBeVisible()
  await expect(report.getByLabel('Zaznacz kurs Maria Bulk Kurs B')).toBeVisible()
  await expect(report.getByLabel('Zaznacz kurs Maria Bulk Kurs C')).toBeVisible()

  await report.getByLabel('Zaznacz kurs Maria Bulk Kurs A').check()
  await report.getByLabel('Zaznacz kurs Maria Bulk Kurs B').check()
  await report.getByLabel('Nowy instruktor prowadzący').selectOption(targetInstructor)
  await report.getByRole('button', { name: 'Przygotuj przypisanie' }).click()
  await expect(report.getByText(/Potwierdź przypisanie instruktora/)).toContainText('2 wybranych kursów')

  const patchResponses = new Map()
  page.on('response', response => {
    const request = response.request()
    const match = new URL(response.url()).pathname.match(/^\/api\/v1\/course-enrollments\/([0-9a-f-]+)$/)
    if (request.method() === 'PATCH' && match) patchResponses.set(match[1], response)
  })
  await report.getByRole('button', { name: 'Potwierdź przypisanie' }).click()
  await expect.poll(() => patchResponses.size).toBe(2)
  expect([...patchResponses.keys()].sort()).toEqual(courses.slice(0, 2).map(course => course.id).sort())
  for (const response of patchResponses.values()) {
    expect(response.status()).toBe(200)
    expect(response.request().headers()['if-match']).toBe('"v1"')
    expect(response.request().postDataJSON()).toEqual({ lead_instructor_id: targetInstructor })
  }
  await expect(report.getByRole('status')).toContainText('Zapisano przypisanie dla 2 z 2 kursów.')

  for (const [index, course] of courses.entries()) {
    const persisted = await page.request.get('/api/v1/course-enrollments/' + course.id)
    expect(persisted.status()).toBe(200)
    const body = await persisted.json()
    expect(body.lead_instructor_id).toBe(index < 2 ? targetInstructor : originalInstructor)
    expect(body.version).toBe(index < 2 ? 2 : 1)
  }

  await report.getByLabel('Zaznacz kurs Maria Bulk Kurs A').check()
  await report.getByLabel('Zaznacz kurs Maria Bulk Kurs C').check()
  await report.getByRole('button', { name: 'Przygotuj przypisanie' }).click()
  const concurrentUpdate = await page.evaluate(async ({ courseId, instructorId }) => {
    const officeContext = document.querySelector('meta[name="office-context"]')?.content
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
      'X-Request-Id': crypto.randomUUID(),
      'If-Match': '"v2"',
    }
    if (officeContext) headers['X-Office-Context'] = officeContext
    const response = await fetch('/api/v1/course-enrollments/' + courseId, {
      method: 'PATCH',
      headers,
      body: JSON.stringify({ lead_instructor_id: instructorId }),
    })
    return { status: response.status, body: await response.json() }
  }, { courseId: courses[0].id, instructorId: originalInstructor })
  expect(concurrentUpdate.status).toBe(200)
  expect(concurrentUpdate.body.version).toBe(3)

  patchResponses.clear()
  await report.getByRole('button', { name: 'Potwierdź przypisanie' }).click()
  await expect.poll(() => patchResponses.size).toBe(2)
  expect([...patchResponses.keys()].sort()).toEqual([courses[0].id, courses[2].id].sort())
  expect(patchResponses.get(courses[0].id).status()).toBe(409)
  expect(patchResponses.get(courses[0].id).request().headers()['if-match']).toBe('"v2"')
  expect(patchResponses.get(courses[2].id).status()).toBe(200)
  expect(patchResponses.get(courses[2].id).request().headers()['if-match']).toBe('"v1"')
  await expect(report.getByRole('status')).toContainText('Zapisano przypisanie dla 1 z 2 kursów.')
  await expect(report.getByRole('list', { name: 'Kursy wymagające ręcznej weryfikacji' })).toContainText('Maria Bulk Kurs A')
  await expect(report.getByRole('list', { name: 'Kursy wymagające ręcznej weryfikacji' })).toContainText('Kurs zmienił się od czasu pobrania raportu')

  const afterPartial = await Promise.all(courses.map(course => page.request.get('/api/v1/course-enrollments/' + course.id)))
  const afterPartialBodies = await Promise.all(afterPartial.map(response => response.json()))
  expect(afterPartialBodies.map(course => [course.lead_instructor_id, course.version])).toEqual([
    [originalInstructor, 3],
    [targetInstructor, 2],
    [targetInstructor, 2],
  ])

  await report.getByLabel('Zaznacz kurs Maria Bulk Kurs C').check()
  await report.getByLabel('Kategoria').selectOption('C')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report).toContainText('Brak aktywnych kursów dla wybranych filtrów.')
  await report.getByLabel('Kategoria').selectOption('B')
  await report.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(report.getByText('Zaznaczono kursów: 0')).toBeVisible()
})

test('course completion is blocked by unmet theory and practical requirements and persists the requirement snapshot', async ({ page }) => {
  await registerOwner(page, 'course-requirements-gate')
  const instructor = await instructorFixture(page, 'course-requirements-gate')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Wymagania')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await courseFields(dialog, instructor, 'BROWSER-REQ-PKK-4272')
  const createdPending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const created = await createdPending
  expect(created.status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const coursesResponse = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments')
  expect(coursesResponse.status()).toBe(200)
  const courses = await coursesResponse.json()
  expect(courses).toHaveLength(1)
  const courseId = courses[0].id
  const requirementsPath = '/api/v1/course-enrollments/' + courseId + '/requirements'
  const coursePath = '/api/v1/course-enrollments/' + courseId
  const requirementsResponse = await page.request.get(requirementsPath)
  expect(requirementsResponse.status()).toBe(200)
  const requirements = await requirementsResponse.json()
  expect(requirements).toMatchObject({
    theory_training_required: true,
    minimum_theory_minutes: 1350,
    practical_training_required: true,
    minimum_practical_minutes: 1800,
  })
  const course = await (await page.request.get(coursePath)).json()
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const transition = () => page.request.post(coursePath + '/stage-transitions', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrf,
      'Idempotency-Key': crypto.randomUUID(),
      'If-Match': '"v' + course.version + '"',
    },
    data: { target_stage: 'training_completed', reason: 'Weryfikacja kompletności E2E' },
  })
  const blocked = await transition()
  expect(blocked.status()).toBe(409)
  const blockedBody = await blocked.json()
  expect(blockedBody.error.message).toContain('theory-minute minimum')
  expect(await (await page.request.get(coursePath)).json()).toMatchObject({ id: courseId, training_stage: 'unassigned', version: course.version })
  await page.reload()
  const persistedRequirements = await page.request.get(requirementsPath)
  expect(persistedRequirements.status()).toBe(200)
  expect(await persistedRequirements.json()).toEqual(requirements)
  expect(await (await page.request.get(coursePath)).json()).toMatchObject({ id: courseId, training_stage: 'unassigned', version: course.version })

  await page.locator('.course-row').getByRole('button', { name: 'Szczegóły', exact: true }).click()
  const summary = page.getByRole('region', { name: 'Realizacja kursu' })
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: Teoria, Praktyka')
  await page.getByPlaceholder('Powód decyzji *').fill('Potwierdzony egzamin państwowy przed kursem')
  const decision = responseFor(page, coursePath + '/exemption-decisions', 'POST')
  await page.getByRole('button', { name: 'Zapisz decyzję', exact: true }).click()
  expect((await decision).ok()).toBeTruthy()
  await expect(summary).toContainText('Teoria — Niewymagany · Próby: 0')
  await expect(summary).toContainText('Podstawa zwolnienia: art_23a')
  await expect(summary).toContainText('Brakuje godzin praktyki')
  await expect(summary).not.toContainText('Brakuje godzin teorii')
  await expect(summary).not.toContainText('Brak zaliczenia egzaminu teoretycznego')
  await expect(summary).toContainText('Brak zaliczenia egzaminu praktycznego')
  await expect(summary).toContainText('Praktyka — Brak podejścia')
  await expect(summary).toContainText('Pozostałe wymagane części egzaminu: Praktyka')
  expect(await (await page.request.get(requirementsPath)).json()).toMatchObject({
    internal_theory_exam_required: false,
    internal_practical_exam_required: true,
    exemption_basis_code: 'art_23a',
  })
})


test('A20 keeps completion gate and formal-document evidence bound to the same student course after reload', async ({ page }) => {
  await registerOwner(page, 'a20-course-case')
  const instructor = await instructorFixture(page, 'a20-course-case')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'A20Sprawa')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  const pkk = 'BROWSER-A20-PKK-4272'
  await courseFields(dialog, instructor, pkk)
  const createPending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const created = await createPending
  expect(created.status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const coursesPath = '/api/v1/students/' + studentId + '/course-enrollments'
  const coursesResponse = await page.request.get(coursesPath)
  expect(coursesResponse.status()).toBe(200)
  const courses = await coursesResponse.json()
  expect(courses).toHaveLength(1)
  const courseId = courses[0].id
  const coursePath = '/api/v1/course-enrollments/' + courseId
  const requirementsPath = coursePath + '/requirements'
  const documentsPath = coursePath + '/formal-documents'
  const initialCourse = await (await page.request.get(coursePath)).json()
  const initialRequirements = await (await page.request.get(requirementsPath)).json()
  expect(initialCourse).toMatchObject({ id: courseId, student_id: studentId, training_stage: 'unassigned' })
  expect(initialRequirements).toMatchObject({
    theory_training_required: true,
    practical_training_required: true,
    minimum_theory_minutes: 1350,
    minimum_practical_minutes: 1800,
  })

  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const blocked = await page.request.post(coursePath + '/stage-transitions', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrf,
      'Idempotency-Key': crypto.randomUUID(),
      'If-Match': '"v' + initialCourse.version + '"',
    },
    data: { target_stage: 'training_completed', reason: 'A20: wymagania nie zostały spełnione' },
  })
  expect(blocked.status()).toBe(409)
  expect((await blocked.json()).error.message).toContain('theory-minute minimum')
  expect(await (await page.request.get(coursePath)).json()).toMatchObject({
    id: courseId, student_id: studentId, training_stage: 'unassigned', version: initialCourse.version,
  })
  expect(await (await page.request.get(documentsPath)).json()).toEqual([])

  await page.reload()
  await expect(page.getByRole('heading', { name: 'Maria A20Sprawa' })).toBeVisible()
  const reloadedCourses = await page.request.get(coursesPath)
  expect(reloadedCourses.status()).toBe(200)
  expect(await reloadedCourses.json()).toMatchObject([
    { id: courseId, student_id: studentId, training_stage: 'unassigned' },
  ])
  expect(await (await page.request.get(requirementsPath)).json()).toEqual(initialRequirements)
  expect(await (await page.request.get(documentsPath)).json()).toEqual([])

  const previewPath = documentsPath + '/preview?document_type=training_record_card'
  const preview = await page.request.get(previewPath)
  expect(preview.status()).toBe(200)
  expect(await preview.json()).toMatchObject({
    course_enrollment_id: courseId,
    document_type: 'training_record_card',
  })
  expect(await (await page.request.get(coursePath)).json()).toMatchObject({
    id: courseId, student_id: studentId, training_stage: 'unassigned', version: initialCourse.version,
  })
})

test('learning progress ignores a late category response and rejects the wrong account', async ({ page }) => {
  await registerOwner(page, 'progress-selection')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'Postep')
  const created = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await created).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  await expect(page.getByRole('heading', { name: 'Maria Postep' })).toBeVisible()
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const path = '/api/v1/students/' + studentId
  const persisted = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(persisted.status()).toBe(200)
  expect(await persisted.json()).toMatchObject({ id: studentId, first_name: 'Maria', last_name: 'Postep' })
  const account = '00000000-0000-4000-8000-000000000001'
  await page.route(url => url.pathname === path + '/learning-accounts', route => route.fulfill({
    json: [{ id: account, login_identifier: 'postep@example.test', language_code: 'pl', status: 'active' }],
  }))
  let release
  const blocked = new Promise(resolve => { release = resolve })
  let mismatch = false
  await page.route(url => url.pathname === path + '/progress', async route => {
    const category = new URL(route.request().url()).searchParams.get('category')
    if (category === 'B') await blocked
    await route.fulfill({ json: {
      learning_account_id: mismatch ? 'other' : account, category_code: category, projection_state: 'ready',
      tests: { passed_count: category === 'B' ? 12 : 34, failed_count: 0, passed_percent: 100, failed_percent: 0 },
      questions: {}, handbook: {}, lectures: {}, topics: [],
    } })
  })
  const isB = request => {
    const url = new URL(request.url())
    return url.pathname === path + '/progress' && url.searchParams.get('category') === 'B'
  }
  const first = page.waitForRequest(isB)
  await page.getByRole('tab', { name: 'Postęp', exact: true }).click()
  await first
  const panel = page.locator('.progress-panel')
  const passed = panel.locator('.progress-card').filter({ hasText: 'Zdane testy' }).first().locator('strong')
  const category = panel.getByRole('combobox', { name: 'Kategoria', exact: true })
  await expect(category).toHaveValue('B')
  await expect(category.locator('option[value="C"]')).toHaveText('C')
  await category.selectOption('C')
  await expect(passed).toHaveText('34')
  const finished = page.waitForEvent('requestfinished', isB)
  release()
  await finished
  await expect(category).toHaveValue('C')
  await expect(passed).toHaveText('34')
  mismatch = true
  await category.selectOption('B')
  await expect(panel.getByRole('alert')).toContainText('innego konta lub kategorii')
  await expect(passed).toHaveCount(0)
  mismatch = false
  await panel.getByRole('button', { name: 'Ponów pobieranie postępu' }).click()
  await expect(passed).toHaveText('12')
})


test('recognized external theory minutes stay course-scoped, auditable and reversible in the student workflow', async ({ page }) => {
  const email = await registerOwner(page, 'external-theory-' + randomBytes(5).toString('hex'))
  const grants = execFileSync('php', ['tests/Browser/owner-training-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(grants.trim()).toBe('BROWSER_TRAINING_GRANTS=PASS')
  const instructor = await instructorFixture(page, 'external-theory-' + randomBytes(5).toString('hex'))
  const providerCalls = watchProviderCalls(page)

  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'ZewnetrzneGodziny')
  const studentCreated = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await studentCreated).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-EXTERNAL-THEORY-8127')
  const courseCreated = responseFor(page, `/api/v1/students/${studentId}/course-enrollments`, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const created = await courseCreated
  expect(created.status()).toBe(201)
  const course = await created.json()
  const courseId = course.id
  const coursePath = '/api/v1/course-enrollments/' + courseId

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-EXTERNAL-THEORY-SECOND-8128')
  const secondCourseCreated = responseFor(page, `/api/v1/students/${studentId}/course-enrollments`, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const secondCourseResponse = await secondCourseCreated
  expect(secondCourseResponse.status()).toBe(201)
  const secondCourse = await secondCourseResponse.json()
  const secondCoursePath = '/api/v1/course-enrollments/' + secondCourse.id
  const secondCourseInitialHours = await page.request.get(secondCoursePath + '/training-hours', { headers: { Accept: 'application/json' } })
  expect(secondCourseInitialHours.status()).toBe(200)
  expect(await secondCourseInitialHours.json()).toMatchObject({
    current_osk: { theory_minutes: 0, practical_minutes: 0 },
    recognized_external: { theory_minutes: 0, practical_minutes: 0 },
    totals: { theory_minutes: 0, practical_minutes: 0 },
  })

  const readCourse = await page.request.get(coursePath, { headers: { Accept: 'application/json' } })
  expect(readCourse.status()).toBe(200)
  const initialTag = readCourse.headers()['etag']
  expect(initialTag).toBe('"v1"')

  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const recognitionIdempotencyKey = randomUUID()
  const recognize = await page.evaluate(async ({ courseId, csrf, initialTag, idempotencyKey }) => {
    const payload = {
      training_part: 'theory',
      recognized_minutes: 90,
      source_school_reference: 'OSK-TRANSFER-2026-14',
      evidence_reference: 'TRANSFER-DOCUMENT-14',
      reason: 'Udokumentowane wcześniejsze szkolenie teoretyczne',
    }
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrf,
      'Idempotency-Key': idempotencyKey,
      'If-Match': initialTag,
    }
    const response = await fetch('/api/v1/course-enrollments/' + courseId + '/recognized-external-training', {
      method: 'POST',
      headers: { ...headers, 'X-Request-Id': crypto.randomUUID() },
      body: JSON.stringify(payload),
    })
    const data = await response.json()
    const replay = await fetch('/api/v1/course-enrollments/' + courseId + '/recognized-external-training', {
      method: 'POST',
      headers: { ...headers, 'X-Request-Id': crypto.randomUUID() },
      body: JSON.stringify(payload),
    })
    return {
      status: response.status,
      data,
      requestPayload: payload,
      replayStatus: replay.status,
      replayData: await replay.json(),
    }
  }, { courseId, csrf, initialTag, idempotencyKey: recognitionIdempotencyKey })
  expect(recognize.status).toBe(201)
  expect(recognize.requestPayload).toMatchObject({
    training_part: 'theory',
    recognized_minutes: 90,
    reason: 'Udokumentowane wcześniejsze szkolenie teoretyczne',
  })
  expect(recognize.data).toMatchObject({
    training_part: 'theory',
    recognized_minutes: 90,
    source_school_reference: 'OSK-TRANSFER-2026-14',
    evidence_reference: 'TRANSFER-DOCUMENT-14',
    revoked_at: null,
  })
  expect(recognize.replayStatus).toBe(201)
  expect(recognize.replayData).toEqual(recognize.data)

  const courseAfterRecognition = await page.request.get(coursePath, { headers: { Accept: 'application/json' } })
  expect(courseAfterRecognition.status()).toBe(200)
  expect(courseAfterRecognition.headers()['etag']).toBe('"v2"')

  const recognized = await page.request.get(coursePath + '/recognized-external-training', { headers: { Accept: 'application/json' } })
  expect(recognized.status()).toBe(200)
  expect(await recognized.json()).toEqual([recognize.data])
  const hoursAfterRecognition = await page.request.get(coursePath + '/training-hours', { headers: { Accept: 'application/json' } })
  expect(hoursAfterRecognition.status()).toBe(200)
  expect(await hoursAfterRecognition.json()).toMatchObject({
    current_osk: { theory_minutes: 0, practical_minutes: 0 },
    recognized_external: { theory_minutes: 90, practical_minutes: 0 },
    totals: { theory_minutes: 90, practical_minutes: 0 },
  })

  const revocationIdempotencyKey = randomUUID()
  const revoke = await page.evaluate(async ({ courseId, recordId, csrf, idempotencyKey }) => {
    const current = await fetch('/api/v1/course-enrollments/' + courseId, { headers: { Accept: 'application/json' } })
    const tag = current.headers.get('etag')
    const payload = { reason: 'Wycofanie uznania po weryfikacji dokumentu' }
    const headers = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrf,
      'If-Match': tag,
      'Idempotency-Key': idempotencyKey,
    }
    const response = await fetch('/api/v1/course-enrollments/' + courseId + '/recognized-external-training/' + recordId + '/revoke', {
      method: 'POST',
      headers: { ...headers, 'X-Request-Id': crypto.randomUUID() },
      body: JSON.stringify(payload),
    })
    const data = await response.json()
    const replay = await fetch('/api/v1/course-enrollments/' + courseId + '/recognized-external-training/' + recordId + '/revoke', {
      method: 'POST',
      headers: { ...headers, 'X-Request-Id': crypto.randomUUID() },
      body: JSON.stringify(payload),
    })
    return {
      status: response.status,
      data,
      requestPayload: payload,
      replayStatus: replay.status,
      replayData: await replay.json(),
    }
  }, { courseId, recordId: recognize.data.id, csrf, idempotencyKey: revocationIdempotencyKey })
  expect(revoke.status).toBe(200)
  expect(revoke.requestPayload).toEqual({ reason: 'Wycofanie uznania po weryfikacji dokumentu' })
  expect(revoke.data).toMatchObject({
    id: recognize.data.id,
    recognized_minutes: 90,
    revoked_at: expect.any(String),
  })
  expect(revoke.replayStatus).toBe(200)
  expect(revoke.replayData).toEqual(revoke.data)

  const courseAfterRevocation = await page.request.get(coursePath, { headers: { Accept: 'application/json' } })
  expect(courseAfterRevocation.status()).toBe(200)
  expect(courseAfterRevocation.headers()['etag']).toBe('"v3"')
  const hoursAfterRevocation = await page.request.get(coursePath + '/training-hours', { headers: { Accept: 'application/json' } })
  expect(hoursAfterRevocation.status()).toBe(200)
  expect(await hoursAfterRevocation.json()).toMatchObject({
    current_osk: { theory_minutes: 0, practical_minutes: 0 },
    recognized_external: { theory_minutes: 0, practical_minutes: 0 },
    totals: { theory_minutes: 0, practical_minutes: 0 },
  })
  const history = await page.request.get(coursePath + '/recognized-external-training', { headers: { Accept: 'application/json' } })
  expect(await history.json()).toHaveLength(1)
  expect((await history.json())[0]).toMatchObject({ id: recognize.data.id, revoked_at: expect.any(String) })
  const secondCourseHistory = await page.request.get(secondCoursePath + '/recognized-external-training', { headers: { Accept: 'application/json' } })
  expect(secondCourseHistory.status()).toBe(200)
  expect(await secondCourseHistory.json()).toEqual([])
  const secondCourseHoursAfterRevocation = await page.request.get(secondCoursePath + '/training-hours', { headers: { Accept: 'application/json' } })
  expect(secondCourseHoursAfterRevocation.status()).toBe(200)
  expect(await secondCourseHoursAfterRevocation.json()).toMatchObject({
    current_osk: { theory_minutes: 0, practical_minutes: 0 },
    recognized_external: { theory_minutes: 0, practical_minutes: 0 },
    totals: { theory_minutes: 0, practical_minutes: 0 },
  })
  expect(providerCalls).toEqual([])
})

test('A07 keeps requirement context and cancel-restore retries isolated to the selected course', async ({ page }) => {
  await registerOwner(page, 'a07-course-context-lifecycle')
  const instructor = await instructorFixture(page, 'a07-course-context-lifecycle')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'A07WieleKursow')
  const studentCreated = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await studentCreated).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-A07-PKK-B-4812')
  const courseBResponse = responseFor(page, '/api/v1/students/' + studentId + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseB = await courseBResponse
  expect(courseB.status()).toBe(201)
  const courseBData = await courseB.json()
  expect(courseBData.driving_category_code).toBe('B')

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-A07-PKK-A-4813')
  await dialog.getByLabel('Kategoria *').selectOption('A')
  const courseAResponse = responseFor(page, '/api/v1/students/' + studentId + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseA = await courseAResponse
  expect(courseA.status()).toBe(201)
  const courseAData = await courseA.json()
  expect(courseAData).toMatchObject({ student_id: studentId, driving_category_code: 'A', version: 1 })

  const rows = page.locator('.course-row')
  const rowA = page.locator('[data-course-enrollment-id="' + courseAData.id + '"]')
  await expect(rows).toHaveCount(2)
  await rowA.getByRole('button', { name: 'Szczegóły', exact: true }).click()
  const contextEditor = page.getByTestId('course-requirement-context')
  await expect(contextEditor).toBeVisible()
  await contextEditor.getByLabel('Egzamin państwowy z teorii zdany przed kursem').check()
  await contextEditor.getByPlaceholder('Numer dokumentu lub referencja').fill('A07-browser-evidence')
  const contextSave = responseFor(page, '/api/v1/course-enrollments/' + courseAData.id + '/requirement-context', 'POST')
  await contextEditor.getByTestId('save-course-requirement-context').click()
  const contextResponse = await contextSave
  expect(contextResponse.status()).toBe(200)
  expect(contextResponse.request().headers()['if-match']).toBe('"v1"')
  expect(contextResponse.request().headers()['idempotency-key']).toBeTruthy()
  expect(await contextResponse.json()).toMatchObject({
    state_theory_passed: true,
    evidence_reference: 'A07-browser-evidence',
    held_categories: [],
  })
  await expect(page.getByRole('status')).toContainText('Kontekst wymagań tego kursu został zapisany')

  const profileAResponse = await page.request.get('/api/v1/course-enrollments/' + courseAData.id + '/requirements', { headers: { Accept: 'application/json' } })
  const profileBResponse = await page.request.get('/api/v1/course-enrollments/' + courseBData.id + '/requirements', { headers: { Accept: 'application/json' } })
  expect(profileAResponse.status()).toBe(200)
  expect(profileBResponse.status()).toBe(200)
  expect(await profileAResponse.json()).toMatchObject({ state_theory_passed: true, evidence_reference: 'A07-browser-evidence' })
  expect(await profileBResponse.json()).toMatchObject({ state_theory_passed: false, evidence_reference: null, held_categories: [] })

  await page.getByRole('dialog').getByRole('button', { name: 'Zamknij', exact: true }).click()
  page.once('dialog', dialog => dialog.accept('A07 lifecycle browser test'))
  const cancelResponse = responseFor(page, '/api/v1/course-enrollments/' + courseAData.id + '/cancel', 'POST')
  await rowA.getByRole('button', { name: 'Anuluj', exact: true }).click()
  const cancelled = await cancelResponse
  expect(cancelled.status()).toBe(200)
  expect(cancelled.request().headers()['if-match']).toBe('"v2"')
  expect(await cancelled.json()).toMatchObject({ id: courseAData.id, version: 3 })
  await expect(rowA.getByRole('button', { name: 'Przywróć', exact: true })).toBeVisible()

  const restoreResponse = responseFor(page, '/api/v1/course-enrollments/' + courseAData.id + '/restore', 'POST')
  await rowA.getByRole('button', { name: 'Przywróć', exact: true }).click()
  const restored = await restoreResponse
  expect(restored.status()).toBe(200)
  expect(restored.request().headers()['if-match']).toBe('"v3"')
  expect(await restored.json()).toMatchObject({ id: courseAData.id, version: 4, cancelled_at: null })

  const coursesResponse = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments', { headers: { Accept: 'application/json' } })
  expect(coursesResponse.status()).toBe(200)
  const persistedCourses = await coursesResponse.json()
  expect(persistedCourses).toHaveLength(2)
  expect(persistedCourses.find(course => course.id === courseAData.id)).toMatchObject({ student_id: studentId, version: 4, cancelled_at: null })
  expect(persistedCourses.find(course => course.id === courseBData.id)).toMatchObject({ student_id: studentId, version: 1, cancelled_at: null })
})

test('A07 creates a fresh course enrollment from a cancelled course without copying course evidence', async ({ page }) => {
  await registerOwner(page, 'a07-new-course-retry')
  const instructor = await instructorFixture(page, 'a07-new-course-retry')
  await page.getByRole('link', { name: 'Kursanci', exact: true }).click()
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, 'A07Ponowienie')
  const studentCreated = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await studentCreated).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()

  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await courseFields(dialog, instructor, 'BROWSER-A07-OLD-PKK-2041')
  const oldCourseResponse = responseFor(page, '/api/v1/students/' + studentId + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const oldCourse = await oldCourseResponse
  expect(oldCourse.status()).toBe(201)
  const oldCourseData = await oldCourse.json()

  const oldRow = page.locator('[data-course-enrollment-id="' + oldCourseData.id + '"]')
  page.once('dialog', prompt => prompt.accept('Anulowanie przed rozpoczęciem nowego enrollmentu'))
  const cancelledResponse = responseFor(page, '/api/v1/course-enrollments/' + oldCourseData.id + '/cancel', 'POST')
  await oldRow.getByRole('button', { name: 'Anuluj', exact: true }).click()
  const cancelled = await cancelledResponse
  expect(cancelled.status()).toBe(200)
  expect(await cancelled.json()).toMatchObject({ id: oldCourseData.id, version: 2 })

  await oldRow.getByTestId('retry-course-as-new').click()
  await expect(page.getByTestId('new-course-retry-notice')).toContainText('Tworzysz nowy kurs dla tej samej osoby')
  await expect(dialog.getByLabel(/^PKK \*/)).toHaveValue('')
  await expect(dialog.getByLabel(/^Godzin teorii/)).toHaveValue('0')
  await expect(dialog.getByLabel(/^Godzin praktyki/)).toHaveValue('0')
  await expect(dialog.getByLabel('Kategoria *')).toHaveValue('B')
  await expect(dialog.getByLabel('Instruktor *')).toHaveValue(instructor)

  const newPkk = 'BROWSER-A07-NEW-PKK-2042'
  await dialog.getByLabel(/^PKK \*/).fill(newPkk)
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-14T10:00')
  const newCourseResponse = responseFor(page, '/api/v1/students/' + studentId + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const created = await newCourseResponse
  expect(created.status()).toBe(201)
  expect(created.request().headers()['idempotency-key']).toBeTruthy()
  const newCourse = await created.json()
  expect(newCourse).toMatchObject({
    student_id: studentId,
    training_type: 'basic',
    driving_category_code: 'B',
    training_stage: 'unassigned',
    version: 1,
    cancelled_at: null,
    declared_theory_minutes: 0,
    declared_practical_minutes: 0,
    initial_cost: null,
  })
  expect(newCourse.id).not.toBe(oldCourseData.id)
  expect(newCourse.pkk_reference_masked).toBe('*'.repeat(newPkk.length - 4) + newPkk.slice(-4))

  const requirements = await page.request.get('/api/v1/course-enrollments/' + newCourse.id + '/requirements', { headers: { Accept: 'application/json' } })
  expect(requirements.status()).toBe(200)
  expect(await requirements.json()).toMatchObject({ state_theory_passed: false, evidence_reference: null, held_categories: [] })
  const newSessions = await page.request.get('/api/v1/course-enrollments/' + newCourse.id + '/training-sessions', { headers: { Accept: 'application/json' } })
  expect(newSessions.status()).toBe(200)
  expect(await newSessions.json()).toEqual([])

  const courses = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments', { headers: { Accept: 'application/json' } })
  expect(courses.status()).toBe(200)
  const persisted = await courses.json()
  expect(persisted).toHaveLength(2)
  expect(persisted.find(course => course.id === oldCourseData.id)).toMatchObject({ version: 2, cancelled_at: expect.any(String) })
  expect(persisted.find(course => course.id === newCourse.id)).toMatchObject({ version: 1, cancelled_at: null, student_id: studentId })
})
