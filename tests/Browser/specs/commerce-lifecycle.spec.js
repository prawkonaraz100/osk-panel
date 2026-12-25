import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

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
  await page.reload()
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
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
  await expect(page.getByRole('heading', { name: 'Zarządzaj egzaminami' })).toBeVisible()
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
  await expect(page.getByRole('heading', { name: 'Zarządzaj egzaminami' })).toBeVisible()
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

// E2E-020: initial assignment is part of the one create-student command.
// Ordinary acceptance test: intentionally not an expected-failure/skip marker.
test('create student with initial learning access atomically and preserve inventory on replay and rejection', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'student-initial-license')
  const stock = stockFixture('initial-license')
  const inventoryPath = '/api/v1/license-inventory'
  const studentsPath = '/api/v1/students'
  const login = 'browser-initial-learner@example.test'
  const contact = 'browser-initial-contact@example.test'
  const before = await getJson(page, inventoryPath)
  expect(before).toHaveLength(2)
  expect(before.every(unit => unit.status === 'available' && unit.product_id === stock.product_id)).toBe(true)
  expect(before.map(unit => unit.id).sort()).toEqual([...stock.ids].sort())
  expect((await getJson(page, studentsPath)).meta.total).toBe(0)

  const dashboardLicenses = page.locator('.dashboard-card').filter({ has: page.getByRole('heading', { name: 'Licencje', exact: true }) })
  const availableMetric = dashboardLicenses.locator('.metric-pair > div').filter({ hasText: 'Dostępne licencje' }).locator('strong')
  const activeMetric = dashboardLicenses.locator('.metric-pair > div').filter({ hasText: 'Aktywne licencje' }).locator('strong')
  await page.goto('/')
  await expect(availableMetric).toHaveText('2')
  await expect(activeMetric).toHaveText('0')

  const browserWrites = []
  page.on('request', request => {
    const path = new URL(request.url()).pathname
    if (request.method() === 'POST' && (path === studentsPath || path === '/api/v1/license-assignments' || /\/learning-accounts$/.test(path))) browserWrites.push(path)
  })

  async function fillInitialAccess(surname, expectedAvailable) {
    await page.goto('/kursanci')
    await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
    const dialog = page.getByRole('dialog')
    await studentFields(dialog, surname)
    await dialog.getByLabel('E-mail do kontaktu', { exact: true }).fill(contact)
    // Proposed accessible labels express the existing student-create screen requirement.
    // The current main is missing the control: this assertion must fail until it is implemented.
    const toggle = dialog.getByRole('checkbox', { name: /przydziel.*licencj/i })
    await expect(toggle, 'Initial license must be selectable inside Dodaj kursanta; a later assignment is not equivalent').toBeVisible()
    await toggle.check()
    await dialog.getByRole('combobox', { name: /rodzaj licencji/i }).selectOption(stock.product_id)
    await expect(dialog.getByText(new RegExp('Dostępne\\s*:?\\s*' + expectedAvailable + '\\b', 'i')).first()).toBeVisible()
    await dialog.getByRole('textbox', { name: /e-?mail lub login|login lub e-?mail/i }).fill(login)
    await dialog.getByRole('combobox', { name: /^Język/ }).selectOption('pl')
    return dialog
  }

  const form = await fillInitialAccess('PoczatkowyDostep', 2)
  const pending = responseFor(page, studentsPath, 'POST')
  await form.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const created = await pending
  expect(created.status()).toBe(201)
  const payload = created.request().postDataJSON()
  expect(payload).toMatchObject({ first_name: 'Maria', last_name: 'PoczatkowyDostep', contact_email: contact, no_pesel: true, initial_license: { language_code: 'pl', target: { new_learning_account: { login_identifier: login, language_code: 'pl' } } } })
  expect(payload.initial_course ?? null).toBeNull()
  expect(payload.initial_license.target).not.toHaveProperty('student_id')
  expect(payload.initial_license.target).not.toHaveProperty('existing_learning_account_id')
  expect(stock.ids).toContain(payload.initial_license.license_inventory_entry_id)
  const assignedUnit = payload.initial_license.license_inventory_entry_id
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  // No later license/account create command may substitute for initial_license.
  expect(browserWrites).toEqual([studentsPath])
  const repeated = await replay(page, created)
  expect(repeated.status()).toBe(201)
  expect(await repeated.json()).toMatchObject({ id: studentId, contact_email: contact })
  const profile = await getJson(page, studentsPath + '/' + studentId)
  expect(profile).toMatchObject({ id: studentId, first_name: 'Maria', last_name: 'PoczatkowyDostep', contact_email: contact })
  expect(await getJson(page, studentsPath + '/' + studentId + '/course-enrollments')).toEqual([])
  const accountPath = studentsPath + '/' + studentId + '/learning-accounts'
  const accounts = await getJson(page, accountPath)
  expect(accounts).toHaveLength(1)
  expect(accounts[0]).toMatchObject({ student_id: studentId, login_identifier: login, language_code: 'pl', status: 'active' })
  const historyPath = accountPath + '/' + accounts[0].id + '/license-assignments'
  const assignments = await getJson(page, historyPath)
  expect(assignments).toHaveLength(1)
  expect(assignments[0]).toMatchObject({ student_id: studentId, learning_account_id: accounts[0].id, inventory_entry_id: assignedUnit, language_code: 'pl', status: 'assigned', presentation_status: 'not_activated', assignment_sequence: 1 })
  const after = await getJson(page, inventoryPath)
  expect(after).toHaveLength(2)
  expect(after.filter(unit => unit.status === 'assigned').map(unit => unit.id)).toEqual([assignedUnit])
  expect(after.filter(unit => unit.status === 'available').map(unit => unit.id)).toEqual(stock.ids.filter(id => id !== assignedUnit))
  const accessPanel = page.locator('.learning-access-panel')
  await expect(accessPanel.getByRole('heading', { name: 'Konta i licencje' })).toBeVisible()
  await expect(accessPanel.locator('.learning-account-card')).toHaveCount(1)
  await expect(accessPanel.locator('.learning-account-card')).toContainText(login)
  await expect(accessPanel.locator('.license-history-row')).toHaveCount(1)
  await expect(accessPanel.locator('.license-history-row')).toContainText('Nie aktywowano')
  await page.reload()
  await expect(accessPanel.locator('.learning-account-card')).toContainText(login)
  await expect(accessPanel.locator('.license-history-row')).toHaveCount(1)
  expect((await getJson(page, studentsPath)).meta.total).toBe(1)

  // A duplicate global learning identifier must fail the entire initial create,
  // not create a second student with an orphaned account or consume the remaining unit.
  const duplicate = await fillInitialAccess('RollbackDostep', 1)
  const rejection = responseFor(page, studentsPath, 'POST')
  await duplicate.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const rejected = await rejection
  expect(rejected.status()).toBe(409)
  expect(await rejected.json()).toMatchObject({ error: { code: 'RESOURCE_VERSION_CONFLICT' } })
  await expect(duplicate).toBeVisible()
  await expect(page.getByRole('alert')).toBeVisible()
  expect(browserWrites).toEqual([studentsPath, studentsPath])
  expect((await getJson(page, studentsPath)).data.map(student => student.id)).toEqual([studentId])
  expect(await getJson(page, inventoryPath)).toEqual(after)
  expect(await getJson(page, accountPath)).toEqual(accounts)
  expect(await getJson(page, historyPath)).toEqual(assignments)
  const audit = stockFixture('initial-license', 'inspect')
  expect(audit.assignments).toEqual([{ id: assignments[0].id, status: 'assigned' }])
  expect(audit.activations).toBe(0)

  await page.goto('/')
  await expect(availableMetric).toHaveText('1')
  await expect(activeMetric).toHaveText('0')
  expect((await getJson(page, '/api/v1/dashboard')).licenses).toEqual({ active_count: 0, available_count: 1 })
  expect(providerCalls).toEqual([])
})


