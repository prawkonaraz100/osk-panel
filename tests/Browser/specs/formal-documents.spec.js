import { expect, test } from '@playwright/test'
import { createHash, randomBytes, randomUUID } from 'node:crypto'
import { readFile } from 'node:fs/promises'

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

async function courseFields(dialog, instructorId, pkk, courseStart = '2026-09-11T10:00') {
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill(pkk)
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill(courseStart)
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

async function createStudentCourse(page, instructor, surname, courseStart) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await courseFields(dialog, instructor.id, 'BROWSER-CALENDAR-PKK-' + surname, courseStart)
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
  await dialog.getByLabel('Data rozpoczęcia *').fill(fixture.day ?? '2026-09-15')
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



test('formal training card: approve first paper revision, download PDF and persist print history', async ({ page }) => {
  const fixture = await calendarFixture(page, 'formal-documents-paper')
  await page.goto('/kursanci/' + fixture.studentId)
  await expect(page.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()

  const courseId = fixture.courseId
  const listPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  const previewPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents/preview?document_type=training_record_card'
  const list = responseFor(page, listPath)
  const preview = responseFor(page, previewPath)
  await page.getByRole('button', { name: 'Odśwież status' }).click()
  expect((await list).status()).toBe(200)
  expect((await preview).status()).toBe(200)

  const approvePath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  page.once('dialog', dialog => dialog.accept())
  const approved = responseFor(page, approvePath, 'POST')
  await page.getByRole('button', { name: 'Zatwierdź i wygeneruj' }).click()
  const approveResponse = await approved
  expect(approveResponse.status()).toBe(201)
  const document = await approveResponse.json()
  expect(document).toMatchObject({
    course_enrollment_id: courseId,
    document_type: 'training_record_card',
    revision: 1,
    document_mode_snapshot: 'paper',
  })

  await expect(page.getByText('R1', { exact: true })).toBeVisible()
  const fileResponse = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/formal-training-documents/' + document.id + '/file'
    && response.request().method() === 'GET',
  )
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Pobierz PDF' }).first().click()
  const [file, downloaded] = await Promise.all([fileResponse, download])
  expect(file.status()).toBe(200)
  const path = await downloaded.path()
  expect(path).toBeTruthy()
  const bytes = await readFile(path)
  expect(bytes.subarray(0, 5).toString()).toBe('%PDF-')
  expect(file.headers()['content-type']).toContain('application/pdf')
  expect(file.headers()['etag']).toContain(document.content_hash)

  page.once('dialog', dialog => dialog.accept())
  const deliveryPath = '/api/v1/formal-training-documents/' + document.id + '/delivery-events'
  const printed = responseFor(page, deliveryPath, 'POST')
  await page.getByRole('button', { name: 'Potwierdź wydruk' }).click()
  const printResponse = await printed
  expect(printResponse.status()).toBe(201)
  expect(await printResponse.json()).toMatchObject({ event_type: 'printed', formal_training_document_id: document.id })

  const historyPath = '/api/v1/formal-training-documents/' + document.id + '/events'
  const history = responseFor(page, historyPath)
  await page.getByRole('button', { name: 'Historia' }).first().click()
  expect((await history).status()).toBe(200)
  await expect(page.getByText('Wydrukowano')).toBeVisible()

  const reload = responseFor(page, listPath)
  await page.reload()
  expect((await reload).status()).toBe(200)
  const persistedHistory = responseFor(page, historyPath)
  await page.getByRole('button', { name: 'Historia' }).first().click()
  expect((await persistedHistory).status()).toBe(200)
  await expect(page.getByText('Wydrukowano')).toBeVisible()
})
