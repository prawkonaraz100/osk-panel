import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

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


async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

async function submitResource(page, path, method = 'POST') {
  const dialog = page.getByRole('dialog')
  const pending = responseFor(page, path, method)
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(method === 'POST' ? 201 : 200)
  if (method === 'POST') expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const data = await response.json()
  await expect(dialog).toHaveCount(0)
  return { data, response }
}

async function createLocation(page) {
  await page.goto('/lokalizacje')
  await page.getByRole('button', { name: 'Dodaj lokalizację' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj *').selectOption('branch')
  await dialog.getByLabel('Nazwa *').fill('Filia Browser')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 7')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  const { data } = await submitResource(page, '/api/v1/locations')
  expect(data).toMatchObject({ name: 'Filia Browser', type_code: 'branch', street_and_number: 'Testowa 7', postal_code: '00-001', city_name: 'Warszawa' })
  await expect(page.getByRole('row').filter({ hasText: 'Filia Browser' })).toContainText('Testowa 7')
  return data
}

async function createInstructor(page, location, name) {
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const dialog = page.getByRole('dialog')
  const email = 'staff-' + name + '@example.test'
  await dialog.getByLabel('E-mail *').fill(email)
  await dialog.getByLabel('Imię *').fill('Jan')
  await dialog.getByLabel('Nazwisko *').fill('Instruktor')
  await dialog.locator('input[type="checkbox"][value="Instructor"]').check()
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  await expect(dialog.getByRole('checkbox', { name: 'Utwórz konto do logowania' })).not.toBeChecked()
  const { data } = await submitResource(page, '/api/v1/staff')
  expect(data).toMatchObject({ email, first_name: 'Jan', last_name: 'Instruktor', staff_type_codes: ['Instructor'], category_ids: [categoryId], location_ids: [location.id], has_login_account: false })
  await expect(page.getByRole('row').filter({ hasText: email })).toContainText('Jan Instruktor')
  return data
}

async function createStudentCourse(page, instructor, surname) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await courseFields(dialog, instructor.id, 'BROWSER-CALENDAR-PKK-' + surname)
  const pending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await pending).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  await expect(page.locator('.course-row')).toHaveCount(1)
  const courses = await getJson(page, '/api/v1/students/' + studentId + '/course-enrollments')
  expect(courses).toHaveLength(1)
  return { studentId, courseId: courses[0].id }
}

const fixtureScript = fileURLToPath(new URL('../stock-fixture.php', import.meta.url))

function stockFixture(mode, action = 'seed') {
  const output = execFileSync('php', [fixtureScript, mode, action], { encoding: 'utf8' })
  // The fixture must produce a single JSON document. Never print its credential on a parse failure.
  try {
    return JSON.parse(output)
  } catch {
    throw new Error('Stock fixture did not produce JSON; inspect its stderr for a sanitized diagnostic.')
  }
}

async function createStudent(page, surname) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  const pending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await pending).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  return new URL(page.url()).pathname.split('/').pop()
}

async function replay(page, response, extraHeaders = {}, freshKey = false) {
  const request = response.request()
  const headers = request.headers()
  expect(headers['idempotency-key']).toBeTruthy()
  expect(headers['x-csrf-token']).toBeTruthy()
  return page.request.post(new URL(request.url()).pathname, {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': headers['x-csrf-token'],
      'Idempotency-Key': freshKey ? randomUUID() : headers['idempotency-key'],
      ...extraHeaders,
    },
    data: request.postDataJSON(),
  })
}