test('owner dashboard shows organization finance totals from real API and refreshes', async ({ page }) => {
  await registerOwner(page, 'finance-dashboard-' + randomUUID())
  const panel = page.getByTestId('finance-summary')
  await expect(panel.getByRole('heading', { name: 'Finanse OSK' })).toBeVisible()
  await expect(panel.getByTestId('finance-students')).toHaveText('0')
  const result = await getJson(page, '/api/v1/finance/summary')
  const money = minor => new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' }).format(minor / 100)
  for (const [field, key] of [['charged', 'total_charged_minor'], ['paid', 'total_paid_minor'], ['balance', 'balance_minor'], ['overdue', 'overdue_minor']]) {
    await expect(panel.getByTestId('finance-' + field)).toHaveText(money(result[key]))
  }
  const pending = responseFor(page, '/api/v1/finance/summary')
  await panel.getByRole('button', { name: 'Odśwież finanse' }).click()
  expect((await pending).status()).toBe(200)
  await expect(panel.getByTestId('finance-students')).toHaveText('0')
})


test('dashboard overdue list groups actual unpaid charges and refreshes after reversal', async ({ page }) => {
  await registerOwner(page, 'overdue-' + randomUUID())
  const a = await createStudent(page, 'ZaleglaA')
  const b = await createStudent(page, 'TerminB')
  const c = await createStudent(page, 'BezTerminuC')
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const post = async (path, data, status = 201) => {
    const response = await page.request.post(path, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'Idempotency-Key': randomUUID() }, data })
    expect(response.status()).toBe(status)
    return response.json()
  }
  const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
  const charge = (student, amount, due) => post('/api/v1/students/' + student + '/charges', { title: 'Rata', amount: { amount_minor: amount, currency: 'PLN' }, due_at: due })
  const first = await charge(a, 10000, '2020-01-01')
  await charge(a, 4000, '2020-01-02')
  await charge(b, 8000, today)
  await charge(c, 12000, null)
  const cancelled = await charge(a, 9000, '2019-01-01')
  await post('/api/v1/students/' + a + '/charges/' + cancelled.id + '/cancel', { reason: 'Korekta' }, 200)
  const payment = await post('/api/v1/students/' + a + '/payments', { charge_id: first.id, amount: { amount_minor: 3000, currency: 'PLN' }, paid_at: new Date().toISOString() })
  await page.goto('/')
  const panel = page.getByTestId('finance-summary')
  const money = minor => new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN' }).format(minor / 100)
  await expect(panel.getByTestId('finance-overdue')).toHaveText(money(11000))
  await expect(panel.getByTestId('finance-balance')).toHaveText(money(31000))
  await panel.getByRole('button', { name: 'Po terminie płatności' }).click()
  const list = page.getByTestId('finance-overdue-list')
  const rows = list.locator('tbody tr')
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText('ZaleglaA')
  await expect(rows.first()).toContainText(money(11000))
  await expect(rows.first()).toContainText('2020-01-01')
  await expect(rows.first().getByRole('link', { name: 'Rozliczenia' })).toHaveAttribute('href', '/kursanci/' + a + '#rozliczenia')
  await list.getByLabel('Filtruj kursantów').fill('TerminB')
  await expect(rows).toHaveCount(0)
  await list.getByLabel('Filtruj kursantów').fill('')
  await post('/api/v1/students/' + a + '/payments/' + payment.id + '/reverse', { reason: 'Korekta' }, 200)
  await panel.getByRole('button', { name: 'Odśwież finanse' }).click()
  await expect(panel.getByTestId('finance-overdue')).toHaveText(money(14000))
  await expect(rows.first()).toContainText(money(14000))
})


