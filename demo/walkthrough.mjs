import { chromium, expect } from '@playwright/test'
import { createHash } from 'node:crypto'
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

const output = resolve(process.env.DEMO_EVIDENCE)
const baseURL = 'http://127.0.0.1:8123'
const formatDay = date => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit' }).format(date)
const demoDay = formatDay(new Date(Date.now() - 86400000))
const courseDay = formatDay(new Date(Date.now() - 3 * 86400000))
const stockScript = fileURLToPath(new URL('./stock-fixture.php', import.meta.url))
const ownerName = 'student-initial-license'
const login = 'maria.demo@example.test'
if (!process.env.DEMO_PASSWORD || process.env.OSK_BROWSER_E2E !== '1') throw Error('Explicit isolated demo environment required')
await mkdir(output, { recursive: true })

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function registerOwner(page, name) {
  const email = 'browser-' + name + '@example.test'
  const password = process.env.DEMO_PASSWORD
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
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill(courseDay + 'T09:00')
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
  await dialog.getByLabel('Nazwa *').fill('Filia Demo')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 7')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  const { data } = await submitResource(page, '/api/v1/locations')
  expect(data).toMatchObject({ name: 'Filia Demo', type_code: 'branch', street_and_number: 'Testowa 7', postal_code: '00-001', city_name: 'Warszawa' })
  await expect(page.getByRole('row').filter({ hasText: 'Filia Demo' })).toContainText('Testowa 7')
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

async function createVehicle(page, location) {
  await page.goto('/pojazdy')
  await page.getByRole('button', { name: 'Dodaj pojazd' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nr rejestracyjny *').fill('WZ 12345')
  await dialog.getByLabel('Marka *').fill('Toyota')
  await dialog.getByLabel('Model *').fill('Yaris')
  await dialog.getByLabel('Rok produkcji').fill('2024')
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  const { data } = await submitResource(page, '/api/v1/vehicles')
  expect(data).toMatchObject({ make: 'Toyota', model: 'Yaris', production_year: 2024, category_ids: [categoryId], location_ids: [location.id] })
  await expect(page.getByRole('row').filter({ hasText: 'Toyota Yaris' })).toHaveCount(1)
  return data
}

async function createStudentCourse(page, instructor, surname) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await courseFields(dialog, instructor.id, 'DEMO-PKK-' + surname)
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

async function calendarFixture(page, name, secondStudent = false) {
  await registerOwner(page, name)
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, name)
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'Kalendarzowa')
  const other = secondStudent ? await createStudentCourse(page, instructor, 'Kolizyjna') : null
  // Fix only the browser clock, so the calendar month/date and DST assertions are reproducible.
  await page.clock.setFixedTime(new Date('2026-09-15T08:00:00+02:00'))
  const pending = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await pending).status()).toBe(200)
  return { location, instructor, vehicle, ...student, other }
}