test('assign and revoke unactivated license restores exactly the original unit', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'license-lifecycle')
  const stock = stockFixture('license')
  const studentId = await createStudent(page, 'Licencyjna')
  const inventoryPath = '/api/v1/license-inventory'
  const before = await getJson(page, inventoryPath)
  expect(before).toHaveLength(2)
  expect(before.map(unit => unit.id).sort()).toEqual(stock.ids.sort())
  expect(before.every(unit => unit.status === 'available' && unit.product_id === stock.product_id)).toBe(true)

  await page.goto('/licencje/panel')
  await expect(page.getByRole('heading', { name: 'Generowanie dostępu' })).toBeVisible()
  const card = page.locator('.license-product-card').filter({ hasText: '30 dni' })
  await expect(card).toHaveCount(1)
  await expect(card.locator('b').first()).toHaveText('2')
  await page.getByRole('button', { name: 'Przydziel licencję', exact: true }).click()
  const drawer = page.locator('.drawer')
  await drawer.getByLabel('Rodzaj licencji').selectOption(stock.product_id)
  await drawer.getByPlaceholder('Imię, nazwisko lub e-mail').fill('Licencyjna')
  await drawer.getByRole('button', { name: /Maria Licencyjna/ }).click()
  await drawer.getByLabel('Login lub e-mail', { exact: true }).fill('browser-learning-lifecycle@example.test')
  await drawer.getByRole('combobox', { name: /^Język/ }).selectOption('pl')
  const pending = responseFor(page, '/api/v1/license-assignments', 'POST')
  await drawer.getByRole('button', { name: 'Przydziel licencję', exact: true }).click()
  const assignedResponse = await pending
  expect(assignedResponse.status()).toBe(201)
  const assignment = await assignedResponse.json()
  expect(assignment).toMatchObject({ student_id: studentId, status: 'assigned', presentation_status: 'not_activated', version: 1 })
  expect(stock.ids).toContain(assignment.inventory_entry_id)
  expect(assignedResponse.request().postDataJSON()).toMatchObject({
    license_inventory_entry_id: assignment.inventory_entry_id,
    target: { student_id: studentId, new_learning_account: { login_identifier: 'browser-learning-lifecycle@example.test', language_code: 'pl' } },
    language_code: 'pl',
  })
  const assignmentReplay = await replay(page, assignedResponse)
  expect(assignmentReplay.status()).toBe(201)
  expect((await assignmentReplay.json()).id).toBe(assignment.id)
  await expect(drawer).toHaveCount(0)
  await expect(card.locator('b').first()).toHaveText('1')
  const reserved = await getJson(page, inventoryPath)
  expect(reserved).toHaveLength(2)
  expect(reserved.filter(unit => unit.status === 'assigned').map(unit => unit.id)).toEqual([assignment.inventory_entry_id])
  expect(reserved.filter(unit => unit.status === 'available')).toHaveLength(1)

  const row = page.getByRole('row').filter({ hasText: 'browser-learning-lifecycle@example.test' })
  await row.getByRole('button', { name: 'Rozwiń' }).click()
  const history = page.locator('.license-history-row')
  await expect(history).toContainText('Nie aktywowano')
  await expect(history.getByRole('button', { name: 'Aktywuj' })).toBeVisible()
  const reason = 'Syntetyczny test cofnięcia przed aktywacją'
  page.once('dialog', dialog => dialog.accept(reason))
  const revokePath = '/api/v1/license-assignments/' + assignment.id + '/revoke-unactivated'
  const revoking = responseFor(page, revokePath, 'POST')
  await history.getByRole('button', { name: 'Zwolnij' }).click()
  const revokedResponse = await revoking
  expect(revokedResponse.status()).toBe(200)
  expect(revokedResponse.request().headers()['if-match']).toBe('"v1"')
  expect(revokedResponse.request().postDataJSON()).toEqual({ reason })
  const revoked = await revokedResponse.json()
  expect(revoked).toMatchObject({ id: assignment.id, inventory_entry_id: assignment.inventory_entry_id, status: 'revoked_before_activation', version: 2 })
  const same = await replay(page, revokedResponse, { 'If-Match': '"v1"' })
  expect(same.status()).toBe(200)
  expect(await same.json()).toEqual(revoked)
  const second = await replay(page, revokedResponse, { 'If-Match': '"v2"' }, true)
  expect(second.status()).toBe(409)
  await expect(page.getByRole('status')).toContainText('Licencja wróciła do puli')
  await expect(card.locator('b').first()).toHaveText('2')
  expect(await getJson(page, inventoryPath)).toEqual(before)
  await page.reload()
  await expect(card.locator('b').first()).toHaveText('2')
  await page.getByRole('checkbox', { name: 'Ukryj zakończone' }).uncheck()
  await row.getByRole('button', { name: 'Rozwiń' }).click()
  await expect(history).toContainText('Zwolniona')
  await expect(history.getByRole('button', { name: 'Zwolnij' })).toHaveCount(0)
  const persisted = await getJson(page, '/api/v1/license-assignments/' + assignment.id)
  expect(persisted).toMatchObject({ status: 'revoked_before_activation', version: 2 })
  const audit = stockFixture('license', 'inspect')
  expect(audit.assignments).toHaveLength(1)
  expect(audit.assignments[0]).toMatchObject({ id: assignment.id, status: 'revoked_before_activation' })
  expect(audit.activations).toBe(0)
  expect(providerCalls).toEqual([])
})