test('student finance installment editor preserves balance and persists dated installments', async ({ page }) => {
  await registerOwner(page, 'installments-' + randomUUID())
  const student = await createStudent(page, 'Ratalny')
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const response = await page.request.post('/api/v1/students/' + student + '/charges', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'Idempotency-Key': randomUUID() },
    data: { title: 'Kurs ratalny', amount: { amount_minor: 100001, currency: 'PLN' } },
  })
  expect(response.status()).toBe(201)
  const charge = await response.json()
  await page.reload()
  const panel = page.locator('#rozliczenia')
  await panel.getByRole('button', { name: 'Rozłóż na raty' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Kwota raty 1').fill('400')
  await dialog.getByLabel('Kwota raty 2').fill('600')
  await dialog.getByLabel('Termin raty 1').fill('2020-01-01')
  await dialog.getByLabel('Termin raty 2').fill('2099-01-01')
  const save = dialog.getByRole('button', { name: 'Zapisz harmonogram rat' })
  await expect(save).toBeDisabled()
  await dialog.getByLabel('Potwierdzam zastąpienie pierwotnej należności ratami.').check()
  await save.click()
  await expect(dialog.getByText('Suma rat musi być równa pierwotnej należności.')).toBeVisible()
  await dialog.getByLabel('Kwota raty 2').fill('600,01')
  await expect(save).toBeDisabled()
  await dialog.getByLabel('Potwierdzam zastąpienie pierwotnej należności ratami.').check()
  const pending = responseFor(page, '/api/v1/students/' + student + '/charges/' + charge.id + '/split', 'POST')
  await save.click()
  expect((await pending).status()).toBe(201)
  await expect(panel.getByText('Należność została rozłożona na raty.')).toBeVisible()
  await page.reload()
  await expect(panel.getByRole('row').filter({ hasText: 'rata 1/2' })).toContainText('2020-01-01')
  await expect(panel.getByRole('row').filter({ hasText: 'rata 2/2' })).toContainText('2099-01-01')
  const ledger = await getJson(page, '/api/v1/students/' + student + '/finance-summary')
  expect(ledger.balance.amount_minor).toBe(100001)
  const charges = await getJson(page, '/api/v1/students/' + student + '/charges')
  expect(charges).toHaveLength(3)
  expect(charges.find(item => item.id === charge.id).status).toBe('cancelled')
})


