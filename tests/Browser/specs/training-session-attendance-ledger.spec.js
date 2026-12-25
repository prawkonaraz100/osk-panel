import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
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

async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

async function submitResource(page, path) {
  const dialog = page.getByRole('dialog')
  const pending = responseFor(page, path, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const data = await response.json()
  await expect(dialog).toHaveCount(0)
  return data
}

async function createLocation(page) {
  await page.goto('/lokalizacje')
  await page.getByRole('button', { name: 'Dodaj lokalizację' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj *').selectOption('branch')
  await dialog.getByLabel('Nazwa *').fill('Oddział Ledger')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 7')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  return submitResource(page, '/api/v1/locations')
}

async function createInstructor(page, location, suffix) {
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const dialog = page.getByRole('dialog')
  const email = 'staff-ledger-' + suffix + '@example.test'
  await dialog.getByLabel('E-mail *').fill(email)
  await dialog.getByLabel('Imię *').fill('Jan')
  await dialog.getByLabel('Nazwisko *').fill('Instruktor')
  await dialog.locator('input[type="checkbox"][value="Instructor"]').check()
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  const instructor = await submitResource(page, '/api/v1/staff')
  expect(instructor).toMatchObject({
    email, first_name: 'Jan', last_name: 'Instruktor',
    staff_type_codes: ['Instructor'], category_ids: [categoryId],
    location_ids: [location.id], has_login_account: false,
  })
  return instructor
}

async function createVehicle(page, location, suffix) {
  await page.goto('/pojazdy')
  await page.getByRole('button', { name: 'Dodaj pojazd' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nr rejestracyjny *').fill('WZ ' + suffix.slice(0, 5))
  await dialog.getByLabel('Marka *').fill('Toyota')
  await dialog.getByLabel('Model *').fill('Yaris')
  await dialog.getByLabel('Rok produkcji').fill('2024')
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  const vehicle = await submitResource(page, '/api/v1/vehicles')
  expect(vehicle.category_ids).toContain(categoryId)
  expect(vehicle.location_ids).toContain(location.id)
  return vehicle
}

async function createStudentCourse(page, instructor, suffix) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Imię *', { exact: true }).fill('Maria')
  await dialog.getByLabel('Nazwisko *', { exact: true }).fill('Ledger ' + suffix)
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await expect(dialog.getByLabel('PESEL', { exact: true })).toBeDisabled()
  await dialog.getByLabel('Data urodzenia *').fill('1999-05-17')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill('BROWSER-LEDGER-PKK-' + suffix)
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-15T08:00')
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructor.id)
  const pending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await pending).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const courses = await getJson(page, '/api/v1/students/' + studentId + '/course-enrollments')
  expect(courses).toHaveLength(1)
  return { studentId, courseId: courses[0].id }
}

const browserTestRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')

function grantTraining(email) {
  const fixture = resolve(browserTestRoot, 'owner-training-fixture.php')
  const result = execFileSync('php', [fixture, email], { cwd: browserTestRoot, encoding: 'utf8' })
  expect(result.trim()).toBe('BROWSER_TRAINING_GRANTS=PASS')
}

async function createLesson(page, fixture) {
  await page.goto('/kalendarz')
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda do rozliczenia')
  await dialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await dialog.getByLabel('Godzina *').fill('10:00')
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const lesson = await response.json()
  expect(lesson).toMatchObject({
    event_type: 'driving_lesson', source_kind: 'training_session',
    student_id: fixture.studentId, course_enrollment_id: fixture.courseId,
    instructor_id: fixture.instructor.id, vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id, status: 'planned', version: 1,
  })
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda do rozliczenia' })).toHaveCount(1)
  return lesson
}

test('Chromium confirms attendance and credits a practical lesson exactly once through the calendar drawer', async ({ page, browser }) => {
  const suffix = randomBytes(5).toString('hex')
  const email = await registerOwner(page, 'ledger-' + suffix)
  grantTraining(email)
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, suffix)
  const vehicle = await createVehicle(page, location, suffix)
  const student = await createStudentCourse(page, instructor, suffix)

  await page.clock.setFixedTime(new Date('2026-09-15T08:00:00+02:00'))
  const fixture = { ...student, instructor, vehicle, location }
  const lesson = await createLesson(page, fixture)
  const hoursPath = '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours'
  const before = await getJson(page, hoursPath)
  expect(before.current_osk).toMatchObject({ practical_minutes: 0 })

  await page.locator('.calendar-chip').filter({ hasText: 'Jazda do rozliczenia' }).click()
  const drawer = page.getByRole('dialog')
  await expect(drawer.getByTestId('training-session-status')).toHaveText('Zaplanowana')
  await expect(drawer.getByTestId('current-practical-minutes')).toHaveText('0 min')
  await expect(drawer.getByRole('button', { name: 'Zakończ jazdę' })).toBeDisabled()

  // Completion without a verified attendance row is rejected by the real API.
  const sessionPath = '/api/v1/training-sessions/' + lesson.source_id
  const sessionBefore = await page.request.get(sessionPath, { headers: { Accept: 'application/json' } })
  expect(sessionBefore.status()).toBe(200)
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const missingAttendance = await page.request.post(sessionPath + '/complete', {
    headers: {
      Accept: 'application/json', 'X-CSRF-TOKEN': csrf,
      'If-Match': sessionBefore.headers()['etag'], 'Idempotency-Key': randomUUID(),
    },
    data: {},
  })
  expect(missingAttendance.status()).toBe(409)
  expect((await getJson(page, hoursPath)).current_osk.practical_minutes).toBe(0)

  const attendancePath = sessionPath + '/attendance'
  const attendancePending = responseFor(page, attendancePath, 'PUT')
  await drawer.getByRole('radio', { name: 'Obecny', exact: true }).check()
  await drawer.getByRole('button', { name: 'Potwierdź obecność' }).click()
  const attendanceResponse = await attendancePending
  expect(attendanceResponse.status()).toBe(200)
  expect((await attendanceResponse.json()).status).toBe('present')
  await expect(drawer.getByText('Obecność została potwierdzona.')).toBeVisible()
  await expect(drawer.getByRole('button', { name: 'Zakończ jazdę' })).toBeEnabled()

  const completePending = responseFor(page, sessionPath + '/complete', 'POST')
  await drawer.getByRole('button', { name: 'Zakończ jazdę' }).click()
  const completeResponse = await completePending
  expect(completeResponse.status()).toBe(200)
  expect(completeResponse.request().headers()['idempotency-key']).toBeTruthy()
  const completed = await completeResponse.json()
  expect(completed).toMatchObject({ id: lesson.source_id, status: 'completed', version: 3 })
  await expect(drawer.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(drawer.getByTestId('current-practical-minutes')).toHaveText('60 min')

  const after = await getJson(page, hoursPath)
  expect(after.current_osk).toMatchObject({ practical_minutes: 60, theory_minutes: 0 })
  expect(after.totals).toMatchObject({ practical_minutes: 60, theory_minutes: 0 })
  const persisted = await getJson(page, sessionPath)
  expect(persisted).toMatchObject({ id: lesson.source_id, status: 'completed', version: 3 })

  // A fresh completion command after success is rejected and cannot double-credit.
  const duplicate = await page.request.post(sessionPath + '/complete', {
    headers: {
      Accept: 'application/json', 'X-CSRF-TOKEN': csrf,
      'If-Match': '"v3"', 'Idempotency-Key': randomUUID(),
    },
    data: {},
  })
  expect(duplicate.status()).toBe(409)
  await page.getByRole('button', { name: 'Odśwież szczegóły' }).click()
  await expect(drawer.getByTestId('current-practical-minutes')).toHaveText('60 min')

  const assertion = execFileSync('php', [
    resolve(browserTestRoot, 'training-ledger-assertion.php'),
    email, lesson.source_id, '1',
  ], { cwd: browserTestRoot, encoding: 'utf8' })
  expect(assertion.trim()).toBe('BROWSER_TRAINING_LEDGER_ASSERTION=PASS')

  // A different organization has no view permission and cannot read this session.
  const otherContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123', locale: 'pl-PL', timezoneId: 'Europe/Warsaw',
  })
  try {
    const otherPage = await otherContext.newPage()
    await registerOwner(otherPage, 'foreign-' + suffix)
    const foreignRead = await otherPage.request.get(sessionPath, { headers: { Accept: 'application/json' } })
    expect([403, 404]).toContain(foreignRead.status())
    const foreignHours = await otherPage.request.get(hoursPath, { headers: { Accept: 'application/json' } })
    expect([403, 404]).toContain(foreignHours.status())
  } finally {
    await otherContext.close()
  }
})