test('exam attempt reserves one unit and authenticated local start consumes it exactly once', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'exam-lifecycle')
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'exam-lifecycle')
  const student = await createStudentCourse(page, instructor, 'Egzaminowa')
  const stock = stockFixture('exam')
  const inventoryPath = '/api/v1/internal-exam/inventory'
  const before = await getJson(page, inventoryPath)
  expect(before.entries).toHaveLength(2)
  expect(before.summary).toMatchObject({ available_total: 2, reserved_total: 0, consumed_total: 0 })
  expect(before.entries.map(entry => entry.id).sort()).toEqual(stock.ids.sort())
  await page.goto('/egzamin-wewnetrzny/panel')
  await expect(page.getByRole('heading', { name: 'Egzaminy wewnętrzne' })).toBeVisible()
  await page.getByRole('button', { name: 'Generuj egzamin', exact: true }).click()
  const drawer = page.getByRole('dialog', { name: 'Generuj egzamin wewnętrzny' })
  await drawer.getByPlaceholder('Imię, nazwisko, e-mail lub login…').fill('Egzaminowa')
  await drawer.getByRole('button', { name: 'Szukaj', exact: true }).click()
  await drawer.getByRole('button', { name: /Maria Egzaminowa.*Teoria/ }).click()
  await drawer.getByLabel('Język egzaminu').selectOption('pl')
  const attemptPath = '/api/v1/course-enrollments/' + student.courseId + '/internal-exam-attempts'
  const creating = responseFor(page, attemptPath, 'POST')
  await drawer.getByRole('button', { name: 'Utwórz próbę i zarezerwuj jednostkę' }).click()
  const createdResponse = await creating
  expect(createdResponse.status()).toBe(201)
  const attempt = await createdResponse.json()
  expect(attempt).toMatchObject({ course_enrollment_id: student.courseId, student_id: student.studentId, exam_part: 'theory', language_code: 'pl', status: 'created', started_at: null })
  expect(createdResponse.request().postDataJSON()).toEqual({ exam_part: 'theory', language_code: 'pl' })
  const createdReplay = await replay(page, createdResponse)
  expect(createdReplay.status()).toBe(201)
  expect((await createdReplay.json()).id).toBe(attempt.id)
  await expect(page.getByRole('status')).toContainText('jedna jednostka egzaminu jest zarezerwowana')
  const reserved = await getJson(page, inventoryPath)
  expect(reserved.summary).toMatchObject({ available_total: 1, reserved_total: 1, consumed_total: 0 })
  const unitId = reserved.entries.find(unit => unit.status === 'reserved').id
  expect(stock.ids).toContain(unitId)
  await drawer.getByRole('radio', { name: /Ta stacja/ }).check()
  await drawer.getByPlaceholder('Wklej aktualne poświadczenie urządzenia').fill(stock.credential)
  const accessPath = '/api/v1/internal-exam-attempts/' + attempt.id + '/accesses'
  const accessPending = responseFor(page, accessPath, 'POST')
  // Register before clicking: the UI sends access issuance and then start sequentially.
  const startPending = page.waitForResponse(response => /\/api\/v1\/internal-exam-accesses\/[^/]+\/start$/.test(new URL(response.url()).pathname) && response.request().method() === 'POST')
  await drawer.getByRole('button', { name: 'Utwórz dostęp i uruchom egzamin' }).click()
  const accessResponse = await accessPending
  expect(accessResponse.status()).toBe(201)
  const access = await accessResponse.json()
  expect(access).toMatchObject({ attempt_id: attempt.id, mode: 'local_current_workstation', station_id: stock.station_id })
  const startResponse = await startPending
  expect(new URL(startResponse.url()).pathname).toBe('/api/v1/internal-exam-accesses/' + access.id + '/start')
  expect(startResponse.status()).toBe(200)
  const started = await startResponse.json()
  expect(started).toMatchObject({ id: attempt.id, status: 'in_progress' })
  expect(started.started_at).toBeTruthy()
  await expect(page.getByRole('status')).toContainText('Jednostka została skonsumowana dokładnie przy starcie')
  const after = await getJson(page, inventoryPath)
  expect(after.summary).toMatchObject({ available_total: 1, reserved_total: 0, consumed_total: 1 })
  expect(after.entries.filter(entry => entry.status === 'consumed').map(entry => entry.id)).toEqual([unitId])
  expect(after.entries).toHaveLength(2)
  const again = await replay(page, startResponse, { 'X-Exam-Station-Credential': stock.credential })
  expect(again.status()).toBe(200)
  expect(await again.json()).toEqual(started)
  const fresh = await replay(page, startResponse, { 'X-Exam-Station-Credential': stock.credential }, true)
  expect(fresh.status()).toBe(409)
  expect(await getJson(page, inventoryPath)).toEqual(after)
  await drawer.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Egzaminy wewnętrzne' })).toBeVisible()
  expect(await getJson(page, '/api/v1/internal-exam-attempts/' + attempt.id)).toMatchObject({ status: 'in_progress', started_at: started.started_at })
  expect(await getJson(page, inventoryPath)).toEqual(after)
  const audit = stockFixture('exam', 'inspect')
  expect(audit.attempts).toEqual([attempt.id])
  expect(audit.accesses).toEqual([access.id])
  const ledger = audit.ledger.filter(entry => entry.internal_exam_inventory_entry_id === unitId)
  expect(ledger.map(entry => entry.event_type)).toEqual(['unit_granted', 'unit_reserved', 'unit_consumed'])
  expect(ledger.map(entry => Number(entry.available_delta))).toEqual([1, -1, 0])
  expect(ledger.slice(1).every(entry => entry.internal_exam_attempt_id === attempt.id)).toBe(true)
  expect(audit.ledger.filter(entry => entry.event_type === 'unit_consumed')).toHaveLength(1)
  expect(providerCalls).toEqual([])
})