async function fillLesson(page, fixture, name, time = '10:00', studentId = fixture.studentId) {
  await page.getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill(name)
  await dialog.getByLabel('Data rozpoczęcia *').fill(demoDay)
  await dialog.getByLabel('Godzina *').fill(time)
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(studentId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  return pending
}

async function createLesson(page, fixture, name, time = '10:00', studentId = fixture.studentId) {
  const response = await fillLesson(page, fixture, name, time, studentId)
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const lesson = await response.json()
  expect(lesson).toMatchObject({
    name, event_type: 'driving_lesson', source_kind: 'training_session',
    student_id: studentId, instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id, location_id: fixture.location.id,
    status: 'planned', version: 1,
  })
  expect(lesson.source_id).toBe(lesson.id)
  await expect(page.getByRole('dialog')).toHaveCount(0)
  await expect(page.locator('.flash.success')).toHaveText('Jazda została zaplanowana.')
  await expect(page.locator('.calendar-chip').filter({ hasText: name })).toHaveCount(1)
  return lesson
}


const browser = await chromium.launch({ headless: true })
const context = await browser.newContext({ baseURL, locale: 'pl-PL', timezoneId: 'Europe/Warsaw', viewport: { width: 1440, height: 900 }, acceptDownloads: true })
const page = await context.newPage()
const providerCalls = watchProviderCalls(page)
const steps = []
let stage = 'init'
const record = (name, facts = {}) => { steps.push({ name, ...facts }); console.log('DEMO_STEP=PASS ' + name) }
const shot = async name => { await page.screenshot({ path: resolve(output, name + '.png'), fullPage: true, animations: 'disabled', mask: [page.locator('input[type=password]'), page.locator('.secret-handoff')] }) }
try {
  stage = 'login'
  await page.goto('/login')
  await shot('01-login')
  await registerOwner(page, ownerName)
  record('Owner login', { status: 200 })
  const stock = JSON.parse(execFileSync('php', [stockScript, 'initial-license', 'seed'], { encoding: 'utf8' }))
  expect(stock.ids).toHaveLength(2)
  await page.reload()
  await expect(page.locator('.dashboard-card').filter({ has: page.getByRole('heading', { name: 'Licencje', exact: true }) }).locator('.metric-pair > div').filter({ hasText: 'Dostępne licencje' }).locator('strong')).toHaveText('2')
  await shot('02-dashboard-before')
  stage = 'school-resources'
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'demo')
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'Kalendarzowa')
  const other = await createStudentCourse(page, instructor, 'Przykladowa')
  await page.goto('/kursanci')
  await expect(page.getByRole('row').filter({ hasText: 'Kalendarzowa' })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: 'Przykladowa' })).toBeVisible()
  await shot('03-students')
  record('School and two students', { location: location.name, studentIds: [student.studentId, other.studentId], courseIds: [student.courseId, other.courseId] })
  stage = 'student-license'
  await page.goto('/kursanci/' + student.studentId)
  const panel = page.locator('.learning-access-panel')
  await expect(panel.getByText('Brak konta do nauki.')).toBeVisible()
  await panel.getByRole('button', { name: 'Przydziel licencję', exact: true }).click()
  const drawer = panel.locator('.drawer')
  await drawer.getByLabel('Rodzaj licencji').selectOption(stock.product_id)
  await drawer.getByLabel('Login lub e-mail', { exact: true }).fill(login)
  await drawer.getByRole('combobox', { name: /^Język/ }).selectOption('pl')
  await shot('04-license-form')
  const assigning = responseFor(page, '/api/v1/license-assignments', 'POST')
  await drawer.getByRole('button', { name: 'Przydziel licencję', exact: true }).click()
  const assigned = await assigning
  expect(assigned.status()).toBe(201)
  const assignment = await assigned.json()
  expect(assignment).toMatchObject({ student_id: student.studentId, status: 'assigned', presentation_status: 'not_activated' })
  await expect(panel.locator('.learning-account-card')).toContainText(login)
  await expect(panel.locator('.license-history-row')).toContainText('Nie aktywowano')
  await shot('05-student-access')
  const inventory = await getJson(page, '/api/v1/license-inventory')
  expect(inventory.filter(unit => unit.status === 'assigned').map(unit => unit.id)).toEqual([assignment.inventory_entry_id])
  expect(inventory.filter(unit => unit.status === 'available')).toHaveLength(1)
  record('Student profile assignment', { status: 201, assignmentId: assignment.id, available: 1, activated: false })
  stage = 'calendar'
  await page.clock.setFixedTime(new Date(demoDay + 'T12:00:00Z'))
  await page.goto('/kalendarz')
  const fixture = { location, instructor, vehicle, ...student }
  const lesson = await createLesson(page, fixture, 'Demo – jazda zakończona', '10:00')
  await createLesson(page, fixture, 'Demo – jazda planowana', '11:00', other.studentId)
  await shot('06-calendar-planned')
  await page.locator('.calendar-chip').filter({ hasText: lesson.name }).click()
  const session = page.getByRole('dialog')
  await session.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendance = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/attendance', 'PUT')
  await session.getByRole('button', { name: 'Potwierdź obecność' }).click()
  expect((await attendance).status()).toBe(200)
  await expect(session.getByRole('button', { name: 'Zakończ jazdę' })).toBeEnabled()
  await shot('07-attendance')
  const completing = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/complete', 'POST')
  await session.getByRole('button', { name: 'Zakończ jazdę' }).click()
  expect((await completing).status()).toBe(200)
  await expect(session.getByTestId('current-practical-minutes')).toHaveText('60 min')
  await shot('08-completed')
  await session.getByRole('button', { name: 'Zamknij', exact: true }).click()
  const hours = await getJson(page, '/api/v1/course-enrollments/' + student.courseId + '/training-hours')
  expect(hours.current_osk.practical_minutes).toBe(60)
  record('Calendar and completed lesson', { date: demoDay, practicalMinutes: 60 })
  stage = 'formal-pdf'
  await page.goto('/kursanci/' + student.studentId)
  const documents = page.locator('.formal-documents-panel')
  const card = documents.locator('.formal-doc-card').filter({ has: page.getByRole('heading', { name: 'Karta szkolenia', exact: true }) })
  await expect(card.getByRole('button', { name: 'Zatwierdź i wygeneruj' })).toBeEnabled()
  await shot('09-document-before')
  const coursePath = '/api/v1/course-enrollments/' + student.courseId + '/formal-documents'
  const preview = await getJson(page, coursePath + '/preview?document_type=training_record_card')
  expect(preview.totals.combined_practical_minutes).toBe(60)
  const approving = responseFor(page, coursePath, 'POST')
  page.once('dialog', dialog => dialog.accept())
  await card.getByRole('button', { name: 'Zatwierdź i wygeneruj', exact: true }).click()
  const approved = await approving
  expect(approved.status()).toBe(201)
  const doc = await approved.json()
  expect(doc.revision).toBe(1)
  await expect(card.locator('.status-pill')).toHaveText('Aktualny')
  await shot('10-document-ready')
  const downloadPending = page.waitForEvent('download')
  const fileResponse = responseFor(page, '/api/v1/formal-training-documents/' + doc.id + '/file')
  await card.getByRole('button', { name: 'Pobierz PDF', exact: true }).click()
  const file = await fileResponse
  expect(file.status()).toBe(200)
  expect(file.headers()['content-type']).toContain('application/pdf')
  const download = await downloadPending
  const pdfPath = resolve(output, 'karta-szkolenia-demo.pdf')
  await download.saveAs(pdfPath)
  const bytes = await readFile(pdfPath)
  expect(bytes.subarray(0, 8).toString()).toBe('%PDF-1.4')
  const digest = createHash('sha256').update(bytes).digest('hex')
  expect(digest).toBe(doc.content_hash)
  record('Actual formal PDF download', { status: 200, revision: doc.revision, sha256: digest, bytes: bytes.length })
  // This is a demo confirmation, not evidence that a physical printer printed a page.
  const printing = responseFor(page, '/api/v1/formal-training-documents/' + doc.id + '/delivery-events', 'POST')
  page.once('dialog', dialog => dialog.accept())
  await card.getByRole('button', { name: 'Potwierdź wydruk' }).click()
  expect((await printing).status()).toBe(201)
  await expect(documents.getByRole('status')).toContainText('Wydruk został zapisany')
  await card.getByRole('button', { name: 'Historia', exact: true }).click()
  const history = documents.locator('.formal-doc-drawer')
  await expect(history.locator('.formal-doc-event-row')).toHaveCount(3)
  await shot('11-document-history')
  await history.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.goto('/')
  const dashboard = await getJson(page, '/api/v1/dashboard')
  expect(dashboard.licenses).toEqual({ active_count: 0, available_count: 1 })
  await expect(page.locator('.dashboard-card').filter({ has: page.getByRole('heading', { name: 'Licencje', exact: true }) }).locator('.metric-pair > div').filter({ hasText: 'Dostępne licencje' }).locator('strong')).toHaveText('1')
  await shot('12-dashboard-after')
  expect(providerCalls).toEqual([])
  await writeFile(resolve(output, 'result.json'), JSON.stringify({ status: 'PASS', release: 'd6990d161695204d52bbd92e588dd1494fc31129', date: demoDay, studentUrl: '/kursanci/' + student.studentId, steps, providerCalls }, null, 2))
  console.log('DEMO_WALKTHROUGH=PASS')
} catch (error) {
  await shot('failure-' + stage).catch(() => {})
  await writeFile(resolve(output, 'result.json'), JSON.stringify({ status: 'FAIL', stage, steps, error: String(error.message).slice(0, 2000) }, null, 2))
  console.error('DEMO_WALKTHROUGH=FAIL stage=' + stage)
  throw error
} finally {
  await context.close()
  await browser.close()
}