test('finance reminders appear on dashboard, persist read state and disappear on opt-out', async ({ page }) => {
  await registerOwner(page, 'fin-notice-' + randomUUID().slice(0, 12))
  const student = await createStudent(page, 'Przypomnienia')
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const created = await page.request.post('/api/v1/students/' + student + '/charges', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'Idempotency-Key': randomUUID() },
    data: { title: 'Rata testowa', amount: { amount_minor: 10000, currency: 'PLN' }, due_at: '2020-01-01' },
  })
  expect(created.status()).toBe(201)
  await page.goto('/ustawienia')
  const settings = page.getByTestId('finance-reminder-settings')
  await expect(settings.getByText('Wyłączone', { exact: true })).toBeVisible()
  const run = () => execFileSync('php', [fileURLToPath(new URL('../../../artisan', import.meta.url)), 'finance:reminders'], { encoding: 'utf8' })
  run()
  const listPath = '/api/v1/notifications?per_page=100'
  const financeItems = async () => (await getJson(page, listPath)).data.filter(item => item.type === 'finance.payment_overdue')
  expect(await financeItems()).toHaveLength(0)
  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, '/api/v1/organization/settings/finance-reminders', 'PUT')
  await settings.getByRole('button', { name: 'Włącz przypomnienia finansowe' }).click()
  expect((await enabled).status()).toBe(200)
  await expect(settings.getByText('Włączone', { exact: true })).toBeVisible()
  run()
  run()
  const items = await financeItems()
  expect(items).toHaveLength(1)
  await page.goto('/')
  const item = page.locator('.notification-item').filter({ hasText: 'Należność po terminie płatności' })
  await expect(item).toHaveCount(1)
  await expect(item).toContainText('Sprawdź aktualne rozliczenia')
  const read = responseFor(page, '/api/v1/notifications/' + items[0].id + '/read', 'POST')
  await item.getByRole('button', { name: 'Oznacz jako przeczytane' }).click()
  expect((await read).status()).toBe(200)
  await expect(item.getByText('Przeczytane', { exact: true })).toBeVisible()
  await page.reload()
  await expect(item.getByText('Przeczytane', { exact: true })).toBeVisible()
  await page.goto('/ustawienia')
  await expect(settings.getByText('Włączone', { exact: true })).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
  const disabled = responseFor(page, '/api/v1/organization/settings/finance-reminders', 'PUT')
  await settings.getByRole('button', { name: 'Wyłącz przypomnienia finansowe' }).click()
  expect((await disabled).status()).toBe(200)
  await expect(settings.getByText('Wyłączone', { exact: true })).toBeVisible()
  run()
  expect(await financeItems()).toHaveLength(0)
  await page.goto('/')
  await expect(page.locator('.notification-section')).not.toContainText('Ładowanie powiadomień…')
  await expect(item).toHaveCount(0)
})
