import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'

const root = new URL('../../..', import.meta.url).pathname

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function registerOwner(page) {
  const suffix = randomBytes(6).toString('hex')
  const email = 'browser-sales-crm-' + suffix + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Golden Path ' + suffix)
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
  const finance = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], {
    cwd: root, env: process.env, encoding: 'utf8',
  })
  expect(finance.trim()).toBe('BROWSER_FINANCE_GRANTS=PASS')
  return { email, password }
}

async function loginOwner(page, owner) {
  await page.context().clearCookies()
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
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
  await dialog.getByLabel('Nazwa *').fill('Oddział Golden Path')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 17')
  await dialog.getByLabel('Kod pocztowy *').fill('05-800')
  await dialog.getByLabel(/^Miasto/).fill('Pruszków')
  return submitResource(page, '/api/v1/locations')
}

async function createInstructor(page, location) {
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const dialog = page.getByRole('dialog')
  const email = 'staff-golden-path-' + randomBytes(5).toString('hex') + '@example.test'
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
    staff_type_codes: ['Instructor'], category_ids: [categoryId], location_ids: [location.id],
    has_login_account: false,
  })
  return instructor
}

async function createVehicle(page, location) {
  await page.goto('/pojazdy')
  await page.getByRole('button', { name: 'Dodaj pojazd' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nr rejestracyjny *').fill('WPR 2030')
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

async function createTenantOwner(page) {
  const suffix = randomBytes(6).toString('hex')
  const email = 'browser-tenant-' + suffix + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await page.getByRole('link', { name: 'aktualny regulamin' }).waitFor()
  await page.getByLabel('Imię', { exact: true }).fill('Jan')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Drugi')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Drugi ' + suffix)
  await page.getByRole('checkbox').check()
  const registered = responseFor(page, '/api/v1/auth/register', 'POST')
  await page.getByRole('button', { name: 'Utwórz konto' }).click()
  expect((await registered).status()).toBe(201)
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  return { email, password }
}

async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

test('Chromium completes CRM lead to first practical lesson through real forms, API and PostgreSQL', async ({ page, browser }) => {
  const owner = await registerOwner(page)
  const nowInstant = new Date()
  const todayDate = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(nowInstant)
  const targetInstant = new Date(Date.now() + 14 * 24 * 60 * 60 * 1000)
  const targetDate = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(targetInstant)
  const weekdayName = new Intl.DateTimeFormat('en-US', {
    timeZone: 'Europe/Warsaw', weekday: 'short',
  }).format(targetInstant)
  const targetWeekday = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 }[weekdayName]
  expect(targetWeekday).toBeTruthy()

  // CRM and the student-attention queue are both default-deny before explicit,
  // isolated test-organization grants are materialized.
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)
  expect((await page.request.get('/api/v1/sales/student-attention-queue')).status()).toBe(403)
  execFileSync('php', [
    'tests/Browser/sales-crm-fixture.php', owner.email, 'with-student-attention',
  ], { cwd: root, env: process.env, encoding: 'utf8' })
  await loginOwner(page, owner)

  const location = await createLocation(page)
  const instructor = await createInstructor(page, location)
  const vehicle = await createVehicle(page, location)
  const categories = await getJson(page, '/api/v1/driving-categories')
  const categoryB = categories.find(item => item.code === 'B')
  expect(categoryB?.id).toBeTruthy()

  await page.goto('/sprzedaz')
  await expect(page.getByRole('button', { name: 'Dodaj lead' })).toBeVisible()
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Maria')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Golden Path')
  await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 987')
  await page.getByLabel('E-mail', { exact: true }).fill('maria.golden-path@example.test')
  await page.getByLabel('Źródło zapytania').fill('web')
  await page.getByLabel('Kategoria prawa jazdy').selectOption(categoryB.id)
  await page.getByLabel('Preferowana lokalizacja').selectOption(location.id)
  const leadCreated = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const leadResponse = await leadCreated
  expect(leadResponse.status()).toBe(201)
  const lead = await leadResponse.json()
  await expect(page.getByRole('heading', { name: 'Maria Golden Path' })).toBeVisible()

  const transition = page.getByTestId('lead-status-transition-form')
  await transition.getByLabel('Nowy etap').selectOption('qualified')
  const qualified = responseFor(page, '/api/v1/sales/leads/' + lead.id + '/transitions', 'POST')
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  expect((await qualified).status()).toBe(200)
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Zakwalifikowany')

  await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  await expect(page.getByText('Brak pasujących kursantów.')).toBeVisible()
  await page.getByLabel('Potwierdź kategorię przy konwersji').selectOption(categoryB.id)
  const convert = responseFor(page, '/api/v1/sales/leads/' + lead.id + '/convert', 'POST')
  page.once('dialog', dialog => dialog.accept())
  await page.getByRole('button', { name: 'Utwórz kursanta' }).click()
  expect((await convert).status()).toBe(200)
  await expect(page.getByRole('link', { name: 'Otwórz profil kursanta' })).toBeVisible()
  const studentId = (await page.getByRole('link', { name: 'Otwórz profil kursanta' }).getAttribute('href')).split('/').pop()
  const convertedLead = await getJson(page, '/api/v1/sales/leads/' + lead.id)
  expect(convertedLead).toMatchObject({
    status: 'enrolled', converted_student_id: studentId,
    converted_category_id: categoryB.id,
  })
  const student = await getJson(page, '/api/v1/students/' + studentId)
  expect(student).toMatchObject({
    id: studentId, first_name: 'Maria', last_name: 'Golden Path',
    default_location_id: location.id,
  })

  // Follow the CRM planner handoff before a course exists: no course means no
  // enabled proposal action and no preflight/write request.
  const noCourseWrites = []
  const noCourseWritePaths = new Set([
    '/api/v1/calendar/driving-schedule-proposals/preview',
    '/api/v1/calendar/driving-schedule-proposals/accept',
    '/api/v1/calendar/driving-lessons',
  ])
  const observeNoCourseWrites = request => {
    if (request.method() === 'POST' && noCourseWritePaths.has(new URL(request.url()).pathname)) {
      noCourseWrites.push(new URL(request.url()).pathname)
    }
  }
  page.on('request', observeNoCourseWrites)
  const plannerHandoff = page.getByRole('link', { name: 'Zaplanuj jazdy' })
  await expect(plannerHandoff).toHaveAttribute('href', '/kalendarz?student=' + studentId + '#driving-schedule-proposals')
  await plannerHandoff.click()
  const planner = page.getByTestId('driving-schedule-proposals')
  await expect(planner.getByLabel('Kursant')).toHaveValue(studentId)
  await expect(planner.getByLabel('Aktywny kurs')).toHaveValue('')
  await expect(planner.getByLabel('Aktywny kurs').locator('option')).toHaveCount(1)
  await expect(planner.getByRole('button', { name: 'Generuj podgląd propozycji' })).toBeDisabled()
  await expect(planner).toContainText('Wybrany kursant nie ma aktywnego kursu do planowania jazd.')
  expect(await getJson(page, '/api/v1/students/' + studentId + '/course-enrollments')).toHaveLength(0)
  const noCourseEvents = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  expect(noCourseEvents.some(item => item.student_id === studentId)).toBe(false)
  page.off('request', observeNoCourseWrites)
  expect(noCourseWrites).toEqual([])

  // Complete the formal identity required by CourseEnrollment before opening the course form.
  await page.goto('/sprzedaz')
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria Golden Path' }).click()
  const studentProfileLink = page.getByRole('link', { name: 'Otwórz profil kursanta' })
  await studentProfileLink.click()
  await expect(page).toHaveURL(new RegExp('/kursanci/' + studentId + '$'))
  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  const studentEditor = page.getByRole('dialog')
  await studentEditor.getByLabel('Kursant nie posiada numeru PESEL').check()
  await studentEditor.getByLabel('Data urodzenia *').fill('1990-05-10')
  const studentUpdatedResponse = responseFor(page, '/api/v1/students/' + studentId, 'PATCH')
  await studentEditor.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await studentUpdatedResponse).status()).toBe(200)
  const formalStudent = await getJson(page, '/api/v1/students/' + studentId)
  expect(formalStudent).toMatchObject({ no_pesel: true, birth_date: '1990-05-10' })

  // Re-enter CRM after the identity update. The persisted conversion category
  // must still restore the explicit course-form handoff.
  await page.goto('/sprzedaz')
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria Golden Path' }).click()
  const courseHandoff = page.getByRole('link', { name: 'Przejdź do formularza kursu' })
  await expect(courseHandoff).toHaveAttribute('href', '/kursanci/' + studentId + '?create_course=1&driving_category_code=B')
  await courseHandoff.click()
  const courseDialog = page.getByRole('dialog')
  await expect(courseDialog.getByLabel('Kategoria *')).toHaveValue('B')
  await courseDialog.getByLabel('Rodzaj *').selectOption('basic')
  await courseDialog.getByLabel(/^PKK \*/).fill('GOLDEN-PATH-PKK-2030-9157')
  await courseDialog.getByLabel('Data i godzina rozpoczęcia *').fill(todayDate + 'T00:00')
  await courseDialog.getByLabel(/^Godzin teorii/).fill('30')
  await courseDialog.getByLabel(/^Godzin praktyki/).fill('30')
  await courseDialog.getByLabel('Instruktor *').selectOption(instructor.id)
  await courseDialog.getByLabel('Lokalizacja').selectOption(location.id)
  const coursePath = '/api/v1/students/' + studentId + '/course-enrollments'
  const courseCreated = responseFor(page, coursePath, 'POST')
  await courseDialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseResponse = await courseCreated
  expect(courseResponse.status()).toBe(201)
  expect(courseResponse.request().headers()['idempotency-key']).toBeTruthy()
  const course = await courseResponse.json()
  expect(course).toMatchObject({
    student_id: studentId, training_type: 'basic', driving_category_code: 'B',
    lead_instructor_id: instructor.id, location_id: location.id,
    declared_theory_minutes: 1350, declared_practical_minutes: 1800,
  })
  expect(course.completed_at ?? null).toBeNull()
  expect(course.interrupted_at ?? null).toBeNull()
  expect(course.cancelled_at ?? null).toBeNull()
  expect(JSON.stringify(course)).not.toContain('GOLDEN-PATH-PKK-2030-9157')
  await expect(page.locator('.course-row')).toHaveCount(1)
  const persistedCourses = await getJson(page, coursePath)
  expect(persistedCourses).toHaveLength(1)
  expect(persistedCourses[0]).toMatchObject({ id: course.id, student_id: studentId, location_id: location.id })
  const persistedCourse = await getJson(page, '/api/v1/course-enrollments/' + course.id)
  expect(persistedCourse).toMatchObject({
    id: course.id, student_id: studentId,
  })
  expect(persistedCourse.completed_at ?? null).toBeNull()
  expect(persistedCourse.interrupted_at ?? null).toBeNull()
  expect(persistedCourse.cancelled_at ?? null).toBeNull()

  // A forged/missing course preflight is denied by the real API and cannot
  // create a lesson. This is separate from the planner's disabled no-course UI.
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const invalidPreflight = await page.request.post('/api/v1/calendar/driving-schedule-proposals/preview', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    data: {
      course_enrollment_id: randomUUID(), instructor_id: instructor.id,
      from: targetDate, to: targetDate,
      duration_minutes: 60, step_minutes: 60,
      vehicle_id: vehicle.id, location_id: location.id,
    },
  })
  expect([403, 404, 422]).toContain(invalidPreflight.status())
  expect((await getJson(page, coursePath)).map(item => item.id)).toEqual([course.id])
  expect((await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')).some(item => item.student_id === studentId)).toBe(false)

  // Return through the CRM-generated planner URL. The query-selected student
  // survives both navigation and a full refresh, and its sole active course
  // is restored from PostgreSQL rather than browser-only state.
  await page.goto('/sprzedaz')
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria Golden Path' }).click()
  await page.getByRole('link', { name: 'Zaplanuj jazdy' }).click()
  await expect(page).toHaveURL(new RegExp('/kalendarz\\?student=' + studentId + '#driving-schedule-proposals'))
  await expect(planner.getByLabel('Kursant')).toHaveValue(studentId)
  await expect(planner.getByLabel('Aktywny kurs')).toHaveValue(course.id)
  await page.reload()
  const refreshedPlanner = page.getByTestId('driving-schedule-proposals')
  await expect(refreshedPlanner.getByLabel('Kursant')).toHaveValue(studentId)
  await expect(refreshedPlanner.getByLabel('Aktywny kurs')).toHaveValue(course.id)

  // Publish a real weekly instructor template, then preview only one future day.
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  await template.getByLabel('Instruktor grafiku').selectOption(instructor.id)
  await template.getByRole('button', { name: 'Dodaj przedział' }).click()
  const interval = template.getByTestId('weekly-interval')
  await interval.getByLabel('Dzień tygodnia').selectOption(String(targetWeekday))
  await interval.getByLabel('Od', { exact: true }).fill('09:00')
  await interval.getByLabel('Do', { exact: true }).fill('11:00')
  const templateSaved = responseFor(page, '/api/v1/instructors/' + instructor.id + '/weekly-template', 'PUT')
  await template.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await templateSaved).status()).toBe(200)

  const eventBounds = await page.evaluate(date => {
    const start = new Date(date + 'T00:00:00')
    const end = new Date(date + 'T23:59:59.999')
    return { from: start.toISOString(), to: end.toISOString() }
  }, targetDate)
  const eventsPath = '/api/v1/calendar/events?from=' + encodeURIComponent(eventBounds.from)
    + '&to=' + encodeURIComponent(eventBounds.to) + '&event_type[]=driving_lesson'
  const beforePreview = await getJson(page, eventsPath)
  expect(beforePreview.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(0)
  const queuePath = '/api/v1/sales/student-attention-queue?page=1&per_page=50&kind=all'
  const queueBefore = await getJson(page, queuePath)
  expect(queueBefore.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: true, upcoming_practical_count: 0,
    }),
  ]))

  const previewPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/preview', 'POST')
  await refreshedPlanner.getByLabel('Od dnia').fill(targetDate)
  await refreshedPlanner.getByLabel('Do dnia').fill(targetDate)
  await refreshedPlanner.getByLabel('Czas jazdy (min)').fill('60')
  await refreshedPlanner.getByLabel('Krok propozycji (min)').fill('60')
  await refreshedPlanner.getByLabel('Pojazd (opcjonalnie)').selectOption(vehicle.id)
  await refreshedPlanner.getByLabel('Lokalizacja (opcjonalnie)').selectOption(location.id)
  await refreshedPlanner.getByTestId('proposal-instructor-select').selectOption(instructor.id)
  await refreshedPlanner.getByRole('button', { name: 'Generuj podgląd propozycji' }).click()
  const previewResponse = await previewPending
  expect(previewResponse.status()).toBe(200)
  const preview = await previewResponse.json()
  expect(preview.available_count).toBeGreaterThan(0)
  expect(preview.candidates.some(item => item.available)).toBe(true)
  await expect(refreshedPlanner).toContainText('To wyłącznie podgląd. Nie tworzy jazd, terminów dostępności ani rezerwacji.')
  const afterPreview = await getJson(page, eventsPath)
  expect(afterPreview.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(0)
  const queueAfterPreview = await getJson(page, queuePath)
  expect(queueAfterPreview.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: true, upcoming_practical_count: 0,
    }),
  ]))

  const candidateCheckboxes = refreshedPlanner.locator('.candidate-list input[type="checkbox"]')
  const candidateCount = await candidateCheckboxes.count()
  expect(candidateCount).toBeGreaterThan(0)
  let kept = false
  for (let index = 0; index < candidateCount; index++) {
    const checkbox = candidateCheckboxes.nth(index)
    const row = refreshedPlanner.locator('.candidate-list li').nth(index)
    const available = await row.getByText('Wolny według aktualnych danych', { exact: true }).count()
    if (!kept && available > 0) {
      if (!(await checkbox.isChecked())) await checkbox.check()
      kept = true
    } else if (await checkbox.isChecked()) {
      await checkbox.uncheck()
    }
  }
  expect(kept).toBe(true)
  await expect(candidateCheckboxes).toHaveCount(candidateCount)
  await expect(refreshedPlanner.getByRole('button', { name: 'Akceptuj i zapisz wybrane' })).toBeEnabled()
  const acceptedPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
  await refreshedPlanner.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
  const acceptedResponse = await acceptedPending
  expect(acceptedResponse.status()).toBe(201)
  expect(acceptedResponse.request().headers()['idempotency-key']).toBeTruthy()
  const accepted = await acceptedResponse.json()
  expect(accepted.created_count).toBe(1)
  expect(accepted.created).toHaveLength(1)
  await expect(refreshedPlanner.getByRole('status')).toContainText('Biuro zapisało 1 jazd')

  const afterEvents = await getJson(page, eventsPath)
  const firstLesson = afterEvents.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)
  expect(firstLesson).toHaveLength(1)
  expect(firstLesson[0]).toMatchObject({
    event_type: 'driving_lesson', source_kind: 'training_session',
    course_enrollment_id: course.id, student_id: studentId,
    instructor_id: instructor.id, vehicle_id: vehicle.id, location_id: location.id,
    status: 'planned', version: 1,
  })
  expect(Date.parse(firstLesson[0].ends_at) - Date.parse(firstLesson[0].starts_at)).toBe(60 * 60 * 1000)
  const persistedSessions = await getJson(page, '/api/v1/course-enrollments/' + course.id + '/training-sessions')
  expect(persistedSessions).toEqual(expect.arrayContaining([
    expect.objectContaining({
      id: firstLesson[0].source_id, course_enrollment_id: course.id,
      session_type: 'practical', status: 'planned',
    }),
  ]))

  const queueAfterSave = await getJson(page, queuePath)
  expect(queueAfterSave.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: false, upcoming_practical_count: 1,
    }),
  ]))
  await page.reload()
  const rereadEvents = await getJson(page, eventsPath)
  expect(rereadEvents.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(1)
  const rereadQueue = await getJson(page, queuePath)
  expect(rereadQueue.data.filter(item => item.student_id === studentId && item.course_id === course.id)).toHaveLength(1)

  // A second OSK has neither CRM nor student/course/calendar grants. It cannot
  // read this tenant's records or preflight a foreign course.
  const otherContext = await browser.newContext({ baseURL: 'http://127.0.0.1:8123', locale: 'pl-PL', timezoneId: 'Europe/Warsaw' })
  try {
    const otherPage = await otherContext.newPage()
    await createTenantOwner(otherPage)
    expect((await otherPage.request.get('/api/v1/sales/leads')).status()).toBe(403)
    expect([403, 404]).toContain((await otherPage.request.get('/api/v1/students/' + studentId)).status())
    expect([403, 404]).toContain((await otherPage.request.get('/api/v1/course-enrollments/' + course.id)).status())
    const otherCsrf = await otherPage.locator('meta[name="csrf-token"]').getAttribute('content')
    const foreignPreflight = await otherPage.request.post('/api/v1/calendar/driving-schedule-proposals/preview', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': otherCsrf },
      data: {
        course_enrollment_id: course.id, instructor_id: instructor.id,
        from: targetDate, to: targetDate,
        duration_minutes: 60, step_minutes: 60,
        vehicle_id: vehicle.id, location_id: location.id,
      },
    })
    expect([403, 404]).toContain(foreignPreflight.status())
  } finally {
    await otherContext.close()
  }
})
))
  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  const studentEditor = page.getByRole('dialog')
  await studentEditor.getByLabel('Kursant nie posiada numeru PESEL').check()
  await studentEditor.getByLabel('Data urodzenia *').fill('1990-05-10')
  const studentUpdatedResponse = responseFor(page, '/api/v1/students/' + studentId, 'PATCH')
  await studentEditor.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await studentUpdatedResponse).status()).toBe(200)
  const formalStudent = await getJson(page, '/api/v1/students/' + studentId)
  expect(formalStudent).toMatchObject({ no_pesel: true, birth_date: '1990-05-10' })

  // Re-enter CRM after the identity update. The persisted conversion category
  // must still restore the explicit course-form handoff.
  await page.goto('/sprzedaz')
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria Golden Path' }).click()
  const courseHandoff = page.getByRole('link', { name: 'Przejdź do formularza kursu' })
  await expect(courseHandoff).toHaveAttribute('href', '/kursanci/' + studentId + '?create_course=1&driving_category_code=B')
  await courseHandoff.click()
  const courseDialog = page.getByRole('dialog')
  await expect(courseDialog.getByLabel('Kategoria *')).toHaveValue('B')
  await courseDialog.getByLabel('Rodzaj *').selectOption('basic')
  await courseDialog.getByLabel(/^PKK \*/).fill('GOLDEN-PATH-PKK-2030-9157')
  await courseDialog.getByLabel('Data i godzina rozpoczęcia *').fill(todayDate + 'T00:00')
  await courseDialog.getByLabel(/^Godzin teorii/).fill('30')
  await courseDialog.getByLabel(/^Godzin praktyki/).fill('30')
  await courseDialog.getByLabel('Instruktor *').selectOption(instructor.id)
  await courseDialog.getByLabel('Lokalizacja').selectOption(location.id)
  const coursePath = '/api/v1/students/' + studentId + '/course-enrollments'
  const courseCreated = responseFor(page, coursePath, 'POST')
  await courseDialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseResponse = await courseCreated
  expect(courseResponse.status()).toBe(201)
  expect(courseResponse.request().headers()['idempotency-key']).toBeTruthy()
  const course = await courseResponse.json()
  expect(course).toMatchObject({
    student_id: studentId, training_type: 'basic', driving_category_code: 'B',
    lead_instructor_id: instructor.id, location_id: location.id,
    declared_theory_minutes: 1350, declared_practical_minutes: 1800,
  })
  expect(course.completed_at ?? null).toBeNull()
  expect(course.interrupted_at ?? null).toBeNull()
  expect(course.cancelled_at ?? null).toBeNull()
  expect(JSON.stringify(course)).not.toContain('GOLDEN-PATH-PKK-2030-9157')
  await expect(page.locator('.course-row')).toHaveCount(1)
  const persistedCourses = await getJson(page, coursePath)
  expect(persistedCourses).toHaveLength(1)
  expect(persistedCourses[0]).toMatchObject({ id: course.id, student_id: studentId, location_id: location.id })
  const persistedCourse = await getJson(page, '/api/v1/course-enrollments/' + course.id)
  expect(persistedCourse).toMatchObject({
    id: course.id, student_id: studentId,
  })
  expect(persistedCourse.completed_at ?? null).toBeNull()
  expect(persistedCourse.interrupted_at ?? null).toBeNull()
  expect(persistedCourse.cancelled_at ?? null).toBeNull()

  // A forged/missing course preflight is denied by the real API and cannot
  // create a lesson. This is separate from the planner's disabled no-course UI.
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const invalidPreflight = await page.request.post('/api/v1/calendar/driving-schedule-proposals/preview', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    data: {
      course_enrollment_id: randomUUID(), instructor_id: instructor.id,
      from: targetDate, to: targetDate,
      duration_minutes: 60, step_minutes: 60,
      vehicle_id: vehicle.id, location_id: location.id,
    },
  })
  expect([403, 404, 422]).toContain(invalidPreflight.status())
  expect((await getJson(page, coursePath)).map(item => item.id)).toEqual([course.id])
  expect((await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')).some(item => item.student_id === studentId)).toBe(false)

  // Return through the CRM-generated planner URL. The query-selected student
  // survives both navigation and a full refresh, and its sole active course
  // is restored from PostgreSQL rather than browser-only state.
  await page.goto('/sprzedaz')
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria Golden Path' }).click()
  await page.getByRole('link', { name: 'Zaplanuj jazdy' }).click()
  await expect(page).toHaveURL(new RegExp('/kalendarz\\?student=' + studentId + '#driving-schedule-proposals'))
  await expect(planner.getByLabel('Kursant')).toHaveValue(studentId)
  await expect(planner.getByLabel('Aktywny kurs')).toHaveValue(course.id)
  await page.reload()
  const refreshedPlanner = page.getByTestId('driving-schedule-proposals')
  await expect(refreshedPlanner.getByLabel('Kursant')).toHaveValue(studentId)
  await expect(refreshedPlanner.getByLabel('Aktywny kurs')).toHaveValue(course.id)

  // Publish a real weekly instructor template, then preview only one future day.
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  await template.getByLabel('Instruktor grafiku').selectOption(instructor.id)
  await template.getByRole('button', { name: 'Dodaj przedział' }).click()
  const interval = template.getByTestId('weekly-interval')
  await interval.getByLabel('Dzień tygodnia').selectOption(String(targetWeekday))
  await interval.getByLabel('Od', { exact: true }).fill('09:00')
  await interval.getByLabel('Do', { exact: true }).fill('11:00')
  const templateSaved = responseFor(page, '/api/v1/instructors/' + instructor.id + '/weekly-template', 'PUT')
  await template.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await templateSaved).status()).toBe(200)

  const eventBounds = await page.evaluate(date => {
    const start = new Date(date + 'T00:00:00')
    const end = new Date(date + 'T23:59:59.999')
    return { from: start.toISOString(), to: end.toISOString() }
  }, targetDate)
  const eventsPath = '/api/v1/calendar/events?from=' + encodeURIComponent(eventBounds.from)
    + '&to=' + encodeURIComponent(eventBounds.to) + '&event_type[]=driving_lesson'
  const beforePreview = await getJson(page, eventsPath)
  expect(beforePreview.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(0)
  const queuePath = '/api/v1/sales/student-attention-queue?page=1&per_page=50&kind=all'
  const queueBefore = await getJson(page, queuePath)
  expect(queueBefore.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: true, upcoming_practical_count: 0,
    }),
  ]))

  const previewPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/preview', 'POST')
  await refreshedPlanner.getByLabel('Od dnia').fill(targetDate)
  await refreshedPlanner.getByLabel('Do dnia').fill(targetDate)
  await refreshedPlanner.getByLabel('Czas jazdy (min)').fill('60')
  await refreshedPlanner.getByLabel('Krok propozycji (min)').fill('60')
  await refreshedPlanner.getByLabel('Pojazd (opcjonalnie)').selectOption(vehicle.id)
  await refreshedPlanner.getByLabel('Lokalizacja (opcjonalnie)').selectOption(location.id)
  await refreshedPlanner.getByTestId('proposal-instructor-select').selectOption(instructor.id)
  await refreshedPlanner.getByRole('button', { name: 'Generuj podgląd propozycji' }).click()
  const previewResponse = await previewPending
  expect(previewResponse.status()).toBe(200)
  const preview = await previewResponse.json()
  expect(preview.available_count).toBeGreaterThan(0)
  expect(preview.candidates.some(item => item.available)).toBe(true)
  await expect(refreshedPlanner).toContainText('To wyłącznie podgląd. Nie tworzy jazd, terminów dostępności ani rezerwacji.')
  const afterPreview = await getJson(page, eventsPath)
  expect(afterPreview.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(0)
  const queueAfterPreview = await getJson(page, queuePath)
  expect(queueAfterPreview.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: true, upcoming_practical_count: 0,
    }),
  ]))

  const candidateCheckboxes = refreshedPlanner.locator('.candidate-list input[type="checkbox"]')
  const candidateCount = await candidateCheckboxes.count()
  expect(candidateCount).toBeGreaterThan(0)
  let kept = false
  for (let index = 0; index < candidateCount; index++) {
    const checkbox = candidateCheckboxes.nth(index)
    const row = refreshedPlanner.locator('.candidate-list li').nth(index)
    const available = await row.getByText('Wolny według aktualnych danych', { exact: true }).count()
    if (!kept && available > 0) {
      if (!(await checkbox.isChecked())) await checkbox.check()
      kept = true
    } else if (await checkbox.isChecked()) {
      await checkbox.uncheck()
    }
  }
  expect(kept).toBe(true)
  await expect(candidateCheckboxes).toHaveCount(candidateCount)
  await expect(refreshedPlanner.getByRole('button', { name: 'Akceptuj i zapisz wybrane' })).toBeEnabled()
  const acceptedPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
  await refreshedPlanner.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
  const acceptedResponse = await acceptedPending
  expect(acceptedResponse.status()).toBe(201)
  expect(acceptedResponse.request().headers()['idempotency-key']).toBeTruthy()
  const accepted = await acceptedResponse.json()
  expect(accepted.created_count).toBe(1)
  expect(accepted.created).toHaveLength(1)
  await expect(refreshedPlanner.getByRole('status')).toContainText('Biuro zapisało 1 jazd')

  const afterEvents = await getJson(page, eventsPath)
  const firstLesson = afterEvents.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)
  expect(firstLesson).toHaveLength(1)
  expect(firstLesson[0]).toMatchObject({
    event_type: 'driving_lesson', source_kind: 'training_session',
    course_enrollment_id: course.id, student_id: studentId,
    instructor_id: instructor.id, vehicle_id: vehicle.id, location_id: location.id,
    status: 'planned', version: 1,
  })
  expect(Date.parse(firstLesson[0].ends_at) - Date.parse(firstLesson[0].starts_at)).toBe(60 * 60 * 1000)
  const persistedSessions = await getJson(page, '/api/v1/course-enrollments/' + course.id + '/training-sessions')
  expect(persistedSessions).toEqual(expect.arrayContaining([
    expect.objectContaining({
      id: firstLesson[0].source_id, course_enrollment_id: course.id,
      session_type: 'practical', status: 'planned',
    }),
  ]))

  const queueAfterSave = await getJson(page, queuePath)
  expect(queueAfterSave.data).toEqual(expect.arrayContaining([
    expect.objectContaining({
      student_id: studentId, course_id: course.id,
      no_upcoming_practical_lesson: false, upcoming_practical_count: 1,
    }),
  ]))
  await page.reload()
  const rereadEvents = await getJson(page, eventsPath)
  expect(rereadEvents.filter(item => item.student_id === studentId && item.course_enrollment_id === course.id)).toHaveLength(1)
  const rereadQueue = await getJson(page, queuePath)
  expect(rereadQueue.data.filter(item => item.student_id === studentId && item.course_id === course.id)).toHaveLength(1)

  // A second OSK has neither CRM nor student/course/calendar grants. It cannot
  // read this tenant's records or preflight a foreign course.
  const otherContext = await browser.newContext({ baseURL: 'http://127.0.0.1:8123', locale: 'pl-PL', timezoneId: 'Europe/Warsaw' })
  try {
    const otherPage = await otherContext.newPage()
    await createTenantOwner(otherPage)
    expect((await otherPage.request.get('/api/v1/sales/leads')).status()).toBe(403)
    expect([403, 404]).toContain((await otherPage.request.get('/api/v1/students/' + studentId)).status())
    expect([403, 404]).toContain((await otherPage.request.get('/api/v1/course-enrollments/' + course.id)).status())
    const otherCsrf = await otherPage.locator('meta[name="csrf-token"]').getAttribute('content')
    const foreignPreflight = await otherPage.request.post('/api/v1/calendar/driving-schedule-proposals/preview', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': otherCsrf },
      data: {
        course_enrollment_id: course.id, instructor_id: instructor.id,
        from: targetDate, to: targetDate,
        duration_minutes: 60, step_minutes: 60,
        vehicle_id: vehicle.id, location_id: location.id,
      },
    })
    expect([403, 404]).toContain(foreignPreflight.status())
  } finally {
    await otherContext.close()
  }
})
