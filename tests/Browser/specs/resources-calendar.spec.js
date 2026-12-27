import { expect, test } from '@playwright/test'
import { createHash, randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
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

async function createLocation(page, name = 'Filia Browser') {
  await page.goto('/lokalizacje')
  await page.getByRole('button', { name: 'Dodaj lokalizację' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj *').selectOption('branch')
  await dialog.getByLabel('Nazwa *').fill(name)
  await dialog.getByLabel('Ulica i numer *').fill(name === 'Filia Browser' ? 'Testowa 7' : 'Testowa 9')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  const { data } = await submitResource(page, '/api/v1/locations')
  expect(data).toMatchObject({ name, type_code: 'branch', street_and_number: name === 'Filia Browser' ? 'Testowa 7' : 'Testowa 9', postal_code: '00-001', city_name: 'Warszawa' })
  await expect(page.getByRole('row').filter({ hasText: name })).toContainText(name === 'Filia Browser' ? 'Testowa 7' : 'Testowa 9')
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

async function createVehicle(page, location, registration = 'WZ 12345', additionalLocations = []) {
  await page.goto('/pojazdy')
  await page.getByRole('button', { name: 'Dodaj pojazd' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nr rejestracyjny *').fill(registration)
  await dialog.getByLabel('Marka *').fill('Toyota')
  await dialog.getByLabel('Model *').fill('Yaris')
  await dialog.getByLabel('Rok produkcji').fill('2024')
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  for (const additionalLocation of additionalLocations) {
    await dialog.getByRole('checkbox', { name: additionalLocation.name, exact: true }).check()
  }
  const { data } = await submitResource(page, '/api/v1/vehicles')
  expect(data).toMatchObject({ make: 'Toyota', model: 'Yaris', production_year: 2024, category_ids: [categoryId] })
  expect([...data.location_ids].sort()).toEqual([location.id, ...additionalLocations.map(item => item.id)].sort())
  await expect(page.getByRole('row').filter({ hasText: 'Toyota Yaris' }).first()).toBeVisible()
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

const browserTestRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')

function grantGroupAttendance(email) {
  const fixture = resolve(browserTestRoot, 'group-attendance-fixture.php')
  const result = execFileSync('php', [fixture, email], { cwd: browserTestRoot, encoding: 'utf8' })
  expect(result.trim()).toBe('BROWSER_GROUP_ATTENDANCE_GRANTS=PASS')
}

function grantWorktime(email) {
  const fixture = resolve(browserTestRoot, 'worktime-fixture.php')
  const result = execFileSync('php', [fixture, email], { cwd: browserTestRoot, encoding: 'utf8' })
  expect(result.trim()).toBe('BROWSER_WORKTIME_FIXTURE=PASS')
}

function grantResourceUtilization(email) {
  const fixture = resolve(browserTestRoot, 'resource-utilization-fixture.php')
  const result = execFileSync('php', [fixture, email], { cwd: browserTestRoot, encoding: 'utf8' })
  expect(result.trim()).toBe('BROWSER_RESOURCE_UTILIZATION_FIXTURE=PASS')
}

async function calendarFixture(page, name, secondStudent = false, fixedTime = '2026-09-15T08:00:00+02:00') {
  const email = await registerOwner(page, name)
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, name)
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'Kalendarzowa')
  const other = secondStudent ? await createStudentCourse(page, instructor, 'Kolizyjna') : null
  // Fix only the browser clock, so the calendar month/date and DST assertions are reproducible.
  await page.clock.setFixedTime(new Date(fixedTime))
  const pending = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await pending).status()).toBe(200)
  return { location, instructor, vehicle, ...student, other, email, day: fixedTime.slice(0, 10) }
}

async function fillLesson(page, fixture, name, time = '10:00', studentId = fixture.studentId) {
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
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

async function createLesson(page, fixture, name, time = '10:00', studentId = fixture.studentId, assertVisible = true) {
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
  if (assertVisible) {
    await expect(page.locator('.calendar-chip').filter({ hasText: name })).toHaveCount(1)
  }
  return lesson
}

async function dragLessonToTarget(source, targetDay) {
  const page = source.page()
  // Weekly resource cards expose their visible action button as the actual
  // draggable surface. Prefer that handle over any legacy draggable ancestor:
  // Chromium starts native HTML drag from the hit-tested element, and a
  // draggable article behind a nested button is not a reliable gesture source.
  const weeklyActionHandle = source.locator('button.weekly-dispatch-lesson-open')
  let draggableSource
  if (await weeklyActionHandle.count() > 0 && await weeklyActionHandle.getAttribute('draggable') === 'true') {
    draggableSource = weeklyActionHandle
    expect(await source.evaluate((container, handle) => container.contains(handle), await draggableSource.elementHandle())).toBe(true)
  } else if (await source.getAttribute('draggable') === 'true') {
    draggableSource = source
  } else {
    draggableSource = source.locator('[draggable="true"]')
  }
  await expect(draggableSource).toHaveAttribute('draggable', 'true')

  // Keep both endpoints visible before mouse-down. Scrolling during a native
  // HTML drag can cancel Chromium's drag session or move the drop surface.
  await page.setViewportSize({ width: 2560, height: 2400 })
  await draggableSource.evaluate(element => element.scrollIntoView({
    block: 'center',
    inline: 'center',
    behavior: 'instant',
  }))
  await targetDay.evaluate(element => element.scrollIntoView({
    block: 'center',
    inline: 'center',
    behavior: 'instant',
  }))
  await page.evaluate(() => new Promise(resolve => {
    requestAnimationFrame(() => requestAnimationFrame(resolve))
  }))

  const sourceBounds = await draggableSource.boundingBox()
  const targetBounds = await targetDay.boundingBox()
  expect(sourceBounds).not.toBeNull()
  expect(targetBounds).not.toBeNull()
  if (!sourceBounds || !targetBounds) throw new Error('Nie można ustalić geometrii przeciągania jazdy.')

  const viewport = await page.evaluate(() => ({ width: window.innerWidth, height: window.innerHeight }))
  const fullyVisible = bounds => bounds.x >= 0
    && bounds.y >= 0
    && bounds.x + bounds.width <= viewport.width
    && bounds.y + bounds.height <= viewport.height
  if (!fullyVisible(sourceBounds) || !fullyVisible(targetBounds)) {
    throw new Error('Źródło i cel przeciągania muszą być jednocześnie widoczne przed rozpoczęciem gestu.')
  }

  // Start on the actual native action handle. The unassigned queue exposes
  // a dedicated draggable button; resource-week containers resolve to their
  // nested action button above. Probe both endpoints against that exact handle
  // so a nearby edit control or overlapping card cannot become the drag source.
  const sourceProbe = await draggableSource.evaluate(element => {
    if (!(element instanceof HTMLElement) || element.getAttribute('draggable') !== 'true') return null
    const bounds = element.getBoundingClientRect()
    // Pick both ends of a short threshold-crossing movement inside the
    // draggable surface. Starting on text and then moving a fixed 24px can
    // leave narrow lesson buttons before Chromium dispatches dragstart.
    const centerX = bounds.left + bounds.width / 2
    const centerY = bounds.top + bounds.height / 2
    // Prefer the draggable element's own padding/border surface, not nested
    // text descendants. Chromium can treat a press on nested button text as a
    // text-selection gesture instead of initiating the draggable ancestor.
    // The top/bottom padding gives a stable, hit-tested path wholly on the
    // native handle while crossing the drag threshold without leaving it.
    const edgeInset = 2
    const edgeStart = Math.max(8, Math.min(16, bounds.width * 0.1))
    const edgeTravel = 24
    const edgeCandidates = [
      { start: [bounds.left + edgeStart, bounds.top + edgeInset], move: [bounds.left + edgeStart + edgeTravel, bounds.top + edgeInset] },
      { start: [bounds.right - edgeStart, bounds.top + edgeInset], move: [bounds.right - edgeStart - edgeTravel, bounds.top + edgeInset] },
      { start: [bounds.left + edgeStart, bounds.bottom - edgeInset], move: [bounds.left + edgeStart + edgeTravel, bounds.bottom - edgeInset] },
      { start: [bounds.right - edgeStart, bounds.bottom - edgeInset], move: [bounds.right - edgeStart - edgeTravel, bounds.bottom - edgeInset] },
    ]
    const interiorCandidates = [
      { start: [centerX - 10, centerY], move: [centerX + 10, centerY] },
      { start: [centerX + 10, centerY], move: [centerX - 10, centerY] },
      { start: [centerX, centerY - 10], move: [centerX, centerY + 10] },
      { start: [centerX, centerY + 10], move: [centerX, centerY - 10] },
    ]
    for (const candidate of edgeCandidates) {
      const point = { x: candidate.start[0], y: candidate.start[1] }
      const dragPoint = { x: candidate.move[0], y: candidate.move[1] }
      if (Math.hypot(dragPoint.x - point.x, dragPoint.y - point.y) < 8) continue
      const hit = document.elementFromPoint(point.x, point.y)
      const destinationHit = document.elementFromPoint(dragPoint.x, dragPoint.y)
      if (hit !== element || destinationHit !== element) continue
      return { point, dragPoint, containsHit: true }
    }
    // Retain a contained interior path for draggable surfaces without exposed
    // padding, but never start on a different nested interactive control.
    for (const candidate of interiorCandidates) {
      const point = { x: candidate.start[0], y: candidate.start[1] }
      const dragPoint = { x: candidate.move[0], y: candidate.move[1] }
      const hit = document.elementFromPoint(point.x, point.y)
      const destinationHit = document.elementFromPoint(dragPoint.x, dragPoint.y)
      if (!hit || !element.contains(hit) || !destinationHit || !element.contains(destinationHit)) continue
      const interactive = hit.closest('button, a, input, select, textarea, [role="button"], [role="link"]')
      if (interactive && interactive !== element) continue
      return { point, dragPoint, containsHit: true }
    }
    return null
  })
  expect(sourceProbe, 'native drag must expose an in-bounds threshold path on the actual draggable lesson surface').not.toBeNull()
  if (!sourceProbe) throw new Error('Nie znaleziono wewnętrznej ścieżki rozpoczęcia przeciągania karty jazdy.')
  const sourcePoint = sourceProbe.point
  const dragThresholdPoint = sourceProbe.dragPoint
  expect(sourceProbe.containsHit, 'native drag must begin on the actual draggable lesson surface').toBe(true)

  // Select a real hit-tested point inside the requested drop boundary. A
  // fixed heading/center coordinate is not portable across day cells,
  // resource rows and published availability windows: some contain quick
  // actions while others have only a narrow drop surface. Probe the interior
  // and reject nested interactive controls without weakening the native drop
  // lifecycle assertion below.
  // Resolve the point and both hit-test invariants in one browser task.
  // Separate evaluate() calls create a time-of-check/time-of-use gap: Vue can
  // patch the dispatch row between them after a confirmed lesson reassignment,
  // making elementFromPoint() observe a different control at the same point.
  const targetProbe = await targetDay.evaluate(element => {
    const bounds = element.getBoundingClientRect()
    const fractions = [0.2, 0.35, 0.5, 0.65, 0.8]
    const interactiveSelector = 'button, a, input, select, textarea, [role="button"], [role="link"]'

    for (const yFraction of fractions) {
      for (const xFraction of fractions) {
        const point = {
          x: bounds.left + bounds.width * xFraction,
          y: bounds.top + bounds.height * yFraction,
        }
        const hit = document.elementFromPoint(point.x, point.y)
        const insideBoundary = Boolean(hit && (hit === element || element.contains(hit)))
        if (!insideBoundary) continue

        const interactive = hit.closest(interactiveSelector)
        // If the requested drop boundary is itself a native control, it is
        // still the intended target. Descendant controls remain excluded.
        const overlapsInteractiveChild = Boolean(interactive && interactive !== element)
        const availabilityChild = hit.closest('.weekly-dispatch-availability-drop-target')
        const overlapsUnrequestedAvailability = Boolean(
          availabilityChild && availabilityChild !== element
          && !element.matches('.weekly-dispatch-availability-drop-target'),
        )
        if (overlapsInteractiveChild || overlapsUnrequestedAvailability) continue

        return { ...point, insideBoundary, overlapsInteractiveChild, overlapsUnrequestedAvailability }
      }
    }

    return null
  })
  expect(targetProbe, 'native drop target must expose a hit-testable non-interactive point inside its boundary').not.toBeNull()
  if (!targetProbe) throw new Error('Nie znaleziono bezpiecznego punktu upuszczenia wewnątrz celu.')
  const targetPoint = { x: targetProbe.x, y: targetProbe.y }
  expect(targetProbe.insideBoundary, 'native drop point must remain inside the requested day/availability target').toBe(true)
  expect(targetProbe.overlapsInteractiveChild, 'native drop point must not overlap an interactive child control').toBe(false)

  // Record the real browser lifecycle. A missing dragstart is a source/gesture
  // failure; a missing drop is a target/gesture failure, not a reason to weaken
  // the ordered native-event assertion.
  await draggableSource.evaluate(element => {
    window.__oskExpectedDragSource = element
  })
  await page.evaluate(() => {
    window.__oskDragLifecycle = []
    window.__oskDragLifecycleListener = event => {
      window.__oskDragLifecycle.push({
        type: event.type,
        target: event.target instanceof Element ? event.target.className.toString() : event.target?.nodeName,
        source: event.type === 'dragstart'
          && (event.target === window.__oskExpectedDragSource
            || window.__oskExpectedDragSource instanceof Element
              && window.__oskExpectedDragSource.contains(event.target)),
        phase: event.eventPhase,
      })
    }
    for (const type of ['dragstart', 'dragenter', 'dragover', 'drop', 'dragend']) {
      document.addEventListener(type, window.__oskDragLifecycleListener, true)
    }
  })

  await page.mouse.move(sourcePoint.x, sourcePoint.y)
  await page.mouse.down()
  try {
    // Cross Chromium's native drag threshold with a sequence of real
    // pointer movements while remaining on the draggable element. A single
    // large mousemove can be coalesced by Chromium before its native HTML
    // drag controller starts; incremental movement reliably crosses the
    // threshold and dispatches dragstart on the source element.
    // Only after dragstart is observed do we traverse to the drop target.
    await page.mouse.move(dragThresholdPoint.x, dragThresholdPoint.y, { steps: 4 })
    const dragStartedFromHandle = await page.evaluate(() => window.__oskDragLifecycle.some(event => event.type === 'dragstart' && event.source))
    expect(dragStartedFromHandle, 'native Chromium drag must start from the actual draggable lesson surface before traversing to the target').toBe(true)
    await page.mouse.move(targetPoint.x, targetPoint.y, { steps: 20 })
  } finally {
    await page.mouse.up()
  }

  const lifecycle = await page.evaluate(() => {
    for (const type of ['dragstart', 'dragenter', 'dragover', 'drop', 'dragend']) {
      document.removeEventListener(type, window.__oskDragLifecycleListener, true)
    }
    delete window.__oskExpectedDragSource
    return window.__oskDragLifecycle
  })
  const eventTypes = lifecycle.map(event => event.type)
  let previousIndex = -1
  for (const requiredType of ['dragstart', 'dragenter', 'dragover', 'drop', 'dragend']) {
    const currentIndex = eventTypes.findIndex((type, index) => index > previousIndex && type === requiredType)
    expect(currentIndex, 'native Chromium drag lifecycle must include ordered '+requiredType).toBeGreaterThan(previousIndex)
    previousIndex = currentIndex
  }
  return lifecycle
}

test('calendar exposes an accessible legend for event type colors', async ({ page }) => {
  await calendarFixture(page, 'calendar-event-color-legend')
  const legend = page.getByTestId('calendar-event-legend')
  await expect(legend).toBeVisible()
  await expect(legend).toContainText('Wydarzenie ogólne')
  await expect(legend).toContainText('Jazda praktyczna')
  await expect(legend).toContainText('Sesja teorii indywidualnej')
  await expect(legend).toContainText('Sesja teorii grupowej')
  await expect(legend).toContainText('Ważna data')
  await expect(legend.locator('.filter-dot.general')).toHaveCount(1)
  await expect(legend.locator('.filter-dot.drive')).toHaveCount(1)
  await expect(legend.locator('.filter-dot.theory')).toHaveCount(2)
  await expect(legend.locator('.filter-dot.important')).toHaveCount(1)
  await expect(legend).toContainText('Kolor określa rodzaj wpisu, nie jego status')
})

test('calendar jumps directly to a selected date and keeps it in the shareable URL', async ({ page }) => {
  await calendarFixture(page, 'calendar-direct-date-navigation')
  const dateInput = page.getByTestId('calendar-date-jump')
  await dateInput.fill('2027-03-28')
  await page.getByTestId('calendar-date-jump-submit').click()
  await expect(dateInput).toHaveValue('2027-03-28')
  await expect(page.locator('#calendar-results-heading')).toHaveText('marzec 2027')
  await expect.poll(() => new URL(page.url()).searchParams.get('date')).toBe('2027-03-28')
  await page.getByRole('button', { name: 'Następny okres' }).click()
  await expect.poll(() => new URL(page.url()).searchParams.get('date')).not.toBe('2027-03-28')
  await expect(dateInput).not.toHaveValue('2027-03-28')
})

test('calendar creates a complete weekly series of practical driving lessons from the real UI', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-recurring-series')
  await page.getByTestId('open-recurring-series').click()
  const dialog = page.getByRole('dialog', { name: 'Cykliczne jazdy kursanta' })
  const studentSelect = dialog.getByTestId('recurring-series-student')
  const courseSelect = dialog.getByLabel('Kurs', { exact: true })
  await expect(studentSelect).toHaveCount(1)
  const studentOption = studentSelect.locator('option').nth(1)
  await expect(studentOption).toHaveAttribute('value', fixture.studentId)
  await expect(studentOption).toHaveText('Maria Kalendarzowa')
  const coursesLoaded = responseFor(page, `/api/v1/students/${fixture.studentId}/course-enrollments`)
  await studentSelect.selectOption(fixture.studentId)
  await expect(studentSelect).toHaveValue(fixture.studentId)
  const coursesResponse = await coursesLoaded
  expect(coursesResponse.status()).toBe(200)
  await expect(courseSelect).toBeEnabled()
  await expect(courseSelect.locator('option')).toHaveCount(2)
  await expect(courseSelect).toHaveValue(fixture.courseId)
  await expect(courseSelect.locator('option').nth(1)).toHaveValue(fixture.courseId)
  await dialog.getByLabel('Instruktor').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Data pierwszej jazdy').fill('2026-09-15')
  await expect(dialog.getByRole('checkbox', { name: 'Wt' })).toBeChecked()
  await dialog.getByLabel('Godzina rozpoczęcia').fill('10:00')
  await dialog.getByLabel('Czas trwania (min)').fill('60')
  await dialog.getByLabel('Liczba tygodni').fill('3')
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)
  const preflightResponses = []
  page.on('response', response => {
    if (response.url().includes('/api/v1/calendar/driving-lessons/preflight') && response.request().method() === 'POST') preflightResponses.push(response)
  })
  await dialog.getByRole('button', { name: 'Sprawdź terminy' }).click()
  const preview = dialog.getByTestId('recurring-series-preview')
  await expect(preview).toContainText('3/3 dostępnych')
  await expect(preview).toContainText('2026-09-15')
  await expect(preview).toContainText('2026-09-22')
  await expect(preview).toContainText('2026-09-29')
  await expect.poll(() => preflightResponses.length).toBe(3)
  expect((await Promise.all(preflightResponses.map(response => response.json()))).every(result => result.available)).toBeTruthy()
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/series', 'POST')
  await dialog.getByRole('button', { name: 'Utwórz całą serię' }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.weeks).toBe(3)
  expect(body.created).toHaveLength(3)
  expect(body.created.map(item => new Date(item.starts_at).toISOString())).toEqual([
    '2026-09-15T08:00:00.000Z',
    '2026-09-22T08:00:00.000Z',
    '2026-09-29T08:00:00.000Z',
  ])
  expect(body.created).toEqual(expect.arrayContaining([
    expect.objectContaining({
      session_type: 'practical',
      course_enrollment_id: fixture.courseId,
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
    }),
  ]))
  expect(body.created.every(item => item.session_type === 'practical'
    && item.course_enrollment_id === fixture.courseId
    && item.instructor_id === fixture.instructor.id
    && item.vehicle_id === fixture.vehicle.id
    && item.location_id === fixture.location.id)).toBeTruthy()
  await expect(dialog).toHaveCount(0)
  const calendarRange = new URLSearchParams({ from: '2026-09-01T00:00:00+02:00', to: '2026-10-01T00:00:00+02:00', 'event_type[]': 'driving_lesson' })
  const calendar = await getJson(page, '/api/v1/calendar/events?' + calendarRange.toString())
  const projectedSeries = calendar.filter(item => body.created.some(created => created.id === item.source_id))
  expect(projectedSeries).toHaveLength(3)
  expect(new Set(projectedSeries.map(item => item.source_id)).size).toBe(3)
})


test('office manages a mixed recurring driving series through preview, explicit reschedule and reasoned cancellation', async ({ page }) => {
  const fixture = await calendarFixture(page, 'recurring-series-office-lifecycle')
  const created = await dashboardMutation(page, '/api/v1/calendar/driving-lessons/series', {
    course_enrollment_id: fixture.courseId,
    starts_at: '2027-01-08T10:00:00+01:00',
    ends_at: '2027-01-08T11:00:00+01:00',
    weeks: 2,
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
    display_name: 'Seria do zarządzania',
  })
  expect(created.series_id).toBeTruthy()
  expect(created.created).toHaveLength(2)
  const historical = created.created[0]
  const future = created.created[1]
  await dashboardMutation(page, '/api/v1/training-sessions/' + historical.id + '/cancel', { reason: 'Termin historyczny anulowany przed zmianą serii' })

  await page.getByTestId('open-recurring-series-manager').click()
  const manager = page.getByTestId('recurring-series-manager')
  await expect(manager).toBeVisible()
  const picker = manager.getByLabel('Wybierz serię')
  await expect(picker.locator('option')).toHaveCount(2)
  await picker.selectOption(created.series_id)
  const historicalRow = manager.getByTestId('series-manager-occurrence-' + historical.id)
  const futureRow = manager.getByTestId('series-manager-occurrence-' + future.id)
  await expect(historicalRow).toContainText('cancelled')
  await expect(historicalRow.getByRole('checkbox')).toBeDisabled()
  await expect(futureRow.getByRole('checkbox')).toBeEnabled()

  let mutationRequests = 0
  page.on('request', request => {
    if (request.method() === 'POST' && /\/calendar\/driving-lesson-series\/[^/]+\/(changes|cancellations)$/.test(new URL(request.url()).pathname)) mutationRequests++
  })
  await futureRow.getByRole('checkbox').check()
  const startInput = futureRow.locator('input[type="datetime-local"]').nth(0)
  const endInput = futureRow.locator('input[type="datetime-local"]').nth(1)
  await expect(startInput).toHaveValue('2027-01-15T10:00')
  await startInput.fill('2027-01-15T11:00')
  await endInput.fill('2027-01-15T12:00')
  const previewResponse = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname.endsWith('/changes/preview'))
  await manager.getByRole('button', { name: 'Sprawdź wybrane terminy' }).click()
  expect((await previewResponse).status()).toBe(200)
  await expect(manager.getByTestId('recurring-series-change-preview')).toContainText('1 możliwych')
  await expect(manager.getByTestId('recurring-series-change-preview')).toContainText('2027-01-15 10:00')
  await expect(manager.getByTestId('recurring-series-change-preview')).toContainText('2027-01-15 11:00')
  await expect(manager.getByTestId('confirm-recurring-series-change')).toBeEnabled()
  expect(mutationRequests).toBe(0)

  const rescheduleResponse = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname.endsWith('/changes'))
  await manager.getByTestId('confirm-recurring-series-change').click()
  expect((await rescheduleResponse).status()).toBe(200)
  await expect(manager.getByTestId('recurring-series-change-results')).toContainText('planned')
  await expect(manager.getByTestId('recurring-series-change-results')).toContainText('v2')
  expect(mutationRequests).toBe(1)

  await manager.getByLabel('Operacja').selectOption('cancel')
  await futureRow.getByRole('checkbox').check()
  await manager.getByLabel('Powód anulowania').fill('Zmiana planu instruktora')
  const cancelPreview = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname.endsWith('/changes/preview'))
  await manager.getByRole('button', { name: 'Sprawdź wybrane terminy' }).click()
  expect((await cancelPreview).status()).toBe(200)
  await expect(manager.getByTestId('recurring-series-change-preview')).toContainText('planned → cancelled')
  await expect(manager.getByTestId('recurring-series-change-preview')).toContainText('Zmiana planu instruktora')
  await expect(manager.getByTestId('confirm-recurring-series-change')).toBeEnabled()
  const cancelResponse = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname.endsWith('/cancellations'))
  await manager.getByTestId('confirm-recurring-series-change').click()
  expect((await cancelResponse).status()).toBe(200)
  await expect(manager.getByTestId('recurring-series-change-results')).toContainText('cancelled')
  await expect(manager.getByTestId('series-manager-occurrence-' + future.id).getByRole('checkbox')).toBeDisabled()
  const calendar = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  const seriesEvents = calendar.filter(item => item.recurring_series_id === created.series_id)
  expect(seriesEvents).toHaveLength(2)
  expect(seriesEvents.find(item => item.source_id === historical.id)?.status).toBe('cancelled')
  expect(seriesEvents.find(item => item.source_id === future.id)?.status).toBe('cancelled')
  expect(mutationRequests).toBe(2)
})

// Real form regression for the demo report: 3 December, 16:00–17:00.
test('dashboard demo regression: form events and formal lesson on the third at 16:00 survive reload and Today once', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'dashboard-demo-december')
  const organizationSettings = await getJson(page, '/api/v1/organization/settings')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const timezoneUpdate = await page.request.patch('/api/v1/organization', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken,
      'If-Match': '"v' + organizationSettings.version + '"',
      'Idempotency-Key': randomUUID(),
    },
    data: { timezone: 'Europe/Warsaw' },
  })
  expect(timezoneUpdate.status()).toBe(200)
  expect((await timezoneUpdate.json()).timezone).toBe('Europe/Warsaw')
  const calendarContext = await getJson(page, '/api/v1/calendar/context')
  expect(calendarContext.timezone).toBe('Europe/Warsaw')
  const before = await getJson(page, '/api/v1/dashboard')
  // Keep the third day of the server's current month for reproducible future reruns.
  // In December 2026 this reproduces the reported date exactly.
  const day = before.calendar.period_start.slice(0, 7) + '-03'
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'dashboard-demo-december')
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'DemoGrudniowa')
  await page.clock.setFixedTime(new Date(day + 'T12:00:00Z'))
  const calendarContextResponse = responseFor(page, '/api/v1/calendar/context')
  await page.goto('/kalendarz')
  expect((await calendarContextResponse).status()).toBe(200)
  expect(await calendarContextResponse.then(response => response.json())).toMatchObject({ timezone: 'Europe/Warsaw' })
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('general_event')
  await dialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Wydarzenie demo')
  await dialog.getByLabel('Data rozpoczęcia *').fill(day)
  await dialog.getByLabel('Godzina *').fill('15:00')
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  const { data: general } = await submitResource(page, '/api/v1/calendar/events')
  expect(general).toMatchObject({ name: 'Wydarzenie demo', event_type: 'general_event', status: 'scheduled' })
  await expect(page.locator('.calendar-chip').filter({ hasText: general.name })).toHaveCount(1)

  const lesson = await createLesson(page, { location, instructor, vehicle, ...student, day }, 'Jazda demo', '16:00')
  expect(lesson.course_enrollment_id).toBe(student.courseId)
  const localTime = value => new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
  }).format(new Date(value))
  expect(localTime(general.starts_at)).toBe(day + ' 15:00')
  expect(localTime(general.ends_at)).toBe(day + ' 16:00')
  expect(localTime(lesson.starts_at)).toBe(day + ' 16:00')
  expect(localTime(lesson.ends_at)).toBe(day + ' 17:00')
  const ids = [general.id, lesson.id]
  const names = [general.name, lesson.name]
  const projection = items => items.filter(item => ids.includes(item.id)).map(item => item.id)
  const fullReload = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  const calendarResponse = await fullReload
  expect(calendarResponse.status()).toBe(200)
  expect(projection(await calendarResponse.json())).toEqual(ids)
  await expect(page.locator('.calendar-chip').filter({ hasText: general.name })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: lesson.name })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: lesson.name })).toContainText('16:00–17:00')
  console.log('DASHBOARD_DEMO calendar-reload ' + day + ' ' + JSON.stringify(ids))

  const titles = page.locator('.dashboard-event strong')
  async function checkInitial(stage, pending) {
    const response = await pending
    expect(response.status()).toBe(200)
    const result = await response.json()
    await expect(page.getByRole('heading', { name: 'Licencje' })).toBeVisible()
    await expect(titles.filter({ hasText: general.name })).toHaveCount(1)
    const actualIds = projection(result.calendar.events)
    console.log('DASHBOARD_DEMO ' + stage + ' ' + day + ' ' + JSON.stringify({ ids: actualIds, titles: await titles.allTextContents() }))
    // Soft checks prove the original missing lesson, Today success and reload failure in one run.
    expect.soft(actualIds, stage + ' API ordered event IDs').toEqual(ids)
    await expect.soft(titles, stage + ' ordered visible events').toHaveText(names, { timeout: 1000 })
  }

  const initial = responseFor(page, '/api/v1/dashboard')
  await page.goto('/')
  await checkInitial('initial', initial)
  const refresh = responseFor(page, '/api/v1/calendar/events')
  await page.getByRole('button', { name: 'Dzisiaj', exact: true }).click()
  const refreshed = await refresh
  expect(refreshed.status()).toBe(200)
  expect(projection(await refreshed.json())).toEqual(ids)
  await expect(page.getByText('Odświeżanie kalendarza…')).toHaveCount(0)
  await expect(titles).toHaveText(names)
  console.log('DASHBOARD_DEMO today ' + day + ' ' + JSON.stringify({ ids, titles: await titles.allTextContents() }))
  const reload = responseFor(page, '/api/v1/dashboard')
  await page.reload()
  await checkInitial('dashboard-reload', reload)
  expect(providerCalls).toEqual([])
})

test('location create and edit persist through real forms', async ({ page }) => {
  await registerOwner(page, 'location')
  const location = await createLocation(page)
  const read = responseFor(page, '/api/v1/locations/' + location.id)
  await page.getByRole('row').filter({ hasText: location.name }).getByRole('button', { name: 'Edytuj' }).click()
  const loaded = await read
  expect(loaded.status()).toBe(200)
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByLabel('Nazwa *')).toHaveValue(location.name)
  await dialog.getByLabel('Nazwa *').fill('Filia Browser II')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 9')
  const { data, response } = await submitResource(page, '/api/v1/locations/' + location.id, 'PATCH')
  expect(response.request().headers()['if-match']).toBe(loaded.headers()['etag'])
  expect(data).toMatchObject({ id: location.id, name: 'Filia Browser II', street_and_number: 'Testowa 9' })
  await page.reload()
  await expect(page.getByRole('row').filter({ hasText: 'Filia Browser II' })).toContainText('Testowa 9')
})

test('instructor create, category and location assignment, edit without login account', async ({ page }) => {
  await registerOwner(page, 'instructor')
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'instructor')
  await page.getByRole('row').filter({ hasText: instructor.email }).getByRole('link', { name: 'Zobacz' }).click()
  await expect(page).toHaveURL('/pracownicy/' + instructor.id)
  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('checkbox', { name: 'B', exact: true })).toBeChecked()
  await expect(dialog.getByRole('checkbox', { name: location.name, exact: true })).toBeChecked()
  await dialog.getByLabel('Telefon').fill('+48 500 600 700')
  const { response } = await submitResource(page, '/api/v1/staff/' + instructor.id, 'PATCH')
  expect(response.request().headers()['if-match']).toBeTruthy()
  await page.reload()
  await expect(page.getByText('+48 500 600 700', { exact: true })).toBeVisible()
  expect(await getJson(page, '/api/v1/staff/' + instructor.id)).toMatchObject({
    phone: '+48 500 600 700', category_ids: instructor.category_ids,
    location_ids: [location.id], has_login_account: false,
  })
})

test('vehicle create and edit preserve category and location', async ({ page }) => {
  await registerOwner(page, 'vehicle')
  const location = await createLocation(page)
  const vehicle = await createVehicle(page, location)
  await page.getByRole('row').filter({ hasText: 'Toyota Yaris' }).getByRole('link', { name: 'Zobacz' }).click()
  await expect(page).toHaveURL('/pojazdy/' + vehicle.id)
  await page.getByRole('button', { name: 'Edytuj dane' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('checkbox', { name: 'B', exact: true })).toBeChecked()
  await expect(dialog.getByRole('checkbox', { name: location.name, exact: true })).toBeChecked()
  await dialog.getByLabel('Numer boczny').fill('L-07')
  const { response } = await submitResource(page, '/api/v1/vehicles/' + vehicle.id, 'PATCH')
  expect(response.request().headers()['if-match']).toBeTruthy()
  await page.reload()
  await expect(page.getByText('L-07', { exact: true })).toBeVisible()
  expect(await getJson(page, '/api/v1/vehicles/' + vehicle.id)).toMatchObject({
    side_number: 'L-07', category_ids: vehicle.category_ids, location_ids: [location.id],
  })
})

test('calendar plans formal practical lesson and reloads one persisted projection', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'calendar-plan')
  const lesson = await createLesson(page, fixture, 'Jazda E2E')
  expect(lesson.course_enrollment_id).toBe(fixture.courseId)
  expect(new Date(lesson.starts_at).toISOString()).toBe('2026-09-15T08:00:00.000Z')
  expect(new Date(lesson.ends_at).toISOString()).toBe('2026-09-15T09:00:00.000Z')
  await page.reload()
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda E2E' })).toContainText('10:00–11:00')
  const persisted = await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.source_id)
  expect(persisted).toMatchObject({ source_id: lesson.source_id, course_enrollment_id: fixture.courseId, status: 'planned' })
  expect(providerCalls).toEqual([])
})

test('planned formal lesson is visible once on initial dashboard and full calendar in the same month', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'dashboard-calendar')
  const before = await getJson(page, '/api/v1/dashboard')
  const month = before.calendar.period_start.slice(0, 7)
  const day = month + '-15'
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'dashboard-calendar')
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'Dashboardowa', month + '-01T09:00')
  await page.clock.setFixedTime(new Date(day + 'T12:00:00Z'))
  await page.goto('/kalendarz')
  const lesson = await createLesson(page, { location, instructor, vehicle, ...student, day }, 'Jazda dashboard')
  const range = new URLSearchParams({ from: before.calendar.period_start, to: before.calendar.period_end })
  const items = await getJson(page, '/api/v1/calendar/events?' + range.toString())
  expect(items.filter(item => item.id === lesson.id)).toHaveLength(1)

  await page.goto('/')
  const event = page.locator('.dashboard-event').filter({ hasText: lesson.name })
  await expect(event).toHaveCount(1)
  const dashboard = await getJson(page, '/api/v1/dashboard')
  expect(dashboard.calendar.period_start).toBe(before.calendar.period_start)
  expect(dashboard.calendar.period_end).toBe(before.calendar.period_end)
  const dashboardEvent = dashboard.calendar.events.find(item => item.id === lesson.id)
  expect(dashboardEvent).toMatchObject({
    id: lesson.id, name: lesson.name, event_type: lesson.event_type, status: 'planned',
  })
  expect(Date.parse(dashboardEvent.starts_at)).toBe(Date.parse(lesson.starts_at))
  expect(Date.parse(dashboardEvent.ends_at)).toBe(Date.parse(lesson.ends_at))
  await page.getByRole('button', { name: 'Dzisiaj', exact: true }).click()
  await expect(event).toHaveCount(1)
  await page.reload()
  await expect(event).toHaveCount(1)
  expect(providerCalls).toEqual([])
})

async function dashboardMutation(page, path, body, tag) {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const response = await page.request.post(path, {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': token,
      'Idempotency-Key': randomUUID(),
      ...(tag ? { 'If-Match': tag } : {}),
    },
    data: body,
  })
  expect(response.ok(), await response.text()).toBe(true)
  return response.json()
}

test('dashboard refresh preserves the initial planned agenda and full calendar keeps terminal events', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'dashboard-refresh')
  const initial = await getJson(page, '/api/v1/dashboard')
  const month = initial.calendar.period_start.slice(0, 7)
  const day = month + '-15'
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'dashboard-refresh')
  const student = await createStudentCourse(page, instructor, 'Odswiezana', month + '-01T09:00')
  await page.clock.setFixedTime(new Date(day + 'T12:00:00Z'))
  const general = await dashboardMutation(page, '/api/v1/calendar/events', {
    event_type: 'general_event', name: 'Planowane ogólne', starts_at: day + 'T08:00:00Z', ends_at: day + 'T09:00:00Z',
  })
  const completed = await dashboardMutation(page, '/api/v1/calendar/events', {
    event_type: 'general_event', name: 'Zakończone ogólne', starts_at: day + 'T09:00:00Z', ends_at: day + 'T10:00:00Z',
  })
  await dashboardMutation(page, '/api/v1/calendar/events/' + completed.id + '/complete', {}, '"v1"')
  const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: student.courseId, name: 'Planowana jazda', starts_at: day + 'T10:00:00Z',
    ends_at: day + 'T11:00:00Z', instructor_id: instructor.id,
  })
  const cancelled = await dashboardMutation(page, '/api/v1/calendar/events', {
    event_type: 'general_event', name: 'Anulowane ogólne', starts_at: day + 'T11:00:00Z', ends_at: day + 'T12:00:00Z',
  })
  await dashboardMutation(page, '/api/v1/calendar/events/' + cancelled.id + '/cancel', { reason: 'Fikcyjna anulacja' }, '"v1"')
  const range = new URLSearchParams({ from: initial.calendar.period_start, to: initial.calendar.period_end })
  const full = await getJson(page, '/api/v1/calendar/events?' + range.toString())
  expect(full.filter(item => [general.id, completed.id, lesson.id, cancelled.id].includes(item.id)).map(item => item.status))
    .toEqual(['scheduled', 'completed', 'planned', 'cancelled'])
  const expected = ['Planowane ogólne', 'Planowana jazda']
  const pending = responseFor(page, '/api/v1/dashboard')
  await page.goto('/')
  expect((await pending).status()).toBe(200)
  const titles = page.locator('.dashboard-event strong')
  await expect(titles).toHaveText(expected)
  await page.getByRole('button', { name: 'Dzisiaj', exact: true }).click()
  await expect(page.getByText('Odświeżanie kalendarza…')).toHaveCount(0)
  await expect(titles).toHaveText(expected)
  await page.reload()
  await expect(titles).toHaveText(expected)
  expect(providerCalls).toEqual([])
})

test.describe('dashboard Warsaw periods outside Poland', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('Today and navigation use Warsaw midnight in winter and summer', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    await registerOwner(page, 'dashboard-warsaw')
    const location = await createLocation(page)
    const instructor = await createInstructor(page, location, 'dashboard-warsaw')
    const student = await createStudentCourse(page, instructor, 'Warszawska', '2026-09-11T09:00')
    for (const [day, offset, from, to, label] of [
      ['2026-12-01', '+01:00', '2026-11-30T23:00:00.000Z', '2026-12-31T23:00:00.000Z', 'grudzień 2026'],
      ['2027-07-01', '+02:00', '2027-06-30T22:00:00.000Z', '2027-07-31T22:00:00.000Z', 'lipiec 2027'],
    ]) {
      const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
        course_enrollment_id: student.courseId, name: 'Jazda ' + day,
        starts_at: day + 'T00:30:00' + offset, ends_at: day + 'T00:50:00' + offset, instructor_id: instructor.id,
      })
      expect(lesson.status).toBe('planned')
      await page.clock.setFixedTime(new Date(day + 'T00:15:00' + offset))
      await page.goto('/')
      await expect(page.getByRole('heading', { name: 'Licencje' })).toBeVisible()
      const refreshed = responseFor(page, '/api/v1/calendar/events')
      await page.getByRole('button', { name: 'Dzisiaj', exact: true }).click()
      const response = await refreshed
      expect(response.status()).toBe(200)
      const query = new URL(response.url()).searchParams
      expect(query.get('from')).toBe(new Date(from).toISOString())
      expect(query.get('to')).toBe(new Date(to).toISOString())
      await expect(page.locator('.dashboard-calendar-toolbar > strong')).toHaveText(label)
      await expect(page.locator('.dashboard-event strong')).toHaveText([lesson.name])
      await page.getByRole('button', { name: 'Poprzedni okres' }).click()
      await expect(page.locator('.dashboard-event strong').filter({ hasText: lesson.name })).toHaveCount(0)
      await page.getByRole('button', { name: 'Następny okres' }).click()
      await expect(page.locator('.dashboard-event strong')).toHaveText([lesson.name])
      await page.getByRole('button', { name: 'Dzień', exact: true }).click()
      await expect(page.locator('.dashboard-event strong')).toHaveText([lesson.name])
      await page.getByRole('button', { name: 'Tydzień', exact: true }).click()
      await expect(page.locator('.dashboard-event strong')).toHaveText([lesson.name])
      await page.getByRole('button', { name: 'Miesiąc', exact: true }).click()
      await expect(page.locator('.dashboard-event strong')).toHaveText([lesson.name])
    }
    expect(providerCalls).toEqual([])
  })
})

test.describe('organization calendar timezone independent of browser timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('month bounds and new lesson civil time use the active OSK timezone', async ({ page }) => {
    const fixture = await calendarFixture(page, 'calendar-org-timezone')
    await page.clock.setFixedTime(new Date('2026-09-15T13:00:00Z'))
    const refresh = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    const response = await refresh
    expect(response.status()).toBe(200)
    const query = new URL(response.url()).searchParams
    expect(query.get('from')).toBe('2026-08-30T22:00:00.000Z')
    expect(query.get('to')).toBe('2026-10-11T22:00:00.000Z')

    const lesson = await createLesson(page, fixture, 'Czas szkoły 10:00', '10:00')
    const localTime = value => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit',
    }).format(new Date(value))
    expect(localTime(lesson.starts_at)).toBe('2026-09-15 10:00')
    expect(localTime(lesson.ends_at)).toBe('2026-09-15 11:00')

    const rejectedWrites = []
    page.on('request', request => {
      if (request.method() === 'POST' && ['/api/v1/calendar/events', '/api/v1/calendar/driving-lessons'].includes(new URL(request.url()).pathname)) {
        rejectedWrites.push(request.url())
      }
    })
    for (const [date, time] of [['2026-03-29', '02:30'], ['2026-10-25', '02:30']]) {
      await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Data rozpoczęcia *').fill(date)
      await dialog.getByLabel('Godzina *').fill(time)
      await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
      await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
      await expect(dialog).toBeVisible()
      await expect(page.getByTestId('calendar-form-error')).toContainText('nie istnieje lub występuje dwukrotnie')
      await dialog.getByRole('button', { name: 'Anuluj' }).click()
    }
    expect(rejectedWrites).toEqual([])
    console.log('CALENDAR_ORG_TIMEZONE_PASS: Auckland browser uses Warsaw month bounds, civil-time entry, and rejects DST gaps/folds')
  })
})

test('calendar filters scheduled lessons by the selected student and can clear the filter', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-student-filter', true)
  const first = await createLesson(page, fixture, 'Jazda kursant pierwszy', '10:00', fixture.studentId)
  const second = await createLesson(page, fixture, 'Jazda kursant drugi', '12:00', fixture.other.studentId)
  const filter = page.getByTestId('calendar-student-filter')

  await expect(page.locator('.calendar-chip').filter({ hasText: first.name })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: second.name })).toHaveCount(1)

  await filter.selectOption(fixture.studentId)
  await expect(page.locator('.calendar-chip').filter({ hasText: first.name })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: second.name })).toHaveCount(0)

  await filter.selectOption(fixture.other.studentId)
  await expect(page.locator('.calendar-chip').filter({ hasText: first.name })).toHaveCount(0)
  await expect(page.locator('.calendar-chip').filter({ hasText: second.name })).toHaveCount(1)
  await expect(page).toHaveURL(new RegExp(`student=${fixture.other.studentId}`))

  await page.reload()
  const restoredFilter = page.getByTestId('calendar-student-filter')
  await expect(restoredFilter).toHaveValue(fixture.other.studentId)
  await expect(page.locator('.calendar-chip').filter({ hasText: first.name })).toHaveCount(0)
  await expect(page.locator('.calendar-chip').filter({ hasText: second.name })).toHaveCount(1)

  await restoredFilter.selectOption('')
  await expect(page.locator('.calendar-chip').filter({ hasText: first.name })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: second.name })).toHaveCount(1)
  await expect(page).not.toHaveURL(/student=/)
  expect([first.student_id, second.student_id]).toEqual([fixture.studentId, fixture.other.studentId])
})

test('calendar can restore every filter to defaults without changing its date or view', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-clear-all-filters', true)
  const lesson = await createLesson(page, fixture, 'Jazda po wyczyszczeniu filtrów', '10:00', fixture.studentId)
  const date = fixture.day
  const filteredUrl = '/kalendarz?types=general_event&status=cancelled&student='
    + encodeURIComponent(fixture.studentId)
    + '&q=brak-dopasowania&staff=&vehicles=&locations=&view=week&date=' + date

  await page.goto(filteredUrl)
  await expect(page.getByTestId('calendar-empty-state')).toBeVisible()
  await expect(page.getByTestId('calendar-clear-filters')).toBeVisible()
  await expect(page.locator('.agenda-item').filter({ hasText: lesson.name })).toHaveCount(0)

  await page.getByTestId('calendar-clear-filters').click()

  await expect(page.locator('.agenda-item').filter({ hasText: lesson.name })).toHaveCount(1)
  await expect(page.getByTestId('calendar-status-filter')).toHaveValue('all')
  await expect(page.getByTestId('calendar-search')).toHaveValue('')
  await expect(page.getByTestId('calendar-student-filter')).toHaveValue('')
  await expect(page.getByTestId('calendar-clear-filters')).toHaveCount(0)
  await expect(page).toHaveURL(new RegExp('view=week'))
  await expect(page).toHaveURL(new RegExp('date=' + date))
  await expect(page).not.toHaveURL(/(?:types|status|student|q|staff|vehicles|locations)=/)
  await expect(page.getByRole('checkbox', { name: 'Jazdy' })).toBeChecked()
})

test('overlapping instructor booking is rejected and adjacent lesson is allowed', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-conflict', true)
  const original = await createLesson(page, fixture, 'Jazda pierwsza')
  const conflict = await fillLesson(page, fixture, 'Jazda kolizyjna', '10:30', fixture.other.studentId)
  expect(conflict.status()).toBe(409)
  const failure = await conflict.json()
  expect(failure.error.code).toBe('CALENDAR_RESOURCE_CONFLICT')
  await expect(page.getByTestId('calendar-form-error')).toContainText(failure.error.message)
  await expect(page.getByRole('dialog')).toBeVisible()
  await page.getByRole('dialog').getByRole('button', { name: 'Anuluj' }).click()
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda kolizyjna' })).toHaveCount(0)
  const next = await createLesson(page, fixture, 'Jazda kolejna', '11:00', fixture.other.studentId)
  expect(next.course_enrollment_id).toBe(fixture.other.courseId)
  await page.reload()
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda pierwsza' })).toHaveCount(1)
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda kolejna' })).toHaveCount(1)
  const items = await getJson(page, '/api/v1/calendar/events?event_type%5B%5D=driving_lesson&from=2026-09-15T00%3A00%3A00%2B02%3A00&to=2026-09-16T00%3A00%3A00%2B02%3A00')
  expect(items.map(item => item.source_id).sort()).toEqual([original.source_id, next.source_id].sort())
})

test('complete present and absent practical lessons and verify authoritative credited minutes', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'training-complete')
  const present = await createLesson(page, fixture, 'Jazda obecność')
  const absent = await createLesson(page, fixture, 'Jazda nieobecność', '11:00')
  const hoursPath = '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours'
  expect((await getJson(page, hoursPath)).current_osk.practical_minutes).toBe(0)

  async function completeLesson(lesson, attendance, expectedMinutes) {
    await page.locator('.calendar-chip').filter({ hasText: lesson.name }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByTestId('training-session-status')).toHaveText('Zaplanowana')
    await expect(dialog.getByRole('button', { name: 'Zakończ jazdę' })).toBeDisabled()
    await expect(dialog.getByRole('radio', { name: 'Obecny', exact: true })).not.toBeChecked()
    await expect(dialog.getByRole('radio', { name: 'Nieobecny', exact: true })).not.toBeChecked()
    await dialog.getByRole('radio', { name: attendance === 'present' ? 'Obecny' : 'Nieobecny', exact: true }).check()
    const path = '/api/v1/training-sessions/' + lesson.source_id
    const attendancePending = responseFor(page, path + '/attendance', 'PUT')
    await dialog.getByRole('button', { name: 'Potwierdź obecność' }).click()
    const recorded = await attendancePending
    expect(recorded.status()).toBe(200)
    expect(recorded.request().headers()['if-match']).toBe('"v1"')
    expect(recorded.request().postDataJSON()).toEqual({ status: attendance })
    const recordedTag = recorded.headers()['etag']
    expect(recordedTag).toBe('"v2"')
    await expect(dialog.getByRole('button', { name: 'Zakończ jazdę' })).toBeEnabled()
    const completionPending = responseFor(page, path + '/complete', 'POST')
    await dialog.getByRole('button', { name: 'Zakończ jazdę' }).click()
    const completed = await completionPending
    expect(completed.status()).toBe(200)
    expect(completed.request().headers()['if-match']).toBe(recordedTag)
    expect(completed.request().headers()['idempotency-key']).toBeTruthy()
    await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
    await expect(dialog.getByTestId('current-practical-minutes')).toHaveText(expectedMinutes + ' min')
    await expect(dialog.getByRole('button', { name: 'Zakończ jazdę' })).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Zamknij', exact: true }).click()
    await expect(page.locator('.calendar-chip').filter({ hasText: lesson.name })).toContainText('Zakończona')
    expect(await getJson(page, path)).toMatchObject({ status: 'completed', duration_minutes: 60, version: 3 })
    expect((await getJson(page, hoursPath)).current_osk.practical_minutes).toBe(expectedMinutes)
  }

  await completeLesson(present, 'present', 60)
  await completeLesson(absent, 'absent', 60)
  await page.reload()
  await page.locator('.calendar-chip').filter({ hasText: present.name }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(dialog.getByTestId('current-practical-minutes')).toHaveText('60 min')
  await expect(dialog.getByRole('button', { name: 'Zakończ jazdę' })).toHaveCount(0)
  expect(providerCalls).toEqual([])
})

test('availability UI publishes edits books cancels and formalizes with real version and resource conflicts', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'availability-ui')
  const root = '/api/v1/availability-slots'
  const calendarPath = '/api/v1/calendar/events?event_type[]=driving_lesson'
  const hoursPath = '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours'
  const panel = page.getByTestId('availability-panel')
  const detail = panel.getByTestId('availability-detail')
  const rows = panel.getByTestId('availability-slot')
  const row = id => panel.locator('[data-slot-id="' + id + '"]')
  const open = async id => {
    await row(id).getByRole('button', { name: 'Szczegóły terminu' }).click()
    await expect(detail).toBeVisible()
  }
  const refresh = async () => {
    const pending = responseFor(page, root)
    await panel.getByRole('button', { name: 'Odśwież terminy' }).click()
    expect((await pending).status()).toBe(200)
    await expect(panel.getByRole('button', { name: 'Publikuj termin' })).toBeEnabled()
  }
  const publish = async (start, end) => {
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Pojazd terminu').selectOption(fixture.vehicle.id)
    await detail.getByLabel('Lokalizacja terminu').selectOption(fixture.location.id)
    await detail.getByLabel('Początek terminu').fill(start)
    await detail.getByLabel('Koniec terminu').fill(end)
    const pending = responseFor(page, root, 'POST')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    const result = await pending
    expect(result.status()).toBe(201)
    expect(result.headers()['etag']).toBe('"v1"')
    expect(result.request().headers()['idempotency-key']).toBeTruthy()
    const item = await result.json()
    expect(item).toMatchObject({ status: 'available', version: 1, instructor_id: fixture.instructor.id })
    await expect(row(item.id).getByTestId('availability-status')).toHaveText('Wolny')
    await expect(detail).toHaveCount(0)
    return item
  }
  const book = async (id, version, status) => {
    await open(id)
    await detail.getByLabel('Kursant rezerwacji').selectOption(fixture.studentId)
    const pending = responseFor(page, root + '/' + id + '/book', 'POST')
    await detail.getByRole('button', { name: 'Zarezerwuj termin' }).click()
    const response = await pending
    expect(response.status()).toBe(status)
    expect(response.request().headers()['if-match']).toBe('"v' + version + '"')
    expect(response.request().headers()['idempotency-key']).toBeTruthy()
    if (status === 200) {
      expect(response.headers()['etag']).toBe('"v' + (version + 1) + '"')
      await expect(row(id).getByTestId('availability-status')).toHaveText('Zarezerwowany')
      await expect(detail).toHaveCount(0)
    }
    return response
  }
  const writes = []
  page.on('request', request => {
    if (new URL(request.url()).pathname.startsWith(root) && request.method() !== 'GET') writes.push(request.method())
  })
  const initial = responseFor(page, root)
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const listed = await initial
  expect(listed.status()).toBe(200)
  expect(new URL(listed.url()).searchParams.get('from')).toBe(new Date('2026-09-01T00:00:00+02:00').toISOString())
  expect(new URL(listed.url()).searchParams.get('to')).toBe(new Date('2026-10-01T00:00:00+02:00').toISOString())
  await expect(panel.getByRole('button', { name: 'Publikuj termin' })).toBeEnabled()
  const first = await publish('2026-09-15T10:00', '2026-09-15T11:00')
  const second = await publish('2026-09-15T10:30', '2026-09-15T11:30')
  expect(new Date(first.starts_at).toISOString()).toBe('2026-09-15T08:00:00.000Z')
  expect(await getJson(page, calendarPath)).toEqual([])
  expect((await getJson(page, hoursPath)).current_osk.practical_minutes).toBe(0)

  await open(first.id)
  await detail.getByRole('button', { name: 'Edytuj termin' }).click()
  await detail.getByLabel('Koniec terminu').fill('2026-09-15T11:15')
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const concurrent = await page.request.patch(root + '/' + first.id, {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token, 'If-Match': '"v1"' },
    data: { ends_at: '2026-09-15T11:20:00+02:00' },
  })
  expect(concurrent.status()).toBe(200)
  expect(concurrent.headers()['etag']).toBe('"v2"')
  const stale = responseFor(page, root + '/' + first.id, 'PATCH')
  await detail.getByRole('button', { name: 'Zapisz termin' }).click()
  const rejected = await stale
  expect(rejected.status()).toBe(409)
  expect(rejected.request().headers()['if-match']).toBe('"v1"')
  expect((await rejected.json()).error.code).toBe('RESOURCE_VERSION_CONFLICT')
  await expect(panel.getByRole('alert')).toContainText('Odśwież listę')
  await expect(detail.getByRole('button', { name: 'Zapisz termin' })).toBeDisabled()
  expect(writes).toEqual(['POST', 'POST', 'PATCH'])
  await refresh()
  await open(first.id)
  await detail.getByRole('button', { name: 'Edytuj termin' }).click()
  await expect(detail.getByLabel('Koniec terminu')).toHaveValue('2026-09-15T11:20')
  await detail.getByLabel('Koniec terminu').fill('2026-09-15T11:15')
  const patch = responseFor(page, root + '/' + first.id, 'PATCH')
  await detail.getByRole('button', { name: 'Zapisz termin' }).click()
  const edited = await patch
  expect(edited.status()).toBe(200)
  expect(edited.request().headers()['if-match']).toBe('"v2"')
  expect(edited.headers()['etag']).toBe('"v3"')
  await expect(detail).toHaveCount(0)

  await book(first.id, 3, 200)
  expect(await getJson(page, calendarPath)).toEqual([expect.objectContaining({ source_kind: 'availability_slot_booking', source_id: first.id })])
  const collision = await book(second.id, 1, 409)
  expect((await collision.json()).error.code).toBe('CALENDAR_RESOURCE_CONFLICT')
  await expect(panel.getByRole('alert')).toContainText('Kolizja zasobów')
  await refresh()
  await expect(row(second.id).getByTestId('availability-status')).toHaveText('Wolny')
  expect((await getJson(page, root)).find(item => item.id === second.id)).toMatchObject({ status: 'available', version: 1, booked_student_id: null })

  await open(first.id)
  await detail.getByLabel('Powód anulowania (opcjonalnie)').fill('Fikcyjna rezygnacja')
  page.once('dialog', dialog => dialog.accept())
  const cancelled = responseFor(page, root + '/' + first.id + '/cancel', 'POST')
  await detail.getByRole('button', { name: 'Anuluj termin' }).click()
  const cancelledResponse = await cancelled
  expect(cancelledResponse.status()).toBe(200)
  expect(cancelledResponse.request().headers()['if-match']).toBe('"v4"')
  await expect(row(first.id).getByTestId('availability-status')).toHaveText('Anulowany')
  expect(await getJson(page, calendarPath)).toEqual([])
  await book(second.id, 1, 200)
  await open(second.id)
  await detail.getByLabel('Kurs do formalnej jazdy').selectOption(fixture.courseId)
  await detail.getByLabel('Nazwa formalnej jazdy').fill('Jazda z rezerwacji UI')
  const formalized = responseFor(page, root + '/' + second.id + '/formalize', 'POST')
  await detail.getByRole('button', { name: 'Utwórz formalną jazdę' }).click()
  const result = await formalized
  expect(result.status()).toBe(201)
  expect(result.request().headers()['if-match']).toBe('"v2"')
  expect(result.request().headers()['idempotency-key']).toBeTruthy()
  expect(result.headers()['etag']).toBe('"v3"')
  const body = await result.json()
  expect(body.training_session).toMatchObject({ course_enrollment_id: fixture.courseId, status: 'planned', session_type: 'practical' })
  await expect(row(second.id).getByTestId('availability-status')).toHaveText('Przekazany do szkolenia')
  expect(await getJson(page, calendarPath)).toEqual([expect.objectContaining({ source_kind: 'training_session', source_id: body.training_session.id, name: 'Jazda z rezerwacji UI' })])
  expect((await getJson(page, hoursPath)).current_osk.practical_minutes).toBe(0)
  await panel.getByRole('button', { name: 'Zamknij dostępność' }).click()
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda z rezerwacji UI' })).toHaveCount(1)
  await page.reload()
  await expect(page.locator('.calendar-chip').filter({ hasText: 'Jazda z rezerwacji UI' })).toHaveCount(1)
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  await expect(rows).toHaveCount(2)
  await open(second.id)
  await expect(detail.getByRole('button', { name: 'Utwórz formalną jazdę' })).toHaveCount(0)
  await expect(detail.getByRole('button', { name: 'Anuluj termin' })).toHaveCount(0)
  expect(writes).toEqual(['POST', 'POST', 'PATCH', 'PATCH', 'POST', 'POST', 'POST', 'POST', 'POST'])
  expect(providerCalls).toEqual([])
  console.log('AVAILABILITY_UI_PASS publication non-reserving; stale 409; explicit refresh; booking collision rollback; cancel releases; formalization exactly once; practical=0')
})

test.describe('availability across Warsaw daylight-saving changes', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('month filters load Warsaw bounds and ambiguous or missing civil minutes cannot be published', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'availability-warsaw')
    const root = '/api/v1/availability-slots'
    const panel = page.getByTestId('availability-panel')
    const detail = panel.getByTestId('availability-detail')
    const rows = panel.getByTestId('availability-slot')
    const writes = []
    page.on('request', request => {
      if (new URL(request.url()).pathname === root && request.method() === 'POST') writes.push(request)
    })
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    await expect(panel.getByRole('button', { name: 'Publikuj termin' })).toBeEnabled()

    async function changeMonth(value, from, to, elapsedHours) {
      const pending = responseFor(page, root)
      await panel.getByLabel('Miesiąc', { exact: true }).fill(value)
      const response = await pending
      expect(response.status()).toBe(200)
      const query = new URL(response.url()).searchParams
      // Availability filters are instants on the wire, while the expected
      // boundaries below are expressed as organization-local civil midnight.
      expect(query.get('from')).toBe(new Date(from).toISOString())
      expect(query.get('to')).toBe(new Date(to).toISOString())
      expect((Date.parse(query.get('to')) - Date.parse(query.get('from'))) / 3600000).toBe(elapsedHours)
      await expect(panel.getByRole('button', { name: 'Publikuj termin' })).toBeEnabled()
      await expect(detail).toHaveCount(0)
    }
    // March loses one hour at the spring transition: 31 local days = 743h.
    await changeMonth('2027-03', '2027-03-01T00:00:00+01:00', '2027-04-01T00:00:00+02:00', 743)
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Początek terminu').fill('2027-03-28T02:30')
    await detail.getByLabel('Koniec terminu').fill('2027-03-28T04:30')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    await expect(panel.getByRole('alert')).toContainText('jednoznaczny przedział czasu')
    expect(writes).toHaveLength(0)
    await detail.getByLabel('Początek terminu').fill('2027-03-28T03:30')
    const pending = responseFor(page, root, 'POST')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    const published = await pending
    expect(published.status()).toBe(201)
    const slot = await published.json()
    expect(new Date(slot.starts_at).toISOString()).toBe('2027-03-28T01:30:00.000Z')
    expect(new Date(slot.ends_at).toISOString()).toBe('2027-03-28T02:30:00.000Z')
    await expect(rows).toHaveCount(1)
    await rows.first().getByRole('button', { name: 'Szczegóły terminu' }).click()
    await expect(detail).toBeVisible()

    // October gains one hour at the autumn transition: 31 local days = 745h.
    await changeMonth('2026-10', '2026-10-01T00:00:00+02:00', '2026-11-01T00:00:00+01:00', 745)
    await expect(rows).toHaveCount(0)
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Początek terminu').fill('2026-10-25T02:30')
    await detail.getByLabel('Koniec terminu').fill('2026-10-25T04:30')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    await expect(panel.getByRole('alert')).toContainText('jednoznaczny przedział czasu')
    expect(writes).toHaveLength(1)

    await changeMonth('2027-03', '2027-03-01T00:00:00+01:00', '2027-04-01T00:00:00+02:00', 743)
    await expect(rows).toHaveCount(1)
    await expect(rows.first()).toHaveAttribute('data-slot-id', slot.id)
    expect(providerCalls).toEqual([])
    console.log('AVAILABILITY_WARSAW_PASS DST gap and fold rejected; exact UTC bounds; month change clears selection')
  })
})

test('theory session completion uses fresh attendance ETag and recovers explicitly from a real concurrent edit', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'theory-completion')
  const coursePath = '/api/v1/course-enrollments/' + fixture.courseId
  const hoursPath = coursePath + '/training-hours'
  const sessionPath = id => '/api/v1/training-sessions/' + id
  const makeTheory = async (startsAt, endsAt) => {
    const item = await dashboardMutation(page, coursePath + '/training-sessions', {
      session_type: 'theory', starts_at: startsAt, ends_at: endsAt, instructor_id: fixture.instructor.id,
    })
    expect(item).toMatchObject({ session_type: 'theory', status: 'planned', version: 1, duration_minutes: 15 })
    return item
  }
  // Existing sessions are created through the real authorized API, not injected into the UI.
  const first = await makeTheory('2026-09-15T12:00:00+02:00', '2026-09-15T12:15:00+02:00')
  const second = await makeTheory('2026-09-15T13:00:00+02:00', '2026-09-15T13:15:00+02:00')
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 0, practical_minutes: 0 })
  expect((await getJson(page, coursePath + '/training-sessions')).map(item => item.id)).toEqual([first.id, second.id])
  const completionRequests = []
  page.on('request', request => {
    if (request.method() === 'POST' && /\/training-sessions\/[^/]+\/complete$/.test(new URL(request.url()).pathname)) completionRequests.push(request)
  })

  await page.goto('/kursanci/' + fixture.studentId)
  const tab = page.getByRole('tab', { name: 'Sesje teorii', exact: true })
  await expect(tab).toBeVisible()
  await tab.click()
  const panel = page.getByTestId('theory-sessions-panel')
  await expect(panel.getByTestId('theory-session-row')).toHaveCount(2)
  const dialog = page.getByRole('dialog')
  const end = dialog.getByRole('button', { name: 'Zakończ sesję teorii', exact: true })
  async function open(item, time) {
    const row = panel.getByTestId('theory-session-row').filter({ hasText: time })
    await expect(row).toHaveCount(1)
    const pending = responseFor(page, sessionPath(item.id))
    await row.getByRole('button', { name: 'Szczegóły', exact: true }).click()
    const loaded = await pending
    expect(loaded.status()).toBe(200)
    expect((await loaded.json()).id).toBe(item.id)
    await expect(dialog.getByRole('heading', { name: 'Sesja teorii', exact: true })).toBeVisible()
    return loaded
  }
  async function confirm(item, tag, expectedTag) {
    await expect(end).toBeDisabled()
    await expect(dialog.getByRole('radio', { name: 'Obecny', exact: true })).not.toBeChecked()
    await dialog.getByRole('radio', { name: 'Obecny', exact: true }).check()
    const pending = responseFor(page, sessionPath(item.id) + '/attendance', 'PUT')
    await dialog.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
    const response = await pending
    expect(response.status()).toBe(200)
    expect(response.request().headers()['if-match']).toBe(tag)
    expect(response.headers()['etag']).toBe(expectedTag)
    expect((await response.json()).session_version).toBe(Number(expectedTag.slice(2, -1)))
    await expect(end).toBeEnabled()
    return response
  }
  async function finish(item, tag, status) {
    const pending = responseFor(page, sessionPath(item.id) + '/complete', 'POST')
    await end.click()
    const response = await pending
    expect(response.status()).toBe(status)
    expect(response.request().headers()['if-match']).toBe(tag)
    expect(response.request().headers()['idempotency-key']).toBeTruthy()
    return response
  }

  expect((await open(first, '12:00')).headers()['etag']).toBe('"v1"')
  await confirm(first, '"v1"', '"v2"')
  const completed = await finish(first, '"v2"', 200)
  expect(await completed.json()).toMatchObject({ id: first.id, status: 'completed', version: 3, duration_minutes: 15 })
  await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('15 min')
  await expect(end).toHaveCount(0)
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 15, practical_minutes: 0 })
  console.log('THEORY_COMPLETION_PASS normal v1 -> attendance v2 -> completion v3; theory=15')
  await dialog.getByRole('button', { name: 'Zamknij', exact: true }).click()

  expect((await open(second, '13:00')).headers()['etag']).toBe('"v1"')
  await confirm(second, '"v1"', '"v2"')
  // An actual concurrent authorized edit, not a mocked 409 or altered response.
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const concurrent = await page.request.patch(sessionPath(second.id), {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token, 'If-Match': '"v2"' },
    data: { ends_at: '2026-09-15T13:20:00+02:00' },
  })
  expect(concurrent.status()).toBe(200)
  expect(concurrent.headers()['etag']).toBe('"v3"')
  expect(await concurrent.json()).toMatchObject({ id: second.id, status: 'planned', version: 3, duration_minutes: 20 })
  const conflict = await finish(second, '"v2"', 409)
  expect((await conflict.json()).error.code).toBe('RESOURCE_VERSION_CONFLICT')
  await expect(dialog.getByRole('alert')).toContainText('Odśwież szczegóły i ponownie zweryfikuj obecność')
  await expect(end).toHaveCount(0)
  expect(completionRequests).toHaveLength(2)
  expect(await getJson(page, sessionPath(second.id))).toMatchObject({ status: 'planned', version: 3 })
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 15, practical_minutes: 0 })

  const refreshed = responseFor(page, sessionPath(second.id))
  await dialog.getByRole('button', { name: 'Odśwież szczegóły', exact: true }).click()
  expect((await refreshed).headers()['etag']).toBe('"v3"')
  await expect(dialog.getByTestId('training-session-duration')).toHaveText('20 min')
  await expect(dialog.getByRole('alert')).toHaveCount(0)
  expect(completionRequests).toHaveLength(2)
  await confirm(second, '"v3"', '"v4"')
  const recovered = await finish(second, '"v4"', 200)
  expect(await recovered.json()).toMatchObject({ id: second.id, status: 'completed', version: 5, duration_minutes: 20 })
  expect(recovered.request().headers()['idempotency-key']).not.toBe(conflict.request().headers()['idempotency-key'])
  await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('35 min')
  await expect(end).toHaveCount(0)
  expect(completionRequests).toHaveLength(3)
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 35, practical_minutes: 0 })

  await dialog.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.reload()
  await tab.click()
  const reopened = await open(second, '13:00')
  expect(reopened.headers()['etag']).toBe('"v5"')
  await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('35 min')
  await expect(end).toHaveCount(0)
  expect(completionRequests).toHaveLength(3)
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 35, practical_minutes: 0 })
  console.log('THEORY_COMPLETION_PASS conflict v2 -> 409 (concurrent v3) -> explicit GET v3 -> attendance v4 -> completion v5; theory=15+20=35; completion POSTs=3')
  expect(providerCalls).toEqual([])
})

test('staff plans an individual theory session in the student UI and completes it once', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'theory-planning')
  const root = '/api/v1/course-enrollments/' + fixture.courseId
  const path = root + '/training-sessions'
  const hoursPath = root + '/training-hours'
  const sessionPath = id => '/api/v1/training-sessions/' + id
  await page.goto('/kursanci/' + fixture.studentId)
  const tab = page.getByRole('tab', { name: 'Sesje teorii', exact: true })
  await tab.click()
  const panel = page.getByTestId('theory-sessions-panel')
  const form = panel.getByTestId('theory-plan')
  const rows = panel.getByTestId('theory-session-row')
  const plan = panel.getByRole('button', { name: 'Zaplanuj sesję teorii', exact: true })
  const writes = []
  page.on('request', request => {
    if (new URL(request.url()).pathname === path && request.method() === 'POST') writes.push(request)
  })
  await expect(rows).toHaveCount(0)
  async function begin(start, end) {
    await plan.click()
    await expect(form.getByLabel('Instruktor sesji')).toHaveValue(fixture.instructor.id)
    await form.getByLabel('Lokalizacja sesji').selectOption(fixture.location.id)
    await form.getByLabel('Początek sesji').fill(start)
    await form.getByLabel('Koniec sesji').fill(end)
  }
  async function save(status) {
    const pending = responseFor(page, path, 'POST')
    await form.getByRole('button', { name: 'Zapisz sesję' }).click()
    const result = await pending
    expect(result.status()).toBe(status)
    expect(result.request().headers()['idempotency-key']).toBeTruthy()
    return result
  }

  await begin('2026-09-15T12:00', '2026-09-15T11:00')
  await form.getByRole('button', { name: 'Zapisz sesję' }).click()
  await expect(form.getByRole('alert')).toContainText('jednoznaczny przedział czasu')
  expect(writes).toHaveLength(0)
  await form.getByLabel('Koniec sesji').fill('2026-09-15T12:30')
  const created = await save(201)
  expect(created.headers()['etag']).toBe('"v1"')
  const first = await created.json()
  expect(first).toMatchObject({ session_type: 'theory', status: 'planned', duration_minutes: 30, instructor_id: fixture.instructor.id, location_id: fixture.location.id })
  expect(new Date(first.starts_at).toISOString()).toBe('2026-09-15T10:00:00.000Z')
  expect(new Date(first.ends_at).toISOString()).toBe('2026-09-15T10:30:00.000Z')
  await expect(rows).toHaveCount(1)
  await expect(form).toHaveCount(0)

  await begin('2026-09-15T12:15', '2026-09-15T12:45')
  const conflict = await save(409)
  expect((await conflict.json()).error.code).toBe('CALENDAR_RESOURCE_CONFLICT')
  await expect(form.getByRole('alert')).toContainText('Kolizja zasobów')
  expect((await getJson(page, path)).map(item => item.id)).toEqual([first.id])
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 0, practical_minutes: 0 })
  expect(writes).toHaveLength(2)
  await form.getByLabel('Początek sesji').fill('2026-09-15T13:00')
  await form.getByLabel('Koniec sesji').fill('2026-09-15T13:15')
  const secondResponse = await save(201)
  const second = await secondResponse.json()
  expect(second).toMatchObject({ session_type: 'theory', status: 'planned', duration_minutes: 15 })
  await expect(rows).toHaveCount(2)
  expect(writes).toHaveLength(3)
  await rows.filter({ hasText: '12:00' }).getByRole('button', { name: 'Szczegóły', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendance = responseFor(page, sessionPath(first.id) + '/attendance', 'PUT')
  await dialog.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
  const verified = await attendance
  expect(verified.status()).toBe(200)
  expect(verified.headers()['etag']).toBe('"v2"')
  const completed = responseFor(page, sessionPath(first.id) + '/complete', 'POST')
  await dialog.getByRole('button', { name: 'Zakończ sesję teorii', exact: true }).click()
  const result = await completed
  expect(result.status()).toBe(200)
  expect(result.request().headers()['if-match']).toBe('"v2"')
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('30 min')
  await expect(dialog.getByRole('button', { name: 'Zakończ sesję teorii', exact: true })).toHaveCount(0)
  await dialog.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.reload()
  await tab.click()
  await expect(rows).toHaveCount(2)
  expect((await getJson(page, path)).map(item => item.id)).toEqual([first.id, second.id])
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 30, practical_minutes: 0 })
  expect(writes).toHaveLength(3)
  expect(providerCalls).toEqual([])
  console.log('THEORY_PLANNING_PASS UI create 201; overlap 409 without extra session; deliberate corrected create 201; attendance and completion 30 minutes once')
})

// E2E-019: uses the same real-UI calendar fixture; no synthetic formal-document rows.
test('formal training card approval, PDF, print history and source-driven immutable revision', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'formal-documents')
  const coursePath = '/api/v1/course-enrollments/' + fixture.courseId + '/formal-documents'
  const studentUrl = '/kursanci/' + fixture.studentId
  const panel = page.locator('.formal-documents-panel')
  const card = panel.locator('.formal-doc-card').filter({ has: page.getByRole('heading', { name: 'Karta szkolenia', exact: true }) })
  const previewPath = coursePath + '/preview?document_type=training_record_card'
  const listDocuments = () => getJson(page, coursePath)
  const eventsPath = id => '/api/v1/formal-training-documents/' + id + '/events'
  await page.goto(studentUrl)
  await expect(panel.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()
  await expect(card.getByRole('button', { name: 'Zatwierdź i wygeneruj' })).toBeEnabled()
  await expect(card.locator('.status-pill')).toHaveText('Wymaga regeneracji')
  await expect(card.locator('.formal-doc-facts')).toContainText('Papierowy')
  expect(await listDocuments()).toEqual([])

  async function approveRevision(preview, revision, button) {
    expect(preview).toMatchObject({ course_enrollment_id: fixture.courseId, document_type: 'training_record_card', document_mode: 'paper', freshness: 'regeneration_required' })
    const pending = responseFor(page, coursePath, 'POST')
    page.once('dialog', dialog => dialog.accept())
    await card.getByRole('button', { name: button, exact: true }).click()
    const approved = await pending
    expect(approved.status()).toBe(201)
    const request = approved.request()
    const headers = request.headers()
    expect(headers['if-match']).toBe('"v' + preview.course_version + '"')
    expect(headers['idempotency-key']).toBeTruthy()
    expect(headers['x-csrf-token']).toBeTruthy()
    expect(request.postDataJSON()).toEqual({
      document_type: 'training_record_card', requirements_revision: preview.requirements_revision,
      evidence_bundle_hash: preview.evidence_bundle_hash, template_id: preview.template.id,
      template_version: preview.template.template_version, renderer_version: preview.template.renderer_version,
      template_content_hash: preview.template.template_content_hash,
    })
    const document = await approved.json()
    expect(document).toMatchObject({ course_enrollment_id: fixture.courseId, document_type: 'training_record_card', revision, document_mode_snapshot: 'paper', evidence_bundle_hash: preview.evidence_bundle_hash, template_id: preview.template.id })
    expect(document.content_hash).toMatch(/^[a-f0-9]{64}$/)
    // Transport replay of the actual UI command, not a second user action.
    const replay = await page.request.post(coursePath, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': headers['x-csrf-token'], 'Idempotency-Key': headers['idempotency-key'], 'If-Match': headers['if-match'] }, data: request.postDataJSON() })
    expect(replay.status()).toBe(201)
    expect(await replay.json()).toEqual(document)
    await expect(card.locator('.status-pill')).toHaveText('Aktualny')
    await expect(card.locator('.formal-doc-current')).toContainText('R' + revision)
    await expect(card.locator('.formal-doc-warning')).toHaveCount(0)
    return document
  }

  async function downloadRevision(document, button) {
    const responsePending = responseFor(page, '/api/v1/formal-training-documents/' + document.id + '/file')
    const downloaded = page.waitForEvent('download')
    await button.click()
    const response = await responsePending
    expect(response.status()).toBe(200)
    expect(response.headers()['content-type']).toContain('application/pdf')
    expect(response.headers()['etag']).toBe('"sha256-' + document.content_hash + '"')
    const download = await downloaded
    expect(download.suggestedFilename()).toBe('training_record_card-r' + document.revision + '.pdf')
    const bytes = await readFile(await download.path())
    expect(bytes.subarray(0, 8).toString()).toBe('%PDF-1.4')
    expect(createHash('sha256').update(bytes).digest('hex')).toBe(document.content_hash)
    return bytes
  }

  const initialPreview = await getJson(page, previewPath)
  expect(initialPreview.totals.combined_practical_minutes).toBe(0)
  expect(initialPreview.latest_document).toBeNull()
  await expect(card.locator('.formal-doc-current')).toHaveCount(0)
  await expect(card.getByText('Bieżące dane źródłowe różnią się od ostatniej rewizji.', { exact: false })).toHaveCount(0)
  await expect(card.getByText('Stary dokument pozostaje w historii', { exact: false })).toHaveCount(0)
  await expect(card.locator('.formal-doc-warning')).toContainText('Dokument nie został jeszcze wygenerowany.')
  await expect(card.locator('.formal-doc-warning')).toContainText('utworzyć pierwszą rewizję.')
  const first = await approveRevision(initialPreview, 1, 'Zatwierdź i wygeneruj')
  expect(await listDocuments()).toEqual([first])
  const firstBytes = await downloadRevision(first, card.getByRole('button', { name: 'Pobierz PDF', exact: true }))
  const history = panel.locator('.formal-doc-drawer')
  await card.getByRole('button', { name: 'Historia', exact: true }).click()
  await expect(history.locator('.formal-doc-event-row')).toHaveCount(2)
  await expect(history).toContainText('Wygenerowano')
  await expect(history).toContainText('Zatwierdzono')
  await history.getByRole('button', { name: 'Zamknij', exact: true }).click()
  const printPath = '/api/v1/formal-training-documents/' + first.id + '/delivery-events'
  const printing = responseFor(page, printPath, 'POST')
  page.once('dialog', dialog => dialog.accept())
  await card.getByRole('button', { name: 'Potwierdź wydruk' }).click()
  const printedResponse = await printing
  expect(printedResponse.status()).toBe(201)
  expect(printedResponse.request().postDataJSON()).toEqual({ event_type: 'printed' })
  const printHeaders = printedResponse.request().headers()
  expect(printHeaders['idempotency-key']).toBeTruthy()
  expect(printHeaders['x-csrf-token']).toBeTruthy()
  const printed = await printedResponse.json()
  expect(printed).toMatchObject({ formal_training_document_id: first.id, event_type: 'printed', optional_asset_id: null })
  await expect(panel.getByRole('status')).toContainText('Wydruk został zapisany')
  const replayPrint = await page.request.post(printPath, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': printHeaders['x-csrf-token'], 'Idempotency-Key': printHeaders['idempotency-key'] }, data: { event_type: 'printed' } })
  expect(replayPrint.status()).toBe(201)
  expect(await replayPrint.json()).toEqual(printed)
  const firstEvents = await getJson(page, eventsPath(first.id))
  expect(firstEvents.map(event => event.event_type).sort()).toEqual(['approved', 'generated', 'printed'])
  expect(await listDocuments()).toEqual([first])

  // Change source facts through the real calendar UI, not direct DB manipulation.
  await page.goto('/kalendarz')
  const lesson = await createLesson(page, fixture, 'Jazda dokumentacja')
  await page.locator('.calendar-chip').filter({ hasText: lesson.name }).click()
  const session = page.getByRole('dialog')
  await session.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendance = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/attendance', 'PUT')
  await session.getByRole('button', { name: 'Potwierdź obecność' }).click()
  const recorded = await attendance
  expect(recorded.status()).toBe(200)
  expect(recorded.request().postDataJSON()).toEqual({ status: 'present' })
  expect(recorded.request().headers()['if-match']).toBe('"v1"')
  const completion = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/complete', 'POST')
  await expect(session.getByRole('button', { name: 'Zakończ jazdę' })).toBeEnabled()
  await session.getByRole('button', { name: 'Zakończ jazdę' }).click()
  const completed = await completion
  expect(completed.status()).toBe(200)
  expect(completed.request().headers()['if-match']).toBe(recorded.headers()['etag'])
  expect(completed.request().headers()['idempotency-key']).toBeTruthy()
  await expect(session.getByTestId('current-practical-minutes')).toHaveText('60 min')
  await session.getByRole('button', { name: 'Zamknij', exact: true }).click()
  expect((await getJson(page, '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours')).current_osk.practical_minutes).toBe(60)

  await page.goto(studentUrl)
  await expect(card.locator('.status-pill')).toHaveText('Wymaga regeneracji')
  await expect(card.getByRole('button', { name: 'Potwierdź wydruk' })).toBeDisabled()
  await expect(card.locator('input[type="file"]')).toBeDisabled()
  await expect(card.getByRole('button', { name: 'Pobierz PDF', exact: true })).toBeEnabled()
  expect(await listDocuments()).toEqual([first])
  expect(await getJson(page, eventsPath(first.id))).toEqual(firstEvents)
  const changedPreview = await getJson(page, previewPath)
  expect(changedPreview.totals.combined_practical_minutes).toBe(60)
  expect(changedPreview.evidence_bundle_hash).not.toBe(first.evidence_bundle_hash)
  expect(changedPreview.latest_document).toMatchObject({ id: first.id, revision: 1 })
  await expect(card.locator('.formal-doc-warning')).toContainText('Bieżące dane źródłowe różnią się od ostatniej rewizji.')
  await expect(card.locator('.formal-doc-warning')).toContainText('Stary dokument pozostaje w historii')
  const second = await approveRevision(changedPreview, 2, 'Zatwierdź nową rewizję')
  expect(second.id).not.toBe(first.id)
  expect(second.content_hash).not.toBe(first.content_hash)
  const revisions = await listDocuments()
  expect(revisions).toHaveLength(2)
  expect(revisions.find(document => document.revision === 1)).toEqual(first)
  expect(revisions.find(document => document.revision === 2)).toEqual(second)
  await page.reload()
  await expect(card.locator('.formal-doc-current')).toContainText('R2')
  await expect(card.locator('.status-pill')).toHaveText('Aktualny')
  const secondBytes = await downloadRevision(second, card.getByRole('button', { name: 'Pobierz PDF', exact: true }))
  expect(secondBytes.equals(firstBytes)).toBe(false)
  expect((await getJson(page, eventsPath(second.id))).map(event => event.event_type).sort()).toEqual(['approved', 'generated'])
  const old = card.locator('.formal-doc-revision-row').filter({ hasText: 'R1' })
  await expect(old).toHaveCount(1)
  const oldBytes = await downloadRevision(first, old.getByRole('button', { name: 'Pobierz', exact: true }))
  expect(oldBytes.equals(firstBytes)).toBe(true)
  await old.getByRole('button', { name: 'Historia', exact: true }).click()
  await expect(history.getByRole('heading', { name: 'Karta szkolenia · R1' })).toBeVisible()
  await expect(history.locator('.formal-doc-event-row')).toHaveCount(3)
  await expect(history).toContainText('Wydrukowano')
  expect(await getJson(page, eventsPath(first.id))).toEqual(firstEvents)
  expect(providerCalls).toEqual([])
})


test('staff calendar publishes replaces and withdraws a real learner offer', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'learner-publication-ui')
  // Choose a future Warsaw day from the actual runtime clock, not the fixed UI clock.
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  await page.clock.setFixedTime(new Date(day + 'T09:00:00Z'))
  await page.goto('/kalendarz')
  await page.goto('/ustawienia')
  await expect(page.getByRole('heading', { name: 'Rezerwacja jazd przez kursantów' })).toBeVisible()
  await expect(page.locator('.settings-booking-card').getByText('Wyłączone', { exact: true })).toBeVisible()
  await page.goto('/kalendarz')
  await expect(page.locator('meta[name="learner-booking-enabled"]')).toHaveAttribute('content', 'false')
  await page.goto('/ustawienia')
  page.once('dialog', dialog => dialog.accept())
  const enablement = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enablement).status()).toBe(200)
  await expect(page.locator('.settings-booking-card').getByText('Włączone', { exact: true })).toBeVisible()
  await page.goto('/kalendarz')
  await expect(page.locator('meta[name="learner-booking-enabled"]')).toHaveAttribute('content', 'true')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  const detail = panel.getByTestId('availability-detail')
  const offer = detail.getByTestId('learner-publication-panel')
  const status = offer.getByTestId('learner-publication-status')
  const root = '/api/v1/availability-slots'
  await panel.getByRole('button', { name: 'Publikuj termin' }).click()
  await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
  await detail.getByLabel('Pojazd terminu').selectOption(fixture.vehicle.id)
  await detail.getByLabel('Lokalizacja terminu').selectOption(fixture.location.id)
  await detail.getByLabel('Początek terminu').fill(day + 'T10:00')
  await detail.getByLabel('Koniec terminu').fill(day + 'T11:00')
  const created = responseFor(page, root, 'POST')
  await detail.getByRole('button', { name: 'Zapisz termin' }).click()
  const createdResponse = await created
  expect(createdResponse.status()).toBe(201)
  const slot = await createdResponse.json()
  const path = root + '/' + slot.id + '/learner-publication'
  const open = async () => {
    await panel.locator('[data-slot-id="' + slot.id + '"]').getByRole('button', { name: 'Szczegóły terminu' }).click()
    await expect(status).toBeVisible()
  }
  await expect(detail).toHaveCount(0)
  await open()
  await expect(status).toHaveText('Termin nieudostępniony')
  async function publish(version) {
    await offer.getByLabel('Kategoria prawa jazdy').selectOption(fixture.instructor.category_ids[0])
    await expect(offer.getByRole('button', { name: 'Udostępnij kursantom' })).toBeDisabled()
    const preview = responseFor(page, path + '/preview')
    await offer.getByRole('button', { name: 'Sprawdź możliwość publikacji' }).click()
    expect((await preview).status()).toBe(200)
    const pending = responseFor(page, path, 'POST')
    await offer.getByRole('button', { name: 'Udostępnij kursantom' }).click()
    const response = await pending
    expect(response.status()).toBe(200)
    expect(response.request().headers()['if-match']).toBe('"v' + version + '"')
    expect(response.request().headers()['idempotency-key']).toBeTruthy()
    const publication = await response.json()
    await expect(status).toHaveText('Oferta opublikowana')
    return publication
  }
  const first = await publish(1)
  await detail.getByRole('button', { name: 'Edytuj termin' }).click()
  await detail.getByLabel('Koniec terminu').fill(day + 'T11:30')
  const edited = responseFor(page, root + '/' + slot.id, 'PATCH')
  await detail.getByRole('button', { name: 'Zapisz termin' }).click()
  expect((await edited).status()).toBe(200)
  await expect(detail).toHaveCount(0)
  await open()
  await expect(status).toHaveText('Oferta nieaktualna — zmieniono termin')
  const second = await publish(2)
  expect(second.id).not.toBe(first.id)
  await page.reload()
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  await open()
  await expect(status).toHaveText('Oferta opublikowana')
  page.once('dialog', dialog => dialog.accept())
  const withdrawn = responseFor(page, path + '/' + second.id + '/withdraw', 'POST')
  await offer.getByRole('button', { name: 'Wycofaj ofertę dla kursantów' }).click()
  const result = await withdrawn
  expect(result.status()).toBe(200)
  expect((await result.json()).withdrawn_at).toBeTruthy()
  await expect(status).toHaveText('Termin nieudostępniony')
  expect(await getJson(page, path)).toMatchObject({ slot_id: slot.id, slot_version: 2, publication: null })
  await expect(panel.locator('[data-slot-id="' + slot.id + '"]').getByTestId('availability-status')).toHaveText('Wolny')
  expect((await getJson(page, '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours')).current_osk.practical_minutes).toBe(0)
  expect(providerCalls).toEqual([])
})



test('staff previews and atomically publishes selected learner slots in bulk', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'bulk-learner-publication')
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  await page.clock.setFixedTime(new Date(day + 'T09:00:00Z'))
  await page.goto('/ustawienia')
  await expect(page.getByRole('heading', { name: 'Rezerwacja jazd przez kursantów' })).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
  const enablement = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enablement).status()).toBe(200)
  await expect(page.locator('.settings-booking-card').getByText('Włączone', { exact: true })).toBeVisible()

  await page.goto('/kalendarz')
  await expect(page.locator('meta[name="learner-booking-enabled"]')).toHaveAttribute('content', 'true')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  const detail = panel.getByTestId('availability-detail')
  const root = '/api/v1/availability-slots'

  async function createSlot(start, end) {
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Pojazd terminu').selectOption(fixture.vehicle.id)
    await detail.getByLabel('Lokalizacja terminu').selectOption(fixture.location.id)
    await detail.getByLabel('Początek terminu').fill(day + 'T' + start)
    await detail.getByLabel('Koniec terminu').fill(day + 'T' + end)
    const created = responseFor(page, root, 'POST')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    const response = await created
    expect(response.status()).toBe(201)
    return response.json()
  }

  const first = await createSlot('10:00', '11:00')
  const second = await createSlot('12:00', '13:00')
  const firstRow = panel.locator('[data-slot-id="' + first.id + '"]')
  const secondRow = panel.locator('[data-slot-id="' + second.id + '"]')
  await firstRow.getByTestId('bulk-publication-slot-select').check()
  await secondRow.getByTestId('bulk-publication-slot-select').check()
  const bulk = panel.getByTestId('bulk-learner-publication')
  await expect(bulk).toContainText('Wybrano 2')
  await bulk.getByLabel('Kategoria prawa jazdy dla wybranych terminów').selectOption(fixture.instructor.category_ids[0])

  const preview = responseFor(page, root + '/learner-publications/preview-bulk', 'POST')
  await bulk.getByTestId('preview-bulk-publication').click()
  expect((await preview).status()).toBe(200)
  await expect(bulk.getByTestId('bulk-publication-preview')).toContainText('Zweryfikowano 2')
  expect((await getJson(page, root + '/' + first.id + '/learner-publication')).publication).toBeNull()
  expect((await getJson(page, root + '/' + second.id + '/learner-publication')).publication).toBeNull()

  page.once('dialog', dialog => dialog.accept())
  const publishing = responseFor(page, root + '/learner-publications/bulk', 'POST')
  await bulk.getByTestId('publish-bulk-publication').click()
  const response = await publishing
  expect(response.status()).toBe(200)
  const result = await response.json()
  expect(result.count).toBe(2)
  expect(result.publications).toHaveLength(2)
  expect(new Set(result.publications.map(item => item.slot_id))).toEqual(new Set([first.id, second.id]))
  expect((await getJson(page, root + '/' + first.id + '/learner-publication')).publication).not.toBeNull()
  expect((await getJson(page, root + '/' + second.id + '/learner-publication')).publication).not.toBeNull()
  await expect(panel.getByTestId('bulk-learner-publication')).toHaveCount(0)
  await expect(panel).toContainText('Udostępniono kursantom 2 terminów.')
  expect(providerCalls).toEqual([])
})


test('staff searches availability slots by Warsaw day and assigned vehicle', async ({ page }) => {
  const fixture = await calendarFixture(page, 'availability-slot-filters')
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  const nextDayDate = new Date(day + 'T12:00:00Z')
  nextDayDate.setDate(nextDayDate.getDate() + 1)
  const nextDay = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(nextDayDate)
  await page.clock.setFixedTime(new Date(day + 'T07:00:00Z'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  const root = '/api/v1/availability-slots'

  async function createSlot(date, time, withVehicle) {
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    const detail = panel.getByTestId('availability-detail')
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Pojazd terminu').selectOption(withVehicle ? fixture.vehicle.id : '')
    await detail.getByLabel('Początek terminu').fill(date + 'T' + time)
    const endHour = String(Number(time.slice(0, 2)) + 1).padStart(2, '0')
    await detail.getByLabel('Koniec terminu').fill(date + 'T' + endHour + ':00')
    const pending = responseFor(page, root, 'POST')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    expect((await pending).status()).toBe(201)
    await expect(detail).toHaveCount(0)
  }

  await createSlot(day, '10:00', true)
  await createSlot(nextDay, '10:00', false)
  const rows = panel.getByTestId('availability-slot')
  await expect(rows).toHaveCount(2)

  await panel.getByLabel('Dzień', { exact: true }).fill(day)
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText('Wolny')

  await panel.getByLabel('Dzień', { exact: true }).fill('')
  await panel.getByLabel('Filtr pojazdu').selectOption(fixture.vehicle.id)
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText('Toyota Yaris')

  await panel.getByLabel('Filtr pojazdu').selectOption('')
  await panel.getByLabel('Dzień', { exact: true }).fill(nextDay)
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText('Bez pojazdu')

  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 1 z 2 terminów')
  await panel.getByRole('button', { name: 'Wyczyść filtry' }).click()
  await expect(rows).toHaveCount(2)
  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 2 z 2 terminów')
  await expect(panel.getByLabel('Dzień', { exact: true })).toHaveValue('')
  await expect(panel.getByLabel('Filtr pojazdu')).toHaveValue('')
  await expect(panel.getByLabel('Status')).toHaveValue('all')
})

test('staff generates weekly availability from the calendar without publishing learner offers', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-availability-ui')
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  await page.clock.setFixedTime(new Date(day + 'T09:00:00Z'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  const detail = panel.getByTestId('availability-detail')
  const root = '/api/v1/availability-slots'
  async function generate() {
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Pojazd terminu').selectOption(fixture.vehicle.id)
    await detail.getByLabel('Początek terminu').fill(day + 'T10:00')
    await detail.getByLabel('Koniec terminu').fill(day + 'T11:00')
    await detail.getByLabel('Liczba tygodni (co tydzień)').fill('3')
    page.once('dialog', dialog => dialog.accept())
    const pending = responseFor(page, root + '/generate-weekly', 'POST')
    await detail.getByRole('button', { name: 'Generuj terminy tygodniowe' }).click()
    const result = await pending
    expect(result.status()).toBe(201)
    expect(result.request().headers()['idempotency-key']).toBeTruthy()
    await expect(detail).toHaveCount(0)
    return result.json()
  }
  const first = await generate()
  expect(first.created).toHaveLength(3)
  expect(first.skipped).toBe(0)
  await expect(panel.getByRole('status')).toContainText('Utworzono: 3')
  expect(first.created.every(slot => slot.status === 'available' && !slot.booked_student_id)).toBe(true)
  const second = await generate()
  expect(second).toEqual({ created: [], skipped: 3 })
  await expect(panel.getByRole('status')).toContainText('Pominięto z powodu kolizji: 3')
  const persisted = await getJson(page, root)
  expect(persisted.filter(slot => first.created.some(created => created.id === slot.id))).toHaveLength(3)
})


test('staff edits and reloads a persistent weekly instructor template', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-template-editor')
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await panel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const editor = page.getByTestId('weekly-template-editor')
  await editor.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  const path = '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template'
  await editor.getByRole('button', { name: 'Dodaj przedział' }).click()
  const row = editor.getByTestId('weekly-interval')
  await row.getByLabel('Dzień tygodnia').selectOption('3')
  await row.getByLabel('Od', { exact: true }).fill('09:00')
  await row.getByLabel('Do', { exact: true }).fill('12:00')
  const pending = responseFor(page, path, 'PUT')
  await editor.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await pending).status()).toBe(200)
  await expect(editor.getByRole('status')).toContainText('Grafik tygodniowy zapisany')
  await page.reload()
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  await panel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  await editor.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await expect(row.getByLabel('Dzień tygodnia')).toHaveValue('3')
  await expect(row.getByLabel('Do', { exact: true })).toHaveValue('12:00')
  await row.getByRole('button', { name: 'Usuń przedział' }).click()
  const cleared = responseFor(page, path, 'PUT')
  await editor.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await cleared).status()).toBe(200)
  expect(await getJson(page, path)).toEqual({ intervals: [] })
})


test('staff generates individual availability slots from a saved instructor template', async ({ page }) => {
  const fixture = await calendarFixture(page, 'template-generation-ui')
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  const weekday = new Date(day + 'T12:00:00Z').getUTCDay() || 7
  await page.clock.setFixedTime(new Date(day + 'T09:00:00Z'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await panel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const editor = page.getByTestId('weekly-template-editor')
  await editor.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await editor.getByRole('button', { name: 'Dodaj przedział' }).click()
  const row = editor.getByTestId('weekly-interval')
  await row.getByLabel('Dzień tygodnia').selectOption(String(weekday))
  await row.getByLabel('Od', { exact: true }).fill('09:00')
  await row.getByLabel('Do', { exact: true }).fill('11:30')
  const generator = editor.getByTestId('template-generator')
  await expect(generator.getByRole('button', { name: 'Generuj z grafiku' })).toBeDisabled()
  await editor.getByRole('button', { name: 'Zapisz grafik' }).click()
  await expect(editor.getByRole('status')).toContainText('Grafik tygodniowy zapisany')
  await generator.getByLabel('Data od').fill(day)
  await generator.getByLabel('Data do').fill(day)
  await generator.getByLabel('Długość terminu (minuty)').fill('60')
  await generator.getByLabel('Pojazd generatora').selectOption(fixture.vehicle.id)
  await generator.getByLabel('Lokalizacja generatora').selectOption(fixture.location.id)
  const path = '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template/generate'
  async function generate() {
    page.once('dialog', dialog => dialog.accept())
    const pending = responseFor(page, path, 'POST')
    await generator.getByRole('button', { name: 'Generuj z grafiku' }).click()
    const result = await pending
    expect(result.status()).toBe(201)
    expect(result.request().headers()['idempotency-key']).toBeTruthy()
    return result.json()
  }
  const first = await generate()
  expect(first.created).toHaveLength(2)
  expect(first.skipped).toBe(0)
  await expect(editor.getByRole('status')).toContainText('Utworzono: 2')
  await expect(panel.locator('[data-slot-id="' + first.created[0].id + '"]')).toBeVisible()
  expect(first.created.every(slot => slot.status === 'available' && !slot.booked_student_id)).toBe(true)
  expect(await generate()).toEqual({ created: [], skipped: 2 })
  await expect(editor.getByRole('status')).toContainText('Pominięto z powodu kolizji: 2')
})


test('staff manages instructor absences and cannot create overlapping availability', async ({ page }) => {
  const fixture = await calendarFixture(page, 'absence-editor')
  const day = new Intl.DateTimeFormat('sv-SE', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date(Date.now() + 2 * 86400000))
  await page.clock.setFixedTime(new Date(day + 'T09:00:00Z'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  const editor = page.getByTestId('instructor-absence-editor')
  const path = '/api/v1/instructors/' + fixture.instructor.id + '/absences'
  async function open() {
    await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
    await editor.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
  }
  async function save() {
    page.once('dialog', dialog => dialog.accept())
    const pending = responseFor(page, path, 'PUT')
    await editor.getByRole('button', { name: 'Zapisz nieobecności' }).click()
    expect((await pending).status()).toBe(200)
    await expect(editor.getByRole('status')).toContainText('Nieobecności zapisane')
  }
  await open()
  await editor.getByRole('button', { name: 'Dodaj nieobecność' }).click()
  const row = editor.getByTestId('absence-interval')
  await row.getByLabel('Początek nieobecności').fill(day + 'T09:00')
  await row.getByLabel('Koniec nieobecności').fill(day + 'T12:00')
  await save()
  await page.reload()
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  await open()
  await expect(row.getByLabel('Początek nieobecności')).toHaveValue(day + 'T09:00')
  await expect(row.getByLabel('Koniec nieobecności')).toHaveValue(day + 'T12:00')
  await panel.getByRole('button', { name: 'Zamknij nieobecności' }).click()
  await panel.getByRole('button', { name: 'Publikuj termin' }).click()
  const detail = panel.getByTestId('availability-detail')
  await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
  await detail.getByLabel('Początek terminu').fill(day + 'T10:00')
  await detail.getByLabel('Koniec terminu').fill(day + 'T11:00')
  const rejected = responseFor(page, '/api/v1/availability-slots', 'POST')
  await detail.getByRole('button', { name: 'Zapisz termin' }).click()
  expect((await rejected).status()).toBe(409)
  await expect(panel.getByRole('alert')).toBeVisible()
  await panel.getByRole('button', { name: 'Odśwież terminy' }).click()
  await open()
  await row.getByRole('button', { name: 'Usuń nieobecność' }).click()
  await save()
  expect(await getJson(page, path)).toEqual({ intervals: [] })
})


test('instructor absence editor previews existing schedule conflicts without mutation', async ({ page }) => {
  const fixture = await calendarFixture(page, 'absence-conflict-preview')
  const lesson = await createLesson(page, fixture, 'Jazda do przeniesienia', '10:00')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
  const editor = page.getByTestId('instructor-absence-editor')
  await editor.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
  await editor.getByRole('button', { name: 'Dodaj nieobecność' }).click()
  const row = editor.getByTestId('absence-interval')
  await row.getByLabel('Początek nieobecności').fill('2026-09-15T09:00')
  await row.getByLabel('Koniec nieobecności').fill('2026-09-15T12:00')
  const preview = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
  await editor.getByRole('button', { name: 'Sprawdź kolizje wszystkich nieobecności' }).click()
  const response = await preview
  expect(response.status()).toBe(200)
  const data = await response.json()
  expect(data.truncated).toBe(false)
  expect(data.conflicts).toContainEqual(expect.objectContaining({
    kind: 'driving_lesson',
    id: lesson.id,
    status: 'planned',
  }))
  await expect(editor).toContainText('Istniejące terminy w przedziale')
  await expect(editor).toContainText('Jazda')
  await expect(editor).toContainText('Plan przełożenia jazd')
  expect(await getJson(page, '/api/v1/calendar/events?event_type%5B%5D=driving_lesson')).toEqual(expect.arrayContaining([
    expect.objectContaining({ source_id: lesson.source_id, status: 'planned' }),
  ]))
});

test('instructor absence planner atomically reschedules conflicting practical lessons before saving absence', async ({ page }) => {
  const fixture = await calendarFixture(page, 'absence-resolution-plan')
  const lesson = await createLesson(page, fixture, 'Jazda do przełożenia', '10:00')
  const replacement = await createInstructor(page, fixture.location, 'absence-resolution-replacement')
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
  const editor = page.getByTestId('instructor-absence-editor')
  await editor.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
  await editor.getByRole('button', { name: 'Dodaj nieobecność' }).click()
  const row = editor.getByTestId('absence-interval')
  await row.getByLabel('Początek nieobecności').fill('2026-09-15T09:00')
  await row.getByLabel('Koniec nieobecności').fill('2026-09-15T12:00')
  const preview = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
  await editor.getByRole('button', { name: 'Sprawdź kolizje wszystkich nieobecności' }).click()
  expect((await preview).status()).toBe(200)
  await expect(editor.getByText('Plan przełożenia jazd')).toBeVisible()
  await expect(editor).toContainText('Jazda do przełożenia')
  await editor.getByTestId('absence-resolution-instructor').selectOption(replacement.id)
  const resolvePath = '/api/v1/instructors/' + fixture.instructor.id + '/absences/resolve'
  page.once('dialog', dialog => dialog.accept())
  const resolved = responseFor(page, resolvePath, 'POST')
  await editor.getByRole('button', { name: 'Przenieś jazdy i zapisz nieobecności atomowo' }).click()
  const response = await resolved
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  expect(await response.json()).toMatchObject({ rescheduled_count: 1 })
  await expect(editor.getByRole('status')).toContainText('atomowo przeplanowano 1 jazd')
  const detail = await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.source_id)
  expect(detail).toMatchObject({ instructor_id: replacement.id, status: 'planned', version: 2 })
  const absences = await getJson(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
  expect(absences.intervals).toHaveLength(1)
  expect(await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')).toEqual(expect.arrayContaining([
    expect.objectContaining({ source_id: lesson.source_id, instructor_id: replacement.id, status: 'planned' }),
  ]))
})

test('calendar ICS export downloads scoped redacted events from real backend', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-ics-export')
  await createLesson(page, fixture, 'Prywatna nazwa jazdy')
  await page.getByRole('button', { name: 'Eksportuj kalendarz (ICS)', exact: true }).click()
  const editor = page.getByTestId('calendar-export')
  await editor.getByLabel('Eksport od', { exact: true }).fill('2026-09-15')
  await editor.getByLabel('Eksport do (włącznie)', { exact: true }).fill('2026-09-14')
  await editor.getByRole('button', { name: 'Pobierz plik ICS' }).click()
  await expect(editor.getByRole('alert')).toContainText('93 dni')
  await editor.getByLabel('Eksport do (włącznie)', { exact: true }).fill('2026-09-15')
  await editor.getByLabel('Pracownik eksportu').selectOption(fixture.instructor.id)
  const pending = page.waitForEvent('download')
  const response = responseFor(page, '/api/v1/calendar/export.ics')
  await editor.getByRole('button', { name: 'Pobierz plik ICS' }).click()
  const exported = await response
  expect(exported.status()).toBe(200)
  expect(new URL(exported.url()).searchParams.get('staff_id')).toBe(fixture.instructor.id)
  const download = await pending
  expect(download.suggestedFilename()).toBe('osk-calendar.ics')
  const body = await readFile(await download.path(), 'utf8')
  expect(body).toContain('BEGIN:VCALENDAR\r\n')
  expect(body).toContain('SUMMARY:Jazda szkoleniowa')
  expect(body).not.toContain('Prywatna nazwa jazdy')
  expect(body.match(/BEGIN:VEVENT/g)).toHaveLength(1)
  await expect(editor).toHaveCount(0)
})


test('calendar subscription UI explicitly enables, rotates and revokes private address', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-subscription-ui')
  await page.getByRole('button', { name: 'Subskrypcje kalendarza', exact: true }).click()
  const panel = page.getByTestId('calendar-subscription')
  await panel.getByLabel('Pracownik subskrypcji').selectOption(fixture.instructor.id)
  await expect(panel.getByRole('status')).toHaveText('Subskrypcja nieaktywna')
  await panel.getByRole('button', { name: 'Włącz subskrypcję' }).click()
  await expect(panel.getByRole('status')).toHaveText('Subskrypcja nieaktywna')
  await panel.getByRole('button', { name: 'Potwierdź zmianę subskrypcji' }).click()
  await expect(panel.getByRole('status')).toHaveText('Subskrypcja aktywna')
  const field = panel.getByLabel('Prywatny adres ICS')
  await expect(field).toBeVisible()
  const first = await field.inputValue()
  expect(new URL(first).searchParams.get('token')).toMatch(/^[a-f0-9]{64}$/)
  expect((await page.request.get(first)).status()).toBe(200)
  await panel.getByRole('button', { name: 'Odnów adres' }).click()
  await panel.getByRole('button', { name: 'Potwierdź zmianę subskrypcji' }).click()
  await expect(field).not.toHaveValue(first)
  await expect(field).toBeVisible()
  const next = await field.inputValue()
  expect((await page.request.get(first)).status()).toBe(404)
  expect((await page.request.get(next)).status()).toBe(200)
  await panel.getByRole('button', { name: 'Wyłącz subskrypcję' }).click()
  await panel.getByRole('button', { name: 'Potwierdź zmianę subskrypcji' }).click()
  await expect(panel.getByRole('status')).toHaveText('Subskrypcja nieaktywna')
  await expect(field).toHaveCount(0)
  expect((await page.request.get(next)).status()).toBe(404)
})


test('theory completion replay with the same idempotency key credits theory minutes only once', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'theory-idempotency')
  const coursePath = '/api/v1/course-enrollments/' + fixture.courseId
  const hoursPath = coursePath + '/training-hours'
  const sessionPath = id => '/api/v1/training-sessions/' + id
  const item = await dashboardMutation(page, coursePath + '/training-sessions', {
    session_type: 'theory',
    starts_at: '2026-09-15T12:00:00+02:00',
    ends_at: '2026-09-15T12:15:00+02:00',
    instructor_id: fixture.instructor.id,
  })
  expect(item).toMatchObject({ session_type: 'theory', status: 'planned', version: 1, duration_minutes: 15 })
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 0, practical_minutes: 0 })

  await page.goto('/kursanci/' + fixture.studentId)
  const tab = page.getByRole('tab', { name: 'Sesje teorii', exact: true })
  await expect(tab).toBeVisible()
  await tab.click()
  const panel = page.getByTestId('theory-sessions-panel')
  const row = panel.getByTestId('theory-session-row').filter({ hasText: '12:00' })
  await expect(row).toHaveCount(1)
  const detailResponse = responseFor(page, sessionPath(item.id))
  await row.getByRole('button', { name: 'Szczegóły', exact: true }).click()
  expect((await detailResponse).status()).toBe(200)
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendanceResponse = responseFor(page, sessionPath(item.id) + '/attendance', 'PUT')
  await dialog.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
  const attendance = await attendanceResponse
  expect(attendance.status()).toBe(200)
  expect(attendance.request().headers()['if-match']).toBe('"v1"')
  expect(attendance.headers()['etag']).toBe('"v2"')

  const completionResponse = responseFor(page, sessionPath(item.id) + '/complete', 'POST')
  await dialog.getByRole('button', { name: 'Zakończ sesję teorii', exact: true }).click()
  const completed = await completionResponse
  expect(completed.status()).toBe(200)
  expect(completed.request().headers()['if-match']).toBe('"v2"')
  const completionRequest = completed.request()
  const completionKey = completionRequest.headers()['idempotency-key']
  expect(completionKey).toBeTruthy()
  const completionBody = completionRequest.postDataJSON()
  expect(await completed.json()).toMatchObject({ id: item.id, status: 'completed', version: 3, duration_minutes: 15 })
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 15, practical_minutes: 0 })

  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const replay = await page.request.post(sessionPath(item.id) + '/complete', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrf,
      'Idempotency-Key': completionKey,
      'If-Match': completionRequest.headers()['if-match'],
    },
    data: completionBody,
  })
  expect(replay.status()).toBe(200)
  expect(await replay.json()).toMatchObject({ id: item.id, status: 'completed', version: 3, duration_minutes: 15 })
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 15, practical_minutes: 0 })

  await page.reload()
  await tab.click()
  await expect(panel.getByTestId('theory-session-row')).toHaveCount(1)
  const persistedDetail = responseFor(page, sessionPath(item.id))
  await panel.getByTestId('theory-session-row').getByRole('button', { name: 'Szczegóły', exact: true }).click()
  expect((await persistedDetail).status()).toBe(200)
  await expect(dialog.getByTestId('training-session-status')).toHaveText('Zakończona')
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('15 min')
  expect((await getJson(page, hoursPath)).current_osk).toEqual({ theory_minutes: 15, practical_minutes: 0 })
  expect(providerCalls).toEqual([])
})


test('weekly instructor planner groups lessons by instructor and starts a prefilled quick lesson from a day lane', async ({ page }) => {
  const fixture = await calendarFixture(page, 'instructor-week-planner')
  await createLesson(page, fixture, 'Zajęty termin instruktora', '08:00')
  const drivingLessonFilter = page.locator('.filter-section').filter({ hasText: 'Rodzaje' }).getByRole('checkbox').nth(1)
  await drivingLessonFilter.uncheck()
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()

  const board = page.getByTestId('instructor-week-board')
  await expect(board).toBeVisible()
  const column = board.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  await expect(column).toBeVisible()
  const workload = column.getByTestId('instructor-week-workload')
  await expect(workload).toContainText('Jazdy: 1')
  await expect(workload).toContainText('zaplanowane: 1')
  await expect(workload).toContainText('zakończone: 0')
  await expect(workload).toContainText('1 h')

  const quickAdd = column.getByRole('button', { name: /Dodaj jazdę: Jan Instruktor · 2026-09-15/ })
  await expect(quickAdd).toBeEnabled()
  await expect(quickAdd).toContainText('09:00')
  await expect(column.getByText('Zajęty termin instruktora')).toHaveCount(0)
  await quickAdd.click()

  const dialog = page.getByRole('dialog')
  await expect(dialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('09:00')

  await dialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda z grafiku instruktora')
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)

  const pending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  expect(await response.json()).toMatchObject({
    name: 'Jazda z grafiku instruktora',
    event_type: 'driving_lesson',
    instructor_id: fixture.instructor.id,
    student_id: fixture.studentId,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
    status: 'planned',
  })
  await expect(dialog).toHaveCount(0)
  // The disabled type filter must continue hiding driving lessons, including the new one.
  await expect(column.getByText('Jazda z grafiku instruktora')).toHaveCount(0)
  await drivingLessonFilter.check()
  await expect(column.getByText('Jazda z grafiku instruktora')).toBeVisible()
})


test('instructor weekly planner overlays saved working hours and absences for each day', async ({ page }) => {
  const fixture = await calendarFixture(page, 'instructor-availability-overlay')
  await page.clock.setFixedTime(new Date('2026-09-15T07:00:00Z'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await panel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  await template.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await template.getByRole('button', { name: 'Dodaj przedział' }).click()
  const working = template.getByTestId('weekly-interval')
  await working.getByLabel('Dzień tygodnia').selectOption('2')
  await working.getByLabel('Od', { exact: true }).fill('09:00')
  await working.getByLabel('Do', { exact: true }).fill('12:00')
  const templateSaved = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', 'PUT')
  await template.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await templateSaved).status()).toBe(200)

  await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
  const absence = page.getByTestId('instructor-absence-editor')
  await absence.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
  await absence.getByRole('button', { name: 'Dodaj nieobecność' }).click()
  const interval = absence.getByTestId('absence-interval')
  await interval.getByLabel('Początek nieobecności').fill('2026-09-15T10:00')
  await interval.getByLabel('Koniec nieobecności').fill('2026-09-15T11:00')
  page.once('dialog', dialog => dialog.accept())
  const absenceSaved = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences', 'PUT')
  await absence.getByRole('button', { name: 'Zapisz nieobecności' }).click()
  expect((await absenceSaved).status()).toBe(200)

  await page.reload()
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()
  const column = page.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  const overlay = column.getByTestId('instructor-availability-overlay')
  await expect(overlay).toBeVisible()
  const tuesday = overlay.locator('[data-overlay-day="2026-09-15"]')
  await expect(tuesday).toContainText('09:00–12:00')
  await expect(tuesday).toContainText('Nieobecny 10:00–11:00')
  await expect(overlay).toContainText('Poza grafikiem')

  const weeklyRead = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template')
  await overlay.getByRole('button', { name: 'Edytuj grafik' }).click()
  expect((await weeklyRead).status()).toBe(200)
  const availability = page.getByTestId('availability-panel')
  const weeklyEditor = page.getByTestId('weekly-template-editor')
  await expect(weeklyEditor.getByLabel('Instruktor grafiku')).toHaveValue(fixture.instructor.id)

  await page.reload()
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()
  const refreshedColumn = page.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  const refreshedOverlay = refreshedColumn.getByTestId('instructor-availability-overlay')
  const absenceRead = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
  await refreshedOverlay.getByRole('button', { name: 'Edytuj nieobecności' }).click()
  expect((await absenceRead).status()).toBe(200)
  const absenceEditor = page.getByTestId('instructor-absence-editor')
  await expect(absenceEditor.getByLabel('Instruktor nieobecności')).toHaveValue(fixture.instructor.id)
})

test('daily dispatch board reconciles instructor and vehicle lanes and surfaces incomplete assignments', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-daily-dispatch-board')
  await createLesson(page, fixture, 'Jazda kompletna', '10:00')
  const incomplete = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda bez pojazdu',
    starts_at: '2026-09-15T12:00:00+02:00',
    ends_at: '2026-09-15T13:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    location_id: fixture.location.id,
  })
  expect(incomplete).toMatchObject({
    name: 'Jazda bez pojazdu',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    status: 'planned',
  })

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  await expect(board).toBeVisible()
  const summary = board.locator('.dispatch-summary')
  await expect(summary.locator('div').nth(0)).toContainText('2')
  await expect(summary.locator('div').nth(1)).toContainText('1')
  await expect(summary.locator('div').nth(2)).toContainText('0')
  await expect(summary.locator('div').nth(3)).toContainText('1')
  await expect(board).toContainText('Wymaga przydziału')
  await expect(board).toContainText('Brak pojazdu')

  const instructorLane = board.getByTestId('dispatch-instructor-group')
  const vehicleLane = board.getByTestId('dispatch-vehicle-group')
  await expect(summary).toHaveAttribute('aria-live', 'polite')
  await expect(instructorLane.getByRole('group', { name: 'Instruktor Jan Instruktor, 2 jazd' })).toBeVisible()
  await expect(vehicleLane.getByRole('group', { name: `Pojazd ${fixture.vehicle.make} ${fixture.vehicle.model}, ${fixture.vehicle.registration_number}, 1 jazd` })).toBeVisible()
  await expect(instructorLane.getByRole('button', { name: /^Jazda\. Jazda kompletna\./ })).toBeVisible()
  await expect(instructorLane).toContainText('Jazda kompletna')
  await expect(instructorLane).toContainText('Jazda bez pojazdu')
  await expect(vehicleLane).toContainText('Jazda kompletna')
  await expect(vehicleLane).not.toContainText('Jazda bez pojazdu')

  await board.locator('.dispatch-unassigned').locator('button.dispatch-lesson-open').click()
  await expect(page.getByRole('dialog', { name: /Jazda bez pojazdu/ })).toBeVisible()
})

test('daily dispatch shows published instructor and vehicle availability in OSK local time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'daily-dispatch-published-availability')
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    if (url.pathname !== '/api/v1/availability-slots') return route.continue()
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'dispatch-instructor-slot',
          status: 'available',
          instructor_id: fixture.instructor.id,
          vehicle_id: null,
          location_id: null,
          starts_at: '2026-09-15T10:00:00.000Z',
          ends_at: '2026-09-15T11:00:00.000Z',
        },
        {
          id: 'dispatch-vehicle-slot',
          status: 'available',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: null,
          starts_at: '2026-09-15T12:00:00.000Z',
          ends_at: '2026-09-15T13:00:00.000Z',
        },
      ]),
    })
  })

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const instructorWindows = board.getByTestId('dispatch-instructor-availability-' + fixture.instructor.id)
  const vehicleWindows = board.getByTestId('dispatch-vehicle-availability-' + fixture.vehicle.id)
  await expect(instructorWindows).toContainText('12:00–13:00')
  await expect(vehicleWindows).toContainText('14:00–15:00')
  await expect(board).toContainText('podglądem planu, nie rezerwacją')
})

test.describe('daily dispatch availability-window handoff uses a non-OSK browser timezone', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('daily dispatch availability-window drop prepares OSK-local lesson draft without saving before confirmation', async ({ page }) => {
  const fixture = await calendarFixture(page, 'daily-dispatch-availability-drop')
  const targetInstructor = await createInstructor(page, fixture.location, 'daily-dispatch-slot-instructor')
  const lessonPatchRequests = []
  page.on('request', request => {
    if (request.method() === 'PATCH' && new URL(request.url()).pathname.startsWith('/api/v1/training-sessions/')) {
      lessonPatchRequests.push(request.url())
    }
  })
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    if (url.pathname !== '/api/v1/availability-slots') return route.continue()
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'daily-dispatch-target-instructor-slot',
          status: 'available',
          instructor_id: targetInstructor.id,
          vehicle_id: null,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T10:00:00.000Z',
          ends_at: '2026-09-15T11:30:00.000Z',
        },
        {
          id: 'daily-dispatch-target-vehicle-slot',
          status: 'available',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T12:00:00.000Z',
          ends_at: '2026-09-15T13:30:00.000Z',
        },
        {
          id: 'daily-dispatch-short-instructor-slot',
          status: 'available',
          instructor_id: targetInstructor.id,
          vehicle_id: null,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T14:00:00.000Z',
          ends_at: '2026-09-15T14:30:00.000Z',
        },
      ]),
    })
  })

  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarLoaded).status()).toBe(200)
  const firstLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda do okna instruktora',
    starts_at: '2026-09-15T08:00:00.000Z',
    ends_at: '2026-09-15T09:00:00.000Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const firstCard = board.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + firstLesson.id + '"]').first()
  const instructorSlot = board.getByTestId('dispatch-instructor-slot-daily-dispatch-target-instructor-slot')
  await expect(firstCard).toBeVisible()
  await expect(instructorSlot).toContainText('12:00–13:30')
  const firstEditorLoaded = responseFor(page, '/api/v1/calendar/driving-lessons/' + firstLesson.id)
  await dragLessonToTarget(firstCard, instructorSlot)
  const firstEditor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(firstEditor).toBeVisible()
  expect((await firstEditorLoaded).status()).toBe(200)
  await expect(firstEditor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T12:00')
  await expect(firstEditor.getByLabel('Instruktor')).toHaveValue(targetInstructor.id)
  const unchangedFirstLesson = await getJson(page, '/api/v1/calendar/driving-lessons/' + firstLesson.id)
  // The driving-lesson API preserves the database driver's canonical timestamp string;
  // compare the parsed instant rather than imposing ISO punctuation on the response.
  expect(Date.parse(unchangedFirstLesson.starts_at)).toBe(Date.parse('2026-09-15T08:00:00.000Z'))
  expect(unchangedFirstLesson).toMatchObject({
    instructor_id: fixture.instructor.id,
    version: 1,
  })
  expect(lessonPatchRequests).toHaveLength(0)
  const firstSave = responseFor(page, '/api/v1/training-sessions/' + firstLesson.id, 'PATCH')
  await firstEditor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  expect((await firstSave).status()).toBe(200)
  await expect(firstEditor.getByRole('status')).toContainText('Zmiana grafiku zapisana.')

  const secondLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda do okna pojazdu',
    starts_at: '2026-09-15T09:00:00.000Z',
    ends_at: '2026-09-15T10:00:00.000Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  await page.reload()
  await page.getByTestId('calendar-dispatch-view-button').click()
  const secondCard = board.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + secondLesson.id + '"]').first()
  const vehicleSlot = board.getByTestId('dispatch-vehicle-slot-daily-dispatch-target-vehicle-slot')
  await expect(secondCard).toBeVisible()
  await expect(vehicleSlot).toContainText('14:00–15:30')
  const secondEditorLoaded = responseFor(page, '/api/v1/calendar/driving-lessons/' + secondLesson.id)
  await dragLessonToTarget(secondCard, vehicleSlot)
  const secondEditor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(secondEditor).toBeVisible()
  expect((await secondEditorLoaded).status()).toBe(200)
  await expect(secondEditor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T14:00')
  await expect(secondEditor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  await expect(secondEditor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  const unchangedSecondLesson = await getJson(page, '/api/v1/calendar/driving-lessons/' + secondLesson.id)
  expect(Date.parse(unchangedSecondLesson.starts_at)).toBe(Date.parse('2026-09-15T09:00:00.000Z'))
  expect(unchangedSecondLesson).toMatchObject({
    vehicle_id: null,
    version: 1,
  })
  expect(lessonPatchRequests).toHaveLength(1)
  const secondSave = responseFor(page, '/api/v1/training-sessions/' + secondLesson.id, 'PATCH')
  await secondEditor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  expect((await secondSave).status()).toBe(200)
  await expect(secondEditor.getByRole('status')).toContainText('Zmiana grafiku zapisana.')
  expect(lessonPatchRequests).toHaveLength(2)

  const thirdLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda dłuższa niż okno',
    starts_at: '2026-09-15T13:00:00.000Z',
    ends_at: '2026-09-15T14:00:00.000Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  await page.reload()
  await page.getByTestId('calendar-dispatch-view-button').click()
  const thirdCard = board.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + thirdLesson.id + '"]').first()
  const shortSlot = board.getByTestId('dispatch-instructor-slot-daily-dispatch-short-instructor-slot')
  await expect(thirdCard).toBeVisible()
  await dragLessonToTarget(thirdCard, shortSlot)
  await expect(page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })).toHaveCount(0)
  expect(lessonPatchRequests).toHaveLength(2)
  })
})

test('A40 populated daily dispatch reflows resource names, availability and lesson actions at narrow widths', async ({ page }) => {
  const fixture = await calendarFixture(page, 'a40-populated-daily-dispatch-reflow')
  await createLesson(page, fixture, 'Jazda z bardzo długim opisem operacyjnym do sprawdzenia zawijania treści', '10:00')
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    if (url.pathname !== '/api/v1/availability-slots') return route.continue()
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'a40-dispatch-instructor-slot',
          status: 'available',
          instructor_id: fixture.instructor.id,
          vehicle_id: null,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T08:00:00.000Z',
          ends_at: '2026-09-15T09:00:00.000Z',
        },
        {
          id: 'a40-dispatch-vehicle-slot',
          status: 'available',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T10:00:00.000Z',
          ends_at: '2026-09-15T11:00:00.000Z',
        },
      ]),
    })
  })

  await page.goto('/kalendarz?view=dispatch')
  const board = page.getByTestId('calendar-dispatch-board')
  const switcher = board.getByTestId('dispatch-mobile-resource-switch')

  for (const width of [320, 360]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(switcher).toBeVisible()
    const instructorGroup = board.getByTestId('dispatch-instructor-group')
    const vehicleGroup = board.getByTestId('dispatch-vehicle-group')
    await switcher.getByRole('button', { name: /Instruktorzy/ }).click()
    await expect(instructorGroup).toBeVisible()
    await expect(instructorGroup).toContainText('Opublikowane okno')
    await expect(instructorGroup).toContainText('Jazda z bardzo długim opisem operacyjnym')
    const instructorEdit = instructorGroup.getByRole('button', { name: /Edytuj \/ przypisz jazdę:/ }).first()
    await expect(instructorEdit).toBeVisible()
    expect(await instructorEdit.evaluate(element => element.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44)
    expect(await instructorGroup.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

    await switcher.getByRole('button', { name: /Pojazdy/ }).click()
    await expect(vehicleGroup).toBeVisible()
    await expect(vehicleGroup).toContainText('Opublikowane okno')
    expect(await vehicleGroup.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  }
})

test('mobile daily dispatch board switches between instructor and vehicle resource lanes without losing assignment queue', async ({ page }) => {
  const fixture = await calendarFixture(page, 'mobile-dispatch-resource-focus')
  await createLesson(page, fixture, 'Mobilna dyspozytornia kompletna', '10:00')
  const incomplete = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Mobilna dyspozytornia bez pojazdu',
    starts_at: '2026-09-15T12:00:00+02:00',
    ends_at: '2026-09-15T13:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    location_id: fixture.location.id,
  })
  expect(incomplete).toMatchObject({ status: 'planned', vehicle_id: null })

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/kalendarz?view=dispatch')
  const board = page.getByTestId('calendar-dispatch-board')
  const resourceSwitch = board.getByTestId('dispatch-mobile-resource-switch')
  const instructors = board.getByTestId('dispatch-instructor-group')
  const vehicles = board.getByTestId('dispatch-vehicle-group')
  await expect(resourceSwitch).toBeVisible()
  await expect(resourceSwitch.getByRole('button', { name: /Instruktorzy/ })).toHaveAttribute('aria-pressed', 'true')
  await expect(instructors).toBeVisible()
  await expect(instructors).toContainText('Mobilna dyspozytornia kompletna')
  await expect(vehicles).toBeHidden()
  await expect(board.locator('.dispatch-unassigned')).toContainText('Mobilna dyspozytornia bez pojazdu')

  await resourceSwitch.getByRole('button', { name: /Pojazdy/ }).click()
  await expect(resourceSwitch.getByRole('button', { name: /Pojazdy/ })).toHaveAttribute('aria-pressed', 'true')
  await expect(vehicles).toBeVisible()
  await expect(vehicles).toContainText('Mobilna dyspozytornia kompletna')
  await expect(instructors).toBeHidden()
  await expect(board.locator('.dispatch-unassigned')).toContainText('Mobilna dyspozytornia bez pojazdu')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})
 
test('daily dispatch sorts instructor and vehicle lanes independently by actual planned workload', async ({ page }) => {
  const fixture = await calendarFixture(page, 'daily-dispatch-workload-sorting')
  const secondInstructor = await createInstructor(page, fixture.location, 'daily-dispatch-second-instructor')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 54321')

  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarLoaded).status()).toBe(200)

  const instructorHeavy = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna dyspozytornia instruktor A',
    starts_at: '2026-09-15T08:00:00+02:00',
    ends_at: '2026-09-15T11:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: secondVehicle.id,
    location_id: fixture.location.id,
  })
  const instructorLightOne = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna dyspozytornia instruktor B 1',
    starts_at: '2026-09-15T12:00:00+02:00',
    ends_at: '2026-09-15T13:00:00+02:00',
    instructor_id: secondInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const instructorLightTwo = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna dyspozytornia instruktor B 2',
    starts_at: '2026-09-15T14:00:00+02:00',
    ends_at: '2026-09-15T15:00:00+02:00',
    instructor_id: secondInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const unassignedLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna dyspozytornia bez pojazdu',
    starts_at: '2026-09-15T16:00:00+02:00',
    ends_at: '2026-09-15T17:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    location_id: fixture.location.id,
  })
  expect(instructorHeavy).toMatchObject({ instructor_id: fixture.instructor.id, vehicle_id: secondVehicle.id, status: 'planned' })
  expect(instructorLightOne).toMatchObject({ instructor_id: secondInstructor.id, vehicle_id: fixture.vehicle.id, status: 'planned' })
  expect(instructorLightTwo).toMatchObject({ instructor_id: secondInstructor.id, vehicle_id: fixture.vehicle.id, status: 'planned' })
  expect(unassignedLesson).toMatchObject({ instructor_id: fixture.instructor.id, vehicle_id: null, status: 'planned' })

  const eventsLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz?view=dispatch')
  expect((await eventsLoaded).status()).toBe(200)
  const board = page.getByTestId('calendar-dispatch-board')
  const instructorRows = board.locator('#dispatch-instructor-group > .dispatch-resource')
  const vehicleRows = board.locator('#dispatch-vehicle-group > .dispatch-resource')
  await expect(instructorRows).toHaveCount(2)
  await expect(vehicleRows).toHaveCount(2)

  const instructorIds = async () => instructorRows.evaluateAll(rows => rows.map(row => row.getAttribute('data-resource-id')))
  const vehicleIds = async () => vehicleRows.evaluateAll(rows => rows.map(row => row.getAttribute('data-resource-id')))
  const defaultInstructorOrder = await instructorIds()
  const defaultVehicleOrder = await vehicleIds()
  expect(defaultInstructorOrder).toHaveLength(2)
  expect(defaultVehicleOrder).toHaveLength(2)

  const eventReads = []
  const mutations = []
  const requests = []
  page.on('request', request => {
    const url = new URL(request.url())
    requests.push(request.method() + ' ' + url.pathname)
    if (request.method() === 'GET' && url.pathname === '/api/v1/calendar/events') eventReads.push(url.pathname)
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(request.method())
      && (url.pathname.startsWith('/api/v1/calendar/driving-lessons')
        || url.pathname.startsWith('/api/v1/training-sessions'))) {
      mutations.push(request.method() + ' ' + url.pathname)
    }
  })
  const readsBeforeSort = eventReads.length
  const requestsBeforeSort = requests.length
  await expect(board.getByLabel('Kolejność instruktorów')).toBeVisible()
  await expect(board.getByLabel('Kolejność pojazdów')).toBeVisible()

  await board.getByTestId('dispatch-instructor-sort').selectOption('least-loaded')
  expect(await instructorIds()).toEqual([secondInstructor.id, fixture.instructor.id])
  expect(await vehicleIds()).toEqual(defaultVehicleOrder)
  await expect(instructorRows.nth(0)).toHaveAttribute('aria-label', 'Instruktor Jan Instruktor, 2 jazd')
  await expect(instructorRows.nth(1)).toHaveAttribute('aria-label', 'Instruktor Jan Instruktor, 2 jazd')

  await board.getByTestId('dispatch-vehicle-sort').selectOption('least-loaded')
  expect(await vehicleIds()).toEqual([fixture.vehicle.id, secondVehicle.id])
  expect(await instructorIds()).toEqual([secondInstructor.id, fixture.instructor.id])

  await board.getByTestId('dispatch-instructor-sort').selectOption('most-loaded')
  expect(await instructorIds()).toEqual([fixture.instructor.id, secondInstructor.id])
  expect(await vehicleIds()).toEqual([fixture.vehicle.id, secondVehicle.id])
  await board.getByTestId('dispatch-vehicle-sort').selectOption('most-loaded')
  expect(await vehicleIds()).toEqual([secondVehicle.id, fixture.vehicle.id])

  await board.getByTestId('dispatch-instructor-sort').selectOption('default')
  await board.getByTestId('dispatch-vehicle-sort').selectOption('default')
  expect(await instructorIds()).toEqual(defaultInstructorOrder)
  expect(await vehicleIds()).toEqual(defaultVehicleOrder)
  await expect(board.locator('.dispatch-unassigned')).toContainText('Dzienna dyspozytornia bez pojazdu')
  const secondInstructorLane = board.locator('#dispatch-instructor-group [data-resource-id="' + secondInstructor.id + '"]')
  await expect(secondInstructorLane.locator('.dispatch-lesson-open').nth(0)).toContainText('Dzienna dyspozytornia instruktor B 1')
  await expect(secondInstructorLane.locator('.dispatch-lesson-open').nth(1)).toContainText('Dzienna dyspozytornia instruktor B 2')
  expect(eventReads).toHaveLength(readsBeforeSort)
  expect(requests).toHaveLength(requestsBeforeSort)
  expect(mutations).toEqual([])
})

test('weekly dispatch selected lessons scope bulk reassign, reschedule and cancel actions across the whole week', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-selected-bulk-actions')
  const first = await createLesson(page, fixture, 'Tygodniowa operacja zbiorcza A', '08:00')
  const second = await createLesson(page, fixture, 'Tygodniowa operacja zbiorcza B', '09:00')
  const outside = await createLesson(page, fixture, 'Tygodniowa operacja poza wyborem', '10:00')

  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const firstChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + first.id + '"]')
  const secondChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + second.id + '"]')
  const outsideChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + outside.id + '"]')
  await expect(firstChecks).toHaveCount(2)
  await expect(secondChecks).toHaveCount(2)
  await expect(outsideChecks).toHaveCount(2)

  await firstChecks.first().check()
  await secondChecks.first().check()
  await expect(firstChecks.nth(1)).toBeChecked()
  await expect(secondChecks.nth(1)).toBeChecked()
  await expect(outsideChecks.first()).not.toBeChecked()
  await expect(board.getByTestId('weekly-dispatch-bulk-actions')).toContainText('Zaznaczono 2 / 20')
  await expect(board.getByTestId('weekly-dispatch-bulk-reassign')).toBeEnabled()
  await expect(board.getByTestId('weekly-dispatch-bulk-reschedule')).toBeEnabled()
  await expect(board.getByTestId('weekly-dispatch-bulk-cancel')).toBeEnabled()

  await board.getByTestId('weekly-dispatch-bulk-reassign').click()
  let panel = page.getByTestId('bulk-resource-reassign')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await panel.getByRole('button', { name: 'Zamknij' }).click()

  await board.getByTestId('weekly-dispatch-bulk-reschedule').click()
  panel = page.getByTestId('bulk-driving-lesson-reschedule')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await panel.getByRole('button', { name: 'Zamknij' }).click()

  await board.getByTestId('weekly-dispatch-bulk-cancel').click()
  panel = page.getByTestId('bulk-driving-lesson-cancel')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await expect(panel).not.toContainText('Tygodniowa operacja poza wyborem')
  expect(await getJson(page, '/api/v1/training-sessions/' + first.id)).toMatchObject({ status: 'planned' })
  expect(await getJson(page, '/api/v1/training-sessions/' + second.id)).toMatchObject({ status: 'planned' })
  expect(await getJson(page, '/api/v1/training-sessions/' + outside.id)).toMatchObject({ status: 'planned' })

  // This part verifies the cancel panel's scoped preview only; no cancellation is submitted.
  // Close the modal explicitly before interacting with the weekly dispatch behind its backdrop.
  await panel.getByRole('button', { name: 'Zamknij' }).click()
  await expect(panel).toBeHidden()

  await board.getByTestId('weekly-dispatch-bulk-clear').click()
  await expect(board.getByTestId('weekly-dispatch-bulk-actions')).toContainText('Zaznaczono 0 / 20')
  await expect(board.getByTestId('weekly-dispatch-bulk-reassign')).toBeDisabled()
})

test('weekly dispatch selected lessons explicitly record attendance and atomically complete only the selected practical lessons', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-bulk-completion')
  const presentLesson = await createLesson(page, fixture, 'Tygodniowa jazda obecny', '08:00')
  const absentLesson = await createLesson(page, fixture, 'Tygodniowa jazda nieobecny', '09:00')
  const outsideLesson = await createLesson(page, fixture, 'Tygodniowa jazda poza wyborem', '10:00')

  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const presentChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + presentLesson.id + '"]')
  const absentChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + absentLesson.id + '"]')
  const outsideChecks = board.locator('[data-testid="weekly-dispatch-lesson-select"][data-lesson-id="' + outsideLesson.id + '"]')
  await presentChecks.first().check()
  await absentChecks.first().check()
  await expect(outsideChecks.first()).not.toBeChecked()

  const completion = board.getByTestId('weekly-dispatch-bulk-completion')
  const presentRow = completion.locator('[data-lesson-id="' + presentLesson.id + '"]')
  const absentRow = completion.locator('[data-lesson-id="' + absentLesson.id + '"]')
  await expect(presentRow).toBeVisible()
  await expect(absentRow).toBeVisible()
  await expect(completion.getByTestId('weekly-dispatch-bulk-completion-review')).toBeDisabled()
  await presentRow.getByLabel('Obecność dla jazdy: Tygodniowa jazda obecny').selectOption('present')
  await absentRow.getByLabel('Obecność dla jazdy: Tygodniowa jazda nieobecny').selectOption('absent')
  await completion.getByTestId('weekly-dispatch-bulk-completion-review').click()
  const confirm = completion.getByRole('group', { name: 'Potwierdzenie zbiorczego zakończenia jazd' })
  await expect(confirm).toContainText('formalne godziny dla obecnych kursantów')
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-complete', 'POST')
  await confirm.getByTestId('weekly-dispatch-bulk-completion-confirm').click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body).toMatchObject({ count: 2 })
  expect(body.completed.map(item => item.id).sort()).toEqual([presentLesson.id, absentLesson.id].sort())
  expect((await getJson(page, '/api/v1/training-sessions/' + presentLesson.id)).status).toBe('completed')
  expect((await getJson(page, '/api/v1/training-sessions/' + absentLesson.id)).status).toBe('completed')
  expect((await getJson(page, '/api/v1/training-sessions/' + outsideLesson.id)).status).toBe('planned')
  expect((await getJson(page, '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours')).current_osk.practical_minutes).toBe(60)
  await expect(board.getByTestId('weekly-dispatch-bulk-actions')).toContainText('Zaznaczono 0 / 20')
  expect(providerCalls).toEqual([])
})

test('daily dispatch selected lessons scope bulk reassign, reschedule and cancel actions', async ({ page }) => {
  const fixture = await calendarFixture(page, 'dispatch-selected-bulk-actions')
  const first = await createLesson(page, fixture, 'Dyspozytornia operacja zbiorcza A', '08:00')
  const second = await createLesson(page, fixture, 'Dyspozytornia operacja zbiorcza B', '09:00')
  await createLesson(page, fixture, 'Dyspozytornia operacja poza wyborem', '10:00')

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const completion = board.getByTestId('dispatch-bulk-completion')
  await completion.locator('[data-lesson-id="' + first.id + '"] input[type="checkbox"]').check()
  await completion.locator('[data-lesson-id="' + second.id + '"] input[type="checkbox"]').check()
  await expect(board.getByTestId('dispatch-bulk-reassign')).toBeEnabled()
  await expect(board.getByTestId('dispatch-bulk-reschedule')).toBeEnabled()
  await expect(board.getByTestId('dispatch-bulk-cancel')).toBeEnabled()

  await board.getByTestId('dispatch-bulk-reassign').click()
  let panel = page.getByTestId('bulk-resource-reassign')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await panel.getByRole('button', { name: 'Zamknij' }).click()

  await board.getByTestId('dispatch-bulk-reschedule').click()
  panel = page.getByTestId('bulk-driving-lesson-reschedule')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await panel.getByRole('button', { name: 'Zamknij' }).click()

  await board.getByTestId('dispatch-bulk-cancel').click()
  panel = page.getByTestId('bulk-driving-lesson-cancel')
  await expect(panel).toBeVisible()
  await expect(panel.locator('input[type="checkbox"]')).toHaveCount(2)
  await expect(panel.locator('input[type="checkbox"]').nth(0)).toBeChecked()
  await expect(panel.locator('input[type="checkbox"]').nth(1)).toBeChecked()
  await expect(panel).not.toContainText('Dyspozytornia operacja poza wyborem')
  expect(await getJson(page, '/api/v1/training-sessions/' + first.id)).toMatchObject({ status: 'planned' })
  expect(await getJson(page, '/api/v1/training-sessions/' + second.id)).toMatchObject({ status: 'planned' })
})

test('daily dispatch board explicitly records attendance and atomically completes selected practical lessons', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'dispatch-bulk-completion')
  const presentLesson = await createLesson(page, fixture, 'Zbiorcza jazda obecny', '08:00')
  const absentLesson = await createLesson(page, fixture, 'Zbiorcza jazda nieobecny', '09:00')

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const completion = board.getByTestId('dispatch-bulk-completion')
  const presentRow = completion.locator('[data-lesson-id="' + presentLesson.id + '"]')
  const absentRow = completion.locator('[data-lesson-id="' + absentLesson.id + '"]')
  await expect(presentRow).toBeVisible()
  await expect(absentRow).toBeVisible()
  await presentRow.getByRole('checkbox').check()
  await absentRow.getByRole('checkbox').check()
  await expect(completion.getByRole('button', { name: 'Sprawdź i potwierdź zakończenie' })).toBeDisabled()
  await presentRow.getByLabel('Obecność dla jazdy: Zbiorcza jazda obecny').selectOption('present')
  await absentRow.getByLabel('Obecność dla jazdy: Zbiorcza jazda nieobecny').selectOption('absent')
  await completion.getByRole('button', { name: 'Sprawdź i potwierdź zakończenie' }).click()
  const confirm = completion.getByRole('group', { name: 'Potwierdzenie zbiorczego zakończenia jazd' })
  await expect(confirm).toContainText('formalne godziny dla obecnych kursantów')
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-complete', 'POST')
  await confirm.getByRole('button', { name: 'Potwierdź zakończenie 2 jazd' }).click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body).toMatchObject({ count: 2 })
  expect(body.completed.map(item => item.id).sort()).toEqual([presentLesson.id, absentLesson.id].sort())
  expect((await getJson(page, '/api/v1/training-sessions/' + presentLesson.id)).status).toBe('completed')
  expect((await getJson(page, '/api/v1/training-sessions/' + absentLesson.id)).status).toBe('completed')
  expect((await getJson(page, '/api/v1/course-enrollments/' + fixture.courseId + '/training-hours')).current_osk.practical_minutes).toBe(60)
  await expect(completion).toContainText('Zaznaczono 0 / 20')
  expect(providerCalls).toEqual([])
})

test('mobile instructor day agenda filters by instructor and supports touch navigation and lesson details', async ({ page }) => {
  const fixture = await calendarFixture(page, 'mobile-instructor-day-agenda')
  const secondInstructor = await createInstructor(page, fixture.location, 'mobile-second-instructor')
  const secondStudent = await createStudentCourse(page, secondInstructor, 'Drugi')
  await page.goto('/kalendarz')
  await createLesson(page, fixture, 'Mobilna jazda Anny', '10:00')
  const secondLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: secondStudent.courseId,
    name: 'Mobilna jazda Jana',
    starts_at: '2026-09-15T12:00:00+02:00',
    ends_at: '2026-09-15T13:00:00+02:00',
    instructor_id: secondInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  expect(secondLesson).toMatchObject({ name: 'Mobilna jazda Jana', instructor_id: secondInstructor.id, status: 'planned' })

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availabilityPanel = page.getByTestId('availability-panel')
  await availabilityPanel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const weeklyEditor = page.getByTestId('weekly-template-editor')
  await weeklyEditor.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await weeklyEditor.getByRole('button', { name: 'Dodaj przedział' }).click()
  const weeklyRow = weeklyEditor.getByTestId('weekly-interval')
  await weeklyRow.getByLabel('Dzień tygodnia').selectOption('2')
  await weeklyRow.getByLabel('Od', { exact: true }).fill('09:00')
  await weeklyRow.getByLabel('Do', { exact: true }).fill('16:00')
  const weeklyPath = '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template'
  const weeklySave = responseFor(page, weeklyPath, 'PUT')
  await weeklyEditor.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await weeklySave).status()).toBe(200)

  await availabilityPanel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
  const absenceEditor = page.getByTestId('instructor-absence-editor')
  await absenceEditor.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
  await absenceEditor.getByRole('button', { name: 'Dodaj nieobecność' }).click()
  const absenceRow = absenceEditor.getByTestId('absence-interval')
  await absenceRow.getByLabel('Początek nieobecności').fill('2026-09-15T14:00')
  await absenceRow.getByLabel('Koniec nieobecności').fill('2026-09-15T15:00')
  page.once('dialog', dialog => dialog.accept())
  const absencePath = '/api/v1/instructors/' + fixture.instructor.id + '/absences'
  const absenceSave = responseFor(page, absencePath, 'PUT')
  await absenceEditor.getByRole('button', { name: 'Zapisz nieobecności' }).click()
  expect((await absenceSave).status()).toBe(200)

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/kalendarz?view=instructors')
  const mobile = page.getByTestId('instructor-mobile-day')
  await expect(mobile).toBeVisible()
  const instructor = mobile.getByLabel('Instruktor dnia')
  await expect(instructor).toHaveValue(fixture.instructor.id)
  await expect(mobile).toContainText('Mobilna jazda Anny')
  await expect(mobile).not.toContainText('Mobilna jazda Jana')
  await expect(mobile.getByText('1', { exact: true }).first()).toBeVisible()
  const quickCreate = mobile.getByTestId('mobile-instructor-quick-create')
  await expect(quickCreate).toBeEnabled()
  await expect(quickCreate).toContainText('08:00')
  await quickCreate.click()
  const quickCreateDialog = page.getByRole('dialog')
  await expect(quickCreateDialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(quickCreateDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(quickCreateDialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(quickCreateDialog.getByLabel('Godzina *')).toHaveValue('08:00')
  await page.keyboard.press('Escape')
  await expect(quickCreateDialog).toHaveCount(0)
  const availability = mobile.getByTestId('instructor-availability-overlay')
  await expect(availability).toContainText('09:00–16:00')
  await expect(availability).toContainText('Nieobecny 14:00–15:00')
  await expect(availability.locator('[data-overlay-day="2026-09-15"]')).toContainText('Wt')
  await expect(availability.getByRole('button', { name: 'Edytuj grafik' })).toBeVisible()

  await instructor.selectOption(secondInstructor.id)
  await expect(availability).toContainText('Poza grafikiem')
  await expect(mobile).toContainText('Mobilna jazda Jana')
  await expect(mobile).not.toContainText('Mobilna jazda Anny')

  await mobile.getByRole('button', { name: 'Poprzedni dzień' }).click()
  await expect(mobile.getByTestId('instructor-mobile-day-empty')).toContainText('Brak jazd w tym dniu')
  await mobile.getByRole('button', { name: 'Następny dzień' }).click()
  await expect(mobile).toContainText('Mobilna jazda Jana')

  await mobile.locator('.instructor-mobile-day-item').filter({ hasText: 'Mobilna jazda Jana' }).locator('button.instructor-mobile-day-open').click()
  await expect(page.getByRole('dialog', { name: /Mobilna jazda Jana/ })).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})

test('mobile vehicle day agenda filters by vehicle and supports day navigation and keyboard lesson editing', async ({ page }) => {
  const fixture = await calendarFixture(page, 'mobile-vehicle-day-agenda')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  await page.goto('/kalendarz')
  await createLesson(page, fixture, 'Mobilna jazda pierwszym pojazdem', '10:00')
  const secondLesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Mobilna jazda drugim pojazdem',
    starts_at: '2026-09-16T12:00:00+02:00',
    ends_at: '2026-09-16T13:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: secondVehicle.id,
    location_id: fixture.location.id,
  })
  expect(secondLesson).toMatchObject({ name: 'Mobilna jazda drugim pojazdem', vehicle_id: secondVehicle.id, status: 'planned' })

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/kalendarz?view=vehicles')
  const mobile = page.getByTestId('vehicle-mobile-day')
  await expect(mobile).toBeVisible()
  const vehicle = mobile.getByLabel('Pojazd dnia')
  await expect(vehicle).toHaveValue(fixture.vehicle.id)
  await expect(mobile).toContainText('Mobilna jazda pierwszym pojazdem')
  await expect(mobile).not.toContainText('Mobilna jazda drugim pojazdem')
  await expect(mobile.getByText('1', { exact: true }).first()).toBeVisible()
  const quickCreate = mobile.getByTestId('mobile-vehicle-quick-create')
  await expect(quickCreate).toBeEnabled()
  await expect(quickCreate).toContainText('08:00')
  await quickCreate.click()
  const quickCreateDialog = page.getByRole('dialog')
  await expect(quickCreateDialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(quickCreateDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(quickCreateDialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await expect(quickCreateDialog.getByLabel('Godzina *')).toHaveValue('08:00')
  await page.keyboard.press('Escape')
  await expect(quickCreateDialog).toHaveCount(0)

  await vehicle.selectOption(secondVehicle.id)
  await expect(mobile).not.toContainText('Mobilna jazda pierwszym pojazdem')
  await mobile.getByRole('button', { name: 'Następny dzień' }).click()
  await expect(mobile).toContainText('Mobilna jazda drugim pojazdem')
  await expect(mobile).not.toContainText('Mobilna jazda pierwszym pojazdem')
  const edit = mobile.getByRole('button', { name: 'Edytuj jazdę: Mobilna jazda drugim pojazdem' })
  await expect(edit).toBeVisible()
  const bounds = await edit.boundingBox()
  expect(bounds).not.toBeNull()
  expect(bounds.x).toBeGreaterThanOrEqual(0)
  expect(bounds.x + bounds.width).toBeLessThanOrEqual(390)
  await edit.focus()
  await page.keyboard.press('Enter')
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(editor).toHaveCount(0)
  await expect(edit).toBeFocused()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
})

test('instructor planner drag-reschedules a planned lesson with versioned conflict validation and copies without history', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-drag-edit-copy')
  const lesson = await createLesson(page, fixture, 'Jazda do przesunięcia', '10:00')
  await createLesson(page, { ...fixture, day: '2026-09-16' }, 'Jazda blokująca termin', '10:00')
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()
  const board = page.getByTestId('instructor-week-board')
  const column = board.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  const source = column.locator('.instructor-week-item-trigger').filter({ hasText: 'Jazda do przesunięcia' })
  await expect(page.getByTestId('calendar-card')).toHaveAttribute('aria-busy', 'false')
  await expect(source).toHaveAttribute('draggable', 'true')
  const targetDay = column.locator('.instructor-week-day').filter({ hasText: 'Śr · 16' })
  await expect(targetDay).toHaveCount(1)
  await expect(targetDay).toContainText('Śr · 16')
  await dragLessonToTarget(source, targetDay)
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-16T10:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-16T11:00')
  const conflictPreview = editor.getByTestId('reschedule-preflight')
  await expect(conflictPreview).toContainText('wykryto 4 konflikty')
  await expect(conflictPreview).toContainText('Instruktor')
  await expect(conflictPreview).toContainText('Kursant')
  await expect(conflictPreview).toContainText('Pojazd')
  await expect(conflictPreview).toContainText('Lokalizacja')
  await expect(editor.getByRole('button', { name: 'Zapisz zmianę' })).toBeDisabled()
  await editor.getByLabel('Rozpoczęcie').fill('2026-09-17T10:00')
  await editor.getByLabel('Zakończenie').fill('2026-09-17T11:00')
  await expect(conflictPreview).toContainText('Brak wykrytych konfliktów')
  await expect(editor.getByRole('button', { name: 'Zapisz zmianę' })).toBeEnabled()
  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  expect(await updated.json()).toMatchObject({ id: lesson.id, status: 'planned', version: 2 })
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana')

  await editor.getByLabel('Rozpoczęcie').fill('2026-09-16T13:00')
  await editor.getByLabel('Zakończenie').fill('2026-09-16T14:00')
  const copyPending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await editor.getByRole('button', { name: 'Kopiuj jazdę' }).click()
  const copied = await copyPending
  expect(copied.status()).toBe(201)
  expect(copied.request().headers()['idempotency-key']).toBeTruthy()
  const copy = await copied.json()
  expect(copy).toMatchObject({
    course_enrollment_id: lesson.course_enrollment_id,
    student_id: lesson.student_id,
    instructor_id: lesson.instructor_id,
    vehicle_id: lesson.vehicle_id,
    location_id: lesson.location_id,
    status: 'planned',
    version: 1,
  })
  expect(copy.id).not.toBe(lesson.id)
  await expect(editor.getByRole('status')).toContainText('Historia obecności, rozliczenia i statusy nie zostały skopiowane')
  await editor.locator('footer').getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.getByTestId('calendar-search').fill('Jazda do przesunięcia')
  // The original lesson and its safe copy intentionally share a name; assert both distinct time slots.
  const matchingLessons = board.locator('.instructor-week-item-trigger').filter({ hasText: 'Jazda do przesunięcia' })
  await expect(matchingLessons).toHaveCount(2)
  await expect(matchingLessons.filter({ hasText: '10:00–11:00' })).toHaveCount(1)
  await expect(matchingLessons.filter({ hasText: '13:00–14:00' })).toHaveCount(1)
  // Both the original and the copy remain linked to the same canonical course student.
  await expect(matchingLessons.filter({ hasText: 'Kalendarzowa' })).toHaveCount(2)
})


test('vehicle week planner drag-reschedules a planned lesson with the selected vehicle and OSK-local time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-vehicle-reschedule')
  const secondVehicle = await createVehicle(page, fixture.location, 'WX 98765')
  const calendarEvents = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarEvents).status()).toBe(200)
  const lesson = await createLesson(page, fixture, 'Jazda do innego pojazdu', '10:00')
  await page.getByTestId('calendar-vehicle-view-button').click()
  const board = page.getByTestId('vehicle-week-board')
  const sourceColumn = board.locator('[data-vehicle-id="' + fixture.vehicle.id + '"]')
  const workload = sourceColumn.getByTestId('vehicle-week-workload')
  await expect(workload).toContainText('Jazdy: 1')
  await expect(workload).toContainText('zaplanowane: 1')
  await expect(workload).toContainText('1 h')
  const source = sourceColumn.locator('.instructor-week-item-trigger').filter({ hasText: 'Jazda do innego pojazdu' })
  await expect(source).toHaveAttribute('draggable', 'true')
  await expect(page.getByTestId('calendar-card')).toHaveAttribute('aria-busy', 'false')
  await expect(board.getByRole('note')).toContainText('Pokazywane są wyłącznie opublikowane okna ze statusem')
  const targetColumn = board.locator('[data-vehicle-id="' + secondVehicle.id + '"]')
  const targetDay = targetColumn.locator('.instructor-week-day').nth(2)
  await dragLessonToTarget(source, targetDay)

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-16T10:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-16T11:00')
  await expect(editor.getByLabel('Pojazd')).toHaveValue(secondVehicle.id)

  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  expect(await updated.json()).toMatchObject({
    id: lesson.id,
    status: 'planned',
    version: 2,
    vehicle_id: secondVehicle.id,
    instructor_id: fixture.instructor.id,
  })
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana')
})

test('vehicle week planner exposes a keyboard and touch friendly edit-reschedule action', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-vehicle-keyboard')
  const lesson = await createLesson(page, fixture, 'Jazda pojazdu klawiaturą', '10:00')
  await page.getByTestId('calendar-vehicle-view-button').click()
  const board = page.getByTestId('vehicle-week-board')
  const column = board.locator('[data-vehicle-id="' + fixture.vehicle.id + '"]')
  const action = column.getByRole('button', { name: 'Edytuj / przesuń jazdę: Jazda pojazdu klawiaturą' })
  await expect(action).toBeVisible()
  await expect(action).toHaveCSS('min-height', '44px')
  await action.focus()
  await page.keyboard.press('Enter')
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T10:00')
  await editor.getByLabel('Rozpoczęcie').fill('2026-09-16T11:00')
  await editor.getByLabel('Zakończenie').fill('2026-09-16T12:00')
  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  expect(await updated.json()).toMatchObject({ id: lesson.id, status: 'planned', version: 2 })
})

test('instructor planner exposes a keyboard and touch friendly edit-reschedule action', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-keyboard-reschedule')
  const lesson = await createLesson(page, fixture, 'Jazda dostępna klawiaturą', '10:00')
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()

  const board = page.getByTestId('instructor-week-board')
  const column = board.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  const action = column.getByRole('button', { name: 'Edytuj / przesuń jazdę: Jazda dostępna klawiaturą' })
  await expect(action).toBeVisible()
  await expect(action).toHaveCSS('min-height', '44px')
  await action.focus()
  await page.keyboard.press('Enter')

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T10:00')
  await editor.getByLabel('Rozpoczęcie').fill('2026-09-16T11:00')
  await editor.getByLabel('Zakończenie').fill('2026-09-16T12:00')

  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana')
  expect(await updated.json()).toMatchObject({ id: lesson.id, status: 'planned', version: 2 })
})

test('driving lesson form previews overlapping student, instructor, vehicle and location claims without reserving them', async ({ page }) => {
  const fixture = await calendarFixture(page, 'resource-preflight')
  await createLesson(page, fixture, 'Zajęta jazda', '10:00')

  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Kandydat kolizyjny')
  await dialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await dialog.getByLabel('Godzina *').fill('10:30')
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  const preflightResponses = []
  page.on('response', response => {
    if (response.url().endsWith('/api/v1/calendar/driving-lessons/preflight') && response.request().method() === 'POST') {
      preflightResponses.push(response)
    }
  })
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await expect(dialog.getByLabel('Kurs *')).toHaveValue(fixture.courseId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)

  const preview = dialog.getByTestId('calendar-resource-preflight')
  await expect.poll(() => preflightResponses.length).toBeGreaterThan(0)
  await expect(preview).toContainText('Serwer wykrył 4 nakładających się zajętości')
  await expect(preview).toContainText('Kursant')
  await expect(preview).toContainText('Instruktor')
  await expect(preview).toContainText('Pojazd')
  await expect(preview).toContainText('Lokalizacja')
  await expect(preview).toContainText('Nie rezerwuje zasobów')
  const preflight = await preflightResponses[preflightResponses.length - 1]
  expect(preflight.status()).toBe(200)
  const preflightBody = await preflight.json()
  expect(preflightBody.available).toBe(false)
  expect(preflightBody.conflicts.map(item => item.resource).sort()).toEqual(['instructor', 'location', 'student', 'vehicle'])
  await expect(dialog.getByRole('button', { name: 'Zapisz', exact: true })).toBeEnabled()

  const projection = await getJson(page, '/api/v1/calendar/events')
  expect(projection.filter(item => item.name === 'Zajęta jazda')).toHaveLength(1)
  expect(projection.filter(item => item.name === 'Kandydat kolizyjny')).toHaveLength(0)
})

test('driving lesson preflight warns on vehicle documents expiring within thirty days without blocking save', async ({ page }) => {
  const fixture = await calendarFixture(page, 'resource-document-expiry-warning')
  const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
  expect(xsrfCookie).toBeTruthy()
  const response = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
    headers: {
      'Idempotency-Key': randomUUID(),
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
    },
    data: { document_type: 'oc_insurance', valid_until: '2026-09-25', asset_id: null },
  })
  expect(response.status()).toBe(201)

  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await dialog.getByLabel('Godzina *').fill('10:00')
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  const preview = dialog.getByTestId('calendar-resource-preflight')
  await expect(preview.getByTestId('resource-document-warnings')).toContainText('OC wygasa 2026-09-25')
  await expect(dialog.getByRole('button', { name: 'Zapisz', exact: true })).toBeEnabled()
})

test('driving lesson preflight hard-blocks an expired vehicle document in the office form', async ({ page }) => {
  const fixture = await calendarFixture(page, 'resource-document-expired-block')
  const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
  expect(xsrfCookie).toBeTruthy()
  const response = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
    headers: {
      'Idempotency-Key': randomUUID(),
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
    },
    data: { document_type: 'technical_inspection', valid_until: '2026-09-14', asset_id: null },
  })
  expect(response.status()).toBe(201)

  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await dialog.getByLabel('Godzina *').fill('10:00')
  await dialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await dialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  const preview = dialog.getByTestId('calendar-resource-preflight')
  await expect(preview.getByTestId('resource-document-blockers')).toContainText('Badanie techniczne wygasł 2026-09-14')
  await expect(dialog.getByRole('button', { name: 'Zapisz', exact: true })).toBeDisabled()
})

test('driving lesson form rejects durations outside fifteen minutes to four hours before preflight or save', async ({ page }) => {
  await calendarFixture(page, 'practical-duration-guard')
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await dialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await dialog.getByLabel('Godzina *').fill('10:00')
  let preflightCalls = 0
  let createCalls = 0
  page.on('request', request => {
    if (request.url().endsWith('/api/v1/calendar/driving-lessons/preflight')) preflightCalls += 1
    if (request.url().endsWith('/api/v1/calendar/driving-lessons') && request.method() === 'POST') createCalls += 1
  })
  const duration = dialog.getByPlaceholder('01:00', { exact: true })
  await expect(dialog).toContainText('Jazda: od 00:15 do 04:00.')

  await duration.fill('00:14')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  await expect(dialog.getByText('Czas trwania jazdy musi wynosić od 15 minut do 4 godzin.')).toBeVisible()
  expect(preflightCalls).toBe(0)
  expect(createCalls).toBe(0)

  await duration.fill('04:01')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  await expect(dialog.getByText('Czas trwania jazdy musi wynosić od 15 minut do 4 godzin.')).toBeVisible()
  expect(preflightCalls).toBe(0)
  expect(createCalls).toBe(0)
})

test('daily print plan lists every calendar entry with complete resource details independent of view filters', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'daily-print-plan')
  await createLesson(page, fixture, 'Poranna jazda do druku', '10:00')
  await createLesson(page, fixture, 'Popołudniowa jazda do druku', '12:00')

  const drivingLessonFilter = page.locator('.filter-section').filter({ hasText: 'Rodzaje' }).getByRole('checkbox').nth(1)
  await drivingLessonFilter.uncheck()

  await page.getByTestId('open-daily-plan-print').click()
  const plan = page.getByTestId('daily-plan-print')
  await expect(plan).toBeVisible()
  await expect(plan.getByRole('heading', { name: /Plan dnia · wtorek, 15 września 2026/i })).toBeVisible()
  await expect(plan).toContainText('Europe/Warsaw · 2 wpisów')

  const rows = plan.getByTestId('daily-plan-row')
  await expect(rows).toHaveCount(2)
  await expect(rows.nth(0)).toContainText('10:00–11:00')
  await expect(rows.nth(0)).toContainText('Poranna jazda do druku')
  await expect(rows.nth(1)).toContainText('12:00–13:00')
  await expect(rows.nth(1)).toContainText('Popołudniowa jazda do druku')
  for (const row of await rows.all()) {
    await expect(row).toContainText('Kalendarzowa')
    await expect(row).toContainText('Jan Instruktor')
    await expect(row).toContainText('Toyota Yaris · WZ 12345')
    await expect(row).toContainText('Filia Browser')
    await expect(row).toContainText('Zaplanowana')
  }

  await page.evaluate(() => {
    window.__dailyPlanPrintCalls = 0
    window.print = () => { window.__dailyPlanPrintCalls += 1 }
  })
  await plan.getByTestId('print-daily-plan').click()
  expect(await page.evaluate(() => window.__dailyPlanPrintCalls)).toBe(1)
  await plan.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await expect(plan).toHaveCount(0)
  expect(providerCalls).toEqual([])
})


test('availability panel filters published slots against live resource claims for the selected student', async ({ page }) => {
  const fixture = await calendarFixture(page, 'availability-student-filter')
  await createLesson(page, fixture, 'Zajęta jazda kursanta', '10:00')

  const root = '/api/v1/availability-slots'
  for (const [start, end] of [
    ['2026-09-15T10:00:00+02:00', '2026-09-15T11:00:00+02:00'],
    ['2026-09-15T12:00:00+02:00', '2026-09-15T13:00:00+02:00'],
  ]) {
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const response = await page.request.post(root, {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: {
        instructor_id: fixture.instructor.id,
        vehicle_id: fixture.vehicle.id,
        location_id: fixture.location.id,
        starts_at: start,
        ends_at: end,
      },
    })
    expect(response.status()).toBe(201)
  }

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const panel = page.getByTestId('availability-panel')
  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 2 z 2 terminów')
  const filteredResponse = responseFor(page, root)
  await panel.getByLabel('Sprawdź kursanta').selectOption(fixture.studentId)
  const filtered = await filteredResponse
  expect(new URL(filtered.url()).searchParams.get('student_id')).toBe(fixture.studentId)
  expect(filtered.status()).toBe(200)
  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 1 z 1 terminów')
  await expect(panel.getByTestId('availability-student-filter-note')).toContainText('To podgląd, nie rezerwacja')
  await expect(panel.getByText('12:00', { exact: false })).toBeVisible()

  await panel.getByRole('button', { name: 'Wyczyść filtry' }).click()
  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 2 z 2 terminów')

  await panel.getByLabel('Od dnia').fill('2026-09-15')
  await panel.getByLabel('Do dnia').fill('2026-09-15')
  await panel.getByLabel('Czas terminu').selectOption('60')
  await panel.getByLabel('Filtr instruktora').selectOption(fixture.instructor.id)
  await panel.getByLabel('Filtr pojazdu').selectOption(fixture.vehicle.id)
  await panel.getByLabel('Filtr lokalizacji').selectOption(fixture.location.id)
  const resourceSearchResponse = responseFor(page, root)
  await panel.getByTestId('search-availability').click()
  const resourceSearch = await resourceSearchResponse
  expect(resourceSearch.status()).toBe(200)
  const query = new URL(resourceSearch.url()).searchParams
  expect(query.get('from')).toBe(new Date('2026-09-15T00:00:00+02:00').toISOString())
  expect(query.get('to')).toBe(new Date('2026-09-16T00:00:00+02:00').toISOString())
  expect(query.get('staff_id')).toBe(fixture.instructor.id)
  expect(query.get('vehicle_id')).toBe(fixture.vehicle.id)
  expect(query.get('location_id')).toBe(fixture.location.id)
  await expect(panel.getByTestId('availability-result-count')).toHaveText('Wyświetlono 2 z 2 terminów')
})


test.describe('A17 waitlist preferences use unambiguous OSK wall time', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('Warsaw DST gap and repeated minute are rejected before a valid post-transition preference is saved', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-waitlist-dst')
    const panel = page.getByTestId('calendar-waitlist')
    await expect(panel).toBeVisible()
    await panel.getByLabel('Kursant').selectOption(fixture.studentId)
    await panel.getByLabel('Kandydat wyraził zgodę na wpisanie do kolejki').check()
    await panel.getByLabel('Identyfikator dowodu zgody').fill('A17-DST-CONSENT')

    let waitlistPosts = 0
    page.on('request', request => {
      if (new URL(request.url()).pathname === '/api/v1/calendar/waitlist' && request.method() === 'POST') waitlistPosts += 1
    })

    await panel.getByLabel('Preferowany termin od').fill('2027-03-28T02:30')
    await panel.getByLabel('Preferowany termin do').fill('2027-03-28T04:00')
    await panel.getByRole('button', { name: 'Dodaj do kolejki' }).click()
    await expect(panel).toContainText('Wybierz jednoznaczną godzinę w strefie czasowej szkoły.')
    expect(waitlistPosts).toBe(0)

    await panel.getByLabel('Preferowany termin od').fill('2026-10-25T02:30')
    await panel.getByLabel('Preferowany termin do').fill('2026-10-25T03:30')
    await panel.getByRole('button', { name: 'Dodaj do kolejki' }).click()
    await expect(panel).toContainText('Wybierz jednoznaczną godzinę w strefie czasowej szkoły.')
    expect(waitlistPosts).toBe(0)

    await panel.getByLabel('Preferowany termin od').fill('2027-04-04T10:00')
    await panel.getByLabel('Preferowany termin do').fill('2027-04-04T11:00')
    const create = responseFor(page, '/api/v1/calendar/waitlist', 'POST')
    await panel.getByRole('button', { name: 'Dodaj do kolejki' }).click()
    const response = await create
    expect(response.status()).toBe(201)
    const entry = await response.json()
    expect(new Date(entry.preferred_from).toISOString()).toBe('2027-04-04T08:00:00.000Z')
    expect(new Date(entry.preferred_until).toISOString()).toBe('2027-04-04T09:00:00.000Z')
    expect(waitlistPosts).toBe(1)
    await expect(panel.locator('.waitlist-entry').filter({ hasText: 'Maria Kalendarzowa' })).toContainText('Oczekuje')
  })
})


test('calendar provides a student-centric weekly plan with workload summary', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-student-week')
  await createLesson(page, fixture, 'Jazda kursanta — plan tygodnia', '10:00')
  await page.getByTestId('calendar-student-filter').selectOption(fixture.studentId)
  await page.getByTestId('calendar-student-view-button').click()

  const workspace = page.getByTestId('student-week-workspace')
  await expect(workspace).toBeVisible()
  await expect(workspace.getByRole('heading', { name: 'Maria Kalendarzowa' })).toBeVisible()
  await expect(workspace.getByText('Jazdy łącznie')).toBeVisible()
  await expect(workspace.getByText('Zaplanowane', { exact: true })).toBeVisible()
  await expect(workspace.getByText('Zakończone', { exact: true })).toBeVisible()
  await expect(workspace.getByText('Jazda kursanta — plan tygodnia')).toBeVisible()
  await expect(workspace.getByText('1', { exact: true })).toHaveCount(2)
  await expect(workspace.getByText('1 h 0 min')).toBeVisible()
})

test('student weekly plan quick-create preselects the student and first free organization-local time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-student-week-quick-create')
  await createLesson(page, fixture, 'Zajęta jazda kursanta', '10:00')
  await page.getByTestId('calendar-student-filter').selectOption(fixture.studentId)
  await page.getByTestId('calendar-student-view-button').click()

  const workspace = page.getByTestId('student-week-workspace')
  const quickCreate = workspace.getByRole('button', {
    name: 'Dodaj jazdę kursantowi: Maria Kalendarzowa · 2026-09-15',
  })
  await expect(quickCreate).toBeVisible()
  await expect(quickCreate).toContainText('Dodaj jazdę 08:00')
  await quickCreate.click()

  const dialog = page.getByRole('dialog')
  await expect(dialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('08:00')
  await expect(dialog.getByLabel('Kursant (opcjonalnie)')).toHaveValue(fixture.studentId)
  await expect(dialog.getByLabel('Kurs *')).toHaveValue(fixture.courseId)
  await dialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await dialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)

  const create = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await create
  expect(response.status()).toBe(201)
  const lesson = await response.json()
  expect(lesson.student_id).toBe(fixture.studentId)
  expect(lesson.course_enrollment_id).toBe(fixture.courseId)
  expect(new Date(lesson.starts_at).toISOString()).toBe('2026-09-15T06:00:00.000Z')
  expect(new Date(lesson.ends_at).toISOString()).toBe('2026-09-15T07:00:00.000Z')
  await expect(dialog).toHaveCount(0)
})



test('office waitlist proposes a free slot and books only after explicit acceptance', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-office-waitlist')
  const root = '/api/v1/availability-slots'
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const officeContextLocator = page.locator('meta[name="office-context"]')
  const officeContext = await officeContextLocator.count() > 0
    ? await officeContextLocator.getAttribute('content')
    : null
  const slotResponse = await page.request.post(root, {
    headers: {
      'X-CSRF-TOKEN': csrfToken,
      ...(officeContext ? { 'X-Office-Context': officeContext } : {}),
      'Idempotency-Key': randomUUID(),
      Accept: 'application/json',
    },
    data: {
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
      starts_at: '2027-01-16T10:00:00+01:00',
      ends_at: '2027-01-16T11:00:00+01:00',
    },
  })
  expect(slotResponse.status()).toBe(201)
  const slot = await slotResponse.json()

  const panel = page.getByTestId('calendar-waitlist')
  await expect(panel).toBeVisible()
  await panel.getByLabel('Kursant').selectOption(fixture.studentId)
  await panel.getByLabel('Preferowany termin od').fill('2027-01-16T09:00')
  await panel.getByLabel('Preferowany termin do').fill('2027-01-16T12:00')
  await panel.getByLabel('Preferowany instruktor — UUID (opcjonalnie)').fill(fixture.instructor.id)
  await panel.getByLabel('Preferowany pojazd — UUID (opcjonalnie)').fill(fixture.vehicle.id)
  await panel.getByLabel('Kandydat wyraził zgodę na wpisanie do kolejki').check()
  await panel.getByLabel('Identyfikator dowodu zgody').fill('browser-consent-proof-001')
  const create = responseFor(page, '/api/v1/calendar/waitlist', 'POST')
  await panel.getByRole('button', { name: 'Dodaj do kolejki' }).click()
  expect((await create).status()).toBe(201)
  const entry = panel.locator('.waitlist-entry').filter({ hasText: 'Maria Kalendarzowa' })
  await expect(entry).toContainText('Oczekuje')

  // Locate the new row through the response-backed list rather than relying on its position.
  const listResponse = await getJson(page, '/api/v1/calendar/waitlist')
  const waitlistEntry = listResponse.data.find(item => item.student_id === fixture.studentId)
  expect(waitlistEntry).toBeTruthy()
  const matchingSuggestions = responseFor(page, '/api/v1/calendar/waitlist/' + waitlistEntry.id + '/suggestions')
  await entry.getByRole('button', { name: 'Znajdź termin' }).click()
  expect((await matchingSuggestions).status()).toBe(200)
  await panel.locator('input[type="radio"]').first().check()

  const offer = responseFor(page, '/api/v1/calendar/waitlist/' + waitlistEntry.id + '/offer', 'POST')
  await panel.getByRole('button', { name: 'Przedstaw propozycję' }).click()
  expect((await offer).status()).toBe(200)
  await expect(entry).toContainText('Propozycja')
  const waitlistSettings = await getJson(page, '/api/v1/calendar/waitlist/settings')
  expect(waitlistSettings.offer_ttl_minutes).toBe(120)
  const offerState = await getJson(page, '/api/v1/calendar/waitlist')
  expect(offerState.data.find(item => item.id === waitlistEntry.id).offer_expires_at).toBeTruthy()

  const availableBefore = await getJson(page, root)
  expect(availableBefore.some(item => item.id === slot.id && item.status === 'available')).toBeTruthy()

  page.once('dialog', dialog => dialog.accept())
  const accept = responseFor(page, '/api/v1/calendar/waitlist/' + waitlistEntry.id + '/accept', 'POST')
  await entry.getByRole('button', { name: 'Akceptuj i zarezerwuj' }).click()
  expect((await accept).status()).toBe(201)
  await expect(panel.locator('.waitlist-entry').filter({ hasText: 'Maria Kalendarzowa' })).toContainText('Zaakceptowano')

  const slotsAfter = await getJson(page, root)
  expect(slotsAfter).toEqual(expect.arrayContaining([
    expect.objectContaining({ id: slot.id, status: 'booked', booked_student_id: fixture.studentId }),
  ]))
})


test('office generator previews resource conflicts and saves only explicitly accepted schedule proposals', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-schedule-proposals')
  await createLesson(page, fixture, 'Zajęta godzina propozycji', '10:00')

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  await template.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await template.getByRole('button', { name: 'Dodaj przedział' }).click()
  const interval = template.getByTestId('weekly-interval')
  await interval.getByLabel('Dzień tygodnia').selectOption('2')
  await interval.getByLabel('Od', { exact: true }).fill('09:00')
  await interval.getByLabel('Do', { exact: true }).fill('12:00')
  const templateSave = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', 'PUT')
  await template.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await templateSave).status()).toBe(200)

  const generator = page.getByTestId('driving-schedule-proposals')
  const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
  await generator.getByLabel('Kursant').selectOption(fixture.studentId)
  const coursesResponse = await coursesLoaded
  expect(coursesResponse.status()).toBe(200)
  await expect(generator.getByLabel('Aktywny kurs')).toBeEnabled()
  await generator.getByLabel('Aktywny kurs').selectOption(fixture.courseId)
  await generator.getByTestId('proposal-instructor-select').selectOption(fixture.instructor.id)
  await generator.getByLabel('Od dnia').fill('2026-09-15')
  await generator.getByLabel('Do dnia').fill('2026-09-15')
  await generator.getByLabel('Czas jazdy (min)').fill('60')
  await generator.getByLabel('Krok propozycji (min)').fill('60')
  await generator.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await generator.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)

  const beforePreview = await getJson(page, '/api/v1/calendar/events')
  expect(beforePreview.filter(item => item.event_type === 'driving_lesson')).toHaveLength(1)
  const previewPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/preview', 'POST')
  await generator.getByRole('button', { name: 'Generuj podgląd propozycji' }).click()
  const previewResponse = await previewPending
  expect(previewResponse.status()).toBe(200)
  const preview = await previewResponse.json()
  expect(preview.available_count).toBe(2)
  expect(preview.conflict_count).toBe(1)
  await expect(generator).toContainText('Konflikt: Kursant, Instruktor, Pojazd, Lokalizacja')
  await expect(generator.getByText('To wyłącznie podgląd. Nie tworzy jazd, terminów dostępności ani rezerwacji.')).toBeVisible()
  expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(1)

  const acceptPending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
  await generator.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
  const accepted = await acceptPending
  expect(accepted.status()).toBe(201)
  expect(accepted.request().headers()['idempotency-key']).toBeTruthy()
  expect(await accepted.json()).toMatchObject({ created_count: 2 })
  await expect(generator.getByRole('status')).toContainText('Biuro zapisało 2 jazd')
  const afterAccept = await getJson(page, '/api/v1/calendar/events')
  expect(afterAccept.filter(item => item.event_type === 'driving_lesson')).toHaveLength(3)
  expect(afterAccept.filter(item => item.name === 'Jazda z propozycji grafiku')).toHaveLength(2)
})


test.describe('A17 proposal generator preserves OSK wall time across spring DST', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('Warsaw Sunday transition window is skipped and the following Sunday previews at 01:00–04:00', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-proposal-spring-dst')
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const availability = page.getByTestId('availability-panel')
    await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
    const template = page.getByTestId('weekly-template-editor')
    await template.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
    await template.getByRole('button', { name: 'Dodaj przedział' }).click()
    const interval = template.getByTestId('weekly-interval')
    await interval.getByLabel('Dzień tygodnia').selectOption('7')
    await interval.getByLabel('Od', { exact: true }).fill('01:00')
    await interval.getByLabel('Do', { exact: true }).fill('04:00')
    const templateSaved = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', 'PUT')
    await template.getByRole('button', { name: 'Zapisz grafik' }).click()
    expect((await templateSaved).status()).toBe(200)

    const generator = page.getByTestId('driving-schedule-proposals')
    const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
    await generator.getByLabel('Kursant').selectOption(fixture.studentId)
    expect((await coursesLoaded).status()).toBe(200)
    await generator.getByLabel('Aktywny kurs').selectOption(fixture.courseId)
    await generator.getByTestId('proposal-instructor-select').selectOption(fixture.instructor.id)
    await generator.getByLabel('Od dnia').fill('2027-03-28')
    await generator.getByLabel('Do dnia').fill('2027-04-04')
    await generator.getByLabel('Czas jazdy (min)').fill('60')
    await generator.getByLabel('Krok propozycji (min)').fill('60')

    const before = (await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')
    const pending = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/preview', 'POST')
    await generator.getByRole('button', { name: 'Generuj podgląd propozycji' }).click()
    const response = await pending
    expect(response.status()).toBe(200)
    const preview = await response.json()
    expect(preview.available_count).toBe(3)
    expect(preview.conflict_count).toBe(0)
    expect(preview.candidates.map(item => new Date(item.starts_at).toISOString())).toEqual([
      '2027-04-03T23:00:00.000Z',
      '2027-04-04T00:00:00.000Z',
      '2027-04-04T01:00:00.000Z',
    ])
    const localStarts = preview.candidates.map(item => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Warsaw',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).format(new Date(item.starts_at)).replace(' ', 'T'))
    expect(localStarts).toEqual([
      '2027-04-04T01:00',
      '2027-04-04T02:00',
      '2027-04-04T03:00',
    ])
    await expect(generator.locator('.candidate-list li')).toHaveCount(3)
    await expect(generator).toContainText('To wyłącznie podgląd. Nie tworzy jazd, terminów dostępności ani rezerwacji.')
    expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toEqual(before)
  })
})


test('office compares instructor proposal availability before explicitly saving selected times', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-proposal-instructor-comparison')
  const secondInstructor = await createInstructor(page, fixture.location, 'proposal-comparison')
  await page.goto('/kalendarz')
  await createLesson(page, fixture, 'Zajęta godzina pierwszego instruktora', '10:00')

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  for (const [instructorId, start, end] of [
    [fixture.instructor.id, '09:00', '11:00'],
    [secondInstructor.id, '12:00', '14:00'],
  ]) {
    await template.getByLabel('Instruktor grafiku').selectOption(instructorId)
    await template.getByRole('button', { name: 'Dodaj przedział' }).click()
    const interval = template.getByTestId('weekly-interval')
    await interval.getByLabel('Dzień tygodnia').selectOption('2')
    await interval.getByLabel('Od', { exact: true }).fill(start)
    await interval.getByLabel('Do', { exact: true }).fill(end)
    const saved = responseFor(page, '/api/v1/instructors/' + instructorId + '/weekly-template', 'PUT')
    await template.getByRole('button', { name: 'Zapisz grafik' }).click()
    expect((await saved).status()).toBe(200)
  }

  const generator = page.getByTestId('driving-schedule-proposals')
  const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
  await generator.getByLabel('Kursant').selectOption(fixture.studentId)
  expect((await coursesLoaded).status()).toBe(200)
  await generator.getByLabel('Aktywny kurs').selectOption(fixture.courseId)
  await generator.getByTestId('proposal-instructor-select').selectOption(fixture.instructor.id)
  await generator.getByLabel('Od dnia').fill('2026-09-15')
  await generator.getByLabel('Do dnia').fill('2026-09-15')
  await generator.getByLabel('Czas jazdy (min)').fill('60')
  await generator.getByLabel('Krok propozycji (min)').fill('60')
  await generator.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await generator.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)
  await generator.getByLabel('Porównaj dostępność kilku instruktorów').check()
  const picker = generator.getByTestId('proposal-instructor-picker')
  await picker.getByLabel('Jan Instruktor').first().check()
  await picker.getByLabel('Jan Instruktor').nth(1).check()

  const proposalResponses = []
  const capturePreview = response => {
    if (response.url().includes('/api/v1/calendar/driving-schedule-proposals/preview') && response.request().method() === 'POST') proposalResponses.push(response)
  }
  page.on('response', capturePreview)
  await picker.getByRole('button', { name: 'Porównaj kombinacje zasobów' }).click()
  const comparison = generator.getByTestId('proposal-instructor-comparison')
  await expect(comparison.locator('.comparison-result')).toHaveCount(2)
  expect(proposalResponses).toHaveLength(2)
  const comparisonPayloads = await Promise.all(proposalResponses.map(async response => ({
    request: response.request().postDataJSON(),
    body: await response.json(),
  })))
  page.off('response', capturePreview)
  expect(comparisonPayloads.map(item => item.request.instructor_id)).toEqual(expect.arrayContaining([fixture.instructor.id, secondInstructor.id]))
  expect(comparisonPayloads.every(item => item.body.proposal_token && item.body.candidates.length > 0)).toBeTruthy()
  await expect(comparison.locator('.comparison-result').first()).toContainText('2 wolnych')
  await expect(comparison.locator('.comparison-result').nth(1)).toContainText('1 wolnych')
  await expect(generator.getByText('Nie utworzono jazd ani rezerwacji', { exact: false })).toBeVisible()
  expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(1)

  await comparison.locator('.comparison-result').first().getByRole('button', { name: 'Użyj tej kombinacji' }).click()
  await expect(generator.getByTestId('proposal-instructor-select')).toHaveValue(secondInstructor.id)
  await expect(generator.getByTestId('proposal-instructor-comparison')).toContainText('Wybrana kombinacja')
  await expect(generator.locator('.candidate-list li')).toHaveCount(2)
  const acceptedRequest = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
  await generator.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
  const accepted = await acceptedRequest
  expect(accepted.status()).toBe(201)
  expect(await accepted.json()).toMatchObject({ created_count: 2 })
  const events = (await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')
  expect(events).toHaveLength(3)
  expect(events.filter(item => item.name === 'Jazda z propozycji grafiku')).toHaveLength(2)
  expect(events.filter(item => item.name === 'Jazda z propozycji grafiku').every(item => item.instructor_id === secondInstructor.id)).toBeTruthy()
})

test('office compares actual proposal availability across instructor vehicle combinations', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-proposal-resource-combinations')
  const secondInstructor = await createInstructor(page, fixture.location, 'proposal-combination')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  for (const instructorId of [fixture.instructor.id, secondInstructor.id]) {
    await template.getByLabel('Instruktor grafiku').selectOption(instructorId)
    await template.getByRole('button', { name: 'Dodaj przedział' }).click()
    const interval = template.getByTestId('weekly-interval')
    await interval.getByLabel('Dzień tygodnia').selectOption('2')
    await interval.getByLabel('Od', { exact: true }).fill('09:00')
    await interval.getByLabel('Do', { exact: true }).fill('14:00')
    const saved = responseFor(page, '/api/v1/instructors/' + instructorId + '/weekly-template', 'PUT')
    await template.getByRole('button', { name: 'Zapisz grafik' }).click()
    expect((await saved).status()).toBe(200)
  }

  const generator = page.getByTestId('driving-schedule-proposals')
  const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
  await generator.getByLabel('Kursant').selectOption(fixture.studentId)
  expect((await coursesLoaded).status()).toBe(200)
  await generator.getByLabel('Aktywny kurs').selectOption(fixture.courseId)
  await generator.getByLabel('Od dnia').fill('2026-09-15')
  await generator.getByLabel('Do dnia').fill('2026-09-15')
  await generator.getByLabel('Czas jazdy (min)').fill('60')
  await generator.getByLabel('Krok propozycji (min)').fill('60')
  await generator.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)
  await generator.getByLabel('Porównaj dostępność kilku instruktorów').check()
  const picker = generator.getByTestId('proposal-instructor-picker')
  await picker.getByLabel('Jan Instruktor').first().check()
  await picker.getByLabel('Jan Instruktor').nth(1).check()
  const vehiclePicker = picker.getByTestId('proposal-vehicle-picker')
  await vehiclePicker.locator('input[type="checkbox"]').nth(0).check()
  await vehiclePicker.locator('input[type="checkbox"]').nth(1).check()

  const requests = []
  const capture = response => {
    if (response.url().includes('/api/v1/calendar/driving-schedule-proposals/preview') && response.request().method() === 'POST') {
      requests.push(response.request().postDataJSON())
    }
  }
  page.on('response', capture)
  await picker.getByRole('button', { name: 'Porównaj kombinacje zasobów' }).click()
  const results = generator.getByTestId('proposal-instructor-comparison')
  await expect(results.locator('.comparison-result')).toHaveCount(4)
  await expect.poll(() => requests.length).toBe(4)
  page.off('response', capture)
  expect(requests.map(item => item.instructor_id)).toEqual(expect.arrayContaining([fixture.instructor.id, secondInstructor.id]))
  expect(requests.map(item => item.vehicle_id)).toEqual(expect.arrayContaining([fixture.vehicle.id, secondVehicle.id]))
  expect(new Set(requests.map(item => item.instructor_id + ':' + item.vehicle_id)).size).toBe(4)
  expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(0)

  const chosen = results.locator('[data-instructor-id="' + secondInstructor.id + '"][data-vehicle-id="' + secondVehicle.id + '"]')
  await chosen.getByRole('button', { name: 'Użyj tej kombinacji' }).click()
  await expect(generator.getByTestId('proposal-instructor-select')).toHaveValue(secondInstructor.id)
  await expect(generator.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(secondVehicle.id)
  await expect(chosen).toContainText('Wybrana kombinacja')
  await expect(generator.locator('.candidate-list li').first()).toBeVisible()
  const acceptedRequest = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
  await generator.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
  const accepted = await acceptedRequest
  expect(accepted.status()).toBe(201)
  const body = await accepted.json()
  expect(body.created_count).toBeGreaterThan(0)
  const events = (await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')
  expect(events).toHaveLength(body.created_count)
  expect(events.every(item => item.instructor_id === secondInstructor.id && item.vehicle_id === secondVehicle.id)).toBeTruthy()
})

test('calendar empty state and role views are keyboard operable on mobile', async ({ page }) => {
  await calendarFixture(page, 'calendar-mobile-keyboard')
  await page.setViewportSize({ width: 390, height: 844 })

  await expect(page.getByRole('status').filter({ hasText: 'Brak wydarzeń w tym okresie' })).toBeVisible()
  const views = page.getByRole('group', { name: 'Widok kalendarza' })
  await expect(views).toBeVisible()
  const week = views.getByRole('button', { name: 'Tydzień' })
  await week.focus()
  await page.keyboard.press('Enter')
  await expect(week).toHaveAttribute('aria-pressed', 'true')

  const student = views.getByRole('button', { name: 'Kursant' })
  await student.focus()
  await page.keyboard.press('Space')
  await expect(student).toHaveAttribute('aria-pressed', 'true')
  await expect(page.getByRole('status').filter({ hasText: 'Brak wydarzeń w tym okresie' })).toBeVisible()
})


test('calendar mobile agenda, keyboard period navigation and retryable loading errors', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await calendarFixture(page, 'calendar-mobile-accessible')

  await expect(page.getByTestId('mobile-month-agenda')).toBeVisible()
  await expect(page.getByTestId('calendar-empty-state')).toBeVisible()

  const card = page.getByTestId('calendar-card')
  expect(await card.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBeTruthy()

  await page.getByRole('main').focus()
  const nextPeriod = responseFor(page, '/api/v1/calendar/events')
  await page.keyboard.press('Alt+ArrowRight')
  expect((await nextPeriod).status()).toBe(200)
  await expect(page.getByTestId('calendar-empty-state')).toBeVisible()

  await page.route('**/api/v1/calendar/events?*', route => route.abort())
  await page.getByRole('button', { name: 'Następny okres' }).click()
  await expect(page.getByTestId('calendar-load-error')).toBeVisible()
  await page.unroute('**/api/v1/calendar/events?*')

  const retry = responseFor(page, '/api/v1/calendar/events')
  await page.getByTestId('calendar-load-error').getByRole('button', { name: /Ponów ładowanie kalendarza/ }).click()
  expect((await retry).status()).toBe(200)
  await expect(page.getByTestId('calendar-empty-state')).toBeVisible()

  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  await expect(page.getByRole('dialog')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByRole('dialog')).toHaveCount(0)
})


test('staff archive is blocked until future calendar claims are resolved', async ({ page }) => {
  const fixture = await calendarFixture(page, 'staff-archive-impact')
  await page.goto('/kalendarz')
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const eventDialog = page.getByRole('dialog')
  await eventDialog.getByLabel('Rodzaj wydarzenia *').selectOption('general_event')
  await eventDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Wydarzenie przed archiwizacją instruktora')
  await eventDialog.getByLabel('Data rozpoczęcia *').fill('2027-01-15')
  await eventDialog.getByLabel('Godzina *').fill('10:00')
  await eventDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await eventDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await submitResource(page, '/api/v1/calendar/events')
  const event = (await getJson(page, '/api/v1/calendar/events?event_type[]=general_event'))[0]
  await page.goto('/pracownicy/' + fixture.instructor.id)
  const dialogs = []
  page.on('dialog', async dialog => {
    dialogs.push(dialog.message())
    await dialog.accept()
  })

  await page.getByRole('button', { name: 'Archiwizuj', exact: true }).click()

  await expect(page.getByRole('alert')).toContainText('Nie można zarchiwizować')
  expect(dialogs).toHaveLength(0)
  expect((await getJson(page, '/api/v1/staff/' + fixture.instructor.id)).archived_at).toBeNull()
  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=general_event')
  expect(events).toEqual(expect.arrayContaining([expect.objectContaining({ id: event.id, status: 'scheduled' })]))
})

test('vehicle archive is blocked until future calendar claims are resolved', async ({ page }) => {
  const fixture = await calendarFixture(page, 'vehicle-archive-impact')
  await page.goto('/kalendarz')
  await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const eventDialog = page.getByRole('dialog')
  await eventDialog.getByLabel('Rodzaj wydarzenia *').selectOption('general_event')
  await eventDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Wydarzenie przed archiwizacją pojazdu')
  await eventDialog.getByLabel('Data rozpoczęcia *').fill('2027-01-15')
  await eventDialog.getByLabel('Godzina *').fill('11:00')
  await eventDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await eventDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await eventDialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await submitResource(page, '/api/v1/calendar/events')
  const event = (await getJson(page, '/api/v1/calendar/events?event_type[]=general_event')).find(item => item.vehicle_id === fixture.vehicle.id)
  await page.goto('/pojazdy/' + fixture.vehicle.id)
  const dialogs = []
  page.on('dialog', async dialog => {
    dialogs.push(dialog.message())
    await dialog.accept()
  })

  await page.getByRole('button', { name: 'Archiwizuj', exact: true }).click()

  await expect(page.getByRole('alert')).toContainText('Nie można zarchiwizować')
  expect(dialogs).toHaveLength(0)
  expect((await getJson(page, '/api/v1/vehicles/' + fixture.vehicle.id)).archived_at).toBeNull()
  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=general_event')
  expect(events).toEqual(expect.arrayContaining([expect.objectContaining({ id: event.id, status: 'scheduled' })]))
})

test('office bulk resource reassignment previews conflicts and requires an explicit skip before atomic save', async ({ page }) => {
  const fixture = await calendarFixture(page, 'bulk-resource-reassign-preview', true)
  const replacement = await createInstructor(page, fixture.location, 'bulk-resource-reassign-new')
  await page.goto('/kalendarz')
  const clear = await createLesson(page, fixture, 'Jazda do zmiany bez konfliktu', '10:00')
  const conflicted = await createLesson(page, fixture, 'Jazda do jawnego pominięcia', '12:00')
  const clearSecond = await createLesson(page, fixture, 'Druga jazda do zmiany', '14:00')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const blocker = await page.request.post('/api/v1/calendar/driving-lessons', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
    data: {
      course_enrollment_id: fixture.other.courseId,
      starts_at: '2026-09-15T12:00:00+02:00',
      ends_at: '2026-09-15T13:00:00+02:00',
      instructor_id: replacement.id,
    },
  })
  expect(blocker.status()).toBe(201)

  await page.getByTestId('open-bulk-resource-reassign').click()
  const panel = page.getByTestId('bulk-resource-reassign')
  await expect(panel.locator('.bulk-reassign-list article')).toHaveCount(3)
  const firstLesson = panel.locator('.bulk-reassign-list article').filter({
    hasText: `${fixture.instructor.first_name} ${fixture.instructor.last_name}`,
  }).first()
  const currentResources = firstLesson.locator('small').nth(1)
  await expect(currentResources).toContainText(`${fixture.instructor.first_name} ${fixture.instructor.last_name}`)
  await expect(currentResources).toContainText(fixture.vehicle.registration_number)
  await panel.getByRole('searchbox', { name: 'Szukaj jazdy po nazwie, dacie lub zasobie' }).fill('jawnego pominiecia')
  await expect(panel.locator('.bulk-reassign-list article')).toHaveCount(1)
  await expect(panel.getByText('Brak instruktora')).toHaveCount(0)
  await panel.getByRole('checkbox').check()
  await panel.getByRole('searchbox', { name: 'Szukaj jazdy po nazwie, dacie lub zasobie' }).fill('')
  await expect(panel.locator('.bulk-reassign-list article')).toHaveCount(3)
  await expect(panel.getByRole('checkbox').nth(1)).toBeChecked()
  await panel.getByRole('checkbox').nth(0).check()
  await panel.getByRole('checkbox').nth(1).check()
  await panel.getByRole('checkbox').nth(2).check()
  await panel.getByLabel('Nowy instruktor').selectOption(replacement.id)
  const availableMessages = panel.getByText('Bez konfliktów — można zmienić zasób.', { exact: true })
  await expect(availableMessages).toHaveCount(2)
  for (const message of await availableMessages.all()) await expect(message).toBeVisible()
  await expect(panel.getByText('Konflikt — wymagana jawna decyzja pominięcia')).toBeVisible()
  const skip = panel.getByLabel('Jawnie pomiń tę jazdę')
  await skip.check()
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByRole('button', { name: 'Zmień zasoby dla bezkonfliktowych jazd' }).click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.updated.map(item => item.id)).toEqual([clear.source_id, clearSecond.source_id])
  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  expect(events.find(item => item.source_id === clear.source_id).instructor_id).toBe(replacement.id)
  expect(events.find(item => item.source_id === conflicted.source_id).instructor_id).toBe(fixture.instructor.id)
})

test('office bulk resource reassignment previews location conflicts and requires explicit skip before atomic save', async ({ page }) => {
  const fixture = await calendarFixture(page, 'bulk-location-reassign-preview', true)
  const replacementLocation = await createLocation(page, 'Filia Zapasowa')
  const blockerInstructor = await createInstructor(page, replacementLocation, 'bulk-location-blocker')
  await page.goto('/kalendarz')
  const clear = await createLesson(page, fixture, 'Jazda lokalizacja bez konfliktu', '10:00')
  const conflicted = await createLesson(page, fixture, 'Jazda lokalizacja do pominięcia', '12:00')
  const clearSecond = await createLesson(page, fixture, 'Druga jazda lokalizacja bez konfliktu', '14:00')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const blocker = await page.request.post('/api/v1/calendar/driving-lessons', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
    data: {
      course_enrollment_id: fixture.other.courseId,
      starts_at: '2026-09-15T12:00:00+02:00',
      ends_at: '2026-09-15T13:00:00+02:00',
      instructor_id: blockerInstructor.id,
      location_id: replacementLocation.id,
    },
  })
  expect(blocker.status()).toBe(201)

  await page.getByTestId('open-bulk-resource-reassign').click()
  const panel = page.getByTestId('bulk-resource-reassign')
  await panel.getByRole('checkbox').nth(0).check()
  await panel.getByRole('checkbox').nth(1).check()
  await panel.getByRole('checkbox').nth(2).check()
  await panel.getByLabel('Nowa lokalizacja').selectOption(replacementLocation.id)
  const availableMessages = panel.getByText('Bez konfliktów — można zmienić zasób.', { exact: true })
  await expect(availableMessages).toHaveCount(2)
  await expect(panel.getByText('Konflikt — wymagana jawna decyzja pominięcia')).toBeVisible()
  await expect(panel.getByText(/Lokalizacja:/)).toBeVisible()
  const skip = panel.getByLabel('Jawnie pomiń tę jazdę')
  await skip.check()

  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByRole('button', { name: 'Zmień zasoby dla bezkonfliktowych jazd' }).click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.updated.map(item => item.id)).toEqual([clear.source_id, clearSecond.source_id])
  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  expect(events.find(item => item.source_id === clear.source_id).location_id).toBe(replacementLocation.id)
  expect(events.find(item => item.source_id === clearSecond.source_id).location_id).toBe(replacementLocation.id)
  expect(events.find(item => item.source_id === conflicted.source_id).location_id).toBe(fixture.location.id)
})

test('office bulk reschedule supports different per-lesson targets and blocks the whole batch on a conflict', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'bulk-reschedule-per-lesson-targets')
  const first = await createLesson(page, fixture, 'Indywidualny termin pierwszy', '10:00')
  const second = await createLesson(page, fixture, 'Indywidualny termin drugi', '12:00')
  const blocker = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Blokada indywidualnego terminu',
    starts_at: '2026-09-16T12:00:00Z',
    ends_at: '2026-09-16T13:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })

  await page.getByTestId('open-bulk-reschedule').click()
  const panel = page.getByTestId('bulk-driving-lesson-reschedule')
  const firstCheck = panel.locator('.bulk-reschedule-row[data-lesson-id="' + first.source_id + '"] input[type="checkbox"]')
  const secondCheck = panel.locator('.bulk-reschedule-row[data-lesson-id="' + second.source_id + '"] input[type="checkbox"]')
  await firstCheck.check()
  await secondCheck.check()
  await panel.getByTestId('bulk-reschedule-target-' + first.source_id).fill('2026-09-16T09:00')
  await panel.getByTestId('bulk-reschedule-target-' + second.source_id).fill('2026-09-16T14:00')

  const bulkWrites = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-reschedule') {
      bulkWrites.push(request)
    }
  })
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  const firstPreview = panel.getByTestId('bulk-reschedule-preview-' + first.source_id)
  const secondPreview = panel.getByTestId('bulk-reschedule-preview-' + second.source_id)
  await expect(firstPreview).toContainText('Termin dostępny')
  await expect(secondPreview).toContainText('Konflikt')
  await expect(panel.getByTestId('bulk-reschedule-save')).toBeDisabled()
  expect(bulkWrites).toEqual([])
  expect(await getJson(page, '/api/v1/training-sessions/' + first.source_id)).toMatchObject({ version: 1, status: 'planned' })
  expect(await getJson(page, '/api/v1/training-sessions/' + second.source_id)).toMatchObject({ version: 1, status: 'planned' })

  await panel.getByTestId('bulk-reschedule-target-' + second.source_id).fill('2026-09-16T15:00')
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(firstPreview).toContainText('Termin dostępny')
  await expect(secondPreview).toContainText('Termin dostępny')
  await expect(panel.getByTestId('bulk-reschedule-save')).toBeEnabled()

  let confirmation = ''
  page.once('dialog', async dialog => {
    confirmation = dialog.message()
    await dialog.accept()
  })
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByTestId('bulk-reschedule-save').click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(confirmation).toContain('Zapisać indywidualne terminy dla 2 jazd?')
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.updated.map(item => item.id)).toEqual([first.source_id, second.source_id])
  expect(body.updated.map(item => item.starts_at)).toEqual([
    '2026-09-16T07:00:00+00:00',
    '2026-09-16T13:00:00+00:00',
  ])
  expect(body.updated.every(item => item.version === 2 && item.course_enrollment_id === fixture.courseId)).toBeTruthy()
  expect(await getJson(page, '/api/v1/training-sessions/' + blocker.id)).toMatchObject({ version: 1, status: 'planned' })
  expect(bulkWrites).toHaveLength(1)
  expect(providerCalls).toEqual([])
})

test('office bulk reschedule assigns distinct instructor vehicle and location targets per lesson with atomic conflict preview', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'bulk-reschedule-per-lesson-resources', true)
  const alternateLocation = await createLocation(page, 'Filia zasobów indywidualnych')
  const alternateInstructor = await createInstructor(page, fixture.location, 'bulk-reschedule-alternate')
  const alternateVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  const secondInstructor = await createInstructor(page, alternateLocation, 'bulk-reschedule-second')
  const secondVehicle = await createVehicle(page, alternateLocation, 'WZ 54322')
  const blockerInstructor = await createInstructor(page, fixture.location, 'bulk-reschedule-blocker')
  // The blocker shares the second lesson's vehicle, but is assigned to the other location.
  const blockedVehicle = await createVehicle(page, alternateLocation, 'WZ 67890', [fixture.location])

  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Indywidualne zasoby pierwszej jazdy',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.other.courseId,
    name: 'Indywidualne zasoby drugiej jazdy',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const blocker = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Blokada pojazdu drugiego terminu',
    // 12:00 Europe/Warsaw is 10:00 UTC on this September date.
    starts_at: '2026-09-16T10:00:00Z',
    ends_at: '2026-09-16T11:00:00Z',
    instructor_id: blockerInstructor.id,
    vehicle_id: blockedVehicle.id,
    location_id: fixture.location.id,
  })

  await page.goto('/kalendarz')
  await page.getByTestId('open-bulk-reschedule').click()
  const panel = page.getByTestId('bulk-driving-lesson-reschedule')
  const firstRow = panel.locator('.bulk-reschedule-row[data-lesson-id="' + first.id + '"]')
  const secondRow = panel.locator('.bulk-reschedule-row[data-lesson-id="' + second.id + '"]')
  await firstRow.locator('input[type="checkbox"]').check()
  await secondRow.locator('input[type="checkbox"]').check()
  await panel.getByTestId('bulk-reschedule-target-' + first.id).fill('2026-09-16T10:00')
  await panel.getByTestId('bulk-reschedule-target-' + second.id).fill('2026-09-16T12:00')

  await panel.getByLabel('Zastępczy instruktor (opcjonalnie)').selectOption(secondInstructor.id)
  await panel.getByLabel('Zastępczy pojazd (opcjonalnie)').selectOption(blockedVehicle.id)
  await panel.getByLabel('Zastępcza lokalizacja (opcjonalnie)').selectOption(alternateLocation.id)
  await panel.getByTestId('bulk-reschedule-instructor-' + first.id).selectOption(alternateInstructor.id)
  await panel.getByTestId('bulk-reschedule-vehicle-' + first.id).selectOption(alternateVehicle.id)
  await panel.getByTestId('bulk-reschedule-location-' + first.id).selectOption('__keep__')
  await panel.getByTestId('bulk-reschedule-instructor-' + second.id).selectOption('__keep__')
  await panel.getByTestId('bulk-reschedule-location-' + second.id).selectOption(alternateLocation.id)

  const bulkWrites = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-reschedule') bulkWrites.push(request)
  })
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(panel.getByTestId('bulk-reschedule-preview-' + first.id)).toContainText('Termin dostępny')
  await expect(panel.getByTestId('bulk-reschedule-preview-' + second.id)).toContainText('Konflikt: vehicle')
  await expect(panel.getByTestId('bulk-reschedule-preview-' + second.id)).not.toContainText('location')
  await expect(panel.getByTestId('bulk-reschedule-save')).toBeDisabled()
  expect(bulkWrites).toEqual([])
  expect(await getJson(page, '/api/v1/training-sessions/' + first.id)).toMatchObject({ version: 1, instructor_id: fixture.instructor.id, vehicle_id: fixture.vehicle.id, location_id: fixture.location.id })
  expect(await getJson(page, '/api/v1/training-sessions/' + second.id)).toMatchObject({ version: 1, instructor_id: fixture.instructor.id, vehicle_id: fixture.vehicle.id, location_id: fixture.location.id })

  await panel.getByTestId('bulk-reschedule-vehicle-' + second.id).selectOption(secondVehicle.id)
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(panel.getByTestId('bulk-reschedule-preview-' + first.id)).toContainText('Termin dostępny')
  await expect(panel.getByTestId('bulk-reschedule-preview-' + second.id)).toContainText('Termin dostępny')
  await expect(panel.getByTestId('bulk-reschedule-save')).toBeEnabled()

  page.once('dialog', dialog => dialog.accept())
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByTestId('bulk-reschedule-save').click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.updated.map(item => item.id)).toEqual([first.id, second.id])
  expect(body.updated[0]).toMatchObject({
    instructor_id: alternateInstructor.id,
    vehicle_id: alternateVehicle.id,
    location_id: fixture.location.id,
    version: 2,
  })
  expect(body.updated[1]).toMatchObject({
    // The row-level keep-current choice takes precedence over the shared instructor default.
    instructor_id: fixture.instructor.id,
    vehicle_id: secondVehicle.id,
    location_id: alternateLocation.id,
    version: 2,
  })
  expect(await getJson(page, '/api/v1/training-sessions/' + blocker.id)).toMatchObject({ version: 1, instructor_id: blockerInstructor.id, vehicle_id: blockedVehicle.id, location_id: fixture.location.id })
  expect(bulkWrites).toHaveLength(1)
  expect(providerCalls).toEqual([])
})

test('office bulk reschedule shifts selected planned lessons by OSK-local days and preserves duration and course', async ({ page }) => {
  const fixture = await calendarFixture(page, 'bulk-driving-lesson-reschedule')
  const first = await createLesson(page, fixture, 'Jazda zbiorcza pierwsza', '10:00')
  const second = await createLesson(page, fixture, 'Jazda zbiorcza druga', '12:00')

  await page.getByTestId('open-bulk-reschedule').click()
  const panel = page.getByTestId('bulk-driving-lesson-reschedule')
  await panel.getByRole('checkbox').nth(0).check()
  await panel.getByRole('checkbox').nth(1).check()
  await panel.getByLabel('Przesuń o liczbę dni').fill('1')
  await panel.getByTestId('bulk-reschedule-apply-shift').click()
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(panel.locator('.bulk-reschedule-preview.is-available')).toHaveCount(2)
  let confirmation = ''
  page.once('dialog', async dialog => {
    confirmation = dialog.message()
    await dialog.accept()
  })

  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByTestId('bulk-reschedule-save').click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(confirmation).toContain('Zapisać indywidualne terminy dla 2 jazd?')
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.updated.map(item => item.id)).toEqual([first.source_id, second.source_id])
  expect(body.updated.map(item => item.starts_at)).toEqual([
    '2026-09-16T08:00:00+00:00',
    '2026-09-16T10:00:00+00:00',
  ])
  expect(body.updated.every(item => item.version === 2 && item.course_enrollment_id === fixture.courseId)).toBeTruthy()
  await expect(panel).toHaveCount(0)
  await expect(page.getByText('Zbiorczo przeplanowano 2 jazdy. Grafik został odświeżony.', { exact: true })).toBeVisible()

  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  const firstEvent = events.find(item => item.source_id === first.source_id)
  const secondEvent = events.find(item => item.source_id === second.source_id)
  expect(firstEvent.status).toBe('planned')
  expect(secondEvent.status).toBe('planned')
  expect(new Date(firstEvent.starts_at).toISOString()).toBe('2026-09-16T08:00:00.000Z')
  expect(new Date(secondEvent.starts_at).toISOString()).toBe('2026-09-16T10:00:00.000Z')
})

test('office searches bulk reschedule lessons by OSK context and preserves hidden selections', async ({ page }) => {
  const fixture = await calendarFixture(page, 'bulk-reschedule-search-context')
  const first = await createLesson(page, fixture, 'Ćwiczenie żółte — pierwszy', '10:00')
  const second = await createLesson(page, fixture, 'Praktyka niebieska — drugi', '12:00')
  const third = await createLesson(page, fixture, 'Praktyka zielona — trzecia', '14:00')

  await page.getByTestId('open-bulk-reschedule').click()
  const panel = page.getByTestId('bulk-driving-lesson-reschedule')
  const search = panel.getByRole('searchbox', { name: 'Szukaj jazdy po nazwie, dacie, kursancie lub zasobie' })
  let searchSideEffects = 0
  page.on('request', request => {
    const pathname = new URL(request.url()).pathname
    if (request.method() === 'POST' && [
      '/api/v1/calendar/driving-lessons/preflight',
      '/api/v1/calendar/driving-lessons/bulk-reschedule',
    ].includes(pathname)) searchSideEffects++
  })
  await expect(panel.locator('.bulk-reschedule-row')).toHaveCount(3)
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"]`)).toContainText('Jan Instruktor')
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"]`)).toContainText(fixture.vehicle.registration_number)
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"]`)).toContainText('Filia Browser')
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"]`)).toContainText('Warszawa')

  await panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"] input[type="checkbox"]`).check()
  await panel.locator(`.bulk-reschedule-row[data-lesson-id="${second.source_id}"] input[type="checkbox"]`).check()
  await expect(panel).toContainText('Zaznaczone: 2')

  await search.fill('cwiczenie zolte')
  await expect(panel.locator('.bulk-reschedule-row')).toHaveCount(1)
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"] input[type="checkbox"]`)).toBeChecked()
  await expect(panel).toContainText('Widoczne: 1 z 3 · Zaznaczone: 2')

  await search.fill('fraza bez wynikow')
  await expect(panel.locator('.bulk-reschedule-row')).toHaveCount(0)
  await expect(panel.locator('.bulk-reschedule-list p[role="status"]')).toContainText('Brak jazd pasujących do wyszukiwania')
  await expect(panel).toContainText('Widoczne: 0 z 3 · Zaznaczone: 2')
  expect(searchSideEffects).toBe(0)

  await search.fill('')
  await expect(panel.locator('.bulk-reschedule-row')).toHaveCount(3)
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${first.source_id}"] input[type="checkbox"]`)).toBeChecked()
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${second.source_id}"] input[type="checkbox"]`)).toBeChecked()
  await expect(panel.locator(`.bulk-reschedule-row[data-lesson-id="${third.source_id}"] input[type="checkbox"]`)).not.toBeChecked()

  await panel.getByLabel('Przesuń o liczbę dni').fill('1')
  await panel.getByTestId('bulk-reschedule-apply-shift').click()
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(panel.locator('.bulk-reschedule-preview.is-available')).toHaveCount(2)
  page.once('dialog', dialog => dialog.accept())
  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
  await panel.getByTestId('bulk-reschedule-save').click()
  const response = await pending
  expect(response.status()).toBe(200)
  const body = await response.json()
  expect(body.updated.map(item => item.id)).toEqual([first.source_id, second.source_id])
  expect(body.count).toBe(2)
})

test('calendar compares published availability across instructors using server-side student resource claims', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-instructor-compare')
  const secondInstructor = await createInstructor(page, fixture.location, 'calendar-instructor-compare-second')
  await page.goto('/kalendarz')
  await createLesson(page, fixture, 'Zajęta jazda porównania', '10:00')

  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  for (const [instructorId, start, end] of [
    [fixture.instructor.id, '2026-09-15T10:00:00+02:00', '2026-09-15T11:00:00+02:00'],
    [secondInstructor.id, '2026-09-15T12:00:00+02:00', '2026-09-15T13:00:00+02:00'],
  ]) {
    const response = await page.request.post('/api/v1/availability-slots', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: { instructor_id: instructorId, vehicle_id: fixture.vehicle.id, location_id: fixture.location.id, starts_at: start, ends_at: end },
    })
    expect(response.status()).toBe(201)
  }

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const compare = page.getByTestId('availability-compare')
  await compare.getByLabel('Kursant do porównania').selectOption(fixture.studentId)
  await compare.getByLabel('Początek zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Koniec zakresu porównania').fill('2026-09-15')
  await compare.locator('[data-instructor-option-id="' + fixture.instructor.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-instructor-option-id="' + secondInstructor.id + '"] input[type="checkbox"]').check()

  let failSecondInstructorOnce = true
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    if (url.searchParams.get('staff_id') === secondInstructor.id && failSecondInstructorOnce) {
      failSecondInstructorOnce = false
      await route.abort()
      return
    }
    await route.continue()
  })

  const comparisons = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/availability-slots' && url.searchParams.get('student_id') === fixture.studentId
  })
  await compare.getByTestId('compare-resources').click()
  expect((await comparisons).status()).toBe(200)
  await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('0 wolnych terminów')
  await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('Nie udało się odczytać terminów')
  await expect(compare.getByTestId('retry-failed-instructors')).toBeVisible()

  const retried = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/availability-slots' && url.searchParams.get('staff_id') === secondInstructor.id
  })
  await compare.getByTestId('retry-failed-instructors').click()
  expect((await retried).status()).toBe(200)
  await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('1 wolnych terminów')
  await expect(compare).toContainText('To podgląd, nie rezerwacja')

  await compare.getByLabel('Długość porównywanego terminu').selectOption('30')
  await expect(compare.locator('[data-resource-id]')).toHaveCount(0)
})


test('calendar availability comparison can compare multiple vehicles for one learner', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-vehicle-compare')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 67890')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')

  for (const [vehicleId, start, end] of [
    [fixture.vehicle.id, '2026-09-15T10:00:00+02:00', '2026-09-15T11:00:00+02:00'],
    [secondVehicle.id, '2026-09-15T12:00:00+02:00', '2026-09-15T13:00:00+02:00'],
  ]) {
    const response = await page.request.post('/api/v1/availability-slots', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: { instructor_id: fixture.instructor.id, vehicle_id: vehicleId, location_id: fixture.location.id, starts_at: start, ends_at: end },
    })
    expect(response.status()).toBe(201)
  }

  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const compare = page.getByTestId('availability-compare')
  await compare.getByLabel('Kursant do porównania').selectOption(fixture.studentId)
  await compare.getByLabel('Początek zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Koniec zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Rodzaj porównywanych zasobów').selectOption('vehicle')
  await compare.getByLabel('Instruktor ograniczający porównanie pojazdów').selectOption(fixture.instructor.id)
  await compare.locator('[data-vehicle-option-id="' + fixture.vehicle.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-vehicle-option-id="' + secondVehicle.id + '"] input[type="checkbox"]').check()

  const firstRequest = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/availability-slots' && url.searchParams.get('vehicle_id') === fixture.vehicle.id
  })
  const secondRequest = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/availability-slots' && url.searchParams.get('vehicle_id') === secondVehicle.id
  })
  await compare.getByTestId('compare-resources').click()
  expect((await firstRequest).status()).toBe(200)
  expect((await secondRequest).status()).toBe(200)
  await expect(compare.locator('[data-resource-id="' + fixture.vehicle.id + '"]')).toContainText('1 wolnych terminów')
  await expect(compare.locator('[data-resource-id="' + secondVehicle.id + '"]')).toContainText('1 wolnych terminów')
  await expect(compare).toContainText('To podgląd, nie rezerwacja')
})

test('calendar compares exact instructor and vehicle combinations for one learner with isolated retry', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-resource-combination-matrix')
  const secondInstructor = await createInstructor(page, fixture.location, 'calendar-resource-combination-second')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const combinations = [
    [fixture.instructor.id, fixture.vehicle.id, '10:00'],
    [fixture.instructor.id, secondVehicle.id, '11:00'],
    [secondInstructor.id, fixture.vehicle.id, '12:00'],
    [secondInstructor.id, secondVehicle.id, '13:00'],
  ]

  for (const [instructorId, vehicleId, start] of combinations) {
    const [hour, minute] = start.split(':').map(Number)
    const end = String(hour + 1).padStart(2, '0') + ':' + String(minute).padStart(2, '0')
    const response = await page.request.post('/api/v1/availability-slots', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: {
        instructor_id: instructorId,
        vehicle_id: vehicleId,
        location_id: fixture.location.id,
        starts_at: '2026-09-15T' + start + ':00+02:00',
        ends_at: '2026-09-15T' + end + ':00+02:00',
      },
    })
    expect(response.status()).toBe(201)
  }

  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const compare = page.getByTestId('availability-compare')
  await compare.getByLabel('Kursant do porównania').selectOption(fixture.studentId)
  await compare.getByLabel('Początek zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Koniec zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Rodzaj porównywanych zasobów').selectOption('combination')
  await compare.locator('[data-instructor-option-id="' + fixture.instructor.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-instructor-option-id="' + secondInstructor.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-vehicle-option-id="' + fixture.vehicle.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-vehicle-option-id="' + secondVehicle.id + '"] input[type="checkbox"]').check()

  let failPairOnce = true
  const requestedPairs = new Set()
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    const instructorId = url.searchParams.get('staff_id')
    const vehicleId = url.searchParams.get('vehicle_id')
    if (url.searchParams.get('student_id') === fixture.studentId && instructorId && vehicleId) {
      requestedPairs.add(instructorId + ':' + vehicleId)
      if (instructorId === secondInstructor.id && vehicleId === secondVehicle.id && failPairOnce) {
        failPairOnce = false
        await route.abort()
        return
      }
    }
    await route.continue()
  })

  await compare.getByTestId('compare-resources').click()
  const failedPair = secondInstructor.id + ':' + secondVehicle.id
  await expect(compare.locator('[data-resource-id]')).toHaveCount(4)
  expect(requestedPairs.size).toBe(4)
  for (const [instructorId, vehicleId] of combinations) {
    const result = compare.locator('[data-resource-id="' + instructorId + ':' + vehicleId + '"]')
    if (instructorId + ':' + vehicleId === failedPair) {
      await expect(result).toContainText('Nie udało się odczytać terminów')
    } else {
      await expect(result).toContainText('1 wolnych terminów')
    }
  }

  const retry = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/availability-slots'
      && url.searchParams.get('staff_id') === secondInstructor.id
      && url.searchParams.get('vehicle_id') === secondVehicle.id
  })
  await compare.getByTestId('retry-failed-instructors').click()
  expect((await retry).status()).toBe(200)
  await expect(compare.locator('[data-resource-id="' + failedPair + '"]')).toContainText('1 wolnych terminów')
  await expect(compare).toContainText('To podgląd, nie rezerwacja')
})

test('calendar day view renders a full organization-local timeline and creates from an empty slot', async ({ page }) => {
  await calendarFixture(page, 'calendar-day-timeline')
  const views = page.getByRole('group', { name: 'Widok kalendarza' })
  const day = views.getByRole('button', { name: 'Dzień', exact: true })
  const pending = responseFor(page, '/api/v1/calendar/events')
  await day.click()
  expect((await pending).status()).toBe(200)

  const timeline = page.getByTestId('calendar-day-timeline')
  await expect(timeline).toBeVisible()
  await expect(timeline.locator('.day-timeline-row')).toHaveCount(48)
  await expect(timeline.locator('.day-timeline-time').first()).toHaveText('00:00')
  await expect(timeline.locator('.day-timeline-time').last()).toHaveText('23:30')

  const firstSlot = timeline.locator('.day-timeline-slot:not(:disabled)').first()
  await firstSlot.click()
  const dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('00:00')
  await dialog.getByRole('button', { name: 'Anuluj' }).click()
  await expect(dialog).toHaveCount(0)
})


test('calendar week time grid drag-reschedules a planned lesson to the selected local time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-week-timeline-reschedule')
  const lesson = await createLesson(page, fixture, 'Jazda do przesunięcia w osi', '10:00')

  await page.getByTestId('calendar-week-timeline-button').click()
  const board = page.getByTestId('calendar-week-timeline')
  const day = board.locator('[data-day-key="2026-09-15"]')
  const source = day.locator('.day-timeline-event-trigger').filter({ hasText: 'Jazda do przesunięcia w osi' })
  const target = day.getByRole('button', { name: 'Dodaj wpis od 12:00' })

  await expect(source).toHaveAttribute('draggable', 'true')
  await dragLessonToTarget(source, target)

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T12:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-15T13:00')

  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  expect(await updated.json()).toMatchObject({ id: lesson.id, status: 'planned', version: 2 })
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana')
})

test('calendar week time grid drag-selects an exact lesson duration without saving', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-week-timeline-range-draft')
  await createLesson(page, fixture, 'Jazda przykrywająca slot osi', '10:00')
  const mutations = []
  page.on('request', request => {
    const path = new URL(request.url()).pathname
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(request.method())
      && (path.startsWith('/api/v1/calendar/') || path.startsWith('/api/v1/training-sessions/'))) {
      mutations.push(request.method() + ' ' + path)
    }
  })

  await page.getByTestId('calendar-week-timeline-button').click()
  // The timeline shell appears before its asynchronous event projection is
  // ready. Wait for the authoritative calendar state before measuring slots;
  // otherwise Vue can replace the day subtree while the range geometry is read.
  await expect(page.getByTestId('calendar-card')).toHaveAttribute('aria-busy', 'false')
  // Resolve the timeline through the settled calendar card, not a document-wide
  // last() match. During the month-to-week transition Vue can retain an outgoing
  // board briefly; that detached/leaving subtree must never supply drag geometry.
  const activeBoard = page.locator('[data-testid="calendar-card"][aria-busy="false"] [data-testid="calendar-week-timeline"]')
  const day = activeBoard.locator('.week-timeline-day[data-day-key="2026-09-15"]')
  // Exercise the real pointer lifecycle: production resolves document-level
  // release coordinates against the physical slot, without pointer capture.
  const dragRange = async (from, to) => {
    const start = day.getByRole('button', { name: 'Dodaj wpis od ' + from })
    const end = day.getByRole('button', { name: 'Dodaj wpis od ' + to })
    // Align the shared timeline scrollport once for the complete range.
    // Calling scrollIntoViewIfNeeded() on each endpoint in sequence is unsafe:
    // the second call can scroll the first endpoint back out of the clipped
    // viewport, so the subsequent native mouse gesture starts outside the grid.
    // Resolve both endpoints and their geometry from the live day locator in
    // one browser task. A prior locator.evaluate(start) could retain a slot
    // while Vue replaces the day subtree after the calendar's busy flag clears.
    await expect(activeBoard).toHaveCount(1)
    await expect(day).toHaveCount(1)
    await expect(start).toBeVisible()
    await expect(end).toBeVisible()
    // The day scrollport is independently scrollable, but it can itself sit
    // below the browser viewport when the page is left at the top of the CRM.
    // Visibility assertions only check CSS visibility, not viewport exposure.
    // Bring the complete active timeline board into the page viewport before
    // aligning its nested horizontal and vertical scroll containers.
    await activeBoard.scrollIntoViewIfNeeded()
    // Resolve the actual start button, its containing day, the end button and
    // both scroll containers in one browser task. This avoids a separate
    // expect.poll() repeatedly querying a board while Vue updates its subtree:
    // the previous readiness poll could stay false even though the scoped
    // start/end locators were already attached and visible.
    const { startPoint: measuredStartPoint, endPoint: measuredEndPoint } = await page.evaluate(range => {
      // Resolve the complete active calendar subtree from the document in one
      // synchronous task. Locator.evaluate can retain a Vue transition node
      // between locator resolution and callback execution even after the
      // settled card has rendered its replacement subtree.
      const boards = Array.from(document.querySelectorAll(
        '[data-testid="calendar-card"][aria-busy="false"] [data-testid="calendar-week-timeline"]',
      ))
      const matchingDays = boards.flatMap(board => (Array.from(
        board.querySelectorAll('.week-timeline-day'),
      )).filter(day => day.dataset.dayKey === range.dayKey).map(day => ({ board, day })))
      const match = matchingDays.length === 1 ? matchingDays[0] : null
      const boardElement = match?.board ?? null
      const dayElement = match?.day ?? null
      const card = boardElement?.closest('[data-testid="calendar-card"]')
      const startElement = Array.from(dayElement?.querySelectorAll('.day-timeline-slot') ?? [])
        .find(slot => (slot).dataset.time === range.from)
      const endElement = Array.from(dayElement?.querySelectorAll('.day-timeline-slot') ?? [])
        .find(slot => (slot).dataset.time === range.to)
      const board = dayElement?.closest('.week-timeline-board')
      const scrollport = dayElement?.querySelector('.week-timeline-scroll')
      const canvas = dayElement?.querySelector('.week-timeline-canvas')

      if (matchingDays.length !== 1 || !(card instanceof HTMLElement)
        || !(boardElement instanceof HTMLElement) || !(dayElement instanceof HTMLElement)
        || !(board instanceof HTMLElement) || !(scrollport instanceof HTMLElement)
        || !(canvas instanceof HTMLElement) || !(startElement instanceof HTMLButtonElement)
        || !(endElement instanceof HTMLButtonElement) || card.getAttribute('aria-busy') !== 'false'
        || !card.isConnected || !boardElement.isConnected || !dayElement.isConnected
        || !startElement.isConnected || !endElement.isConnected
        || !card.contains(boardElement) || !boardElement.contains(dayElement)
        || startElement.dataset.time !== range.from || endElement.dataset.time !== range.to
        || dayElement.dataset.dayKey !== range.dayKey) {
        throw new Error('Requested range endpoints must belong to the same connected weekly day')
      }

      // Bring the requested day into the board's real horizontal viewport.
      const boardRect = board.getBoundingClientRect()
      const dayRect = dayElement.getBoundingClientRect()
      const visibleLeft = boardRect.left + board.clientLeft
      const visibleRight = visibleLeft + board.clientWidth
      const horizontalMargin = 8
      if (dayRect.left < visibleLeft + horizontalMargin) {
        board.scrollLeft = Math.max(0, board.scrollLeft - (visibleLeft + horizontalMargin - dayRect.left))
      } else if (dayRect.right > visibleRight - horizontalMargin) {
        board.scrollLeft = Math.min(
          board.scrollWidth - board.clientWidth,
          board.scrollLeft + dayRect.right - (visibleRight - horizontalMargin),
        )
      }

      // Scroll the day's independent vertical timeline so both endpoints are
      // physically hittable, preserving the exact selected interval.
      const scrollRect = scrollport.getBoundingClientRect()
      const startRect = startElement.getBoundingClientRect()
      const endRect = endElement.getBoundingClientRect()
      const rangeTop = Math.min(startRect.top, endRect.top)
      const rangeBottom = Math.max(startRect.bottom, endRect.bottom)
      const margin = 12
      // A nested scrollport may be clipped by the document viewport even when
      // its own client box contains the requested interval. Align against the
      // intersection of both viewports so the native pointer starts on pixels
      // that are actually exposed to the user, not merely inside scroll content.
      const visibleTop = Math.max(scrollRect.top, margin)
      const visibleBottom = Math.min(scrollRect.bottom, window.innerHeight) - margin
      if (rangeBottom - rangeTop > visibleBottom - visibleTop) {
        throw new Error('Timeline range does not fit in the visible browser scrollport')
      }
      if (rangeTop < visibleTop) {
        scrollport.scrollTop = Math.max(0, scrollport.scrollTop - (visibleTop - rangeTop))
      } else if (rangeBottom > visibleBottom) {
        scrollport.scrollTop = Math.min(
          scrollport.scrollHeight - scrollport.clientHeight,
          scrollport.scrollTop + rangeBottom - visibleBottom,
        )
      }

      const startBounds = startElement.getBoundingClientRect()
      const endBounds = endElement.getBoundingClientRect()
      return {
        startPoint: { x: startBounds.left + startBounds.width / 2, y: startBounds.top + startBounds.height / 2 },
        endPoint: { x: endBounds.left + endBounds.width / 2, y: endBounds.top + endBounds.height / 2 },
      }
    }, { from, to, dayKey: '2026-09-15' })
    const resolveVisibleHitPoint = async (locator, measuredPoint, endpoint) => {
      const point = await locator.evaluate((element, center) => {
        const rect = element.getBoundingClientRect()
        const candidates = [
          center,
          { x: center.x, y: rect.top + rect.height * 0.25 },
          { x: center.x, y: rect.top + rect.height * 0.75 },
          { x: rect.left + rect.width * 0.25, y: center.y },
          { x: rect.left + rect.width * 0.75, y: center.y },
          { x: rect.left + rect.width * 0.25, y: rect.top + rect.height * 0.25 },
          { x: rect.left + rect.width * 0.75, y: rect.top + rect.height * 0.25 },
          { x: rect.left + rect.width * 0.25, y: rect.top + rect.height * 0.75 },
          { x: rect.left + rect.width * 0.75, y: rect.top + rect.height * 0.75 },
        ]
        return candidates.find(candidate => {
          if (candidate.x < rect.left || candidate.x > rect.right
            || candidate.y < rect.top || candidate.y > rect.bottom
            || candidate.x < 0 || candidate.y < 0
            || candidate.x >= window.innerWidth || candidate.y >= window.innerHeight) return false
          const hit = document.elementFromPoint(candidate.x, candidate.y)
          return hit === element || (hit instanceof Element && element.contains(hit))
        }) ?? null
      }, measuredPoint)
      expect(point, endpoint + ' range endpoint must expose a real visible slot hit target')
        .not.toBeNull()
      return point
    }
    const startPoint = await resolveVisibleHitPoint(start, measuredStartPoint, from)
    const endPoint = await resolveVisibleHitPoint(end, measuredEndPoint, to)
    await page.mouse.move(startPoint.x, startPoint.y)
    await page.mouse.down()
    await page.mouse.move(endPoint.x, endPoint.y, { steps: 6 })
    await page.mouse.up()
  }

  await dragRange('09:00', '14:00')
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(mutations).toEqual([])

  // The fixture includes a planned lesson at 10:00. Its event card overlays
  // the empty-slot hit target, so begin and end on genuinely free timeline slots.
  await dragRange('11:00', '12:30')
  let dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('11:00')
  await expect(dialog.getByLabel('Ilość godzin')).toHaveValue('01:30')
  await expect(dialog.getByTestId('calendar-form-notice')).toContainText('zaznaczonego zakresu')
  expect(mutations).toEqual([])
  await dialog.getByRole('button', { name: 'Anuluj' }).click()
  await expect(dialog).toHaveCount(0)

  await dragRange('12:00', '11:00')
  dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('11:00')
  await expect(dialog.getByLabel('Ilość godzin')).toHaveValue('01:00')
  expect(mutations).toEqual([])
  await dialog.getByRole('button', { name: 'Anuluj' }).click()
  await expect(dialog).toHaveCount(0)
})

test('calendar week time grid shows seven local-day timelines and prefills a selected free slot', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-week-time-grid')
  await createLesson(page, fixture, 'Jazda siatka tygodnia', '10:00')

  await page.getByTestId('calendar-week-timeline-button').click()
  const board = page.getByTestId('calendar-week-timeline')
  await expect(board).toBeVisible()
  await expect(board.locator('[data-day-key]')).toHaveCount(7)

  const selectedDay = board.locator('[data-day-key="2026-09-15"]')
  await expect(selectedDay.getByText('Jazda siatka tygodnia')).toBeVisible()
  await expect(selectedDay.getByText('10:00–11:00')).toBeVisible()
  await selectedDay.getByRole('button', { name: 'Dodaj wpis od 11:00' }).click()

  const dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('11:00')
})


test('daily dispatch unassigned queue filters supported missing vehicle state and preserves instructor requirement', async ({ page }) => {
  const fixture = await calendarFixture(page, 'daily-dispatch-unassigned-filters')
  const missingVehicle = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna kolejka bez pojazdu',
    starts_at: '2026-09-15T10:00:00+02:00',
    ends_at: '2026-09-15T11:00:00+02:00',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    location_id: fixture.location.id,
  })
  expect(missingVehicle).toMatchObject({
    status: 'planned',
    version: 1,
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
  })

  const rejectedInstructorless = await page.request.post('/api/v1/calendar/driving-lessons', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': await page.locator('meta[name="csrf-token"]').getAttribute('content'),
      'Idempotency-Key': randomUUID(),
    },
    data: {
      course_enrollment_id: fixture.courseId,
      name: 'Niedozwolona jazda bez instruktora',
      starts_at: '2026-09-15T12:00:00+02:00',
      ends_at: '2026-09-15T13:00:00+02:00',
      instructor_id: null,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
    },
  })
  expect(rejectedInstructorless.status()).toBe(422)
  expect((await rejectedInstructorless.json()).errors.instructor_id)
    .toContain('The instructor id field is required.')

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz?view=dispatch')
  expect((await loaded).status()).toBe(200)
  const board = page.getByTestId('calendar-dispatch-board')
  const queue = board.locator('.dispatch-unassigned')
  const cards = queue.getByTestId('dispatch-lesson-card')
  const allFilter = board.getByTestId('dispatch-unassigned-filter-all')
  const instructorFilter = board.getByTestId('dispatch-unassigned-filter-instructor')
  const vehicleFilter = board.getByTestId('dispatch-unassigned-filter-vehicle')
  await expect(cards).toHaveCount(1)
  await expect(allFilter).toHaveAttribute('aria-pressed', 'true')
  await expect(queue.getByText('1 z 1 jazd')).toBeVisible()

  const requests = []
  const mutations = []
  page.on('request', request => {
    const url = new URL(request.url())
    requests.push(request.method() + ' ' + url.pathname)
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(request.method())) {
      mutations.push(request.method() + ' ' + url.pathname)
    }
  })
  const requestsBeforeFiltering = requests.length

  await instructorFilter.click()
  await expect(instructorFilter).toHaveAttribute('aria-pressed', 'true')
  await expect(cards).toHaveCount(0)
  await expect(queue.getByText('0 z 1 jazd')).toBeVisible()
  await expect(queue.getByRole('status')).toHaveText('Brak jazd z wybranym brakiem przydziału.')

  await vehicleFilter.click()
  await expect(vehicleFilter).toHaveAttribute('aria-pressed', 'true')
  await expect(cards).toHaveCount(1)
  await expect(queue.getByText('1 z 1 jazd')).toBeVisible()
  await expect(cards.filter({ hasText: 'Dzienna kolejka bez pojazdu' })).toHaveCount(1)

  await allFilter.click()
  await expect(allFilter).toHaveAttribute('aria-pressed', 'true')
  await expect(cards).toHaveCount(1)
  await expect(queue.getByText('1 z 1 jazd')).toBeVisible()
  expect(requests).toHaveLength(requestsBeforeFiltering)
  expect(mutations).toEqual([])
})

test('daily dispatch bulk assignment preflights and atomically assigns only the selected OSK-local day', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'daily-dispatch-bulk-assignment')
  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna jazda bez pojazdu A',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna jazda bez pojazdu B',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const outsideDay = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda spoza dnia dyspozytorni',
    starts_at: '2026-09-16T08:00:00Z',
    ends_at: '2026-09-16T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz?view=dispatch')
  expect((await loaded).status()).toBe(200)
  const board = page.getByTestId('calendar-dispatch-board')
  await board.getByTestId('dispatch-open-bulk-assignment').click()
  const bulk = board.getByTestId('dispatch-bulk-assignment')
  const firstCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + first.id + '"]')
  const secondCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + second.id + '"]')
  await expect(firstCard).toHaveCount(1)
  await expect(secondCard).toHaveCount(1)
  await expect(bulk.getByTestId('unassigned-lesson-card')).toHaveCount(2)
  await expect(bulk.locator('[data-lesson-id="' + outsideDay.id + '"]')).toHaveCount(0)

  await firstCard.getByRole('checkbox').check()
  await secondCard.getByRole('checkbox').check()
  await firstCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await secondCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await expect(firstCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(secondCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeEnabled()

  page.on('dialog', dialog => dialog.accept())
  const assignment = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-assign', 'POST')
  await bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' }).click()
  const response = await assignment
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  expect(await response.json()).toMatchObject({ count: 2 })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + first.id))
    .toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + second.id))
    .toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + outsideDay.id))
    .toMatchObject({ version: 1, vehicle_id: null })
  expect(providerCalls).toEqual([])
})


test('daily dispatch bulk assignment blocks the entire day batch when one lesson conflicts', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'daily-dispatch-bulk-assignment-conflict', true)
  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna jazda z konfliktem zasobu',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const conflictLocation = await createLocation(page, 'Filia kolizyjna dyspozytorni')
  const otherInstructor = await createInstructor(page, conflictLocation, 'daily-dispatch-conflict-instructor')
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.other.courseId,
    name: 'Pojazd zajęty w dziennej dyspozytorni',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: conflictLocation.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Dzienna jazda bez konfliktu zasobu',
    starts_at: '2026-09-15T12:00:00Z',
    ends_at: '2026-09-15T13:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz?view=dispatch')
  expect((await loaded).status()).toBe(200)
  const board = page.getByTestId('calendar-dispatch-board')
  await board.getByTestId('dispatch-open-bulk-assignment').click()
  const bulk = board.getByTestId('dispatch-bulk-assignment')
  const firstCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + first.id + '"]')
  const secondCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + second.id + '"]')
  await expect(firstCard).toHaveCount(1)
  await expect(secondCard).toHaveCount(1)
  await firstCard.getByRole('checkbox').check()
  await secondCard.getByRole('checkbox').check()
  await firstCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await secondCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await expect(firstCard.locator('[data-preview-state="conflict"]')).toBeVisible()
  await expect(secondCard.locator('[data-preview-state="available"]')).toBeVisible()
  const assignmentRequests = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-assign') {
      assignmentRequests.push(request)
    }
  })
  await expect(bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeDisabled()
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + first.id))
    .toMatchObject({ version: 1, vehicle_id: null })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + second.id))
    .toMatchObject({ version: 1, vehicle_id: null })
  expect(assignmentRequests).toEqual([])
  expect(providerCalls).toEqual([])
})

test('calendar unassigned lesson queue exposes missing vehicle and saves assignment only after explicit confirmation', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'unassigned-lesson-queue')
  const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda bez pojazdu',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
  })
  expect(lesson).toMatchObject({
    name: 'Jazda bez pojazdu',
    status: 'planned',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    version: 1,
  })

  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  expect((await calendarLoaded).status()).toBe(200)
  await page.getByTestId('calendar-unassigned-view-button').click()

  const queue = page.getByTestId('unassigned-lesson-queue')
  await expect(queue).toBeVisible()
  await expect(queue.getByTestId('unassigned-total')).toHaveText('1')
  await expect(queue.getByTestId('unassigned-instructor-count')).toHaveText('0')
  await expect(queue.getByTestId('unassigned-vehicle-count')).toHaveText('1')
  const card = queue.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + lesson.id + '"]')
  await expect(card).toHaveCount(1)
  await expect(card).toContainText('Jazda bez pojazdu')
  await expect(card).toContainText('Maria Kalendarzowa')
  await expect(card).toContainText('Brak pojazdu')

  await card.getByRole('button', { name: 'Uzupełnij przydział: Jazda bez pojazdu' }).click()
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor.getByLabel('Pojazd')).toHaveValue('')
  await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  await expect(editor.getByRole('button', { name: 'Zapisz zmianę' })).toBeEnabled()

  await editor.getByLabel('Pojazd').selectOption(fixture.vehicle.id)
  const updatePending = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const updated = await updatePending
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect(updated.headers()['etag']).toBe('"v2"')
  expect(await updated.json()).toMatchObject({
    id: lesson.id,
    status: 'planned',
    version: 2,
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
  })
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana')
  await expect(queue.getByTestId('unassigned-total')).toHaveText('0')
  await expect(queue.getByTestId('unassigned-lesson-empty')).toBeVisible()
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.id)).toMatchObject({
    id: lesson.id,
    version: 2,
    vehicle_id: fixture.vehicle.id,
  })
  expect(providerCalls).toEqual([])
})

test('calendar unassigned bulk assignment blocks the whole batch when any selected resource preview conflicts', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'unassigned-bulk-assignment-conflict', true)
  const target = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda do przydzielenia z konfliktem',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
  })
  const otherInstructor = await createInstructor(page, fixture.location, 'unassigned-conflict-other')
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.other.courseId,
    name: 'Zajęty zasób w tym samym czasie',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
  })
  const secondTarget = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Druga jazda do przydzielenia',
    starts_at: '2026-09-15T12:00:00Z',
    ends_at: '2026-09-15T13:00:00Z',
    instructor_id: fixture.instructor.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-unassigned-view-button').click()
  const refreshedQueue = page.getByTestId('unassigned-lesson-queue')
  const firstCard = refreshedQueue.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + target.id + '"]')
  const secondCard = refreshedQueue.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + secondTarget.id + '"]')
  await firstCard.getByRole('checkbox').check()
  await secondCard.getByRole('checkbox').check()
  await firstCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await secondCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await expect(firstCard.locator('[data-preview-state="conflict"]')).toBeVisible()
  await expect(secondCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(refreshedQueue.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeDisabled()
  await expect(firstCard.getByRole('alert')).toContainText('Nie można przydzielić tej jazdy')
  expect(providerCalls).toEqual([])
})

test('calendar dispatch board assigns individual resources to selected lessons atomically', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'unassigned-bulk-assignment')
  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Pierwsza jazda bez pojazdu',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Druga jazda bez pojazdu',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
  })
  expect(first.vehicle_id).toBeNull()
  expect(second.vehicle_id).toBeNull()

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-unassigned-view-button').click()
  const queue = page.getByTestId('unassigned-lesson-queue')
  await expect(queue.getByTestId('unassigned-total')).toHaveText('2')
  await queue.locator('[data-testid="unassigned-lesson-card"]').nth(0).getByRole('checkbox').check()
  await queue.locator('[data-testid="unassigned-lesson-card"]').nth(1).getByRole('checkbox').check()
  for (const card of await queue.locator('[data-testid="unassigned-lesson-card"]').all()) {
    await card.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  }
  await expect(queue.locator('[data-preview-state="available"]')).toHaveCount(2)
  await expect(queue.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeEnabled()
  page.on('dialog', dialog => dialog.accept())

  const assignment = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-assign', 'POST')
  await queue.getByRole('button', { name: 'Zapisz przydziały (2/20)' }).click()
  const response = await assignment
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  expect(await response.json()).toMatchObject({ count: 2 })
  await expect(queue.getByRole('status')).toContainText('Przydzielono zasoby do 2 jazd')
  await expect(queue.getByTestId('unassigned-total')).toHaveText('0')
  await expect(queue.getByTestId('unassigned-lesson-empty')).toBeVisible()
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + first.id)).toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + second.id)).toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(providerCalls).toEqual([])
})

test('weekly dispatch workbench shows seven OSK days, both resource perspectives and unassigned queue without implicit writes', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-workbench')
  const complete = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Kompletnie przydzielona jazda tygodnia',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const unassigned = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda tygodnia bez pojazdu',
    starts_at: '2026-09-17T10:00:00Z',
    ends_at: '2026-09-17T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  expect((await loaded).status()).toBe(200)
  const before = await getJson(page, '/api/v1/calendar/driving-lessons/' + unassigned.id)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  await expect(board).toBeVisible()
  await expect(board.locator('.weekly-dispatch-summary')).toHaveAttribute('aria-live', 'polite')
  await expect(board.locator('.weekly-dispatch-summary')).toHaveAttribute('aria-atomic', 'true')
  await expect(board.locator('.weekly-dispatch-day')).toHaveCount(14)
  await expect(board.getByText('Wymaga przydziału — cały tydzień')).toBeVisible()
  await expect(board.locator('[data-testid="weekly-dispatch-unassigned"]').filter({ hasText: 'Jazda tygodnia bez pojazdu' })).toBeVisible()
  await expect(board.getByRole('heading', { name: 'Instruktorzy' })).toBeVisible()
  await expect(board.getByRole('heading', { name: 'Pojazdy' })).toBeVisible()
  await expect(board.getByRole('group', { name: /Instruktor Jan Instruktor, .* jazd/ })).toBeVisible()
  await expect(board.getByRole('group', { name: /Pojazd Toyota Yaris, .* jazd/ })).toBeVisible()
  await expect(board.locator('.weekly-dispatch-day').first()).toHaveAttribute('role', 'group')
  const instructorTuesday = board.locator('[data-testid="weekly-dispatch-instructor-day"][data-resource-id="' + fixture.instructor.id + '"][data-date="2026-09-15"]')
  const instructorThursday = board.locator('[data-testid="weekly-dispatch-instructor-day"][data-resource-id="' + fixture.instructor.id + '"][data-date="2026-09-17"]')
  const vehicleTuesday = board.locator('[data-testid="weekly-dispatch-vehicle-day"][data-resource-id="' + fixture.vehicle.id + '"][data-date="2026-09-15"]')
  await expect(instructorTuesday.getByTestId('weekly-dispatch-resource-day-summary')).toHaveText('1 jazda · 0 bez pojazdu')
  await expect(instructorThursday.getByTestId('weekly-dispatch-resource-day-summary')).toHaveText('1 jazda · 1 bez pojazdu')
  await expect(vehicleTuesday.getByTestId('weekly-dispatch-resource-day-summary')).toHaveText('1 jazda · 0 bez instruktora')
  await expect(instructorThursday).toHaveAttribute('aria-label', /czw\., 17 wrz: 1 jazda · 1 bez pojazdu/)
  await expect(board.locator('[data-testid="weekly-dispatch-unassigned"]').getByRole('button', { name: /Edytuj \/ przypisz jazdę:.*Jazda tygodnia bez pojazdu/ })).toBeVisible()
  await page.setViewportSize({ width: 390, height: 844 })
  const mobileSwitch = board.getByTestId('weekly-dispatch-mobile-switch')
  const instructorsSwitch = mobileSwitch.getByTestId('weekly-dispatch-instructors-switch')
  const vehiclesSwitch = mobileSwitch.getByTestId('weekly-dispatch-vehicles-switch')
  const instructorGroup = board.locator('#weekly-instructors-group')
  const vehicleGroup = board.locator('#weekly-vehicles-group')
  await expect(instructorsSwitch).toHaveText('Instruktorzy (1)')
  await expect(vehiclesSwitch).toHaveText('Pojazdy (1)')
  await expect(instructorsSwitch).toHaveAttribute('aria-controls', 'weekly-instructors-group')
  await expect(vehiclesSwitch).toHaveAttribute('aria-controls', 'weekly-vehicles-group')
  await expect(instructorsSwitch).toHaveAttribute('aria-pressed', 'true')
  await expect(instructorGroup).toBeVisible()
  await expect(vehicleGroup).toBeHidden()
  await instructorsSwitch.focus()
  await page.keyboard.press('Tab')
  await expect(vehiclesSwitch).toBeFocused()
  await expect(vehiclesSwitch).toHaveCSS('outline-style', 'solid')
  await vehiclesSwitch.click()
  await expect(vehiclesSwitch).toHaveAttribute('aria-pressed', 'true')
  await expect(instructorsSwitch).toHaveAttribute('aria-pressed', 'false')
  await expect(instructorGroup).toBeHidden()
  await expect(vehicleGroup).toBeVisible()
  await expect(board.locator('[data-testid="weekly-dispatch-unassigned"]').filter({ hasText: 'Jazda tygodnia bez pojazdu' })).toBeVisible()
  await instructorsSwitch.click()
  await expect(instructorsSwitch).toHaveAttribute('aria-pressed', 'true')
  await expect(instructorGroup).toBeVisible()
  await expect(vehicleGroup).toBeHidden()
  await page.setViewportSize({ width: 1440, height: 1000 })
  await expect(board.locator('.weekly-dispatch-lesson').filter({ hasText: 'Kompletnie przydzielona jazda tygodnia' })).toHaveCount(2)

  const editorResponse = responseFor(page, '/api/v1/calendar/driving-lessons/' + unassigned.id)
  await board.locator('[data-testid="weekly-dispatch-unassigned"]').filter({ hasText: 'Jazda tygodnia bez pojazdu' }).getByRole('button', { name: /Edytuj \/ przypisz jazdę:/ }).click()
  expect((await editorResponse).status()).toBe(200)
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.locator('form')).toBeVisible()
  await expect(editor.getByLabel('Instruktor', { exact: true })).toHaveValue(fixture.instructor.id)
  await expect(editor.getByLabel('Pojazd', { exact: true })).toHaveValue('')
  await editor.locator('footer').getByRole('button', { name: 'Zamknij', exact: true }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + unassigned.id)).toMatchObject({ version: before.version, vehicle_id: null })
  expect(providerCalls).toEqual([])
})

test('weekly dispatch sorts instructor and vehicle lanes independently by actual planned workload', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-workload-sorting')
  const secondInstructor = await createInstructor(page, fixture.location, 'weekly-dispatch-second-instructor')
  const secondVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  const secondCourse = await createStudentCourse(page, secondInstructor, 'MniejObciazona')
  const firstResourceFixture = { ...fixture }
  const secondResourceFixture = { ...fixture, instructor: secondInstructor, vehicle: secondVehicle, ...secondCourse }

  // Creating the second student navigates away from the calendar; return before using its event editor.
  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarLoaded).status()).toBe(200)

  await createLesson(page, firstResourceFixture, 'Obciążenie instruktor A i pojazd A 1', '08:00')
  await createLesson(page, firstResourceFixture, 'Obciążenie instruktor A i pojazd A 2', '10:00')
  await createLesson(page, secondResourceFixture, 'Obciążenie instruktor B i pojazd B', '12:00')

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const instructorRows = board.locator('#weekly-instructors-group > .weekly-dispatch-resource')
  const vehicleRows = board.locator('#weekly-vehicles-group > .weekly-dispatch-resource')
  await expect(instructorRows).toHaveCount(2)
  await expect(vehicleRows).toHaveCount(2)

  const instructorIds = async () => instructorRows.evaluateAll(rows => rows.map(row => row.getAttribute('data-resource-id')))
  const vehicleIds = async () => vehicleRows.evaluateAll(rows => rows.map(row => row.getAttribute('data-resource-id')))
  const defaultInstructorOrder = await instructorIds()
  const defaultVehicleOrder = await vehicleIds()
  expect(defaultInstructorOrder).toHaveLength(2)
  expect(defaultVehicleOrder).toHaveLength(2)

  const mutations = []
  page.on('request', request => {
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(request.method())
      && /\/api\/v1\/(calendar\/driving-lessons|training-sessions)/.test(new URL(request.url()).pathname)) {
      mutations.push(request.method() + ' ' + new URL(request.url()).pathname)
    }
  })

  await board.getByTestId('weekly-dispatch-instructor-sort').selectOption('least-loaded')
  expect(await instructorIds()).toEqual([secondInstructor.id, fixture.instructor.id])
  expect(await vehicleIds()).toEqual(defaultVehicleOrder)

  await board.getByTestId('weekly-dispatch-vehicle-sort').selectOption('most-loaded')
  expect(await vehicleIds()).toEqual([fixture.vehicle.id, secondVehicle.id])
  expect(await instructorIds()).toEqual([secondInstructor.id, fixture.instructor.id])

  await board.getByTestId('weekly-dispatch-instructor-sort').selectOption('most-loaded')
  expect(await instructorIds()).toEqual([fixture.instructor.id, secondInstructor.id])
  await board.getByTestId('weekly-dispatch-instructor-sort').selectOption('default')
  await board.getByTestId('weekly-dispatch-vehicle-sort').selectOption('default')
  expect(await instructorIds()).toEqual(defaultInstructorOrder)
  expect(await vehicleIds()).toEqual(defaultVehicleOrder)
  await expect(board.locator('.weekly-dispatch-lesson')).toHaveCount(6)
  expect(mutations).toEqual([])
})

test('weekly dispatch drag-reschedules planned lessons through explicit versioned editor saves', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-drag-reschedule')
  const lesson = await createLesson(page, fixture, 'Jazda do przesunięcia w dyspozytorni', '10:00')
  expect(new Date(lesson.starts_at).toISOString()).toBe('2026-09-15T08:00:00.000Z')
  expect(new Date(lesson.ends_at).toISOString()).toBe('2026-09-15T09:00:00.000Z')
  expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Europe/Warsaw')
  expect((await getJson(page, '/api/v1/calendar/context')).timezone).toBe('Europe/Warsaw')
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const instructorSourceDay = board.locator('[data-testid="weekly-dispatch-instructor-day"][data-date="2026-09-15"][data-resource-id="' + fixture.instructor.id + '"]')
  const source = instructorSourceDay.locator('.weekly-dispatch-lesson').filter({ hasText: 'Jazda do przesunięcia w dyspozytorni' })
  const sourceHandle = source.locator('button.weekly-dispatch-lesson-open')
  await expect(source).not.toHaveAttribute('draggable', 'true')
  await expect(sourceHandle).toHaveAttribute('draggable', 'true')
  const instructorTargetDay = board.locator('[data-testid="weekly-dispatch-instructor-day"][data-date="2026-09-16"][data-resource-id="' + fixture.instructor.id + '"]')
  await expect(instructorTargetDay.getByTestId('weekly-dispatch-resource-day-summary')).toContainText('0 jazd')
  await expect(instructorTargetDay.locator('.weekly-dispatch-lesson')).toHaveCount(0)
  await dragLessonToTarget(source, instructorTargetDay)

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-16T10:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-16T11:00')
  await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  const writesBeforeConfirm = []
  const observeWrites = request => {
    if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/' + lesson.id)) writesBeforeConfirm.push(request)
  }
  page.on('request', observeWrites)
  await expect(editor.getByRole('button', { name: 'Zapisz zmianę' })).toBeEnabled()
  expect(writesBeforeConfirm).toHaveLength(0)
  const firstUpdate = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const firstResponse = await firstUpdate
  expect(firstResponse.status()).toBe(200)
  expect(firstResponse.request().headers()['if-match']).toBe('"v1"')
  expect(firstResponse.headers()['etag']).toBe('"v2"')
  expect(await firstResponse.json()).toMatchObject({
    id: lesson.id,
    status: 'planned',
    version: 2,
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  page.off('request', observeWrites)
  await expect(editor.getByRole('button', { name: 'Cofnij ostatnią zmianę' })).toBeEnabled()
  await editor.getByLabel('Zamknij').click()
  await expect(editor).toHaveCount(0)

  const vehicleSourceDay = board.locator('[data-testid="weekly-dispatch-vehicle-day"][data-date="2026-09-16"][data-resource-id="' + fixture.vehicle.id + '"]')
  const movedSource = vehicleSourceDay.locator('.weekly-dispatch-lesson').filter({ hasText: 'Jazda do przesunięcia w dyspozytorni' })
  const movedSourceHandle = movedSource.locator('button.weekly-dispatch-lesson-open')
  await expect(movedSource).not.toHaveAttribute('draggable', 'true')
  await expect(movedSourceHandle).toHaveAttribute('draggable', 'true')
  const vehicleTargetDay = board.locator('[data-testid="weekly-dispatch-vehicle-day"][data-date="2026-09-17"][data-resource-id="' + fixture.vehicle.id + '"]')
  await expect(vehicleTargetDay.getByTestId('weekly-dispatch-resource-day-summary')).toContainText('0 jazd')
  await expect(vehicleTargetDay.locator('.weekly-dispatch-lesson')).toHaveCount(0)
  await dragLessonToTarget(movedSource, vehicleTargetDay)
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-17T10:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-17T11:00')
  await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  const secondUpdate = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const secondResponse = await secondUpdate
  expect(secondResponse.status()).toBe(200)
  expect(secondResponse.request().headers()['if-match']).toBe('"v2"')
  expect(secondResponse.headers()['etag']).toBe('"v3"')
  expect(await secondResponse.json()).toMatchObject({
    id: lesson.id,
    status: 'planned',
    version: 3,
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
})
test('weekly dispatch groups unassigned lessons by OSK-local day and keeps day counts aligned with filters', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-unassigned-day-groups')
  const lessonInputs = [
    { name: 'Brak pojazdu — wtorek pierwszy', starts_at: '2026-09-15T08:00:00Z', ends_at: '2026-09-15T09:00:00Z' },
    { name: 'Brak pojazdu — wtorek drugi', starts_at: '2026-09-15T09:00:00Z', ends_at: '2026-09-15T10:00:00Z' },
    { name: 'Brak pojazdu — czwartek', starts_at: '2026-09-17T08:00:00Z', ends_at: '2026-09-17T09:00:00Z' },
  ]
  for (const lesson of lessonInputs) {
    await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.courseId,
      name: lesson.name,
      starts_at: lesson.starts_at,
      ends_at: lesson.ends_at,
      instructor_id: fixture.instructor.id,
      location_id: fixture.location.id,
    })
  }

  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()

  const board = page.getByTestId('calendar-weekly-dispatch')
  const groups = board.getByTestId('weekly-dispatch-unassigned-day-group')
  await expect(groups).toHaveCount(2)
  await expect(groups.nth(0)).toHaveAttribute('data-date', '2026-09-15')
  await expect(groups.nth(0)).toContainText('2 jazdy')
  await expect(groups.nth(0).getByTestId('weekly-dispatch-unassigned')).toHaveCount(2)
  await expect(groups.nth(1)).toHaveAttribute('data-date', '2026-09-17')
  await expect(groups.nth(1)).toContainText('1 jazda')
  await expect(groups.nth(1).getByTestId('weekly-dispatch-unassigned')).toHaveCount(1)

  await board.getByTestId('weekly-dispatch-unassigned-filter-instructor').click()
  await expect(groups).toHaveCount(0)
  await expect(board.getByText('0 z 3 jazd')).toBeVisible()

  await board.getByTestId('weekly-dispatch-unassigned-filter-all').click()
  await expect(groups).toHaveCount(2)
  await expect(board.getByTestId('weekly-dispatch-unassigned')).toHaveCount(3)
})

test('weekly dispatch unassigned queue filters missing instructor and vehicle without changing lesson data', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-unassigned-filters')
  const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda do filtrowania brakującego pojazdu',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const cards = board.getByTestId('weekly-dispatch-unassigned')
  await expect(cards).toHaveCount(1)
  await expect(board.getByTestId('weekly-dispatch-unassigned-filter-all')).toHaveAttribute('aria-pressed', 'true')

  await board.getByTestId('weekly-dispatch-unassigned-filter-instructor').click()
  await expect(board.getByTestId('weekly-dispatch-unassigned-filter-instructor')).toHaveAttribute('aria-pressed', 'true')
  await expect(cards).toHaveCount(0)
  await expect(board.getByText('0 z 1 jazd')).toBeVisible()

  await board.getByTestId('weekly-dispatch-unassigned-filter-vehicle').click()
  await expect(board.getByTestId('weekly-dispatch-unassigned-filter-vehicle')).toHaveAttribute('aria-pressed', 'true')
  await expect(cards).toHaveCount(1)
  await expect(cards).toContainText('Jazda do filtrowania brakującego pojazdu')

  await board.getByTestId('weekly-dispatch-unassigned-filter-all').click()
  await expect(cards).toHaveCount(1)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.id)).toMatchObject({
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    version: 1,
  })
})

test('weekly dispatch unassigned queue drag assigns available resources through explicit versioned saves', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-unassigned-drag-assignment')
  const settings = await getJson(page, '/api/v1/organization/settings')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const timezoneUpdate = await page.request.patch('/api/v1/organization', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken,
      'If-Match': '"v' + settings.version + '"',
      'Idempotency-Key': randomUUID(),
    },
    data: { timezone: 'Europe/Warsaw' },
  })
  expect(timezoneUpdate.status()).toBe(200)
  expect((await timezoneUpdate.json()).timezone).toBe('Europe/Warsaw')
  const calendarContext = await getJson(page, '/api/v1/calendar/context')
  expect(calendarContext.timezone).toBe('Europe/Warsaw')
  await page.reload()
  const secondInstructor = await createInstructor(page, fixture.location, 'weekly-dispatch-unassigned-target')
  const missingVehicleForInstructorLane = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda tygodnia bez pojazdu — pas instruktora',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const missingVehicleForVehicleLane = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda tygodnia bez pojazdu — pas pojazdu',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  expect(Date.parse(missingVehicleForInstructorLane.starts_at)).toBe(Date.parse('2026-09-15T08:00:00Z'))
  expect(Date.parse(missingVehicleForInstructorLane.ends_at)).toBe(Date.parse('2026-09-15T09:00:00Z'))
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  const writes = []
  const observeWrites = request => {
    if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/')) writes.push(request)
  }
  page.on('request', observeWrites)

  const instructorLaneCard = board.locator('[data-testid="weekly-dispatch-unassigned"][data-lesson-id="' + missingVehicleForInstructorLane.id + '"]')
  const instructorTarget = board.locator('[data-testid="weekly-dispatch-instructor-day"][data-resource-id="' + secondInstructor.id + '"][data-date="2026-09-16"]')
  const instructorLaneDragHandle = instructorLaneCard.getByTestId('weekly-dispatch-unassigned-drag-handle')
  await expect(instructorLaneDragHandle).toHaveAttribute('data-lesson-id', missingVehicleForInstructorLane.id)
  await expect(instructorLaneCard).toHaveAttribute('draggable', 'true')
  await expect(instructorLaneDragHandle).toBeVisible()
  await dragLessonToTarget(instructorLaneCard, instructorTarget)
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-16T10:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-16T11:00')
  await expect(editor.getByLabel('Instruktor')).toHaveValue(secondInstructor.id)
  await expect(editor.getByLabel('Pojazd')).toHaveValue('')
  expect(writes).toHaveLength(0)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + missingVehicleForInstructorLane.id)).toMatchObject({
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    version: 1,
  })
  const instructorUpdate = responseFor(page, '/api/v1/training-sessions/' + missingVehicleForInstructorLane.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const instructorSaved = await instructorUpdate
  expect(instructorSaved.status()).toBe(200)
  expect(instructorSaved.request().headers()['if-match']).toBe('"v1"')
  expect(instructorSaved.headers()['etag']).toBe('"v2"')
  expect(await instructorSaved.json()).toMatchObject({
    id: missingVehicleForInstructorLane.id,
    instructor_id: secondInstructor.id,
    vehicle_id: null,
    version: 2,
  })
  writes.length = 0
  await editor.getByLabel('Zamknij').click()
  await expect(editor).toHaveCount(0)

  const vehicleLaneCard = board.locator('[data-testid="weekly-dispatch-unassigned"][data-lesson-id="' + missingVehicleForVehicleLane.id + '"]')
  const vehicleTarget = board.locator('[data-testid="weekly-dispatch-vehicle-day"][data-resource-id="' + fixture.vehicle.id + '"][data-date="2026-09-17"]')
  const vehicleLaneDragHandle = vehicleLaneCard.getByTestId('weekly-dispatch-unassigned-drag-handle')
  await expect(vehicleLaneCard).toHaveAttribute('draggable', 'true')
  await expect(vehicleLaneDragHandle).toBeVisible()
  const vehicleEditorRead = responseFor(page, '/api/v1/calendar/driving-lessons/' + missingVehicleForVehicleLane.id)
  await dragLessonToTarget(vehicleLaneCard, vehicleTarget)
  expect((await vehicleEditorRead).status()).toBe(200)
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-17T12:00')
  await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-17T13:00')
  await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  expect(writes).toHaveLength(0)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + missingVehicleForVehicleLane.id)).toMatchObject({
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    version: 1,
  })
  const vehicleUpdate = responseFor(page, '/api/v1/training-sessions/' + missingVehicleForVehicleLane.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const vehicleSaved = await vehicleUpdate
  expect(vehicleSaved.status()).toBe(200)
  expect(vehicleSaved.request().headers()['if-match']).toBe('"v1"')
  expect(vehicleSaved.headers()['etag']).toBe('"v2"')
  expect(await vehicleSaved.json()).toMatchObject({
    id: missingVehicleForVehicleLane.id,
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    version: 2,
  })
  page.off('request', observeWrites)
  expect(providerCalls).toEqual([])
})

test('weekly dispatch empty resource cells open a prefilled explicit lesson form without saving', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-quick-create')
  await createLesson(page, fixture, 'Zajęty termin tygodnia', '10:00')
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.reload()
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })

  const instructorCell = board.locator('[data-testid="weekly-dispatch-instructor-quick-create"][data-resource-id="' + fixture.instructor.id + '"][data-date="2026-09-14"]')
  await expect(instructorCell).toBeVisible()
  await instructorCell.click()
  const instructorDialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(instructorDialog).toBeVisible()
  await expect(instructorDialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(instructorDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-14')
  await expect(instructorDialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(instructorDialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await instructorDialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(instructorDialog).toHaveCount(0)

  const vehicleCell = board.locator('[data-testid="weekly-dispatch-vehicle-quick-create"][data-resource-id="' + fixture.vehicle.id + '"][data-date="2026-09-14"]')
  await expect(vehicleCell).toBeVisible()
  await vehicleCell.click()
  const vehicleDialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(vehicleDialog).toBeVisible()
  await expect(vehicleDialog.getByLabel('Rodzaj wydarzenia *')).toHaveValue('driving_lesson')
  await expect(vehicleDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-14')
  await expect(vehicleDialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(vehicleDialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await vehicleDialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(vehicleDialog).toHaveCount(0)
  expect(writes).toEqual([])
})

test('weekly dispatch offers quick-create in partially occupied instructor and vehicle days at the first free OSK-local time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-partial-day-quick-create', false, '2026-09-14T08:00:00+02:00')
  const existing = await createLesson(page, fixture, 'Poranna jazda zajmująca zasoby', '08:00')
  expect(existing.instructor_id).toBe(fixture.instructor.id)
  expect(existing.vehicle_id).toBe(fixture.vehicle.id)

  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })

  const instructorCell = board.locator('[data-testid="weekly-dispatch-instructor-quick-create"][data-resource-id="' + fixture.instructor.id + '"][data-date="2026-09-14"]')
  await expect(instructorCell).toBeVisible()
  await expect(instructorCell).toContainText('09:00')
  await instructorCell.click()
  const instructorDialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(instructorDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-14')
  await expect(instructorDialog.getByLabel('Godzina *')).toHaveValue('09:00')
  await expect(instructorDialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await instructorDialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(instructorDialog).toHaveCount(0)

  const vehicleCell = board.locator('[data-testid="weekly-dispatch-vehicle-quick-create"][data-resource-id="' + fixture.vehicle.id + '"][data-date="2026-09-14"]')
  await expect(vehicleCell).toBeVisible()
  await expect(vehicleCell).toContainText('09:00')
  await vehicleCell.click()
  const vehicleDialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(vehicleDialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-14')
  await expect(vehicleDialog.getByLabel('Godzina *')).toHaveValue('09:00')
  await expect(vehicleDialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await vehicleDialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(vehicleDialog).toHaveCount(0)
  expect(writes).toEqual([])
})

test('weekly dispatch quick-create finds a common slot when instructor and vehicle are occupied at different times', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-paired-resource-availability', true, '2026-09-14T08:00:00+02:00')
  const otherInstructor = await createInstructor(page, fixture.location, 'weekly-paired-other-instructor')
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Instruktor zajęty o ósmej',
    starts_at: '2026-09-14T06:00:00Z',
    ends_at: '2026-09-14T07:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.other.courseId,
    name: 'Pojazd zajęty o dziewiątej',
    starts_at: '2026-09-14T07:00:00Z',
    ends_at: '2026-09-14T08:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })
  const instructorCell = board.locator('[data-testid="weekly-dispatch-instructor-quick-create"][data-resource-id="' + fixture.instructor.id + '"][data-date="2026-09-14"]')
  await expect(instructorCell).toContainText('10:00')
  await instructorCell.click()
  let dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  const vehicleCell = board.locator('[data-testid="weekly-dispatch-vehicle-quick-create"][data-resource-id="' + fixture.vehicle.id + '"][data-date="2026-09-14"]')
  await expect(vehicleCell).toContainText('10:00')
  await vehicleCell.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(writes).toEqual([])
  expect(providerCalls).toEqual([])
})


test('daily dispatch resource lanes quick-create lessons with the first free OSK-local time without saving', async ({ page }) => {
  const fixture = await calendarFixture(page, 'daily-dispatch-quick-create')
  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const instructorQuickCreate = board.locator('[data-testid="dispatch-instructor-quick-create"][data-resource-id="' + fixture.instructor.id + '"]')
  const vehicleQuickCreate = board.locator('[data-testid="dispatch-vehicle-quick-create"][data-resource-id="' + fixture.vehicle.id + '"]')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })

  await expect(instructorQuickCreate).toContainText('08:00')
  await instructorQuickCreate.click()
  let dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue(fixture.day)
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('08:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  await expect(vehicleQuickCreate).toContainText('08:00')
  await vehicleQuickCreate.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue(fixture.day)
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('08:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  expect(writes).toEqual([])
  const occupiedLesson = await createLesson(page, fixture, 'Jazda zajmująca zasoby dziennej dyspozytorni', '08:00', fixture.studentId, false)
  writes.length = 0
  await expect(board.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + occupiedLesson.id + '"]')).toHaveCount(2)
  await expect(instructorQuickCreate).toContainText('09:00')
  await instructorQuickCreate.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('09:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  await expect(vehicleQuickCreate).toContainText('09:00')
  await vehicleQuickCreate.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('09:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(writes).toEqual([])
})

test('daily dispatch board drag and drop prepares resource assignment and saves only after confirmation', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'dispatch-drag-drop')
  const secondInstructor = await createInstructor(page, fixture.location, 'dispatch-drag-target')
  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarLoaded).status()).toBe(200)

  const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Jazda do przypisania metodą przeciągnij i upuść',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  expect(lesson).toMatchObject({
    status: 'planned',
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    version: 1,
  })

  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const unassignedCard = board.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + lesson.id + '"]').first()
  const vehicleLane = board.locator('[data-resource-kind="vehicle"][data-resource-id="' + fixture.vehicle.id + '"]')
  await expect(unassignedCard).toBeVisible()
  await expect(vehicleLane).toBeVisible()
  const editorLoaded = responseFor(page, '/api/v1/calendar/driving-lessons/' + lesson.id)
  await unassignedCard.dragTo(vehicleLane, { steps: 8 })

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  expect((await editorLoaded).status()).toBe(200)
  await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.id)).toMatchObject({
    vehicle_id: null,
    instructor_id: fixture.instructor.id,
    version: 1,
  })

  const vehicleAssignment = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  const calendarRefresh = responseFor(page, '/api/v1/calendar/events')
  await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const vehicleSaved = await vehicleAssignment
  expect(vehicleSaved.status()).toBe(200)
  expect(vehicleSaved.request().headers()['if-match']).toBe('"v1"')
  expect(await vehicleSaved.json()).toMatchObject({ id: lesson.id, vehicle_id: fixture.vehicle.id, version: 2 })
  await expect(editor.getByRole('status')).toContainText('Zmiana grafiku zapisana.')
  expect((await calendarRefresh).status()).toBe(200)
  const sourceLane = board.locator('[data-resource-kind="instructor"][data-resource-id="' + fixture.instructor.id + '"]')
  const sourceCard = sourceLane.locator('[data-testid="dispatch-lesson-card"][data-lesson-id="' + lesson.id + '"]')
  await expect(sourceCard).toBeVisible()
  await editor.getByLabel('Zamknij').click()
  const targetInstructorLane = board.locator('[data-resource-kind="instructor"][data-resource-id="' + secondInstructor.id + '"]')
  await expect(sourceCard).toBeVisible()
  await expect(targetInstructorLane).toBeVisible()
  await sourceCard.dragTo(targetInstructorLane, { steps: 8 })

  const instructorEditor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(instructorEditor.getByLabel('Instruktor')).toHaveValue(secondInstructor.id)
  await expect(instructorEditor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.id)).toMatchObject({
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    version: 2,
  })

  const instructorAssignment = responseFor(page, '/api/v1/training-sessions/' + lesson.id, 'PATCH')
  await instructorEditor.getByRole('button', { name: 'Zapisz zmianę' }).click()
  const instructorSaved = await instructorAssignment
  expect(instructorSaved.status()).toBe(200)
  expect(instructorSaved.request().headers()['if-match']).toBe('"v2"')
  expect(await instructorSaved.json()).toMatchObject({
    id: lesson.id,
    instructor_id: secondInstructor.id,
    vehicle_id: fixture.vehicle.id,
    version: 3,
  })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.id)).toMatchObject({
    instructor_id: secondInstructor.id,
    vehicle_id: fixture.vehicle.id,
    version: 3,
  })
  expect(providerCalls).toEqual([])
})

test('A40 dashboard and calendar landmarks reflow without page-level horizontal overflow', async ({ page }) => {
  await registerOwner(page, 'a40-responsive-accessibility')
  for (const width of [320, 360, 640, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 })
    await expect(page.getByRole('main', { name: 'Panel główny' })).toBeVisible()
    const dashboardOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(dashboardOverflow, 'dashboard page overflow at ' + width + 'px').toBe(false)
  }

  await page.goto('/kalendarz')
  await expect(page.getByRole('main', { name: 'Kalendarz' })).toBeVisible()
  for (const width of [320, 360, 640, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 })
    const calendarOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(calendarOverflow, 'calendar page overflow at ' + width + 'px').toBe(false)
  }
})

test('A40 calendar creation dialog manages keyboard focus and restores its trigger', async ({ page }) => {
  await calendarFixture(page, 'a40-dialog-focus')
  const trigger = page.getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).first()
  await trigger.focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog).toBeVisible()
  await expect(dialog.getByLabel('Rodzaj wydarzenia *')).toBeFocused()

  const closeButton = dialog.getByRole('button', { name: 'Zamknij', exact: true })
  const saveButton = dialog.getByRole('button', { name: 'Zapisz', exact: true })
  // The close action precedes the form fields in DOM order. Shift+Tab from
  // the first field therefore reaches the close action; only Shift+Tab from
  // that first tabbable control should wrap to the final form action.
  await page.keyboard.press('Shift+Tab')
  await expect(closeButton).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  await expect(saveButton).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(closeButton).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(trigger).toBeFocused()
})

test('A40 lesson editor opens with keyboard focus, traps Tab, closes on Escape and restores its trigger', async ({ page }) => {
  const fixture = await calendarFixture(page, 'a40-lesson-editor-focus')
  await createLesson(page, fixture, 'Jazda edytowana klawiaturą', '10:00')
  await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()

  const board = page.getByTestId('instructor-week-board')
  const column = board.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
  const trigger = column.getByRole('button', { name: 'Edytuj / przesuń jazdę: Jazda edytowana klawiaturą' })
  const writes = []
  page.on('request', request => {
    if (request.method() === 'PATCH' && new URL(request.url()).pathname.startsWith('/api/v1/training-sessions/')) writes.push(request)
  })
  await expect(trigger).toBeVisible()
  await trigger.focus()
  await page.keyboard.press('Enter')

  const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
  await expect(editor).toBeVisible()
  const startsAt = editor.getByLabel('Rozpoczęcie')
  await expect(startsAt).toBeFocused()
  // The preflight request enables the final submit control asynchronously.
  // Wait for the tab order to settle before asserting the focus-trap boundary.
  const preflight = editor.getByTestId('reschedule-preflight')
  await expect(preflight).toContainText('Brak wykrytych konfliktów dla wybranego terminu.')
  await expect(editor.getByRole('button', { name: 'Zapisz zmianę' })).toBeEnabled()

  await page.keyboard.press('Shift+Tab')
  const close = editor.getByLabel('Zamknij')
  await expect(close).toBeFocused()
  await page.keyboard.press('Shift+Tab')
  const lastControl = editor.locator('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])').last()
  await expect(lastControl).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(close).toBeFocused()

  await page.keyboard.press('Escape')
  await expect(editor).toHaveCount(0)
  await expect(trigger).toBeFocused()
  expect(writes).toHaveLength(0)
})

test('group theory attendance credits every course once and preserves correction history', async ({ page }) => {
  const fixture = await calendarFixture(page, 'groupattendance', true)
  grantGroupAttendance(fixture.email)
  expect(fixture.other).not.toBeNull()
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')

  const created = await page.request.post('/api/v1/group-training-sessions', {
    headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf },
    data: {
      starts_at: '2026-09-16T10:00:00+02:00',
      ends_at: '2026-09-16T11:00:00+02:00',
      instructor_id: fixture.instructor.id,
      course_enrollment_ids: [fixture.courseId, fixture.other.courseId],
    },
  })
  expect(created.status()).toBe(201)
  const group = await created.json()
  expect(group.participants).toHaveLength(2)

  for (const participant of group.participants) {
    const marked = await page.request.put(
      '/api/v1/group-training-sessions/' + group.id + '/participants/' + participant.id + '/attendance',
      { headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf }, data: { status: 'present', reason: 'Obecny na teorii' } },
    )
    expect(marked.status()).toBe(200)
  }

  const completed = await page.request.post('/api/v1/group-training-sessions/' + group.id + '/complete', { headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf }, data: {} })
  expect(completed.status()).toBe(200)

  const correctedParticipant = group.participants[0]
  const corrected = await page.request.post(
    '/api/v1/group-training-sessions/' + group.id + '/participants/' + correctedParticipant.id + '/attendance-corrections',
    { headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf }, data: { status: 'absent', reason: 'Korekta podpisanej listy obecności' } },
  )
  expect(corrected.status()).toBe(200)
  const refreshed = await corrected.json()
  expect(refreshed.attendance_history).toHaveLength(3)
  expect(refreshed.attendance_history.at(-1)).toMatchObject({
    event_type: 'corrected',
    previous_status: 'present',
    new_status: 'absent',
  })

  const debt = await page.request.get('/api/v1/group-training-attendance/debt')
  expect(debt.status()).toBe(200)
  const balances = await debt.json()
  const first = balances.find(row => row.course_enrollment_id === fixture.courseId)
  const second = balances.find(row => row.course_enrollment_id === fixture.other.courseId)
  expect(first.outstanding_minutes).toBeGreaterThan(second.outstanding_minutes)
})

test('group theory attendance workspace creates, marks, completes and corrects a group session', async ({ page }) => {
  const fixture = await calendarFixture(page, 'groupattendanceui', true)
  grantGroupAttendance(fixture.email)
  await page.goto('/kursanci/' + fixture.studentId)
  await page.getByRole('tab', { name: 'Sesje teorii' }).click()
  const panel = page.getByTestId('group-theory-attendance')
  await expect(panel).toBeVisible()
  await panel.getByRole('button', { name: 'Utwórz sesję grupową' }).click()
  const checkboxes = panel.locator('input[type="checkbox"]')
  await expect(checkboxes).toHaveCount(2)
  await checkboxes.nth(0).check()
  await checkboxes.nth(1).check()
  await panel.locator('select').nth(0).selectOption(fixture.instructor.id)
  await panel.locator('input[type="datetime-local"]').nth(0).fill('2026-09-16T10:00')
  await panel.locator('input[type="datetime-local"]').nth(1).fill('2026-09-16T11:00')
  await panel.getByRole('button', { name: 'Zapisz sesję' }).click()
  await expect(panel.locator('.participant-list li')).toHaveCount(2)
  await panel.getByRole('button', { name: 'Oznacz wszystkich obecnych' }).click()
  await expect(panel.locator('.participant-list')).not.toContainText('Nieoznaczona')
  await panel.getByRole('button', { name: 'Zakończ i nalicz minuty' }).click()
  await expect(panel.getByText('Zakończono sesję i rozliczono obecnych kursantów.')).toBeVisible()
  await panel.locator('form select').nth(0).selectOption({ index: 1 })
  await panel.locator('form select').nth(1).selectOption('absent')
  await panel.locator('form input').fill('Korekta podpisanej listy obecności')
  await panel.getByRole('button', { name: 'Zapisz korektę' }).click()
  const attendanceHistory = panel.locator('details')
  await expect(attendanceHistory.locator('summary')).toContainText('Historia korekt i obecności (3)')
  await attendanceHistory.locator('summary').click()
  await expect(attendanceHistory.locator('li')).toHaveCount(3)
  await expect(attendanceHistory.getByText(/Korekta podpisanej listy obecności/)).toBeVisible()
})

test('group theory attendance remains default-deny until explicitly granted to the organization', async ({ page }) => {
  await registerOwner(page, 'group-attendance-default-deny')
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, 'group-attendance-default-deny')
  await createStudentCourse(page, instructor, 'BezGrupowychUprawnien')
  const student = await createStudentCourse(page, instructor, 'DrugiBezGrupowychUprawnien')
  await page.goto('/kursanci/' + student.studentId)
  await page.getByRole('tab', { name: 'Sesje teorii' }).click()
  await expect(page.getByTestId('group-theory-attendance')).toHaveCount(0)
  const response = await page.request.get('/api/v1/group-training-attendance/courses', { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(403)
})


test('shared calendar displays individual theory sessions with course-scoped student and instructor details', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-individual-theory-projection')
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const created = await page.request.post('/api/v1/course-enrollments/' + fixture.courseId + '/training-sessions', {
    headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf },
    data: {
      session_type: 'theory',
      starts_at: '2026-09-16T10:00:00+02:00',
      ends_at: '2026-09-16T10:45:00+02:00',
      instructor_id: fixture.instructor.id,
      location_id: fixture.location.id,
    },
  })
  expect(created.status()).toBe(201)
  const session = await created.json()
  expect(session).toMatchObject({
    session_type: 'theory',
    status: 'planned',
    course_enrollment_id: fixture.courseId,
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })

  const projection = await page.request.get(
    '/api/v1/calendar/events?from=2026-09-16T00:00:00Z&to=2026-09-17T00:00:00Z&event_type[]=individual_theory_session',
  )
  expect(projection.status()).toBe(200)
  const events = await projection.json()
  expect(events).toHaveLength(1)
  expect(events[0]).toMatchObject({
    id: session.id,
    source_kind: 'training_session',
    source_id: session.id,
    course_enrollment_id: fixture.courseId,
    event_type: 'individual_theory_session',
    name: 'Sesja teorii',
    student_id: fixture.studentId,
    instructor_id: fixture.instructor.id,
    vehicle_id: null,
    location_id: fixture.location.id,
    status: 'planned',
    version: 1,
  })
  expect(events[0].starts_at).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/)
  expect(events[0].ends_at).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/)
  expect(Date.parse(events[0].starts_at)).toBe(Date.parse(session.starts_at))
  expect(Date.parse(events[0].ends_at)).toBe(Date.parse(session.ends_at))

  await page.reload()
  const chip = page.locator('.calendar-chip.theory').filter({ hasText: 'Sesja teorii' })
  await expect(chip).toHaveCount(1)
  await expect(chip).toContainText('10:00')
  await chip.click()
  const drawer = page.getByRole('dialog')
  await expect(drawer.getByText('Szkolenie teoretyczne')).toBeVisible()
  await expect(drawer.getByTestId('training-session-status')).toHaveText('Zaplanowana')
  await expect(drawer).toContainText('Maria Kalendarzowa')
  await expect(drawer.getByRole('button', { name: 'Edytuj / przesuń jazdę' })).toHaveCount(0)
})

test('shared calendar displays group theory sessions without exposing participant identities', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-group-theory-projection', true)
  grantGroupAttendance(fixture.email)
  expect(fixture.other).not.toBeNull()
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')

  const created = await page.request.post('/api/v1/group-training-sessions', {
    headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf },
    data: {
      starts_at: '2026-09-16T10:00:00+02:00',
      ends_at: '2026-09-16T11:00:00+02:00',
      instructor_id: fixture.instructor.id,
      course_enrollment_ids: [fixture.courseId, fixture.other.courseId],
    },
  })
  expect(created.status()).toBe(201)
  const group = await created.json()
  expect(group.participants).toHaveLength(2)

  const projection = await page.request.get(
    '/api/v1/calendar/events?from=2026-09-16T00:00:00Z&to=2026-09-17T00:00:00Z&event_type[]=group_theory_session',
  )
  expect(projection.status()).toBe(200)
  const events = await projection.json()
  expect(events).toHaveLength(1)
  expect(events[0]).toMatchObject({
    id: group.id,
    source_kind: 'group_training_session',
    source_id: group.id,
    event_type: 'group_theory_session',
    name: 'Sesja teorii grupowej',
    instructor_id: fixture.instructor.id,
    student_id: null,
    vehicle_id: null,
    status: 'planned',
  })
  expect(events[0]).not.toHaveProperty('participants')

  await page.reload()
  const chip = page.locator('.calendar-chip.theory').filter({ hasText: 'Sesja teorii grupowej' })
  await expect(chip).toHaveCount(1)
  await expect(chip).toContainText('10:00')
})

test.describe('A40 calendar event accessibility', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('event names expose OSK-local status and resources and distinguish both repeated DST times', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a40-accessible-dst-events', true)
    await page.clock.setFixedTime(new Date('2026-10-25T00:15:00+02:00'))

    const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.courseId,
      name: 'Pierwsza powtórzona godzina',
      starts_at: '2026-10-25T02:30:00+02:00',
      ends_at: '2026-10-25T02:50:00+02:00',
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
    })
    const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.other.courseId,
      name: 'Druga powtórzona godzina',
      starts_at: '2026-10-25T02:30:00+01:00',
      ends_at: '2026-10-25T02:50:00+01:00',
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
    })
    expect(first.starts_at).not.toBe(second.starts_at)

    await page.goto('/kalendarz')
    const firstEvent = page.locator('button.calendar-chip.lesson-trigger').filter({ hasText: first.name })
    const secondEvent = page.locator('button.calendar-chip.lesson-trigger').filter({ hasText: second.name })
    await expect(firstEvent).toBeVisible()
    await expect(secondEvent).toBeVisible()
    await expect(firstEvent).toContainText('02:30 (GMT+2)–02:50 (GMT+2)')
    await expect(secondEvent).toContainText('02:30 (GMT+1)–02:50 (GMT+1)')
    await expect(firstEvent).toHaveAttribute('aria-label', /Jazda.*25\.10\.2026.*GMT\+2.*Zaplanowana.*Maria Kalendarzowa.*Jan Instruktor/s)
    await expect(secondEvent).toHaveAttribute('aria-label', /Jazda.*25\.10\.2026.*GMT\+1.*Zaplanowana.*Kolizyjna.*Jan Instruktor/s)

    await page.getByTestId('open-daily-plan-print').click()
    const table = page.getByRole('table', { name: 'Wpisy kalendarza w wybranym dniu' })
    await expect(table).toBeVisible()
    await expect(table.getByRole('columnheader')).toHaveCount(8)
    for (const header of await table.getByRole('columnheader').all()) {
      await expect(header).toHaveAttribute('scope', 'col')
    }
    expect(providerCalls).toEqual([])
  })
})


test('A40 dashboard and calendar provide keyboard skip navigation and responsive page bounds', async ({ page }) => {
  await registerOwner(page, 'a40-accessibility-layout')

  await page.keyboard.press('Tab')
  const dashboardSkip = page.getByRole('link', { name: 'Przejdź do treści głównej' })
  await expect(dashboardSkip).toBeFocused()
  await expect(dashboardSkip).toBeVisible()
  await dashboardSkip.press('Enter')
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeFocused()
  await expect(page.getByRole('main', { name: 'Panel główny' })).toBeVisible()

  for (const width of [320, 360, 640, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 })
    const dashboardOverflows = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(dashboardOverflows, 'dashboard page-level horizontal overflow at ' + width + ' CSS px').toBe(false)
  }

  await page.goto('/kalendarz')
  await expect(page.getByRole('main', { name: 'Kalendarz' })).toBeVisible()
  await page.keyboard.press('Tab')
  const calendarSkip = page.getByRole('link', { name: 'Przejdź do treści kalendarza' })
  await expect(calendarSkip).toBeFocused()
  await expect(calendarSkip).toBeVisible()
  await calendarSkip.press('Enter')
  await expect(page.locator('#calendar-results-heading')).toBeFocused()

  for (const width of [320, 360, 640, 768, 1280]) {
    await page.setViewportSize({ width, height: 900 })
    const calendarOverflows = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(calendarOverflows, 'calendar page-level horizontal overflow at ' + width + ' CSS px').toBe(false)
  }

  const createButton = page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true })
  await createButton.focus()
  await createButton.press('Enter')
  const dialog = page.getByRole('dialog')
  await expect(dialog).toBeVisible()
  await expect(dialog.locator('input:not([disabled]), select:not([disabled]), textarea:not([disabled])').first()).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(createButton).toBeFocused()
})

test('A40 narrow and 200-percent-effective layouts preserve long event content and mobile lesson editing', async ({ page }) => {
  const fixture = await calendarFixture(page, 'a40-zoom-responsive-operator')
  const todayParts = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Europe/Warsaw',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(new Date())
  fixture.day = `${todayParts.find(part => part.type === 'year').value}-${todayParts.find(part => part.type === 'month').value}-${todayParts.find(part => part.type === 'day').value}`
  await page.clock.setFixedTime(new Date())
  await page.goto('/kalendarz')
  const longTitle = 'Jazda praktyczna — przygotowanie do egzaminu państwowego, manewry i jazda w ruchu miejskim'
  await createLesson(page, fixture, longTitle, '10:00')

  // A 200% desktop zoom halves the available CSS viewport. Exercise the
  // resulting 320/360 CSS-pixel layouts directly, without changing browser state.
  for (const width of [320, 360]) {
    await page.setViewportSize({ width, height: 900 })
    await page.goto('/')
    const dashboardTitle = page.locator('.dashboard-event strong').filter({ hasText: longTitle })
    await expect(dashboardTitle).toBeVisible()
    await expect(dashboardTitle).toHaveText(longTitle)
    await expect(dashboardTitle).toHaveCSS('white-space', 'normal')
    const dashboardOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(dashboardOverflow, 'dashboard overflow at ' + width + ' effective CSS px').toBe(false)

    await page.goto('/kalendarz?view=instructors')
    const mobile = page.getByTestId('instructor-mobile-day')
    await expect(mobile).toBeVisible()
    const edit = mobile.getByRole('button', { name: 'Edytuj jazdę: ' + longTitle })
    await expect(edit).toBeVisible()
    await expect(mobile).toContainText(longTitle)
    const calendarOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth)
    expect(calendarOverflow, 'calendar overflow at ' + width + ' effective CSS px').toBe(false)

    const metricsColumns = await mobile.locator('.instructor-mobile-day-metrics').evaluate(element =>
      getComputedStyle(element).gridTemplateColumns.split(' ').length,
    )
    expect(metricsColumns, 'mobile metrics columns at ' + width + ' CSS px').toBe(width <= 380 ? 2 : 4)
    const editBounds = await edit.boundingBox()
    expect(editBounds).not.toBeNull()
    expect(editBounds.x).toBeGreaterThanOrEqual(0)
    expect(editBounds.x + editBounds.width).toBeLessThanOrEqual(width)

    if (width === 320) {
      await edit.focus()
      await page.keyboard.press('Enter')
      const editor = page.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
      await expect(editor).toBeVisible()
      await expect(editor.getByLabel('Rozpoczęcie')).toBeFocused()
      const editorBounds = await editor.boundingBox()
      expect(editorBounds).not.toBeNull()
      expect(editorBounds.x).toBeGreaterThanOrEqual(0)
      expect(editorBounds.x + editorBounds.width).toBeLessThanOrEqual(width)
      await page.keyboard.press('Escape')
      await expect(editor).toHaveCount(0)
      await expect(edit).toBeFocused()
    }
  }
})

test('calendar daily plan downloads a dedicated complete PDF artifact', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-daily-plan-pdf')
  await createLesson(page, fixture, 'Jazda do planu PDF', '10:00')

  await page.getByTestId('open-daily-plan-print').click()
  const downloadPending = page.waitForEvent('download')
  await page.getByTestId('download-daily-plan-pdf').click()
  const download = await downloadPending
  const downloadUrl = new URL(download.url())

  expect(downloadUrl.pathname).toBe('/api/v1/calendar/day-plan.pdf')
  expect(downloadUrl.searchParams.get('date')).toBe('2026-09-15')
  expect(download.suggestedFilename()).toBe('plan-dnia-2026-09-15.pdf')

  expect(await download.failure()).toBeNull()

  const response = await page.request.get(download.url())
  expect(response.status()).toBe(200)
  expect(response.headers()['content-type']).toContain('application/pdf')
  expect(response.headers()['content-disposition']).toContain('plan-dnia-2026-09-15.pdf')
  expect(response.headers()['cache-control']).toBe('no-store, private')
  expect(response.headers()['x-calendar-timezone']).toBe('Europe/Warsaw')
  expect(response.headers()['x-calendar-row-count']).toBe('1')

  const bytes = await response.body()
  expect(bytes.subarray(0, 8).toString()).toBe('%PDF-1.4')
  expect(bytes.toString('latin1')).toContain('PNR-CALENDAR-DAILY-PLAN-V1')
  expect(bytes.toString('latin1')).toContain(Buffer.from('Jazda do planu PDF').toString('hex'))
  expect(bytes.toString('latin1')).toContain(Buffer.concat([Buffer.from('Toyota Yaris '), Buffer.from([0xb7]), Buffer.from(' WZ 12345')]).toString('hex'))
})



test.describe('A17 calendar resource boards use the organization timezone outside Poland', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('instructor, vehicle and day views preserve the same Warsaw civil date and time', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-cross-view-timezone')
    const name = 'Jazda A17 — 10:00 czasu OSK'
    await createLesson(page, fixture, name, '10:00')

    const instructorRequest = responseFor(page, '/api/v1/calendar/events')
    await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()
    const instructorResponse = await instructorRequest
    expect(instructorResponse.status()).toBe(200)
    const instructorRange = new URL(instructorResponse.url()).searchParams
    expect(instructorRange.get('from')).toBe('2026-09-13T22:00:00.000Z')
    expect(instructorRange.get('to')).toBe('2026-09-20T22:00:00.000Z')

    const instructorBoard = page.getByTestId('instructor-week-board')
    const instructorColumn = instructorBoard.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
    const instructorLesson = instructorColumn.locator('.instructor-week-item-trigger').filter({ hasText: name })
    await expect(instructorLesson).toHaveCount(1)
    await expect(instructorLesson).toContainText('10:00–11:00')
    await expect(instructorColumn.locator('.instructor-week-day').filter({ hasText: name })).toContainText('Wt · 15')

    const vehicleRequest = responseFor(page, '/api/v1/calendar/events')
    await page.getByTestId('calendar-vehicle-view-button').click()
    const vehicleResponse = await vehicleRequest
    expect(vehicleResponse.status()).toBe(200)
    const vehicleRange = new URL(vehicleResponse.url()).searchParams
    expect(vehicleRange.get('from')).toBe('2026-09-13T22:00:00.000Z')
    expect(vehicleRange.get('to')).toBe('2026-09-20T22:00:00.000Z')

    const vehicleBoard = page.getByTestId('vehicle-week-board')
    const vehicleColumn = vehicleBoard.locator('[data-vehicle-id="' + fixture.vehicle.id + '"]')
    const vehicleLesson = vehicleColumn.locator('.instructor-week-item-trigger').filter({ hasText: name })
    await expect(vehicleLesson).toHaveCount(1)
    await expect(vehicleLesson).toContainText('10:00–11:00')
    await expect(vehicleColumn.locator('.instructor-week-day').filter({ hasText: name })).toContainText('Wt · 15')

    const dayRequest = responseFor(page, '/api/v1/calendar/events')
    await page.getByRole('group', { name: 'Widok kalendarza' }).getByRole('button', { name: 'Dzień', exact: true }).click()
    const dayResponse = await dayRequest
    expect(dayResponse.status()).toBe(200)
    const dayRange = new URL(dayResponse.url()).searchParams
    expect(dayRange.get('from')).toBe('2026-09-14T22:00:00.000Z')
    expect(dayRange.get('to')).toBe('2026-09-15T22:00:00.000Z')

    const dayTimeline = page.getByTestId('calendar-day-timeline')
    await expect(dayTimeline.locator('.day-timeline-header')).toContainText('Europe/Warsaw')
    await expect(dayTimeline.locator('.day-timeline-time').first()).toHaveText('00:00')
    await expect(dayTimeline.locator('.day-timeline-time').last()).toHaveText('23:30')
    const dayLesson = dayTimeline.locator('.day-timeline-event-trigger').filter({ hasText: name })
    await expect(dayLesson).toHaveCount(1)
    await expect(dayLesson).toContainText('10:00–11:00')
  })
})

test('mobile instructor day agenda shows only its published available windows in OSK time', async ({ page }) => {
  const fixture = await calendarFixture(page, 'mobile-instructor-published-availability')
  const otherInstructor = await createInstructor(page, fixture.location, 'mobile-instructor-other')
  await page.goto('/kalendarz')
  const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
  expect(xsrfCookie).toBeTruthy()
  const createSlot = async (instructorId, startsAt, endsAt) => page.request.post('/api/v1/availability-slots', {
    headers: {
      'Idempotency-Key': randomUUID(),
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
    },
    data: {
      instructor_id: instructorId,
      vehicle_id: null,
      location_id: fixture.location.id,
      starts_at: startsAt,
      ends_at: endsAt,
    },
  })
  expect((await createSlot(fixture.instructor.id, '2026-09-15T10:00:00.000Z', '2026-09-15T11:00:00.000Z')).status()).toBe(201)
  expect((await createSlot(otherInstructor.id, '2026-09-15T12:00:00.000Z', '2026-09-15T13:00:00.000Z')).status()).toBe(201)

  await page.setViewportSize({ width: 390, height: 844 })
  const slotsRead = page.waitForResponse(response =>
    response.url().includes('/api/v1/availability-slots?') && response.request().method() === 'GET')
  await page.goto('/kalendarz?view=instructors')
  expect((await slotsRead).status()).toBe(200)
  const mobile = page.getByTestId('instructor-mobile-day')
  await expect(mobile).toBeVisible()
  await mobile.getByLabel('Instruktor dnia').selectOption(fixture.instructor.id)
  const windows = mobile.getByTestId('mobile-instructor-availability-windows-' + fixture.instructor.id)
  await expect(windows).toContainText('12:00–13:00')
  await expect(windows).not.toContainText('14:00–15:00')
  await expect(windows).toContainText('To podgląd publikacji, nie gwarancja braku konfliktu')
  await expect(windows).not.toContainText('Kursant')
  await mobile.getByLabel('Instruktor dnia').selectOption(otherInstructor.id)
  await expect(mobile.getByTestId('mobile-instructor-availability-windows-' + otherInstructor.id)).toContainText('14:00–15:00')
  await expect(mobile.getByTestId('mobile-instructor-availability-windows-' + otherInstructor.id)).not.toContainText('12:00–13:00')
})

test.describe('A17 vehicle weekly availability projection', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('shows published available windows in OSK local time and supports retry without exposing learner identity', async ({ page }) => {
    const fixture = await calendarFixture(page, 'calendar-vehicle-week-availability')
    const emptyVehicle = await createVehicle(page, fixture.location, 'WX 98765')
    const calendarEvents = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)
    const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
    expect(xsrfCookie).toBeTruthy()
    const created = await page.request.post('/api/v1/availability-slots', {
      headers: {
        'Idempotency-Key': randomUUID(),
        'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
        'X-Requested-With': 'XMLHttpRequest',
      },
      data: {
        instructor_id: fixture.instructor.id,
        vehicle_id: fixture.vehicle.id,
        location_id: fixture.location.id,
        starts_at: '2026-09-15T10:00:00.000Z',
        ends_at: '2026-09-15T11:00:00.000Z',
      },
    })
    expect(created.status()).toBe(201)

    let failFirstRead = true
    await page.route('**/api/v1/availability-slots?*', async route => {
      if (route.request().method() === 'GET' && failFirstRead) {
        failFirstRead = false
        await route.fulfill({
          status: 503,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Temporary availability projection failure' }),
        })
        return
      }
      await route.continue()
    })

    const failedRead = page.waitForResponse(response =>
      response.url().includes('/api/v1/availability-slots?') && response.request().method() === 'GET')
    await page.getByTestId('calendar-vehicle-view-button').click()
    const board = page.getByTestId('vehicle-week-board')
    expect((await failedRead).status()).toBe(503)
    const alert = board.getByRole('alert')
    await expect(alert).toContainText('Nie udało się pobrać opublikowanych okien dostępności pojazdów.')
    const retry = alert.getByRole('button', { name: 'Ponów' })
    const successfulRead = page.waitForResponse(response =>
      response.url().includes('/api/v1/availability-slots?') && response.request().method() === 'GET')
    await retry.click()
    expect((await successfulRead).status()).toBe(200)

    const summary = board.getByTestId('vehicle-availability-summary-' + fixture.vehicle.id)
    await expect(summary).toContainText('Opublikowane dostępne okna: 1')
    await expect(board.getByTestId('vehicle-availability-summary-' + emptyVehicle.id)).toContainText('Brak opublikowanych dostępnych okien')
    const availabilityWindow = board.getByTestId('vehicle-availability-windows-' + fixture.vehicle.id + '-2026-09-15')
    await expect(availabilityWindow).toContainText('Opublikowane okno')
    await expect(availabilityWindow).toContainText('12:00–13:00')
    await expect(availabilityWindow).not.toContainText('Kalendarzowa')
    await expect(board.getByText('To podgląd publikacji, nie gwarancja braku konfliktu; zapis jazdy nadal wymaga serwerowego sprawdzenia.')).toBeVisible()

    await page.setViewportSize({ width: 390, height: 844 })
    const mobile = board.getByTestId('vehicle-mobile-day')
    await expect(mobile).toBeVisible()
    await mobile.getByLabel('Pojazd dnia').selectOption(fixture.vehicle.id)
    const mobileWindow = mobile.getByTestId('mobile-vehicle-availability-windows-' + fixture.vehicle.id)
    await expect(mobileWindow).toContainText('12:00–13:00')
  })
})


test('vehicle week planner surfaces document expiry warnings without blocking schedule actions', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-vehicle-document-readiness')
  // calendarFixture fixes the browser clock to 2026-09-15; seed dates must
  // use that same OSK-local civil day rather than the test runner's wall clock.
  const today = '2026-09-15'
  const shiftDate = (value, days) => {
    const date = new Date(value + 'T00:00:00Z')
    date.setUTCDate(date.getUTCDate() + days)
    return date.toISOString().slice(0, 10)
  }
  const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
  expect(xsrfCookie).toBeTruthy()
  const requestHeaders = {
    'Idempotency-Key': randomUUID(),
    'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
    'X-Requested-With': 'XMLHttpRequest',
  }
  const expired = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
    headers: requestHeaders,
    data: { document_type: 'technical_inspection', valid_until: shiftDate(today, -1), asset_id: null },
  })
  expect(expired.status()).toBe(201)
  const expiring = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
    headers: { ...requestHeaders, 'Idempotency-Key': randomUUID() },
    data: { document_type: 'oc_insurance', valid_until: shiftDate(today, 10), asset_id: null },
  })
  expect(expiring.status()).toBe(201)

  const calendarEvents = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarEvents).status()).toBe(200)
  await page.getByTestId('calendar-vehicle-view-button').click()

  const column = page.locator('[data-vehicle-id="' + fixture.vehicle.id + '"]')
  const warning = column.getByTestId('vehicle-document-warning')
  await expect(warning).toContainText('Badanie techniczne: wygasło ' + shiftDate(today, -1))
  await expect(warning).toContainText('OC: wygasa za 10 dni (' + shiftDate(today, 10) + ')')
  // A resource-specific quick slot may correctly be disabled when that
  // day has no free hour. Verify the independent calendar create action stays
  // available while the warning is present, rather than assuming free capacity.
  const createAction = page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true })
  await expect(createAction).toBeEnabled()
  await createAction.click()
  await expect(page.getByRole('dialog')).toBeVisible()
})


test.describe('A17 staff document warnings use the OSK civil date', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('instructor document expiry boundaries follow Los Angeles local today outside the OSK timezone', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-staff-document-warning-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // 17:00Z is 10:00 on Sep 15 in Los Angeles, but Sep 16 in Auckland.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')

    const staffRead = await page.request.get('/api/v1/staff/' + fixture.instructor.id, {
      headers: { Accept: 'application/json' },
    })
    expect(staffRead.status()).toBe(200)
    const instructor = await staffRead.json()
    const staffEtag = staffRead.headers().etag
    expect(staffEtag).toBeTruthy()
    const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
    expect(xsrfCookie).toBeTruthy()
    const staffUpdated = await page.request.patch('/api/v1/staff/' + fixture.instructor.id, {
      headers: {
        'If-Match': staffEtag,
        Accept: 'application/json',
        'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
        'X-Requested-With': 'XMLHttpRequest',
        'X-Request-Id': randomUUID(),
      },
      data: {
        card_valid_until: '2026-09-15',
        medical_exam_valid_until: '2026-10-15',
      },
    })
    expect(staffUpdated.status()).toBe(200)

    const calendarEvents = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)
    await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()

    const column = page.getByTestId('instructor-week-column')
      .filter({ hasText: instructor.first_name + ' ' + instructor.last_name })
    await expect(column).toHaveCount(1)
    const warning = column.getByTestId('staff-document-warning')
    await expect(warning).toContainText('Uprawnienia instruktora: wygasa dziś')
    await expect(warning).toContainText('Badania lekarskie: wygasa za 30 dni (2026-10-15)')
    await expect(warning).not.toContainText('wygasło 2026-09-15')

    const filterWarning = page.getByTestId('staff-document-warning-indicator')
    await expect(filterWarning).toHaveCount(1)
    await expect(filterWarning).toHaveAttribute('title', /Uprawnienia instruktora: wygasa dziś/)
    await expect(filterWarning).toHaveAttribute('title', /Badania lekarskie: wygasa za 30 dni/)

    const legend = page.getByTestId('resource-document-legend')
    await expect(legend).toContainText('liczone według daty lokalnej OSK')
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_STAFF_DOCUMENT_WARNING_TIMEZONE_PASS: instructor expiry boundaries use Los Angeles civil date outside the OSK timezone')
  })
})


test.describe('A17 vehicle document warnings use the OSK civil date', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('expiry boundaries follow Los Angeles local today when Auckland is already on the next day', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-vehicle-document-warning-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // 17:00Z is 10:00 on Sep 15 in Los Angeles, but Sep 16 in Auckland.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')
    const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
    expect(xsrfCookie).toBeTruthy()
    const requestHeaders = {
      'Idempotency-Key': randomUUID(),
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
    }

    const inspection = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
      headers: requestHeaders,
      data: { document_type: 'technical_inspection', valid_until: '2026-09-15', asset_id: null },
    })
    expect(inspection.status()).toBe(201)
    const insurance = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
      headers: { ...requestHeaders, 'Idempotency-Key': randomUUID() },
      data: { document_type: 'oc_insurance', valid_until: '2026-10-15', asset_id: null },
    })
    expect(insurance.status()).toBe(201)
    const distant = await page.request.post('/api/v1/vehicles/' + fixture.vehicle.id + '/documents', {
      headers: { ...requestHeaders, 'Idempotency-Key': randomUUID() },
      data: { document_type: 'ac_insurance', valid_until: '2026-10-16', asset_id: null },
    })
    expect(distant.status()).toBe(201)

    const calendarEvents = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)
    await page.getByTestId('calendar-vehicle-view-button').click()

    const column = page.locator('[data-vehicle-id="' + fixture.vehicle.id + '"]')
    const warning = column.getByTestId('vehicle-document-warning')
    await expect(warning).toContainText('Badanie techniczne: wygasa dziś')
    await expect(warning).toContainText('OC: wygasa za 30 dni (2026-10-15)')
    await expect(warning).not.toContainText('AC:')
    await expect(warning).not.toContainText('wygasło 2026-09-15')
    const legend = page.getByTestId('resource-document-legend')
    await expect(legend).toContainText('liczone według daty lokalnej OSK')
    console.log('CALENDAR_A17_VEHICLE_DOCUMENT_WARNING_TIMEZONE_PASS: expiry boundaries use Los Angeles civil date outside the OSK timezone')
  })
})


test.describe('A17 recurring driving series preserves OSK wall time across DST', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('the Warsaw recurring-series form keeps 10:00 through the autumn offset change', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-recurring-series-dst', false, '2027-10-19T08:00:00+02:00')
    await page.getByTestId('open-recurring-series').click()
    const dialog = page.getByRole('dialog', { name: 'Cykliczne jazdy kursanta' })
    const studentSelect = dialog.getByTestId('recurring-series-student')
    const courseSelect = dialog.getByLabel('Kurs', { exact: true })
    const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
    await studentSelect.selectOption(fixture.studentId)
    expect((await coursesLoaded).status()).toBe(200)
    await expect(courseSelect).toBeEnabled()
    await courseSelect.selectOption(fixture.courseId)
    await dialog.getByLabel('Instruktor').selectOption(fixture.instructor.id)
    await dialog.getByLabel('Data pierwszej jazdy').fill('2027-10-22')
    await dialog.getByLabel('Godzina rozpoczęcia').fill('10:00')
    await dialog.getByLabel('Czas trwania (min)').fill('60')
    await dialog.getByLabel('Liczba tygodni').fill('3')
    await dialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
    await dialog.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)

    const preflightRequests = []
    const preflightResponses = []
    page.on('request', request => {
      if (new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/preflight' && request.method() === 'POST') {
        preflightRequests.push(request.postDataJSON())
      }
    })
    page.on('response', response => {
      if (new URL(response.url()).pathname === '/api/v1/calendar/driving-lessons/preflight' && response.request().method() === 'POST') {
        preflightResponses.push(response)
      }
    })
    await dialog.getByRole('button', { name: 'Sprawdź terminy' }).click()
    const preview = dialog.getByTestId('recurring-series-preview')
    await expect(preview).toContainText('3/3 dostępnych')
    await expect(preview).toContainText('2027-10-22')
    await expect(preview).toContainText('2027-10-29')
    await expect(preview).toContainText('2027-11-05')
    await expect.poll(() => preflightRequests.length).toBe(3)
    await expect.poll(() => preflightResponses.length).toBe(3)
    expect(preflightRequests.map(request => request.starts_at)).toEqual([
      '2027-10-22T08:00:00.000Z',
      '2027-10-29T08:00:00.000Z',
      '2027-11-05T09:00:00.000Z',
    ])
    expect(preflightRequests.map(request => request.ends_at)).toEqual([
      '2027-10-22T09:00:00.000Z',
      '2027-10-29T09:00:00.000Z',
      '2027-11-05T10:00:00.000Z',
    ])
    expect(preflightRequests.every(request =>
      Date.parse(request.ends_at) - Date.parse(request.starts_at) === 60 * 60_000,
    )).toBeTruthy()
    const preflightLocalEnds = preflightRequests.map(request => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Warsaw',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).format(new Date(request.ends_at)).replace(' ', 'T'))
    expect(preflightLocalEnds).toEqual([
      '2027-10-22T11:00',
      '2027-10-29T11:00',
      '2027-11-05T11:00',
    ])
    expect((await Promise.all(preflightResponses.map(response => response.json()))).every(result => result.available)).toBeTruthy()

    const pending = responseFor(page, '/api/v1/calendar/driving-lessons/series', 'POST')
    await dialog.getByRole('button', { name: 'Utwórz całą serię' }).click()
    const response = await pending
    expect(response.status()).toBe(201)
    const body = await response.json()
    expect(body.weeks).toBe(3)
    expect(body.created.map(item => new Date(item.starts_at).toISOString())).toEqual([
      '2027-10-22T08:00:00.000Z',
      '2027-10-29T08:00:00.000Z',
      '2027-11-05T09:00:00.000Z',
    ])
    expect(body.created.map(item => new Date(item.ends_at).toISOString())).toEqual([
      '2027-10-22T09:00:00.000Z',
      '2027-10-29T09:00:00.000Z',
      '2027-11-05T10:00:00.000Z',
    ])
    expect(body.created.map(item => new Date(item.starts_at).toISOString())).toEqual(
      preflightRequests.map(request => request.starts_at),
    )
    expect(body.created.map(item => new Date(item.ends_at).toISOString())).toEqual(
      preflightRequests.map(request => request.ends_at),
    )
    const localStarts = body.created.map(item => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Europe/Warsaw',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).format(new Date(item.starts_at)).replace(' ', 'T'))
    expect(localStarts).toEqual([
      '2027-10-22T10:00',
      '2027-10-29T10:00',
      '2027-11-05T10:00',
    ])
    expect(body.created.every(item => item.course_enrollment_id === fixture.courseId
      && item.instructor_id === fixture.instructor.id
      && item.vehicle_id === fixture.vehicle.id
      && item.location_id === fixture.location.id)).toBeTruthy()
    await expect(dialog).toHaveCount(0)
  })
})

test.describe('A17 resource availability comparison uses the OSK timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('instructor comparison uses Los Angeles local-day bounds and labels outside the OSK timezone', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-resource-availability-compare')
    const secondInstructor = await createInstructor(page, fixture.location, 'a17-resource-availability-compare-second')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    for (const [instructorId, start, end] of [
      [fixture.instructor.id, '2026-09-15T10:00:00-07:00', '2026-09-15T11:00:00-07:00'],
      [secondInstructor.id, '2026-09-15T12:00:00-07:00', '2026-09-15T13:00:00-07:00'],
    ]) {
      const response = await page.request.post('/api/v1/availability-slots', {
        headers: {
          Accept: 'application/json',
          'X-CSRF-TOKEN': csrfToken,
          'Idempotency-Key': randomUUID(),
        },
        data: {
          instructor_id: instructorId,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: start,
          ends_at: end,
        },
      })
      expect(response.status()).toBe(201)
    }

    await page.goto('/kalendarz')
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const compare = page.getByTestId('availability-compare')
    await compare.getByLabel('Kursant do porównania').selectOption(fixture.studentId)
    await compare.getByLabel('Początek zakresu porównania').fill('2026-09-15')
    await compare.getByLabel('Koniec zakresu porównania').fill('2026-09-15')
    await compare.locator('[data-instructor-option-id="' + fixture.instructor.id + '"] input[type="checkbox"]').check()
    await compare.locator('[data-instructor-option-id="' + secondInstructor.id + '"] input[type="checkbox"]').check()

    const availabilityRequests = []
    page.on('request', request => {
      const url = new URL(request.url())
      if (url.pathname === '/api/v1/availability-slots' && url.searchParams.get('student_id') === fixture.studentId) {
        availabilityRequests.push(url)
      }
    })
    await compare.getByTestId('compare-resources').click()
    await expect(compare.locator('[data-resource-id]')).toHaveCount(2)
    await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('1 wolnych terminów')
    await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('10:00')
    await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('11:00')
    await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('1 wolnych terminów')
    await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('12:00')
    await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('13:00')

    expect(availabilityRequests).toHaveLength(2)
    for (const url of availabilityRequests) {
      expect(url.searchParams.get('from')).toBe('2026-09-15T07:00:00.000Z')
      expect(url.searchParams.get('to')).toBe('2026-09-16T07:00:00.000Z')
    }
    expect(new Set(availabilityRequests.map(url => url.searchParams.get('staff_id')))).toEqual(
      new Set([fixture.instructor.id, secondInstructor.id]),
    )
    expect(await getJson(page, '/api/v1/availability-slots?student_id=' + fixture.studentId + '&from=2026-09-15T07%3A00%3A00.000Z&to=2026-09-16T07%3A00%3A00.000Z')).toHaveLength(2)
    console.log('CALENDAR_A17_AVAILABILITY_COMPARE_PASS: Auckland browser compares Los Angeles OSK slots using the exact 24-hour local day and local labels')
  })
})

test.describe('A17 proposal resource-combination matrix uses the OSK timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('all instructor–vehicle previews preserve Los Angeles local day and candidate times', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-proposal-combination-timezone')
    const secondInstructor = await createInstructor(page, fixture.location, 'a17-proposal-combination-timezone-second')
    const secondVehicle = await createVehicle(page, fixture.location, 'WZ 67890')

    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // In Auckland this instant is already the following local date; in Los Angeles it is 10:00 on Sep 15.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    await page.goto('/kalendarz')
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const availability = page.getByTestId('availability-panel')
    await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
    const template = page.getByTestId('weekly-template-editor')
    for (const instructorId of [fixture.instructor.id, secondInstructor.id]) {
      await template.getByLabel('Instruktor grafiku').selectOption(instructorId)
      await template.getByRole('button', { name: 'Dodaj przedział' }).click()
      const interval = template.getByTestId('weekly-interval')
      await interval.getByLabel('Dzień tygodnia').selectOption('2')
      await interval.getByLabel('Od', { exact: true }).fill('09:00')
      await interval.getByLabel('Do', { exact: true }).fill('11:00')
      const saved = responseFor(page, '/api/v1/instructors/' + instructorId + '/weekly-template', 'PUT')
      await template.getByRole('button', { name: 'Zapisz grafik' }).click()
      expect((await saved).status()).toBe(200)
    }

    const generator = page.getByTestId('driving-schedule-proposals')
    const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
    await generator.getByLabel('Kursant').selectOption(fixture.studentId)
    expect((await coursesLoaded).status()).toBe(200)
    await generator.getByLabel('Aktywny kurs').selectOption(fixture.courseId)
    await generator.getByLabel('Od dnia').fill('2026-09-15')
    await generator.getByLabel('Do dnia').fill('2026-09-15')
    await generator.getByLabel('Czas jazdy (min)').fill('60')
    await generator.getByLabel('Krok propozycji (min)').fill('60')
    await generator.getByLabel('Lokalizacja (opcjonalnie)').selectOption(fixture.location.id)
    await generator.getByLabel('Porównaj dostępność kilku instruktorów').check()
    const picker = generator.getByTestId('proposal-instructor-picker')
    await picker.getByLabel('Jan Instruktor').first().check()
    await picker.getByLabel('Jan Instruktor').nth(1).check()
    const vehiclePicker = picker.getByTestId('proposal-vehicle-picker')
    await vehiclePicker.locator('input[type="checkbox"]').nth(0).check()
    await vehiclePicker.locator('input[type="checkbox"]').nth(1).check()

    const previewResponses = []
    const capture = response => {
      if (response.url().includes('/api/v1/calendar/driving-schedule-proposals/preview') && response.request().method() === 'POST') {
        previewResponses.push(response)
      }
    }
    page.on('response', capture)
    await picker.getByRole('button', { name: 'Porównaj kombinacje zasobów' }).click()
    const results = generator.getByTestId('proposal-instructor-comparison')
    await expect(results.locator('.comparison-result')).toHaveCount(4)
    await expect.poll(() => previewResponses.length).toBe(4)
    page.off('response', capture)

    const previews = await Promise.all(previewResponses.map(async response => ({
      request: response.request().postDataJSON(),
      status: response.status(),
      body: await response.json(),
    })))
    expect(previews.every(item => item.status === 200)).toBeTruthy()
    expect(previews.every(item => item.request.from === '2026-09-15' && item.request.to === '2026-09-15')).toBeTruthy()
    expect(new Set(previews.map(item => item.request.instructor_id + ':' + item.request.vehicle_id)).size).toBe(4)
    expect(previews.every(item => item.body.available_count === 2 && item.body.conflict_count === 0)).toBeTruthy()
    const expectedInstants = ['2026-09-15T16:00:00.000Z', '2026-09-15T17:00:00.000Z']
    for (const preview of previews) {
      expect(preview.body.candidates.map(item => new Date(item.starts_at).toISOString())).toEqual(expectedInstants)
    }
    expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(0)

    const chosen = results.locator('[data-instructor-id="' + secondInstructor.id + '"][data-vehicle-id="' + secondVehicle.id + '"]')
    await chosen.getByRole('button', { name: 'Użyj tej kombinacji' }).click()
    await expect(generator.getByTestId('proposal-instructor-select')).toHaveValue(secondInstructor.id)
    await expect(generator.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(secondVehicle.id)
    const candidates = generator.locator('.candidate-list li')
    await expect(candidates).toHaveCount(2)
    await expect(candidates.nth(0)).toContainText('09:00')
    await expect(candidates.nth(1)).toContainText('10:00')
    await expect(candidates.nth(0)).not.toContainText('04:00')
    await expect(candidates.nth(0)).not.toContainText('05:00')
    await expect(candidates.nth(1)).not.toContainText('04:00')
    await expect(candidates.nth(1)).not.toContainText('05:00')

    const acceptedRequest = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/accept', 'POST')
    await generator.getByRole('button', { name: 'Akceptuj i zapisz wybrane' }).click()
    const accepted = await acceptedRequest
    expect(accepted.status()).toBe(201)
    expect(await accepted.json()).toMatchObject({ created_count: 2 })
    const events = (await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')
    expect(events).toHaveLength(2)
    expect(events.every(item => item.instructor_id === secondInstructor.id && item.vehicle_id === secondVehicle.id)).toBeTruthy()
    expect(events.map(item => new Date(item.starts_at).toISOString()).sort()).toEqual(expectedInstants)
    console.log('CALENDAR_A17_PROPOSAL_COMBINATION_TIMEZONE_PASS: four instructor-vehicle previews preserve the OSK local day and wall times outside the OSK timezone')
  })
})

test.describe('A17 instructor availability overlay uses OSK-local days', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('splits an overnight absence across the correct Los Angeles weekdays', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-instructor-absence-overlay-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // In Auckland it is Wednesday; the OSK local date is still Tuesday.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    await page.goto('/kalendarz')
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const panel = page.getByTestId('availability-panel')
    await panel.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
    const template = page.getByTestId('weekly-template-editor')
    await template.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
    await template.getByRole('button', { name: 'Dodaj przedział' }).click()
    const working = template.getByTestId('weekly-interval')
    await working.getByLabel('Dzień tygodnia').selectOption('2')
    await working.getByLabel('Od', { exact: true }).fill('09:00')
    await working.getByLabel('Do', { exact: true }).fill('12:00')
    const templateSaved = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', 'PUT')
    await template.getByRole('button', { name: 'Zapisz grafik' }).click()
    expect((await templateSaved).status()).toBe(200)

    await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
    const absence = page.getByTestId('instructor-absence-editor')
    await absence.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
    await absence.getByRole('button', { name: 'Dodaj nieobecność' }).click()
    const interval = absence.getByTestId('absence-interval')
    await interval.getByLabel('Początek nieobecności').fill('2026-09-15T23:00')
    await interval.getByLabel('Koniec nieobecności').fill('2026-09-16T01:00')
    page.once('dialog', dialog => dialog.accept())
    const absenceSaved = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences', 'PUT')
    await absence.getByRole('button', { name: 'Zapisz nieobecności' }).click()
    expect((await absenceSaved).status()).toBe(200)
    const persisted = await getJson(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
    expect(persisted.intervals).toHaveLength(1)
    expect(new Date(persisted.intervals[0].starts_at).toISOString()).toBe('2026-09-16T06:00:00.000Z')
    expect(new Date(persisted.intervals[0].ends_at).toISOString()).toBe('2026-09-16T08:00:00.000Z')

    await page.reload()
    await page.getByRole('button', { name: 'Instruktorzy', exact: true }).click()
    const column = page.getByTestId('instructor-week-column').filter({ hasText: 'Jan Instruktor' }).first()
    const overlay = column.getByTestId('instructor-availability-overlay')
    await expect(overlay).toBeVisible()
    await expect(overlay).toContainText('America/Los_Angeles')
    const tuesday = overlay.locator('[data-overlay-day="2026-09-15"]')
    const wednesday = overlay.locator('[data-overlay-day="2026-09-16"]')
    await expect(tuesday).toContainText('09:00–12:00')
    await expect(tuesday).toContainText('Nieobecny 23:00–24:00')
    await expect(wednesday).toContainText('Nieobecny 00:00–01:00')
    await expect(tuesday).not.toContainText('Nieobecny 00:00')
    await expect(wednesday).not.toContainText('Nieobecny 23:00')
    console.log('CALENDAR_A17_INSTRUCTOR_ABSENCE_OVERLAY_TIMEZONE_PASS: overnight absence is split on Los Angeles local days outside the OSK timezone')
  })
})



test.describe('A17 remaining operator projections use the organization timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  async function setOrganizationTimezone(page, timezone) {
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const response = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone },
    })
    expect(response.status()).toBe(200)
    expect((await response.json()).timezone).toBe(timezone)
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    const loaded = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await loaded).status()).toBe(200)
  }

  test('group theory calendar projection renders the OSK local day in an Auckland browser', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-group-theory-projection-timezone', true)
    grantGroupAttendance(fixture.email)
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const created = await page.request.post('/api/v1/group-training-sessions', {
      headers: { 'Idempotency-Key': randomUUID(), 'X-CSRF-TOKEN': csrf },
      data: {
        starts_at: '2026-09-15T17:00:00Z',
        ends_at: '2026-09-15T18:00:00Z',
        instructor_id: fixture.instructor.id,
        course_enrollment_ids: [fixture.courseId, fixture.other.courseId],
      },
    })
    expect(created.status()).toBe(201)
    const group = await created.json()
    expect(group.participants).toHaveLength(2)

    const projectionResponse = await page.request.get(
      '/api/v1/calendar/events?from=2026-09-15T07:00:00Z&to=2026-09-16T07:00:00Z&event_type[]=group_theory_session',
    )
    expect(projectionResponse.status()).toBe(200)
    const events = await projectionResponse.json()
    expect(events).toHaveLength(1)
    expect(events[0]).toMatchObject({
      id: group.id,
      event_type: 'group_theory_session',
      starts_at: '2026-09-15T17:00:00+00:00',
      ends_at: '2026-09-15T18:00:00+00:00',
    })
    expect(events[0]).not.toHaveProperty('participants')

    await page.reload()
    const chip = page.locator('.calendar-chip.theory').filter({ hasText: 'Sesja teorii grupowej' })
    await expect(chip).toHaveCount(1)
    await expect(chip).toContainText('10:00')
    await expect(chip).not.toContainText('03:00')
  })

  test('daily dispatch board keeps assigned and unassigned lanes on the OSK local day', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-dispatch-projections-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const assignedName = 'A17 dyspozytornia 10:00 OSK'
    await createLesson(page, fixture, assignedName, '10:00')
    const incomplete = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.courseId,
      name: 'A17 nieprzypisana 12:00 OSK',
      starts_at: '2026-09-15T19:00:00Z',
      ends_at: '2026-09-15T20:00:00Z',
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      location_id: fixture.location.id,
    })
    expect(incomplete).toMatchObject({ status: 'planned', vehicle_id: null })

    await page.getByTestId('calendar-dispatch-view-button').click()
    const board = page.getByTestId('calendar-dispatch-board')
    await expect(board).toBeVisible()
    const instructorAssigned = board.getByTestId('dispatch-instructor-group').getByTestId('dispatch-lesson-card')
      .filter({ hasText: assignedName })
    const vehicleAssigned = board.getByTestId('dispatch-vehicle-group').getByTestId('dispatch-lesson-card')
      .filter({ hasText: assignedName })
    await expect(instructorAssigned).toHaveCount(1)
    await expect(vehicleAssigned).toHaveCount(1)
    await expect(instructorAssigned).toContainText('10:00–11:00')
    await expect(vehicleAssigned).toContainText('10:00–11:00')
    const unassigned = board.locator('.dispatch-unassigned').getByTestId('dispatch-lesson-card')
      .filter({ hasText: 'A17 nieprzypisana 12:00 OSK' })
    await expect(unassigned).toContainText('12:00–13:00')
    await expect(unassigned.locator('button.dispatch-lesson-open')).toHaveAttribute('aria-label', /15\.09\.2026/)
  })

  test('mobile instructor agenda renders the OSK date and wall-clock time outside its timezone', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-mobile-instructor-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const name = 'A17 mobilna jazda instruktora'
    await createLesson(page, fixture, name, '10:00')
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/kalendarz?view=instructors')
    const mobile = page.getByTestId('instructor-mobile-day')
    await expect(mobile).toBeVisible()
    const item = mobile.locator('.instructor-mobile-day-item').filter({ hasText: name })
    await expect(item).toHaveCount(1)
    await expect(item).toContainText('10:00–11:00')
    await expect(item).toHaveAttribute('aria-label', /15\.09\.2026.*10:00–11:00/)
  })

  test('mobile vehicle agenda renders the OSK date and wall-clock time outside its timezone', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-mobile-vehicle-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const name = 'A17 mobilna jazda pojazdu'
    await createLesson(page, fixture, name, '10:00')
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/kalendarz?view=vehicles')
    const mobile = page.getByTestId('vehicle-mobile-day')
    await expect(mobile).toBeVisible()
    const item = mobile.locator('.instructor-mobile-day-item').filter({ hasText: name })
    await expect(item).toHaveCount(1)
    await expect(item).toContainText('10:00–11:00')
    await expect(item).toHaveAttribute('aria-label', /15\.09\.2026.*10:00–11:00/)
  })

  test('unassigned lesson queue formats its date and time in the OSK timezone', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-unassigned-queue-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const lesson = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.courseId,
      name: 'A17 kolejka bez pojazdu',
      starts_at: '2026-09-15T19:00:00Z',
      ends_at: '2026-09-15T20:00:00Z',
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      location_id: fixture.location.id,
    })
    expect(lesson).toMatchObject({ status: 'planned', vehicle_id: null })
    const loaded = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await loaded).status()).toBe(200)
    await page.getByTestId('calendar-unassigned-view-button').click()
    const queue = page.getByTestId('unassigned-lesson-queue')
    const card = queue.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + lesson.id + '"]')
    await expect(card).toBeVisible()
    await expect(card.locator('.unassigned-lesson-time')).toContainText('15.09.2026')
    await expect(card.locator('.unassigned-lesson-time')).toContainText('12:00')
    await expect(card.locator('.unassigned-lesson-time')).not.toContainText('07:00')
  })

  test('daily plan PDF uses the OSK civil date and timezone header', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-daily-plan-pdf-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    await createLesson(page, fixture, 'A17 plan dnia 10:00 OSK', '10:00')
    await page.getByTestId('open-daily-plan-print').click()
    const downloadPending = page.waitForEvent('download')
    await page.getByTestId('download-daily-plan-pdf').click()
    const download = await downloadPending
    const downloadUrl = new URL(download.url())
    expect(downloadUrl.pathname).toBe('/api/v1/calendar/day-plan.pdf')
    expect(downloadUrl.searchParams.get('date')).toBe('2026-09-15')
    expect(download.suggestedFilename()).toBe('plan-dnia-2026-09-15.pdf')
    expect(await download.failure()).toBeNull()
    const response = await page.request.get(download.url())
    expect(response.status()).toBe(200)
    expect(response.headers()['content-type']).toContain('application/pdf')
    expect(response.headers()['cache-control']).toBe('no-store, private')
    expect(response.headers()['x-calendar-timezone']).toBe('America/Los_Angeles')
    expect(response.headers()['x-calendar-row-count']).toBe('1')
    const bytes = await response.body()
    expect(bytes.subarray(0, 8).toString()).toBe('%PDF-1.4')
    expect(bytes.toString('latin1')).toContain('PNR-CALENDAR-DAILY-PLAN-V1')
    expect(bytes.toString('latin1')).toContain(Buffer.from('A17 plan dnia 10:00 OSK').toString('hex'))
  })
})

test('calendar resource filters explain expired and expiring staff and vehicle documents', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-resource-document-legend')

  const staffRead = await page.request.get('/api/v1/staff/' + fixture.instructor.id, {
    headers: { Accept: 'application/json' },
  })
  expect(staffRead.status()).toBe(200)
  const staffEtag = staffRead.headers().etag
  expect(staffEtag).toBeTruthy()
  const xsrfCookie = (await page.context().cookies()).find(cookie => cookie.name === 'XSRF-TOKEN')
  expect(xsrfCookie).toBeTruthy()
  const staffUpdated = await page.request.patch('/api/v1/staff/' + fixture.instructor.id, {
    headers: {
      'If-Match': staffEtag,
      Accept: 'application/json',
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
      'X-Request-Id': randomUUID(),
    },
    data: {
      card_valid_until: '2026-09-14',
      medical_exam_valid_until: '2026-09-25',
    },
  })
  expect(staffUpdated.status()).toBe(200)

  const vehicleRead = await page.request.get('/api/v1/vehicles/' + fixture.vehicle.id, {
    headers: { Accept: 'application/json' },
  })
  expect(vehicleRead.status()).toBe(200)
  const vehicleEtag = vehicleRead.headers().etag
  expect(vehicleEtag).toBeTruthy()
  const vehicleUpdated = await page.request.patch('/api/v1/vehicles/' + fixture.vehicle.id, {
    headers: {
      'If-Match': vehicleEtag,
      Accept: 'application/json',
      'X-XSRF-TOKEN': decodeURIComponent(xsrfCookie.value),
      'X-Requested-With': 'XMLHttpRequest',
      'X-Request-Id': randomUUID(),
    },
    data: { oc_valid_until: '2026-09-15' },
  })
  expect(vehicleUpdated.status()).toBe(200)

  const staffList = responseFor(page, '/api/v1/staff')
  const vehicleList = responseFor(page, '/api/v1/vehicles')
  await page.goto('/kalendarz')
  expect((await staffList).status()).toBe(200)
  expect((await vehicleList).status()).toBe(200)

  const staffWarning = page.getByTestId('staff-document-warning-indicator')
  await expect(staffWarning).toHaveCount(1)
  await expect(staffWarning).toHaveAttribute('title', /Uprawnienia instruktora: wygasło 2026-09-14/)
  await expect(staffWarning).toHaveAttribute('title', /Badania lekarskie: wygasa za 10 dni/)

  const vehicleWarning = page.getByTestId('vehicle-document-warning-indicator')
  await expect(vehicleWarning).toHaveCount(1)
  await expect(vehicleWarning).toHaveAttribute('title', /OC: wygasa dziś/)

  const legend = page.getByTestId('resource-document-legend')
  await expect(legend).toContainText('Dokument wygasł')
  await expect(legend).toContainText('Dokument wygasa w ciągu 30 dni')
  await expect(legend).toContainText('Nieprawidłowa data źródłowa')
  await expect(legend).toContainText('Ostateczna walidacja możliwości zapisania jazdy pozostaje po stronie serwera')
})


test.describe('A17 bulk lesson rescheduling uses OSK wall time outside the organization timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('bulk reschedule preserves Los Angeles lesson dates, wall times and durations in an Auckland browser', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-bulk-reschedule-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // 09:00 on Sep 15 in Los Angeles is already Sep 16 in Auckland.
    await page.clock.setFixedTime(new Date('2026-09-15T16:00:00Z'))
    const refreshed = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await refreshed).status()).toBe(200)
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')

    const first = await createLesson(page, fixture, 'Jazda A17 zbiorcza pierwsza', '10:00')
    const second = await createLesson(page, fixture, 'Jazda A17 zbiorcza druga', '12:00')
    expect(new Date(first.starts_at).toISOString()).toBe('2026-09-15T17:00:00.000Z')
    expect(new Date(second.starts_at).toISOString()).toBe('2026-09-15T19:00:00.000Z')

    await page.getByTestId('open-bulk-reschedule').click()
    const panel = page.getByTestId('bulk-driving-lesson-reschedule')
    await expect(panel).toContainText('Strefa szkoły: America/Los_Angeles')
    await expect(panel).toContainText('2026-09-15T10:00–2026-09-15T11:00')
    await expect(panel).toContainText('2026-09-15T12:00–2026-09-15T13:00')
    await panel.getByRole('checkbox').nth(0).check()
    await panel.getByRole('checkbox').nth(1).check()
    await panel.getByLabel('Przesuń o liczbę dni').fill('1')
  await panel.getByTestId('bulk-reschedule-apply-shift').click()
  await panel.getByTestId('bulk-reschedule-preview-button').click()
  await expect(panel.locator('.bulk-reschedule-preview.is-available')).toHaveCount(2)

    let confirmation = ''
    page.once('dialog', async dialog => {
      confirmation = dialog.message()
      await dialog.accept()
    })
    const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-reschedule', 'POST')
    await panel.getByTestId('bulk-reschedule-save').click()
    const response = await pending
    expect(response.status()).toBe(200)
    expect(confirmation).toContain('Zapisać indywidualne terminy dla 2 jazd?')
    expect(response.request().headers()['idempotency-key']).toBeTruthy()

    const body = await response.json()
    expect(body.count).toBe(2)
    expect(body.updated.map(item => item.id)).toEqual([first.source_id, second.source_id])
    expect(body.updated.map(item => new Date(item.starts_at).toISOString())).toEqual([
      '2026-09-16T17:00:00.000Z',
      '2026-09-16T19:00:00.000Z',
    ])
    expect(body.updated.map(item => new Date(item.ends_at).toISOString())).toEqual([
      '2026-09-16T18:00:00.000Z',
      '2026-09-16T20:00:00.000Z',
    ])
    expect(body.updated.every(item => item.version === 2 && item.course_enrollment_id === fixture.courseId)).toBeTruthy()
    await expect(panel).toHaveCount(0)
    await expect(page.getByText('Zbiorczo przeplanowano 2 jazdy. Grafik został odświeżony.', { exact: true })).toBeVisible()

    const events = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
    const firstEvent = events.find(item => item.source_id === first.source_id)
    const secondEvent = events.find(item => item.source_id === second.source_id)
    expect(firstEvent.status).toBe('planned')
    expect(secondEvent.status).toBe('planned')
    const oskLabel = value => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'America/Los_Angeles',
      year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).format(new Date(value))
    const deviceLabel = value => new Intl.DateTimeFormat('sv-SE', {
      timeZone: 'Pacific/Auckland',
      year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).format(new Date(value))
    expect(oskLabel(firstEvent.starts_at)).toBe('2026-09-16 10:00')
    expect(oskLabel(firstEvent.ends_at)).toBe('2026-09-16 11:00')
    expect(oskLabel(secondEvent.starts_at)).toBe('2026-09-16 12:00')
    expect(oskLabel(secondEvent.ends_at)).toBe('2026-09-16 13:00')
    expect(deviceLabel(firstEvent.starts_at)).toBe('2026-09-17 05:00')
    expect(deviceLabel(secondEvent.starts_at)).toBe('2026-09-17 07:00')
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_BULK_RESCHEDULE_TIMEZONE_PASS: Auckland browser preserves Los Angeles OSK wall times, duration, course and atomic batch')
  })
})


test.describe('A17 instructor absence resolution uses OSK wall time outside the browser timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('absence conflict preview and atomic reschedule preserve Los Angeles local time in an Auckland browser', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-absence-resolution-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    const refreshed = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await refreshed).status()).toBe(200)
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')

    const lesson = await createLesson(page, fixture, 'Jazda A17 — kolizja nieobecności', '10:00')
    expect(new Date(lesson.starts_at).toISOString()).toBe('2026-09-15T17:00:00.000Z')
    expect(new Date(lesson.ends_at).toISOString()).toBe('2026-09-15T18:00:00.000Z')
    const replacement = await createInstructor(page, fixture.location, 'a17-absence-resolution-replacement')

    await page.goto('/kalendarz')
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const panel = page.getByTestId('availability-panel')
    await panel.getByRole('button', { name: 'Urlopy i nieobecności instruktorów' }).click()
    const editor = page.getByTestId('instructor-absence-editor')
    await editor.getByLabel('Instruktor nieobecności').selectOption(fixture.instructor.id)
    await editor.getByRole('button', { name: 'Dodaj nieobecność' }).click()
    const row = editor.getByTestId('absence-interval')
    await row.getByLabel('Początek nieobecności').fill('2026-09-15T09:00')
    await row.getByLabel('Koniec nieobecności').fill('2026-09-15T12:00')

    const preview = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
    await editor.getByRole('button', { name: 'Sprawdź kolizje wszystkich nieobecności' }).click()
    expect((await preview).status()).toBe(200)
    await expect(editor.getByText('Plan przełożenia jazd')).toBeVisible()
    await expect(editor).toContainText('Jazda A17 — kolizja nieobecności')
    await expect(editor).toContainText('10:00')
    await expect(editor).not.toContainText('05:00')

    await editor.getByTestId('absence-resolution-instructor').selectOption(replacement.id)
    const resolvePath = '/api/v1/instructors/' + fixture.instructor.id + '/absences/resolve'
    page.once('dialog', dialog => dialog.accept())
    const resolved = responseFor(page, resolvePath, 'POST')
    await editor.getByRole('button', { name: 'Przenieś jazdy i zapisz nieobecności atomowo' }).click()
    const response = await resolved
    expect(response.status()).toBe(200)
    expect(response.request().headers()['idempotency-key']).toBeTruthy()
    expect(await response.json()).toMatchObject({ rescheduled_count: 1 })

    const detail = await getJson(page, '/api/v1/calendar/driving-lessons/' + lesson.source_id)
    expect(detail).toMatchObject({
      instructor_id: replacement.id,
      status: 'planned',
      version: 2,
    })
    expect(new Date(detail.starts_at).toISOString()).toBe('2026-09-15T17:00:00.000Z')
    expect(new Date(detail.ends_at).toISOString()).toBe('2026-09-15T18:00:00.000Z')
    const absences = await getJson(page, '/api/v1/instructors/' + fixture.instructor.id + '/absences')
    expect(absences.intervals).toHaveLength(1)
    expect(await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')).toEqual(expect.arrayContaining([
      expect.objectContaining({ source_id: lesson.source_id, instructor_id: replacement.id, status: 'planned' }),
    ]))
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_ABSENCE_RESOLUTION_TIMEZONE_PASS: Auckland browser preserves Los Angeles absence and lesson wall times')
  })
})



test.describe('A17 calendar ICS projections use the OSK timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('calendar export and private instructor feed preserve Los Angeles local-day scope outside the OSK timezone', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-ics-projections-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // 17:00Z is 09:00 on Jan 19 in Los Angeles, but Jan 20 in Auckland.
    // The event later that evening is still inside the private feed's live retention window.
    await page.clock.setFixedTime(new Date('2027-01-19T17:00:00Z'))
    fixture.day = '2027-01-19'
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')
    const calendarEvents = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)

    const lesson = await createLesson(page, fixture, 'A17 ICS lokalna jazda', '23:00')
    expect(new Date(lesson.starts_at).toISOString()).toBe('2027-01-20T07:00:00.000Z')
    expect(new Date(lesson.ends_at).toISOString()).toBe('2027-01-20T08:00:00.000Z')

    await page.getByRole('button', { name: 'Eksportuj kalendarz (ICS)', exact: true }).click()
    const editor = page.getByTestId('calendar-export')
    await expect(editor.getByLabel('Eksport od', { exact: true })).toHaveValue('2027-01-01')
    await expect(editor.getByLabel('Eksport do (włącznie)', { exact: true })).toHaveValue('2027-01-31')
    const downloadPending = page.waitForEvent('download')
    const exportResponsePending = responseFor(page, '/api/v1/calendar/export.ics')
    await editor.getByRole('button', { name: 'Pobierz plik ICS' }).click()
    const exported = await exportResponsePending
    expect(exported.status()).toBe(200)
    const exportUrl = new URL(exported.url())
    expect(exportUrl.searchParams.get('from')).toBe('2027-01-01')
    expect(exportUrl.searchParams.get('to')).toBe('2027-01-31')
    const download = await downloadPending
    const exportBody = await readFile(await download.path(), 'utf8')
    expect(exportBody).toContain('DTSTART:20270120T070000Z')
    expect(exportBody).toContain('DTEND:20270120T080000Z')
    expect(exportBody).toContain('SUMMARY:Jazda szkoleniowa')
    expect(exportBody).not.toContain('A17 ICS lokalna jazda')

    await page.getByRole('button', { name: 'Subskrypcje kalendarza', exact: true }).click()
    const subscription = page.getByTestId('calendar-subscription')
    await subscription.getByLabel('Pracownik subskrypcji').selectOption(fixture.instructor.id)
    await subscription.getByRole('button', { name: 'Włącz subskrypcję' }).click()
    await subscription.getByRole('button', { name: 'Potwierdź zmianę subskrypcji' }).click()
    const feedUrl = await subscription.getByLabel('Prywatny adres ICS').inputValue()
    const feed = await page.request.get(feedUrl)
    expect(feed.status()).toBe(200)
    const feedBody = await feed.text()
    expect(feedBody).toContain('DTSTART:20270120T070000Z')
    expect(feedBody).toContain('DTEND:20270120T080000Z')
    expect(feedBody).toContain('SUMMARY:Jazda szkoleniowa')
    expect(feedBody).not.toContain('A17 ICS lokalna jazda')
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_ICS_PROJECTIONS_TIMEZONE_PASS: export and private instructor feed retain Los Angeles civil-day scope and UTC event instants outside the OSK timezone')
  })
})


test.describe('A17 availability slot publication uses the OSK timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('office availability list and editor preserve Los Angeles local month and wall time', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-availability-publication-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // In Auckland this instant is already Sep 16; the OSK local day is Sep 15.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    const refreshed = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await refreshed).status()).toBe(200)
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')

    const panelRequest = page.waitForRequest(request => {
      const url = new URL(request.url())
      return url.pathname === '/api/v1/availability-slots' && request.method() === 'GET'
    })
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const panel = page.getByTestId('availability-panel')
    await expect(panel).toContainText('America/Los_Angeles')
    const listRequest = new URL((await panelRequest).url())
    expect(listRequest.searchParams.get('from')).toBe('2026-09-01T07:00:00.000Z')
    expect(listRequest.searchParams.get('to')).toBe('2026-10-01T07:00:00.000Z')

    const detail = panel.getByTestId('availability-detail')
    await panel.getByRole('button', { name: 'Publikuj termin' }).click()
    await detail.getByLabel('Instruktor terminu').selectOption(fixture.instructor.id)
    await detail.getByLabel('Pojazd terminu').selectOption(fixture.vehicle.id)
    await detail.getByLabel('Lokalizacja terminu').selectOption(fixture.location.id)
    await detail.getByLabel('Początek terminu').fill('2026-09-15T10:00')
    await detail.getByLabel('Koniec terminu').fill('2026-09-15T11:00')

    const created = responseFor(page, '/api/v1/availability-slots', 'POST')
    await detail.getByRole('button', { name: 'Zapisz termin' }).click()
    const createdResponse = await created
    expect(createdResponse.status()).toBe(201)
    expect(createdResponse.request().headers()['idempotency-key']).toBeTruthy()
    const slot = await createdResponse.json()
    expect(new Date(slot.starts_at).toISOString()).toBe('2026-09-15T17:00:00.000Z')
    expect(new Date(slot.ends_at).toISOString()).toBe('2026-09-15T18:00:00.000Z')
    await expect(detail).toHaveCount(0)

    const slotRow = panel.locator('[data-slot-id="' + slot.id + '"]')
    const oskLabel = new Intl.DateTimeFormat('pl-PL', {
      dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/Los_Angeles',
    }).format(new Date(slot.starts_at))
    await expect(slotRow).toContainText(oskLabel)
    await expect(slotRow).toContainText('10:00')
    await expect(slotRow).not.toContainText('05:00')

    await page.reload()
    await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
    const persistedRow = page.getByTestId('availability-panel').locator('[data-slot-id="' + slot.id + '"]')
    await expect(persistedRow).toBeVisible()
    await persistedRow.getByRole('button', { name: 'Szczegóły terminu' }).click()
    const persistedDetail = page.getByTestId('availability-detail')
    await persistedDetail.getByRole('button', { name: 'Edytuj termin' }).click()
    await expect(persistedDetail.getByLabel('Początek terminu')).toHaveValue('2026-09-15T10:00')
    await expect(persistedDetail.getByLabel('Koniec terminu')).toHaveValue('2026-09-15T11:00')
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_AVAILABILITY_PUBLICATION_TIMEZONE_PASS: Auckland browser preserves Los Angeles availability month and slot wall time')
  })
})



test.describe('A17 weekly time grid uses OSK civil days outside the organization timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  test('seven day timelines keep lesson placement and free-slot creation on the Los Angeles local day', async ({ page }) => {
    const providerCalls = watchProviderCalls(page)
    const fixture = await calendarFixture(page, 'a17-week-timeline-timezone')
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'America/Los_Angeles' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('America/Los_Angeles')

    // At 17:00Z Los Angeles is still Tuesday 15 September, Auckland is Wednesday 16 September.
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    const calendarEvents = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)

    const lesson = await createLesson(page, fixture, 'Jazda A17 tygodniowa oś czasu', '10:00')
    expect(new Date(lesson.starts_at).toISOString()).toBe('2026-09-15T17:00:00.000Z')
    expect(new Date(lesson.ends_at).toISOString()).toBe('2026-09-15T18:00:00.000Z')

    await page.getByTestId('calendar-week-timeline-button').click()
    const board = page.getByTestId('calendar-week-timeline')
    await expect(board).toBeVisible()
    await expect(board.locator('[data-day-key]')).toHaveCount(7)

    const organizationDay = board.locator('[data-day-key="2026-09-15"]')
    const browserNextDay = board.locator('[data-day-key="2026-09-16"]')
    const event = organizationDay.locator('.day-timeline-event-trigger').filter({ hasText: lesson.name })
    await expect(event).toHaveCount(1)
    await expect(event).toContainText('10:00–11:00')
    await expect(organizationDay).toContainText('Wt')
    await expect(browserNextDay.locator('.day-timeline-event-trigger').filter({ hasText: lesson.name })).toHaveCount(0)
    await expect(organizationDay.locator('.day-timeline-time').first()).toHaveText('00:00')
    await expect(organizationDay.locator('.day-timeline-time').last()).toHaveText('23:30')

    await organizationDay.getByRole('button', { name: 'Dodaj wpis od 11:00' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
    await expect(dialog.getByLabel('Godzina *')).toHaveValue('11:00')
    await dialog.getByRole('button', { name: 'Anuluj' }).click()
    expect(providerCalls).toEqual([])
    console.log('CALENDAR_A17_WEEK_TIMELINE_TIMEZONE_PASS: seven-day timeline and free-slot editor preserve Los Angeles local civil date and wall time in an Auckland browser')
  })
})


test('office can copy an instructor day only after the full schedule passes conflict preflight', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-instructor-day')
  const first = await createLesson(page, fixture, 'Kopia dnia — pierwsza', '10:00')
  const second = await createLesson(page, fixture, 'Kopia dnia — druga', '12:00')

  await page.getByTestId('open-calendar-day-copy').click()
  const panel = page.getByTestId('calendar-day-copy')
  await panel.getByLabel('Dzień źródłowy').fill('2026-09-15')
  await panel.getByLabel('Instruktor źródłowy').selectOption(fixture.instructor.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz jazdy dnia' }).click()
  expect((await loaded).status()).toBe(200)
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')

  await panel.getByLabel('Dzień docelowy').fill('2026-09-15')
  await panel.getByLabel('Instruktor docelowy').selectOption(fixture.instructor.id)
  await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
  await expect(panel).toContainText('Żadna jazda nie została skopiowana.')
  await expect(panel.getByRole('button', { name: /Potwierdź kopiowanie/ })).toBeDisabled()
  expect(await getJson(page, '/api/v1/calendar/events?from=2026-09-14T22:00:00.000Z&to=2026-09-15T22:00:00.000Z&event_type[]=driving_lesson')).toHaveLength(2)

  await panel.getByLabel('Dzień docelowy').fill('2026-09-16')
  await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
  await expect(panel).toContainText('Wszystkie jazdy przeszły kontrolę')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') writes.push(request)
  })
  await panel.getByRole('button', { name: 'Potwierdź kopiowanie 2 jazd' }).click()
  await expect(panel).toContainText('Skopiowano 2 jazd')
  expect(writes).toHaveLength(1)
  expect(writes[0].headers()['idempotency-key']).toBeTruthy()
  expect(writes[0].postDataJSON().lessons).toHaveLength(2)

  const targetDay = await getJson(page, '/api/v1/calendar/events?from=2026-09-15T22:00:00.000Z&to=2026-09-16T22:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetDay.filter(item => item.name?.startsWith('Kopia dnia'))
  expect(copied).toHaveLength(2)
  expect(copied.map(item => item.course_enrollment_id)).toEqual([first.course_enrollment_id, second.course_enrollment_id])
  expect(copied.map(item => item.status)).toEqual(['planned', 'planned'])
  expect(copied.every(item => item.version === 1)).toBe(true)
  expect(copied.every(item => item.instructor_id === fixture.instructor.id)).toBe(true)
})


test('office can copy a vehicle day to another vehicle after the full schedule passes conflict preflight', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-vehicle-day')
  const first = await createLesson(page, fixture, 'Kopia pojazdu — pierwsza', '10:00')
  const second = await createLesson(page, fixture, 'Kopia pojazdu — druga', '12:00')
  const targetVehicle = await createVehicle(page, fixture.location, 'WZ 54321')
  const loadedEvents = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loadedEvents).status()).toBe(200)

  await page.getByTestId('open-calendar-vehicle-day-copy').click()
  const panel = page.getByTestId('calendar-vehicle-day-copy')
  await panel.getByLabel('Dzień źródłowy').fill('2026-09-15')
  await panel.getByLabel('Pojazd źródłowy').selectOption(fixture.vehicle.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz jazdy dnia' }).click()
  expect((await loaded).status()).toBe(200)
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')

  await panel.getByLabel('Dzień docelowy').fill('2026-09-15')
  await panel.getByLabel('Pojazd docelowy').selectOption(fixture.vehicle.id)
  await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
  await expect(panel).toContainText('Żadna jazda nie została skopiowana.')
  await expect(panel.getByRole('button', { name: /Potwierdź kopiowanie/ })).toBeDisabled()

  await panel.getByLabel('Dzień docelowy').fill('2026-09-16')
  await panel.getByLabel('Pojazd docelowy').selectOption(targetVehicle.id)
  await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
  await expect(panel).toContainText('Wszystkie jazdy przeszły kontrolę')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') writes.push(request)
  })
  await panel.getByRole('button', { name: 'Potwierdź kopiowanie 2 jazd' }).click()
  await expect(panel).toContainText('Skopiowano 2 jazd')
  expect(writes).toHaveLength(1)
  expect(writes[0].headers()['idempotency-key']).toBeTruthy()
  expect(writes[0].postDataJSON().lessons).toHaveLength(2)
  expect(writes[0].postDataJSON().lessons.every(item => item.vehicle_id === targetVehicle.id)).toBe(true)

  const targetDay = await getJson(page, '/api/v1/calendar/events?from=2026-09-15T22:00:00.000Z&to=2026-09-16T22:00:00.000Z&event_type[]=driving_lesson&vehicle_id=' + targetVehicle.id)
  const copied = targetDay.filter(item => item.name?.startsWith('Kopia pojazdu'))
  expect(copied).toHaveLength(2)
  expect(copied.map(item => item.course_enrollment_id)).toEqual([first.course_enrollment_id, second.course_enrollment_id])
  expect(copied.map(item => item.status)).toEqual(['planned', 'planned'])
  expect(copied.every(item => item.instructor_id === fixture.instructor.id)).toBe(true)
  expect(copied.every(item => item.vehicle_id === targetVehicle.id)).toBe(true)
})


test.describe('A17 instructor and vehicle day-copy workflows use OSK civil dates outside the browser timezone', () => {
  test.use({ timezoneId: 'Pacific/Auckland' })

  async function setOrganizationTimezone(page, timezone) {
    const settings = await getJson(page, '/api/v1/organization/settings')
    const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const response = await page.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone },
    })
    expect(response.status()).toBe(200)
    expect((await response.json()).timezone).toBe(timezone)
    await page.clock.setFixedTime(new Date('2026-09-15T17:00:00Z'))
    const loaded = responseFor(page, '/api/v1/calendar/events')
    await page.reload()
    expect((await loaded).status()).toBe(200)
    expect(await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)).toBe('Pacific/Auckland')
  }

  function expectRfc3339Instants(actualValues, expectedValues) {
    expect(actualValues).toHaveLength(expectedValues.length)
    const actualInstants = actualValues.map(value => {
      expect(value).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/)
      const instant = Date.parse(value)
      expect(Number.isFinite(instant)).toBe(true)
      return instant
    })
    expect(actualInstants).toEqual(expectedValues.map(value => Date.parse(value)))
  }

  function oskWallClock(value) {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'America/Los_Angeles',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).formatToParts(new Date(value))
    const fields = Object.fromEntries(parts.filter(part => part.type !== 'literal').map(part => [part.type, part.value]))
    return `${fields.year}-${fields.month}-${fields.day} ${fields.hour}:${fields.minute}`
  }

  function expectOskDayCopyInstants(copied, payload) {
    expectRfc3339Instants(copied.map(item => item.starts_at), payload.map(item => item.starts_at))
    expectRfc3339Instants(copied.map(item => item.ends_at), payload.map(item => item.ends_at))
    expect(copied.map(item => oskWallClock(item.starts_at))).toEqual([
      '2026-09-16 10:00',
      '2026-09-16 12:00',
    ])
    expect(copied.map(item => Date.parse(item.ends_at) - Date.parse(item.starts_at))).toEqual([
      60 * 60 * 1000,
      60 * 60 * 1000,
    ])
  }

  test('instructor day copy reads and creates the complete day using Los Angeles civil time', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-instructor-day-copy-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const first = await createLesson(page, fixture, 'A17 kopia instruktora 10:00 OSK', '10:00')
    const second = await createLesson(page, fixture, 'A17 kopia instruktora 12:00 OSK', '12:00')

    await page.getByTestId('open-calendar-day-copy').click()
    const panel = page.getByTestId('calendar-day-copy')
    await panel.getByLabel('Dzień źródłowy').fill('2026-09-15')
    await panel.getByLabel('Instruktor źródłowy').selectOption(fixture.instructor.id)
    const loaded = responseFor(page, '/api/v1/calendar/events')
    await panel.getByRole('button', { name: 'Pobierz jazdy dnia' }).click()
    const sourceResponse = await loaded
    expect(sourceResponse.status()).toBe(200)
    const sourceUrl = new URL(sourceResponse.url())
    expect(sourceUrl.searchParams.get('from')).toBe('2026-09-15T07:00:00.000Z')
    expect(sourceUrl.searchParams.get('to')).toBe('2026-09-16T07:00:00.000Z')
    await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')

    await panel.getByLabel('Dzień docelowy').fill('2026-09-15')
    await panel.getByLabel('Instruktor docelowy').selectOption(fixture.instructor.id)
    await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
    await expect(panel).toContainText('Żadna jazda nie została skopiowana.')
    await expect(panel.getByRole('button', { name: /Potwierdź kopiowanie/ })).toBeDisabled()

    await panel.getByLabel('Dzień docelowy').fill('2026-09-16')
    await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
    await expect(panel).toContainText('Wszystkie jazdy przeszły kontrolę')
    const writes = []
    page.on('request', request => {
      if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') writes.push(request)
    })
    await panel.getByRole('button', { name: 'Potwierdź kopiowanie 2 jazd' }).click()
    await expect(panel).toContainText('Skopiowano 2 jazd')
    expect(writes).toHaveLength(1)
    expect(writes[0].headers()['idempotency-key']).toBeTruthy()
    const payload = writes[0].postDataJSON().lessons
    expect(payload).toHaveLength(2)
    expect(payload.map(item => item.starts_at)).toEqual(['2026-09-16T17:00:00.000Z', '2026-09-16T19:00:00.000Z'])
    expect(payload.map(item => item.ends_at)).toEqual(['2026-09-16T18:00:00.000Z', '2026-09-16T20:00:00.000Z'])

    const targetDay = await getJson(page, '/api/v1/calendar/events?from=2026-09-16T07:00:00.000Z&to=2026-09-17T07:00:00.000Z&event_type[]=driving_lesson')
    const copied = targetDay.filter(item => item.name?.startsWith('A17 kopia instruktora'))
    expect(copied).toHaveLength(2)
    expect(copied.map(item => item.course_enrollment_id)).toEqual([first.course_enrollment_id, second.course_enrollment_id])
    expectOskDayCopyInstants(copied, payload)
    expect(copied.every(item => item.instructor_id === fixture.instructor.id)).toBe(true)
    expect(copied.every(item => item.status === 'planned' && item.version === 1)).toBe(true)
    const sourceDay = await getJson(page, '/api/v1/calendar/events?from=2026-09-15T07:00:00.000Z&to=2026-09-16T07:00:00.000Z&event_type[]=driving_lesson')
    expect(sourceDay.filter(item => item.name?.startsWith('A17 kopia instruktora'))).toHaveLength(2)
  })

  test('vehicle day copy preserves OSK wall time and assigns the copied batch to the selected vehicle', async ({ page }) => {
    const fixture = await calendarFixture(page, 'a17-vehicle-day-copy-timezone')
    await setOrganizationTimezone(page, 'America/Los_Angeles')
    const first = await createLesson(page, fixture, 'A17 kopia pojazdu 10:00 OSK', '10:00')
    const second = await createLesson(page, fixture, 'A17 kopia pojazdu 12:00 OSK', '12:00')
    const targetVehicle = await createVehicle(page, fixture.location, 'WZ 54321')

    const panelOpen = responseFor(page, '/api/v1/calendar/events')
    await page.goto('/kalendarz')
    expect((await panelOpen).status()).toBe(200)
    await page.getByTestId('open-calendar-vehicle-day-copy').click()
    const panel = page.getByTestId('calendar-vehicle-day-copy')
    await panel.getByLabel('Dzień źródłowy').fill('2026-09-15')
    await panel.getByLabel('Pojazd źródłowy').selectOption(fixture.vehicle.id)
    const loaded = responseFor(page, '/api/v1/calendar/events')
    await panel.getByRole('button', { name: 'Pobierz jazdy dnia' }).click()
    const sourceResponse = await loaded
    expect(sourceResponse.status()).toBe(200)
    const sourceUrl = new URL(sourceResponse.url())
    expect(sourceUrl.searchParams.get('from')).toBe('2026-09-15T07:00:00.000Z')
    expect(sourceUrl.searchParams.get('to')).toBe('2026-09-16T07:00:00.000Z')
    await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')

    await panel.getByLabel('Dzień docelowy').fill('2026-09-15')
    await panel.getByLabel('Pojazd docelowy').selectOption(fixture.vehicle.id)
    await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
    await expect(panel).toContainText('Żadna jazda nie została skopiowana.')
    await expect(panel.getByRole('button', { name: /Potwierdź kopiowanie/ })).toBeDisabled()

    await panel.getByLabel('Dzień docelowy').fill('2026-09-16')
    await panel.getByLabel('Pojazd docelowy').selectOption(targetVehicle.id)
    await panel.getByRole('button', { name: 'Sprawdź cały plan' }).click()
    await expect(panel).toContainText('Wszystkie jazdy przeszły kontrolę')
    const writes = []
    page.on('request', request => {
      if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') writes.push(request)
    })
    await panel.getByRole('button', { name: 'Potwierdź kopiowanie 2 jazd' }).click()
    await expect(panel).toContainText('Skopiowano 2 jazd')
    expect(writes).toHaveLength(1)
    expect(writes[0].headers()['idempotency-key']).toBeTruthy()
    const payload = writes[0].postDataJSON().lessons
    expect(payload).toHaveLength(2)
    expect(payload.every(item => item.vehicle_id === targetVehicle.id)).toBe(true)
    expect(payload.map(item => item.starts_at)).toEqual(['2026-09-16T17:00:00.000Z', '2026-09-16T19:00:00.000Z'])
    expect(payload.map(item => item.ends_at)).toEqual(['2026-09-16T18:00:00.000Z', '2026-09-16T20:00:00.000Z'])

    const targetDay = await getJson(page, '/api/v1/calendar/events?from=2026-09-16T07:00:00.000Z&to=2026-09-17T07:00:00.000Z&event_type[]=driving_lesson&vehicle_id=' + targetVehicle.id)
    const copied = targetDay.filter(item => item.name?.startsWith('A17 kopia pojazdu'))
    expect(copied).toHaveLength(2)
    expect(copied.map(item => item.course_enrollment_id)).toEqual([first.course_enrollment_id, second.course_enrollment_id])
    expectOskDayCopyInstants(copied, payload)
    expect(copied.every(item => item.instructor_id === fixture.instructor.id)).toBe(true)
    expect(copied.every(item => item.vehicle_id === targetVehicle.id)).toBe(true)
    expect(copied.every(item => item.status === 'planned' && item.version === 1)).toBe(true)
  })
})


test.describe('calendar work-time OSK timezone', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('worktime dates, displayed intervals and form writes use the OSK timezone', async ({ page }) => {
    const suffix = randomBytes(6).toString('hex')
    const email = await registerOwner(page, 'worktime-' + suffix)
    grantWorktime(email)

    const location = await createLocation(page)
    const instructor = await createInstructor(page, location, 'worktime-' + suffix)
    await page.clock.setFixedTime(new Date('2026-12-20T12:00:00Z'))

    const accessResponse = responseFor(page, '/api/v1/calendar/worktime/access')
    await page.goto('/kalendarz?view=worktime')
    const access = await accessResponse
    expect(access.status()).toBe(200)
    expect(await access.json()).toMatchObject({ enabled: true, can_view: true, can_manage: true, timezone: 'Europe/Warsaw' })

    const panel = page.locator('.worktime-panel')
    await expect(panel).toContainText('Europe/Warsaw')
    const from = panel.locator('.worktime-range input[type="date"]').nth(0)
    const to = panel.locator('.worktime-range input[type="date"]').nth(1)
    await expect(from).toHaveValue('2026-12-14')
    await expect(to).toHaveValue('2026-12-20')

    const form = panel.locator('.worktime-entry-form')
    const times = form.locator('input[type="datetime-local"]')
    await form.locator('select').selectOption({ label: 'Jan Instruktor' })
    await times.nth(0).fill('2026-12-18T09:00')
    await times.nth(1).fill('2026-12-18T10:00')
    await form.getByLabel('Przerwy (min)').fill('10')

    const firstPending = responseFor(page, '/api/v1/calendar/worktime', 'POST')
    await form.getByRole('button', { name: 'Dodaj wpis' }).click()
    const firstResponse = await firstPending
    expect(firstResponse.status()).toBe(201)
    expect(firstResponse.request().postDataJSON()).toMatchObject({
      starts_at: '2026-12-18T08:00:00.000Z',
      ends_at: '2026-12-18T09:00:00.000Z',
      break_minutes: 10,
    })

    await form.locator('select').selectOption({ label: 'Jan Instruktor' })
    await times.nth(0).fill('2026-12-19T09:00')
    await times.nth(1).fill('2026-12-19T10:00')
    await form.getByLabel('Przerwy (min)').fill('10')
    const pending = responseFor(page, '/api/v1/calendar/worktime', 'POST')
    await form.getByRole('button', { name: 'Dodaj wpis' }).click()
    const response = await pending
    expect(response.status()).toBe(201)
    expect(response.request().postDataJSON()).toMatchObject({
      starts_at: '2026-12-19T08:00:00.000Z',
      ends_at: '2026-12-19T09:00:00.000Z',
      break_minutes: 10,
    })

    const dayGroups = panel.getByTestId('worktime-day-group')
    await expect(dayGroups).toHaveCount(2)
    await expect(dayGroups.nth(0)).toHaveAttribute('data-work-date', '2026-12-18')
    await expect(dayGroups.nth(1)).toHaveAttribute('data-work-date', '2026-12-19')
    await expect(dayGroups.nth(0)).toContainText('0 h 50 min netto')
    await expect(dayGroups.nth(1)).toContainText('0 h 50 min netto')

    const staffFilter = panel.locator('.worktime-range input[type="text"]')
    await staffFilter.fill(instructor.id)
    await panel.getByRole('button', { name: 'Filtruj' }).click()
    await expect(dayGroups).toHaveCount(2)

    await panel.getByRole('button', { name: 'Poprzedni tydzień' }).click()
    await expect(from).toHaveValue('2026-12-07')
    await expect(to).toHaveValue('2026-12-13')
    await expect(panel.getByText('Brak wpisów w wybranym okresie.')).toBeVisible()
    await panel.getByRole('button', { name: 'Następny tydzień' }).click()
    await expect(from).toHaveValue('2026-12-14')
    await expect(to).toHaveValue('2026-12-20')
    await expect(staffFilter).toHaveValue(instructor.id)
    await expect(dayGroups).toHaveCount(2)
    await expect(dayGroups.nth(0)).toContainText('18.12.2026, 09:00')
    await expect(dayGroups.nth(0)).toContainText('18.12.2026, 10:00')
    await expect(dayGroups.nth(1)).toContainText('19.12.2026, 09:00')
    await expect(dayGroups.nth(1)).toContainText('19.12.2026, 10:00')
  })
})


test('calendar availability comparison can restart after criteria change while old reads are pending', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-availability-compare-stale')
  const secondInstructor = await createInstructor(page, fixture.location, 'calendar-availability-compare-stale-second')
  await page.goto('/kalendarz')

  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  for (const [instructorId, start, end] of [
    [fixture.instructor.id, '2026-09-15T10:00:00+02:00', '2026-09-15T11:00:00+02:00'],
    [secondInstructor.id, '2026-09-15T12:00:00+02:00', '2026-09-15T13:00:00+02:00'],
  ]) {
    const response = await page.request.post('/api/v1/availability-slots', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: { instructor_id: instructorId, vehicle_id: fixture.vehicle.id, location_id: fixture.location.id, starts_at: start, ends_at: end },
    })
    expect(response.status()).toBe(201)
  }

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const compare = page.getByTestId('availability-compare')
  await compare.getByLabel('Kursant do porównania').selectOption(fixture.studentId)
  await compare.getByLabel('Początek zakresu porównania').fill('2026-09-15')
  await compare.getByLabel('Koniec zakresu porównania').fill('2026-09-15')
  await compare.locator('[data-instructor-option-id="' + fixture.instructor.id + '"] input[type="checkbox"]').check()
  await compare.locator('[data-instructor-option-id="' + secondInstructor.id + '"] input[type="checkbox"]').check()

  let delayedReads = 0
  await page.route('**/api/v1/availability-slots?*', async route => {
    const url = new URL(route.request().url())
    if (url.searchParams.get('student_id') === fixture.studentId && delayedReads < 2) {
      delayedReads += 1
      await new Promise(resolve => setTimeout(resolve, 1200))
    }
    await route.continue()
  })

  const requests = []
  const responses = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname === '/api/v1/availability-slots' && url.searchParams.get('student_id') === fixture.studentId) requests.push(request)
  })
  page.on('response', response => {
    const url = new URL(response.url())
    if (url.pathname === '/api/v1/availability-slots' && url.searchParams.get('student_id') === fixture.studentId) responses.push(response)
  })

  await compare.getByTestId('compare-resources').click()
  await expect.poll(() => requests.length).toBe(2)

  await compare.getByLabel('Długość porównywanego terminu').selectOption('30')
  await expect(compare.getByTestId('compare-resources')).toBeEnabled()
  await compare.getByTestId('compare-resources').click()

  await expect.poll(() => responses.length).toBe(2)
  await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('0 wolnych terminów')
  await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('0 wolnych terminów')

  await expect.poll(() => responses.length).toBe(4)
  await expect(compare.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('0 wolnych terminów')
  await expect(compare.locator('[data-resource-id="' + secondInstructor.id + '"]')).toContainText('0 wolnych terminów')
})


test('calendar resource utilization compares instructor and vehicle recorded-slot occupancy with OSK-local daily detail', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-resource-utilization')
  grantResourceUtilization(fixture.email)
  await page.reload()
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const createSlot = async (start, end, locationId = fixture.location.id) => {
    const response = await page.request.post('/api/v1/availability-slots', {
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
      data: {
        instructor_id: fixture.instructor.id,
        vehicle_id: fixture.vehicle.id,
        location_id: locationId,
        starts_at: start,
        ends_at: end,
      },
    })
    expect(response.status()).toBe(201)
    return response.json()
  }

  await createSlot('2026-09-15T10:00:00+02:00', '2026-09-15T11:00:00+02:00')
  const booked = await createSlot('2026-09-15T12:00:00+02:00', '2026-09-15T13:00:00+02:00', null)
  const booking = await page.request.post('/api/v1/availability-slots/' + booked.id + '/book', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken,
      'Idempotency-Key': randomUUID(),
      'If-Match': '"v1"',
    },
    data: { student_id: fixture.studentId },
  })
  expect(booking.status()).toBe(200)

  await page.getByTestId('calendar-resource-utilization-view-button').click()
  const panel = page.getByTestId('calendar-resource-utilization')
  await expect(panel.getByTestId('resource-utilization-summary')).toBeVisible()
  await panel.getByLabel('Od').fill('2026-09-15')
  await panel.getByLabel('Do').fill('2026-09-15')
  const reportResponse = responseFor(page, '/api/v1/calendar/resource-utilization')
  await panel.getByTestId('resource-utilization-apply').click()
  const response = await reportResponse
  expect(response.status()).toBe(200)
  const report = await response.json()
  expect(report).toMatchObject({
    timezone: 'Europe/Warsaw',
    period: { from: '2026-09-15', to: '2026-09-15', inclusive_days: 1 },
    totals: {
      instructors: { booked_minutes: 60, available_minutes: 60, occupancy_percent: 50 },
      vehicles: { booked_minutes: 60, available_minutes: 60, occupancy_percent: 50 },
    },
  })
  expect(JSON.stringify(report)).not.toContain(fixture.studentId)
  await expect(panel.getByTestId('instructor-utilization-summary')).toContainText('50.00%')
  await expect(panel.getByTestId('vehicle-utilization-summary')).toContainText('50.00%')
  await expect(panel.locator('[data-resource-id="' + fixture.instructor.id + '"]')).toContainText('1 h')
  await expect(panel.locator('[data-resource-id="' + fixture.vehicle.id + '"]')).toContainText('Toyota Yaris')

  await panel.locator('details').first().locator('summary').click()
  await expect(panel.locator('details').first()).toContainText('2026-09-15')

  await panel.getByLabel('Zasób').selectOption('vehicle')
  await panel.getByLabel('Lokalizacja').selectOption(fixture.location.id)
  const filteredResponse = responseFor(page, '/api/v1/calendar/resource-utilization')
  await panel.getByTestId('resource-utilization-apply').click()
  expect((await filteredResponse).status()).toBe(200)
  await expect(panel.getByRole('heading', { name: 'Obłożenie pojazdów' })).toBeVisible()
  await expect(panel.getByRole('heading', { name: 'Obłożenie instruktorów' })).toHaveCount(0)
  await expect(panel.locator('[data-resource-id="' + fixture.vehicle.id + '"]')).toBeVisible()
  await expect(panel.getByTestId('vehicle-utilization-summary')).toContainText('0.00%')
  await expect(panel).not.toContainText(fixture.studentId)
})


test('completed lesson offers a conflict-checked next slot and opens the existing editor without saving', async ({ page }) => {
  const fixture = await calendarFixture(page, 'quick-next-lesson')
  const lesson = await createLesson(page, fixture, 'Jazda do ponownego umówienia')
  const context = (await getJson(page, '/api/v1/calendar/context'))
  const timezone = context.timezone
  const localToday = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year:'numeric', month:'2-digit', day:'2-digit' }).format(new Date(context.as_of))
  const [year, month, day] = localToday.split('-').map(Number)
  const nextDate = new Date(Date.UTC(year, month - 1, day + 1)).toISOString().slice(0, 10)
  const weekday = new Date(nextDate + 'T12:00:00Z').getUTCDay() || 7

  await page.getByRole('button', { name: 'Dostępność i rezerwacje' }).click()
  const availability = page.getByTestId('availability-panel')
  await availability.getByRole('button', { name: 'Grafiki tygodniowe instruktorów' }).click()
  const template = page.getByTestId('weekly-template-editor')
  await template.getByLabel('Instruktor grafiku').selectOption(fixture.instructor.id)
  await template.getByRole('button', { name: 'Dodaj przedział' }).click()
  const interval = template.getByTestId('weekly-interval').last()
  await interval.getByLabel('Dzień tygodnia').selectOption(String(weekday))
  await interval.getByLabel('Od', { exact: true }).fill('09:00')
  await interval.getByLabel('Do', { exact: true }).fill('12:00')
  const templateSave = responseFor(page, '/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', 'PUT')
  await template.getByRole('button', { name: 'Zapisz grafik' }).click()
  expect((await templateSave).status()).toBe(200)
  await availability.getByRole('button', { name: 'Zamknij grafiki tygodniowe' }).click()
  await availability.getByRole('button', { name: 'Zamknij dostępność' }).click()
  await expect(availability).toHaveCount(0)

  await page.locator('.calendar-chip').filter({ hasText: lesson.name }).click()
  const details = page.getByRole('dialog')
  await details.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendance = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/attendance', 'PUT')
  await details.getByRole('button', { name: 'Potwierdź obecność' }).click()
  expect((await attendance).status()).toBe(200)
  const completion = responseFor(page, '/api/v1/training-sessions/' + lesson.source_id + '/complete', 'POST')
  await details.getByRole('button', { name: 'Zakończ jazdę' }).click()
  expect((await completion).status()).toBe(200)
  await details.getByRole('button', { name: 'Umów kolejną jazdę' }).click()

  const quick = page.getByRole('dialog', { name: 'Umów kolejną jazdę' })
  await expect(quick.getByLabel('Aktywny kurs')).toHaveValue(fixture.courseId)
  await quick.getByLabel('Od').fill(nextDate)
  await quick.getByLabel('Do').fill(nextDate)
  const before = (await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson').length
  const preview = responseFor(page, '/api/v1/calendar/driving-schedule-proposals/preview', 'POST')
  await quick.getByRole('button', { name: 'Pokaż najbliższe wolne terminy' }).click()
  expect((await preview).status()).toBe(200)
  await quick.getByRole('button', { name: /Otwórz edytor/ }).first().click()
  await expect(page.getByRole('dialog', { name: 'Dodaj wydarzenie' })).toBeVisible()
  expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(before)
  await page.getByRole('button', { name: 'Zamknij', exact: true }).last().click()
  expect((await getJson(page, '/api/v1/calendar/events')).filter(item => item.event_type === 'driving_lesson')).toHaveLength(before)
})


test('cancelled future lesson offers FIFO waitlist candidates and opens the existing editor without saving', async ({ page }) => {
  // The browser clock is fixed to the current OSK-local day, while the
  // cancelled lesson is scheduled for tomorrow so it remains future-dated
  // for the real server clock throughout the test.
  const oskToday = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date())
  const [year, month, day] = oskToday.split('-').map(Number)
  const tomorrowDate = new Date(Date.UTC(year, month - 1, day + 1, 12))
  const targetDay = [
    tomorrowDate.getUTCFullYear(),
    String(tomorrowDate.getUTCMonth() + 1).padStart(2, '0'),
    String(tomorrowDate.getUTCDate()).padStart(2, '0'),
  ].join('-')
  const fixture = await calendarFixture(page, 'calendar-cancelled-slot-waitlist', false, `${oskToday}T08:00:00Z`)
  fixture.day = targetDay
  const lesson = await createLesson(page, fixture, 'Jazda zwolniona dla kolejki', '10:00')
  await dashboardMutation(page, '/api/v1/training-sessions/' + lesson.source_id + '/cancel', {
    reason: 'Kursant odwołał jazdę',
  })
  const entry = await dashboardMutation(page, '/api/v1/calendar/waitlist', {
    student_id: fixture.studentId,
    consent_given: true,
    consent_evidence_type: 'signed_form',
    consent_evidence_reference: 'BROWSER-CANCELLED-WAITLIST-CONSENT',
    consent_text_version: 'waitlist-v1',
    consented_at: new Date().toISOString(),
    preferred_from: targetDay + 'T09:00:00+01:00',
    preferred_until: targetDay + 'T12:00:00+01:00',
  })
  await page.reload()
  const chip = page.locator('.calendar-chip').filter({ hasText: 'Jazda zwolniona dla kolejki' })
  await expect(chip).toBeVisible()
  await chip.click()
  const drawer = page.getByRole('dialog')
  await expect(drawer.getByTestId('training-session-status')).toContainText('Anulowana')
  const vacancy = drawer.getByTestId('cancelled-slot-waitlist')
  await expect(vacancy).toBeVisible()
  await expect(vacancy).toContainText('Kalendarzowa')
  const offerResponse = responseFor(page, '/api/v1/calendar/waitlist/cancelled-lessons/' + lesson.source_id + '/offers', 'POST')
  await vacancy.getByRole('button', { name: 'Przedstaw ofertę na 30 minut' }).click()
  const offerPayload = await (await offerResponse).json()
  const persistedOffer = offerPayload.offer
  expect(persistedOffer.status).toBe('offered')
  expect(persistedOffer.training_session_id).toBe(lesson.source_id)
  expect(new Date(persistedOffer.expires_at).getTime()).toBeGreaterThan(Date.now())
  const choose = vacancy.getByRole('button', { name: 'Wybierz i otwórz edytor' })
  await expect(choose).toBeVisible()
  await choose.click()
  const editor = page.getByRole('dialog')
  await expect(editor.getByLabel('Kursant (opcjonalnie)')).toHaveValue(fixture.studentId)
  await expect(editor.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(editor.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await expect(editor.getByLabel('Data rozpoczęcia *')).toHaveValue(targetDay)
  await expect(editor.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(editor.getByText('Sprawdź dane i konflikty w edytorze. Zapis nastąpi dopiero po ręcznym potwierdzeniu.')).toBeVisible()
  await expect(editor.getByRole('button', { name: 'Zapisz', exact: true })).toBeVisible()
  expect((await page.request.get('/api/v1/calendar/waitlist')).ok()).toBe(true)
  expect(entry.id).toBeTruthy()
  const accepted = await dashboardMutation(page, '/api/v1/calendar/waitlist/cancelled-lesson-offers/' + persistedOffer.id + '/accept', {})
  expect(accepted.offer.status).toBe('accepted')
  expect(accepted.training_session.status).toBe('planned')
  expect(accepted.training_session.course_enrollment_id).toBe(fixture.courseId)
})

test('weekly dispatch shows published vehicle availability in OSK time without exposing booking identity', async ({ page }) => {
  const browser = page.context().browser()
  if (!browser) throw new Error('Nie można utworzyć kontekstu przeglądarki dla testu strefy czasowej.')
  const timezoneContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Pacific/Auckland',
  })
  const timezonePage = await timezoneContext.newPage()
  try {
    const fixture = await calendarFixture(timezonePage, 'weekly-dispatch-vehicle-availability')
    const requests = []
    await timezonePage.route('**/api/v1/availability-slots?*', async route => {
      requests.push(route.request().url())
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify([
          {
            id: 'vehicle-available-slot',
            instructor_id: null,
            vehicle_id: fixture.vehicle.id,
            location_id: null,
            starts_at: '2026-09-15T07:00:00Z',
            ends_at: '2026-09-15T08:30:00Z',
            status: 'available',
          },
          {
            id: 'vehicle-booked-slot',
            instructor_id: null,
            vehicle_id: fixture.vehicle.id,
            location_id: null,
            starts_at: '2026-09-15T09:00:00Z',
            ends_at: '2026-09-15T10:00:00Z',
            status: 'booked',
            booked_student_id: 'private-student-id',
          },
        ]),
      })
    })

    const loaded = responseFor(timezonePage, '/api/v1/availability-slots')
    await timezonePage.getByTestId('calendar-weekly-dispatch-view-button').click()
    expect((await loaded).status()).toBe(200)
    const board = timezonePage.getByTestId('calendar-weekly-dispatch')
    const vehicleGroup = board.locator('#weekly-vehicles-group')
    const resource = vehicleGroup.locator('.weekly-dispatch-resource').filter({ hasText: fixture.vehicle.registration_number }).first()
    const tuesday = resource.locator('[data-testid="weekly-dispatch-vehicle-day"][data-date="2026-09-15"]')
    await expect(tuesday.getByTestId('weekly-dispatch-vehicle-availability')).toHaveText('Opublikowane okno · 09:00–10:30')
    await expect(tuesday).not.toContainText('11:00–12:00')
    await expect(board).not.toContainText('private-student-id')
    await expect(vehicleGroup).toContainText('nie gwarancją braku konfliktu')
    expect(requests).toHaveLength(1)

    await timezonePage.setViewportSize({ width: 390, height: 844 })
    await board.getByTestId('weekly-dispatch-vehicles-switch').click()
    await expect(vehicleGroup).toBeVisible()
    await expect(tuesday.getByTestId('weekly-dispatch-vehicle-availability')).toBeVisible()
  } finally {
    await timezoneContext.close()
  }
})

test('weekly dispatch drops a planned lesson onto a concrete vehicle availability window without saving until confirmed', async ({ page }) => {
  const browser = page.context().browser()
  if (!browser) throw new Error('Nie można utworzyć kontekstu przeglądarki dla testu strefy czasowej.')
  const timezoneContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Pacific/Auckland',
  })
  const timezonePage = await timezoneContext.newPage()
  try {
    const fixture = await calendarFixture(timezonePage, 'weekly-dispatch-vehicle-window-drop')
    const first = await createLesson(timezonePage, fixture, 'Jazda do okna dostępności', '10:00')
    const second = await createLesson(timezonePage, fixture, 'Jazda do krótkiego okna', '14:00')
    const providerCalls = watchProviderCalls(timezonePage)
    await timezonePage.route('**/api/v1/availability-slots?*', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'weekly-vehicle-long-window',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T07:00:00Z',
          ends_at: '2026-09-15T08:30:00Z',
          status: 'available',
        },
        {
          id: 'weekly-vehicle-short-window',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T10:00:00Z',
          ends_at: '2026-09-15T10:30:00Z',
          status: 'available',
        },
      ]),
    }))

    const loaded = responseFor(timezonePage, '/api/v1/availability-slots')
    await timezonePage.getByTestId('calendar-weekly-dispatch-view-button').click()
    expect((await loaded).status()).toBe(200)
    const board = timezonePage.getByTestId('calendar-weekly-dispatch')
    const vehicleGroup = board.locator('#weekly-vehicles-group')
    const resource = vehicleGroup.locator('.weekly-dispatch-resource').filter({ hasText: fixture.vehicle.registration_number }).first()
    const tuesday = resource.locator('[data-testid="weekly-dispatch-vehicle-day"][data-date="2026-09-15"]')
    const slots = tuesday.getByTestId('weekly-dispatch-vehicle-availability')
    await expect(slots).toHaveCount(2)
    await expect(slots.nth(0)).toHaveAttribute('aria-label', /Opublikowane okno pojazdu.*09:00–10:30/)
    await expect(slots.nth(1)).toHaveAttribute('aria-label', /Opublikowane okno pojazdu.*12:00–12:30/)

    // The lesson starts on the fixture instructor's lane; the target lane
    // belongs to the separately-created instructor. Locate the source across
    // the board, then drop it onto the target instructor's published window.
    const firstSource = board.locator('#weekly-instructors-group .weekly-dispatch-resource[data-resource-id="' + fixture.instructor.id + '"] .weekly-dispatch-lesson').filter({ hasText: first.name })
    const dragLifecycle = await dragLessonToTarget(firstSource, slots.nth(0))
    const instructorDrop = dragLifecycle.find(event => event.type === 'drop')
    expect(instructorDrop?.target).toContain('weekly-dispatch-availability-drop-target')
    const editor = timezonePage.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
    await expect(editor).toBeVisible()
    await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T09:00')
    await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-15T10:00')
    await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
    await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
    const writesBeforeConfirm = []
    const observeWrites = request => {
      if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/')) writesBeforeConfirm.push(request)
    }
    timezonePage.on('request', observeWrites)
    expect(writesBeforeConfirm).toHaveLength(0)
    const update = responseFor(timezonePage, '/api/v1/training-sessions/' + first.id, 'PATCH')
    await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
    const response = await update
    expect(response.status()).toBe(200)
    expect(response.request().headers()['if-match']).toBe('"v1"')
    expect(response.headers()['etag']).toBe('"v2"')
    expect(await response.json()).toMatchObject({
      id: first.id,
      version: 2,
      status: 'planned',
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
    })
    expect(writesBeforeConfirm).toHaveLength(1)
    timezonePage.off('request', observeWrites)
    await editor.getByLabel('Zamknij').click()
    await expect(editor).toHaveCount(0)

    const secondSource = tuesday.locator('.weekly-dispatch-lesson').filter({ hasText: second.name })
    await dragLessonToTarget(secondSource, slots.nth(1))
    await expect(editor).toHaveCount(0)
    expect(writesBeforeConfirm).toHaveLength(1)
    expect(providerCalls).toEqual([])
  } finally {
    await timezoneContext.close()
  }
})

test('weekly dispatch exposes vehicle availability errors and retries the existing read', async ({ page }) => {
  await calendarFixture(page, 'weekly-dispatch-vehicle-availability-retry')
  let attempts = 0
  await page.route('**/api/v1/availability-slots?*', async route => {
    attempts += 1
    if (attempts === 1) {
      await route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'Unavailable' }) })
      return
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([]) })
  })

  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const vehicleGroup = page.getByTestId('calendar-weekly-dispatch').locator('#weekly-vehicles-group')
  await expect(vehicleGroup.getByRole('alert')).toContainText('Nie udało się pobrać opublikowanych okien dostępności pojazdów.')
  const retried = responseFor(page, '/api/v1/availability-slots')
  await vehicleGroup.getByRole('button', { name: 'Ponów' }).click()
  expect((await retried).status()).toBe(200)
  await expect(vehicleGroup.getByTestId('weekly-dispatch-vehicle-availability-empty')).toHaveText('Brak opublikowanych okien dostępności pojazdów w tym tygodniu.')
  expect(attempts).toBe(2)
})

test('weekly dispatch shows instructor working hours and absences with links to their existing editors', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-instructor-availability')
  await page.route('**/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', route => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ intervals: [{ day: 2, start: '09:00', end: '12:00' }] }),
  }))
  await page.route('**/api/v1/instructors/' + fixture.instructor.id + '/absences', route => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ intervals: [{ starts_at: '2026-09-15T08:00:00Z', ends_at: '2026-09-15T09:00:00Z' }] }),
  }))

  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const resource = page.locator('.weekly-dispatch-resource').filter({ hasText: 'Jan Instruktor' }).first()
  const overlay = resource.getByTestId('instructor-availability-overlay')
  await expect(overlay).toBeVisible()
  const tuesday = overlay.locator('[data-overlay-day="2026-09-15"]')
  await expect(tuesday).toContainText('09:00–12:00')
  await expect(tuesday).toContainText('Nieobecny 10:00–11:00')
  await expect(overlay).toContainText('Europe/Warsaw')

  await overlay.getByRole('button', { name: 'Edytuj grafik' }).click()
  const editor = page.getByTestId('weekly-template-editor')
  await expect(editor).toBeVisible()
  await expect(editor.getByLabel('Instruktor grafiku')).toHaveValue(fixture.instructor.id)
})

test('office previews and copies an instructor week with an explicit skip for a conflicting lesson', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-instructor-week')
  const sourceTuesday = await createLesson(page, { ...fixture, day: '2026-09-15' }, 'Tydzień źródłowy — wtorek', '10:00')
  const sourceThursday = await createLesson(page, { ...fixture, day: '2026-09-17' }, 'Tydzień źródłowy — czwartek', '12:00')
  await createLesson(page, { ...fixture, day: '2026-09-22' }, 'Zajęty termin docelowy', '10:00')

  await page.getByTestId('open-calendar-instructor-week-copy').click()
  const panel = page.getByTestId('calendar-instructor-week-copy')
  await expect(panel.getByLabel('Poniedziałek tygodnia źródłowego')).toHaveValue('2026-09-14')
  await panel.getByLabel('Instruktor').selectOption(fixture.instructor.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz tydzień' }).click()
  const sourceResponse = await loaded
  expect(sourceResponse.status()).toBe(200)
  const sourceUrl = new URL(sourceResponse.url())
  expect(sourceUrl.searchParams.get('from')).toBe('2026-09-13T22:00:00.000Z')
  expect(sourceUrl.searchParams.get('to')).toBe('2026-09-20T22:00:00.000Z')
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')
  await expect(panel).toContainText('Cel: 2026-09-21 – 2026-09-27')

  let bulkWrites = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały tydzień' }).click()
  await expect(panel).toContainText('Podgląd tygodnia przed zapisem')
  await expect(panel).toContainText('Kursant: Maria Kalendarzowa')
  await expect(panel).toContainText('Pojazd:')
  await expect(panel).toContainText('Konflikt/blokada:')
  await expect(panel.getByRole('button', { name: /Zapisz 1 jazd/ })).toBeDisabled()
  expect(bulkWrites).toBe(0)

  const skip = panel.getByLabel('Pomiń tę konfliktową jazdę')
  await expect(skip).toHaveCount(1)
  await skip.check()
  const save = panel.getByRole('button', { name: 'Zapisz 1 jazd do następnego tygodnia' })
  await expect(save).toBeEnabled()
  await save.click()
  await expect(panel).toContainText('Zapisano 1 jazd. Pominięto jawnie: 1.')
  expect(bulkWrites).toBe(1)

  const targetWeek = await getJson(page, '/api/v1/calendar/events?from=2026-09-20T22:00:00.000Z&to=2026-09-27T22:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetWeek.filter(item => item.name === 'Tydzień źródłowy — czwartek')
  expect(copied).toHaveLength(1)
  expect(copied[0].course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
  expect(copied[0].instructor_id).toBe(fixture.instructor.id)
  expect(copied[0].vehicle_id).toBe(fixture.vehicle.id)
  expect(copied[0].status).toBe('planned')
  expect(copied[0].version).toBe(1)
  expect(targetWeek.filter(item => item.name === 'Tydzień źródłowy — wtorek')).toHaveLength(0)
  expect(targetWeek.filter(item => item.name === 'Zajęty termin docelowy')).toHaveLength(1)
  expect(sourceTuesday.course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
})


test('office previews and copies a vehicle week with an explicit skip for a conflicting lesson', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-vehicle-week')
  const sourceTuesday = await createLesson(page, { ...fixture, day: '2026-09-15' }, 'Tydzień pojazdu — wtorek', '10:00')
  const sourceThursday = await createLesson(page, { ...fixture, day: '2026-09-17' }, 'Tydzień pojazdu — czwartek', '12:00')
  await createLesson(page, { ...fixture, day: '2026-09-22' }, 'Zajęty termin docelowy', '10:00')

  await page.getByTestId('open-calendar-vehicle-week-copy').click()
  const panel = page.getByTestId('calendar-vehicle-week-copy')
  await expect(panel.getByLabel('Poniedziałek tygodnia źródłowego')).toHaveValue('2026-09-14')
  await panel.getByLabel('Pojazd').selectOption(fixture.vehicle.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz tydzień' }).click()
  const sourceResponse = await loaded
  expect(sourceResponse.status()).toBe(200)
  const sourceUrl = new URL(sourceResponse.url())
  expect(sourceUrl.searchParams.get('from')).toBe('2026-09-13T22:00:00.000Z')
  expect(sourceUrl.searchParams.get('to')).toBe('2026-09-20T22:00:00.000Z')
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')
  await expect(panel).toContainText('Cel: 2026-09-21 – 2026-09-27')

  let bulkWrites = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały tydzień' }).click()
  await expect(panel).toContainText('Podgląd tygodnia przed zapisem')
  await expect(panel).toContainText('Kursant: Maria Kalendarzowa')
  await expect(panel).toContainText('Instruktor:')
  await expect(panel).toContainText('Konflikt/blokada:')
  await expect(panel.getByRole('button', { name: /Zapisz 1 jazd/ })).toBeDisabled()
  expect(bulkWrites).toBe(0)

  const skip = panel.getByLabel('Pomiń tę konfliktową jazdę')
  await expect(skip).toHaveCount(1)
  await skip.check()
  const save = panel.getByRole('button', { name: 'Zapisz 1 jazd do następnego tygodnia' })
  await expect(save).toBeEnabled()
  await save.click()
  await expect(panel).toContainText('Zapisano 1 jazd. Pominięto jawnie: 1.')
  expect(bulkWrites).toBe(1)

  const targetWeek = await getJson(page, '/api/v1/calendar/events?from=2026-09-20T22:00:00.000Z&to=2026-09-27T22:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetWeek.filter(item => item.name === 'Tydzień pojazdu — czwartek')
  expect(copied).toHaveLength(1)
  expect(copied[0].course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
  expect(copied[0].instructor_id).toBe(fixture.instructor.id)
  expect(copied[0].vehicle_id).toBe(fixture.vehicle.id)
  expect(copied[0].status).toBe('planned')
  expect(copied[0].version).toBe(1)
  expect(targetWeek.filter(item => item.name === 'Tydzień pojazdu — wtorek')).toHaveLength(0)
  expect(targetWeek.filter(item => item.name === 'Zajęty termin docelowy')).toHaveLength(1)
  expect(sourceTuesday.course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
})

test('office previews and copies a complete OSK week with an explicit skip for a conflicting lesson', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-whole-osk-week')
  const sourceTuesday = await createLesson(page, { ...fixture, day: '2026-09-15' }, 'Cały OSK — wtorek', '10:00')
  const sourceThursday = await createLesson(page, { ...fixture, day: '2026-09-17' }, 'Cały OSK — czwartek', '12:00')
  await createLesson(page, { ...fixture, day: '2026-09-22' }, 'Zajęty termin docelowy', '10:00')

  await page.getByTestId('open-calendar-weekly-dispatch-copy').click()
  const panel = page.getByTestId('calendar-weekly-dispatch-copy')
  await expect(panel.getByLabel('Poniedziałek tygodnia źródłowego')).toHaveValue('2026-09-14')
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz tydzień' }).click()
  const sourceResponse = await loaded
  expect(sourceResponse.status()).toBe(200)
  const sourceUrl = new URL(sourceResponse.url())
  expect(sourceUrl.searchParams.has('staff_id')).toBe(false)
  expect(sourceUrl.searchParams.has('vehicle_id')).toBe(false)
  expect(sourceUrl.searchParams.get('from')).toBe('2026-09-13T22:00:00.000Z')
  expect(sourceUrl.searchParams.get('to')).toBe('2026-09-20T22:00:00.000Z')
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')
  await expect(panel).toContainText('Cel: 2026-09-21 – 2026-09-27')

  let bulkWrites = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały tydzień' }).click()
  await expect(panel).toContainText('Podgląd tygodnia przed zapisem')
  await expect(panel).toContainText('Kursant: Maria Kalendarzowa')
  await expect(panel).toContainText('Instruktor:')
  await expect(panel).toContainText('Pojazd:')
  await expect(panel).toContainText('Konflikt/blokada:')
  await expect(panel.getByRole('button', { name: /Zapisz 1 jazd/ })).toBeDisabled()
  expect(bulkWrites).toBe(0)

  const skip = panel.getByLabel('Pomiń tę konfliktową jazdę')
  await expect(skip).toHaveCount(1)
  await skip.check()
  const save = panel.getByRole('button', { name: 'Zapisz 1 jazd do następnego tygodnia' })
  await expect(save).toBeEnabled()
  await save.click()
  await expect(panel).toContainText('Zapisano 1 jazd. Pominięto jawnie: 1.')
  expect(bulkWrites).toBe(1)

  const targetWeek = await getJson(page, '/api/v1/calendar/events?from=2026-09-20T22:00:00.000Z&to=2026-09-27T22:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetWeek.filter(item => item.name === 'Cały OSK — czwartek')
  expect(copied).toHaveLength(1)
  expect(copied[0].course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
  expect(copied[0].instructor_id).toBe(fixture.instructor.id)
  expect(copied[0].vehicle_id).toBe(fixture.vehicle.id)
  expect(copied[0].status).toBe('planned')
  expect(copied[0].version).toBe(1)
  expect(targetWeek.filter(item => item.name === 'Cały OSK — wtorek')).toHaveLength(0)
  expect(targetWeek.filter(item => item.name === 'Zajęty termin docelowy')).toHaveLength(1)
  expect(sourceTuesday.course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
})

test('office previews and copies an instructor month with an explicit skip for a conflicting lesson', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-instructor-month')
  const sourceTuesday = await createLesson(page, { ...fixture, day: '2026-09-15' }, 'Miesiąc instruktora — wtorek', '10:00')
  const sourceThursday = await createLesson(page, { ...fixture, day: '2026-09-17' }, 'Miesiąc instruktora — czwartek', '12:00')
  const occupiedLesson = await createLesson(page, { ...fixture, day: '2026-10-15' }, 'Zajęty termin docelowy', '10:00', fixture.studentId, false)
  const occupiedDay = await getJson(page, '/api/v1/calendar/events?from=2026-10-14T22:00:00.000Z&to=2026-10-15T22:00:00.000Z&event_type[]=driving_lesson')
  expect(occupiedDay.some(item => item.source_id === occupiedLesson.source_id)).toBe(true)

  await page.getByTestId('open-calendar-instructor-month-copy').click()
  const panel = page.getByTestId('calendar-instructor-month-copy')
  await expect(panel.getByLabel('Miesiąc źródłowy')).toHaveValue('2026-09')
  await panel.getByLabel('Instruktor').selectOption(fixture.instructor.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz miesiąc' }).click()
  const sourceResponse = await loaded
  expect(sourceResponse.status()).toBe(200)
  const sourceUrl = new URL(sourceResponse.url())
  expect(sourceUrl.searchParams.get('from')).toBe('2026-08-31T22:00:00.000Z')
  expect(sourceUrl.searchParams.get('to')).toBe('2026-09-30T22:00:00.000Z')
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')
  await expect(panel).toContainText('Cel: 2026-10-01 – 2026-10-31')

  let bulkWrites = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały miesiąc' }).click()
  await expect(panel).toContainText('Podgląd miesiąca przed zapisem')
  await expect(panel).toContainText('Kursant: Maria Kalendarzowa')
  await expect(panel).toContainText('Instruktor:')
  await expect(panel).toContainText('Konflikt/blokada:')
  await expect(panel.getByRole('button', { name: /Zapisz 1 jazd/ })).toBeDisabled()
  expect(bulkWrites).toBe(0)

  const skip = panel.getByLabel('Pomiń tę konfliktową jazdę')
  await expect(skip).toHaveCount(1)
  await skip.check()
  const save = panel.getByRole('button', { name: 'Zapisz 1 jazd do następnego miesiąca' })
  await expect(save).toBeEnabled()
  await save.click()
  await expect(panel).toContainText('Zapisano 1 jazd. Pominięto jawnie: 1.')
  expect(bulkWrites).toBe(1)

  const targetWeek = await getJson(page, '/api/v1/calendar/events?from=2026-09-30T22:00:00.000Z&to=2026-10-31T23:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetWeek.filter(item => item.name === 'Miesiąc instruktora — czwartek')
  expect(copied).toHaveLength(1)
  expect(copied[0].course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
  expect(copied[0].instructor_id).toBe(fixture.instructor.id)
  expect(copied[0].vehicle_id).toBe(fixture.vehicle.id)
  expect(copied[0].status).toBe('planned')
  expect(copied[0].version).toBe(1)
  expect(targetWeek.filter(item => item.name === 'Miesiąc instruktora — wtorek')).toHaveLength(0)
  expect(targetWeek.filter(item => item.name === 'Zajęty termin docelowy')).toHaveLength(1)
  expect(sourceTuesday.course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
})


test('office previews and copies a vehicle month with an explicit skip for a conflicting lesson', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-vehicle-month')
  const sourceTuesday = await createLesson(page, { ...fixture, day: '2026-09-15' }, 'Miesiąc pojazdu — wtorek', '10:00')
  const sourceThursday = await createLesson(page, { ...fixture, day: '2026-09-17' }, 'Miesiąc pojazdu — czwartek', '12:00')
  const occupiedLesson = await createLesson(page, { ...fixture, day: '2026-10-15' }, 'Zajęty termin docelowy', '10:00', fixture.studentId, false)
  const occupiedDay = await getJson(page, '/api/v1/calendar/events?from=2026-10-14T22:00:00.000Z&to=2026-10-15T22:00:00.000Z&event_type[]=driving_lesson')
  expect(occupiedDay.some(item => item.source_id === occupiedLesson.source_id)).toBe(true)

  await page.getByTestId('open-calendar-vehicle-month-copy').click()
  const panel = page.getByTestId('calendar-vehicle-month-copy')
  await expect(panel.getByLabel('Miesiąc źródłowy')).toHaveValue('2026-09')
  await panel.getByLabel('Pojazd').selectOption(fixture.vehicle.id)
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await panel.getByRole('button', { name: 'Pobierz miesiąc' }).click()
  const sourceResponse = await loaded
  expect(sourceResponse.status()).toBe(200)
  const sourceUrl = new URL(sourceResponse.url())
  expect(sourceUrl.searchParams.get('from')).toBe('2026-08-31T22:00:00.000Z')
  expect(sourceUrl.searchParams.get('to')).toBe('2026-09-30T22:00:00.000Z')
  await expect(panel).toContainText('Znaleziono 2 zaplanowanych jazd')
  await expect(panel).toContainText('Cel: 2026-10-01 – 2026-10-31')

  let bulkWrites = 0
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały miesiąc' }).click()
  await expect(panel).toContainText('Podgląd miesiąca przed zapisem')
  await expect(panel).toContainText('Kursant: Maria Kalendarzowa')
  await expect(panel).toContainText('Instruktor:')
  await expect(panel).toContainText('Konflikt/blokada:')
  await expect(panel.getByRole('button', { name: /Zapisz 1 jazd/ })).toBeDisabled()
  expect(bulkWrites).toBe(0)

  const skip = panel.getByLabel('Pomiń tę konfliktową jazdę')
  await expect(skip).toHaveCount(1)
  await skip.check()
  const save = panel.getByRole('button', { name: 'Zapisz 1 jazd do następnego miesiąca' })
  await expect(save).toBeEnabled()
  await save.click()
  await expect(panel).toContainText('Zapisano 1 jazd. Pominięto jawnie: 1.')
  expect(bulkWrites).toBe(1)

  const targetWeek = await getJson(page, '/api/v1/calendar/events?from=2026-09-30T22:00:00.000Z&to=2026-10-31T23:00:00.000Z&event_type[]=driving_lesson')
  const copied = targetWeek.filter(item => item.name === 'Miesiąc pojazdu — czwartek')
  expect(copied).toHaveLength(1)
  expect(copied[0].course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
  expect(copied[0].instructor_id).toBe(fixture.instructor.id)
  expect(copied[0].vehicle_id).toBe(fixture.vehicle.id)
  expect(copied[0].status).toBe('planned')
  expect(copied[0].version).toBe(1)
  expect(targetWeek.filter(item => item.name === 'Miesiąc pojazdu — wtorek')).toHaveLength(0)
  expect(targetWeek.filter(item => item.name === 'Zajęty termin docelowy')).toHaveLength(1)
  expect(sourceTuesday.course_enrollment_id).toBe(sourceThursday.course_enrollment_id)
})



test('vehicle month copy blocks a source day that does not exist in the target month', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-copy-vehicle-month-invalid-day', false, '2026-03-15T08:00:00+01:00')
  await createLesson(page, { ...fixture, day: '2026-03-31' }, 'Miesiąc pojazdu — ostatni dzień', '10:00')

  await page.getByTestId('open-calendar-vehicle-month-copy').click()
  const panel = page.getByTestId('calendar-vehicle-month-copy')
  await panel.getByLabel('Miesiąc źródłowy').fill('2026-03')
  await panel.getByLabel('Pojazd').selectOption(fixture.vehicle.id)
  await panel.getByRole('button', { name: 'Pobierz miesiąc' }).click()
  await expect(panel).toContainText('Znaleziono 1 zaplanowanych jazd')

  let preflightWrites = 0
  let bulkWrites = 0
  page.on('request', request => {
    const pathname = new URL(request.url()).pathname
    if (request.method() === 'POST' && pathname === '/api/v1/calendar/driving-lessons/preflight') preflightWrites++
    if (request.method() === 'POST' && pathname === '/api/v1/calendar/driving-lessons/bulk-copy') bulkWrites++
  })
  await panel.getByRole('button', { name: 'Sprawdź cały miesiąc' }).click()
  await expect(panel.getByRole('alert')).toContainText('Dzień jazdy nie występuje w miesiącu docelowym')
  expect(preflightWrites).toBe(0)
  expect(bulkWrites).toBe(0)
})


test('office atomically cancels selected planned driving lessons with one audited reason', async ({ page }) => {
  const fixture = await calendarFixture(page, 'bulk-driving-lesson-cancel')
  const first = await createLesson(page, fixture, 'Jazda do zbiorczego anulowania A', '10:00')
  const second = await createLesson(page, fixture, 'Jazda do zbiorczego anulowania B', '12:00')

  await page.getByTestId('open-bulk-cancel').click()
  const panel = page.getByTestId('bulk-driving-lesson-cancel')
  await panel.getByRole('checkbox').nth(0).check()
  await panel.getByRole('checkbox').nth(1).check()
  await panel.getByTestId('bulk-cancel-reason').fill('Zmiana organizacyjna — odwołanie dnia')
  let confirmation = ''
  page.once('dialog', async dialog => {
    confirmation = dialog.message()
    await dialog.accept()
  })

  const pending = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-cancel', 'POST')
  await panel.getByTestId('confirm-bulk-cancel').click()
  const response = await pending
  expect(response.status()).toBe(200)
  expect(confirmation).toContain('Anulować 2 zaplanowane jazdy?')
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const body = await response.json()
  expect(body.count).toBe(2)
  expect(body.cancelled.map(item => item.id)).toEqual([first.source_id, second.source_id])

  await expect(panel).toHaveCount(0)
  await expect(page.getByText('Anulowano 2 jazdy. Zasoby zostały zwolnione, a historia zaktualizowana.', { exact: true })).toBeVisible()
  const events = await getJson(page, '/api/v1/calendar/events?event_type[]=driving_lesson')
  for (const id of [first.source_id, second.source_id]) {
    expect(events.find(item => item.source_id === id).status).toBe('cancelled')
  }
  expect(events.filter(item => [first.source_id, second.source_id].includes(item.source_id))).toHaveLength(2)
})


test('office can open, edit, complete and cancel a manual calendar event from its calendar entry', async ({ page }) => {
  const fixture = await calendarFixture(page, 'general-event-lifecycle-ui')

  async function createGeneralEvent(name, time) {
    await page.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
    const editor = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
    await editor.getByLabel('Rodzaj wydarzenia *').selectOption('general_event')
    await editor.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill(name)
    await editor.getByLabel('Data rozpoczęcia *').fill(fixture.day)
    await editor.getByLabel('Godzina *').fill(time)
    await editor.getByPlaceholder('01:00', { exact: true }).fill('01:00')
    const { data } = await submitResource(page, '/api/v1/calendar/events')
    return data
  }

  const editable = await createGeneralEvent('Odprawa biura', '14:00')
  const detailRead = responseFor(page, '/api/v1/calendar/events/' + editable.id)
  await page.locator('.calendar-chip').filter({ hasText: editable.name }).click()
  expect((await detailRead).status()).toBe(200)
  const detail = page.getByTestId('calendar-general-event-detail')
  await expect(detail).toContainText('Odprawa biura')
  await expect(detail).toContainText('Zaplanowane')
  await expect(detail).toContainText('Wersja')

  await detail.getByRole('button', { name: 'Edytuj' }).click()
  const editor = page.getByRole('dialog', { name: 'Edytuj wydarzenie' })
  await editor.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Odprawa biura — zmieniona')
  await editor.getByLabel('Godzina *').fill('15:00')
  const update = responseFor(page, '/api/v1/calendar/events/' + editable.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmiany' }).click()
  const updated = await update
  expect(updated.status()).toBe(200)
  expect(updated.request().headers()['if-match']).toBe('"v1"')
  expect((await updated.json()).version).toBe(2)
  await expect(editor).toHaveCount(0)

  const refreshedDetail = responseFor(page, '/api/v1/calendar/events/' + editable.id)
  await page.locator('.calendar-chip').filter({ hasText: 'Odprawa biura — zmieniona' }).click()
  expect((await refreshedDetail).status()).toBe(200)
  const updatedDrawer = page.getByTestId('calendar-general-event-detail')
  await expect(updatedDrawer).toContainText('Odprawa biura — zmieniona')
  page.once('dialog', dialog => dialog.accept())
  const complete = responseFor(page, '/api/v1/calendar/events/' + editable.id + '/complete', 'POST')
  await updatedDrawer.getByRole('button', { name: 'Oznacz jako zakończone' }).click()
  const completed = await complete
  expect(completed.status()).toBe(200)
  expect(completed.request().headers()['if-match']).toBe('"v2"')
  expect(completed.request().headers()['idempotency-key']).toBeTruthy()
  await expect(updatedDrawer).toContainText('Zakończone')

  await updatedDrawer.getByRole('button', { name: 'Zamknij' }).click()
  const cancellable = await createGeneralEvent('Spotkanie odwołane', '17:00')
  await page.locator('.calendar-chip').filter({ hasText: cancellable.name }).click()
  const cancelDrawer = page.getByTestId('calendar-general-event-detail')
  await expect(cancelDrawer).toContainText('Spotkanie odwołane')
  const dialogs = []
  page.on('dialog', async dialog => {
    dialogs.push(dialog.type())
    if (dialog.type() === 'prompt') await dialog.accept('Zmiana planu biura')
    else await dialog.accept()
  })
  const cancel = responseFor(page, '/api/v1/calendar/events/' + cancellable.id + '/cancel', 'POST')
  await cancelDrawer.getByRole('button', { name: 'Odwołaj wydarzenie' }).click()
  const cancelled = await cancel
  expect(cancelled.status()).toBe(200)
  expect(cancelled.request().headers()['if-match']).toBe('"v1"')
  expect(cancelled.request().headers()['idempotency-key']).toBeTruthy()
  expect((await cancelled.json()).status).toBe('cancelled')
  expect(dialogs).toEqual(['prompt', 'confirm'])
  await expect(cancelDrawer).toContainText('Odwołane')
})


test('calendar bulk reschedule panel closes on Escape and restores its trigger', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-bulk-reschedule-escape')
  await createLesson(page, fixture, 'Pierwsza jazda do przeplanowania', '10:00')
  await createLesson(page, fixture, 'Druga jazda do przeplanowania', '12:00')
  await page.goto('/kalendarz')

  const trigger = page.getByTestId('open-bulk-reschedule')
  await expect(trigger).toBeEnabled()
  await trigger.focus()
  await trigger.click()

  const dialog = page.getByTestId('bulk-driving-lesson-reschedule')
  await expect(dialog).toBeVisible()
  await expect(dialog.locator('input[type="number"]')).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(trigger).toBeFocused()
})

test('calendar bulk resource and copy panels close on Escape and restore their triggers', async ({ page }) => {
  const fixture = await calendarFixture(page, 'calendar-workspace-panels-escape-focus')
  await createLesson(page, fixture, 'Pierwsza jazda do operacji zbiorczych', '10:00')
  await createLesson(page, fixture, 'Druga jazda do operacji zbiorczych', '12:00')
  await page.goto('/kalendarz')

  const panels = [
    ['open-bulk-reschedule', 'bulk-driving-lesson-reschedule'],
    ['open-bulk-resource-reassign', 'bulk-resource-reassign'],
    ['open-bulk-cancel', 'bulk-driving-lesson-cancel'],
    ['open-calendar-day-copy', 'calendar-day-copy'],
    ['open-calendar-instructor-month-copy', 'calendar-instructor-month-copy'],
    ['open-calendar-vehicle-month-copy', 'calendar-vehicle-month-copy'],
    ['open-calendar-instructor-week-copy', 'calendar-instructor-week-copy'],
    ['open-calendar-vehicle-week-copy', 'calendar-vehicle-week-copy'],
    ['open-calendar-vehicle-day-copy', 'calendar-vehicle-day-copy'],
    ['open-calendar-weekly-dispatch-copy', 'calendar-weekly-dispatch-copy'],
  ]

  for (const [triggerId, panelId] of panels) {
    const trigger = page.getByTestId(triggerId)
    const panel = page.getByTestId(panelId)
    await expect(trigger).toBeEnabled()
    await trigger.focus()
    await trigger.click()
    await expect(panel).toBeVisible()
    const firstField = panel.locator('input:not([disabled]), select:not([disabled]), textarea:not([disabled])').first()
    await expect(firstField).toBeFocused()

    const controls = panel.locator('button:not(:disabled):visible, input:not(:disabled):visible, select:not(:disabled):visible, textarea:not(:disabled):visible, a[href]:visible, [tabindex]:not([tabindex="-1"]):visible')
    const firstControl = controls.first()
    const lastControl = controls.last()
    expect(await controls.count()).toBeGreaterThan(1)
    // The close button is part of the focus order, not skipped by the trap.
    await expect(panel.getByRole('button', { name: 'Zamknij' })).toBeVisible()
    await firstControl.focus()
    await page.keyboard.press('Shift+Tab')
    await expect(lastControl).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(firstControl).toBeFocused()

    // A modal must reclaim focus even if it is programmatically moved outside
    // the calendar workspace; the document-level capture handler owns this.
    if (triggerId === 'open-bulk-resource-reassign') {
      await page.locator('.calendar-workspace').focus()
      await page.keyboard.press('Tab')
      await expect(firstControl).toBeFocused()
    }

    await firstField.focus()
    await page.keyboard.press('Escape')
    await expect(panel).toHaveCount(0)
    await expect(trigger).toBeFocused()
  }
})


test('weekly dispatch bulk assignment preflights every selected lesson before one atomic save', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-bulk-assignment')
  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Tygodniowa jazda bez pojazdu A',
    starts_at: '2026-09-15T08:00:00Z',
    ends_at: '2026-09-15T09:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Tygodniowa jazda bez pojazdu B',
    starts_at: '2026-09-16T10:00:00Z',
    ends_at: '2026-09-16T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  await board.getByTestId('weekly-dispatch-open-bulk-assignment').click()
  const bulk = board.getByTestId('weekly-dispatch-bulk-assignment')
  const firstCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + first.id + '"]')
  const secondCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + second.id + '"]')
  await firstCard.getByRole('checkbox').check()
  await secondCard.getByRole('checkbox').check()
  await firstCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await secondCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await expect(firstCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(secondCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeEnabled()
  page.on('dialog', dialog => dialog.accept())
  const assignment = responseFor(page, '/api/v1/calendar/driving-lessons/bulk-assign', 'POST')
  await bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' }).click()
  const response = await assignment
  expect(response.status()).toBe(200)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  expect(await response.json()).toMatchObject({ count: 2 })
  await expect(bulk.getByRole('status')).toContainText('Przydzielono zasoby do 2 jazd')
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + first.id)).toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + second.id)).toMatchObject({ version: 2, vehicle_id: fixture.vehicle.id })
  expect(providerCalls).toEqual([])
})

test('weekly dispatch bulk assignment keeps the whole batch blocked when one lesson conflicts', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'weekly-dispatch-bulk-assignment-conflict', true)
  const first = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Tygodniowa jazda z konfliktem',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const conflictLocation = await createLocation(page, 'Filia kolizyjna tygodnia')
  const otherInstructor = await createInstructor(page, conflictLocation, 'weekly-bulk-conflict-instructor')
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.other.courseId,
    name: 'Zajęty pojazd tygodnia',
    starts_at: '2026-09-15T10:00:00Z',
    ends_at: '2026-09-15T11:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: conflictLocation.id,
  })
  const second = await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Tygodniowa jazda bez konfliktu',
    starts_at: '2026-09-16T12:00:00Z',
    ends_at: '2026-09-16T13:00:00Z',
    instructor_id: fixture.instructor.id,
    location_id: fixture.location.id,
  })
  const loaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await loaded).status()).toBe(200)
  await page.getByTestId('calendar-weekly-dispatch-view-button').click()
  const board = page.getByTestId('calendar-weekly-dispatch')
  await board.getByTestId('weekly-dispatch-open-bulk-assignment').click()
  const bulk = board.getByTestId('weekly-dispatch-bulk-assignment')
  const firstCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + first.id + '"]')
  const secondCard = bulk.locator('[data-testid="unassigned-lesson-card"][data-lesson-id="' + second.id + '"]')
  await firstCard.getByRole('checkbox').check()
  await secondCard.getByRole('checkbox').check()
  await firstCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await secondCard.getByLabel('Przydziel pojazd').selectOption(fixture.vehicle.id)
  await expect(firstCard.locator('[data-preview-state="conflict"]')).toBeVisible()
  await expect(secondCard.locator('[data-preview-state="available"]')).toBeVisible()
  await expect(bulk.getByRole('button', { name: 'Zapisz przydziały (2/20)' })).toBeDisabled()
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + first.id)).toMatchObject({ version: 1, vehicle_id: null })
  expect(await getJson(page, '/api/v1/calendar/driving-lessons/' + second.id)).toMatchObject({ version: 1, vehicle_id: null })
  expect(providerCalls).toEqual([])
})


test('mobile day quick-create pairs the selected resource with a free counterpart resource', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'mobile-day-paired-quick-create', true, '2026-09-15T08:00:00+02:00')
  const otherInstructor = await createInstructor(page, fixture.location, 'mobile-paired-other-instructor')
  const otherStudent = await createStudentCourse(page, otherInstructor, 'Mobilny')

  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Instruktor zajęty o ósmej',
    starts_at: '2026-09-15T06:00:00Z',
    ends_at: '2026-09-15T07:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: otherStudent.courseId,
    name: 'Pojazd zajęty o dziewiątej',
    starts_at: '2026-09-15T07:00:00Z',
    ends_at: '2026-09-15T08:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })

  await page.setViewportSize({ width: 390, height: 844 })
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })

  await page.goto('/kalendarz?view=instructors')
  const instructorAgenda = page.getByTestId('instructor-mobile-day')
  await expect(instructorAgenda).toBeVisible()
  await instructorAgenda.getByLabel('Instruktor dnia').selectOption(fixture.instructor.id)
  const instructorQuickCreate = instructorAgenda.getByTestId('mobile-instructor-quick-create')
  await expect(instructorQuickCreate).toContainText('10:00')
  await instructorQuickCreate.click()
  let dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  await page.goto('/kalendarz?view=vehicles')
  const vehicleAgenda = page.getByTestId('vehicle-mobile-day')
  await expect(vehicleAgenda).toBeVisible()
  await vehicleAgenda.getByLabel('Pojazd dnia').selectOption(fixture.vehicle.id)
  const vehicleQuickCreate = vehicleAgenda.getByTestId('mobile-vehicle-quick-create')
  await expect(vehicleQuickCreate).toContainText('10:00')
  await vehicleQuickCreate.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  expect(writes).toEqual([])
  expect(providerCalls).toEqual([])
})


test('daily dispatch quick-create pairs the selected resource with a free counterpart at the earliest common time', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  const fixture = await calendarFixture(page, 'daily-dispatch-paired-quick-create', true, '2026-09-15T08:00:00+02:00')
  const otherInstructor = await createInstructor(page, fixture.location, 'daily-dispatch-paired-other-instructor')
  const otherStudent = await createStudentCourse(page, otherInstructor, 'Dyspozytornia')

  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: fixture.courseId,
    name: 'Instruktor zajęty o ósmej',
    starts_at: '2026-09-15T06:00:00Z',
    ends_at: '2026-09-15T07:00:00Z',
    instructor_id: fixture.instructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })
  await dashboardMutation(page, '/api/v1/calendar/driving-lessons', {
    course_enrollment_id: otherStudent.courseId,
    name: 'Pojazd zajęty o dziewiątej',
    starts_at: '2026-09-15T07:00:00Z',
    ends_at: '2026-09-15T08:00:00Z',
    instructor_id: otherInstructor.id,
    vehicle_id: fixture.vehicle.id,
    location_id: fixture.location.id,
  })

  const calendarLoaded = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await calendarLoaded).status()).toBe(200)
  await page.getByTestId('calendar-dispatch-view-button').click()
  const board = page.getByTestId('calendar-dispatch-board')
  const writes = []
  page.on('request', request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons') writes.push(request)
  })

  const instructorQuickCreate = board.locator('[data-testid="dispatch-instructor-quick-create"][data-resource-id="' + fixture.instructor.id + '"]')
  await expect(instructorQuickCreate).toContainText('10:00')
  await instructorQuickCreate.click()
  let dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  const vehicleQuickCreate = board.locator('[data-testid="dispatch-vehicle-quick-create"][data-resource-id="' + fixture.vehicle.id + '"]')
  await expect(vehicleQuickCreate).toContainText('10:00')
  await vehicleQuickCreate.click()
  dialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await expect(dialog.getByLabel('Data rozpoczęcia *')).toHaveValue('2026-09-15')
  await expect(dialog.getByLabel('Godzina *')).toHaveValue('10:00')
  await expect(dialog.getByLabel('Instruktor (opcjonalnie)')).toHaveValue(fixture.instructor.id)
  await expect(dialog.getByLabel('Pojazd (opcjonalnie)')).toHaveValue(fixture.vehicle.id)
  await dialog.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await expect(dialog).toHaveCount(0)

  expect(writes).toEqual([])
  expect(providerCalls).toEqual([])
})


test('free driving window suggestion opens a prefilled lesson draft without creating a schedule mutation', async ({ page }) => {
  const fixture = await calendarFixture(page, 'free-window-draft')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const template = await page.request.put('/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
    data: { intervals: [{ day: 2, start: '10:00', end: '12:00' }] },
  })
  expect(template.status()).toBe(200)

  await page.getByTestId('open-free-window-search').click()
  const panel = page.getByTestId('free-window-search-panel')
  await panel.getByTestId('free-window-from').fill('2026-09-15')
  await panel.getByTestId('free-window-to').fill('2026-09-15')
  await panel.getByTestId('free-window-duration').selectOption('60')
  await panel.getByTestId('free-window-instructor').selectOption(fixture.instructor.id)
  await panel.getByTestId('free-window-vehicle').selectOption(fixture.vehicle.id)
  await panel.getByTestId('free-window-location').selectOption(fixture.location.id)
  await panel.getByTestId('free-window-student').selectOption(fixture.studentId)
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.locator('.free-window-results > ol > li')).toHaveCount(2)

  const mutations = []
  page.on('request', request => {
    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(request.method())
      && /\/api\/v1\/calendar\/driving-lessons(?:$|\?)/.test(new URL(request.url()).pathname)) {
      mutations.push(request.method() + ' ' + new URL(request.url()).pathname)
    }
  })

  await panel.getByTestId('free-window-create-lesson').first().click()
  const drawer = page.locator('.event-drawer')
  await expect(drawer).toBeVisible()
  await expect(drawer.locator('select').nth(0)).toHaveValue('driving_lesson')
  await expect(drawer.locator('input[type="date"]')).toHaveValue('2026-09-15')
  await expect(drawer.locator('input[type="time"]')).toHaveValue('10:00')
  await expect(drawer.locator('input[placeholder="01:00"]')).toHaveValue('01:00')
  await expect(drawer.locator('select').nth(1)).toHaveValue(fixture.studentId)
  await expect(drawer.locator('select').nth(3)).toHaveValue(fixture.instructor.id)
  await expect(drawer.locator('select').nth(4)).toHaveValue(fixture.vehicle.id)
  await expect(drawer.locator('select').nth(5)).toHaveValue(fixture.location.id)
  await expect(drawer).toContainText('Zapis nastąpi dopiero po ręcznym potwierdzeniu')
  await expect(drawer.locator('select').nth(2)).toHaveValue(fixture.courseId)
  await expect(drawer.getByTestId('calendar-resource-preflight')).toBeVisible()
  expect(mutations).toEqual([])
})


test('free driving window search projects instructor template, excludes current claims and never writes schedule state', async ({ page }) => {
  const fixture = await calendarFixture(page, 'free-windows')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const template = await page.request.put('/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
    data: { intervals: [{ day: 2, start: '10:00', end: '12:00' }] },
  })
  expect(template.status()).toBe(200)
  const published = await page.request.post('/api/v1/availability-slots', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
    data: {
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
      starts_at: '2026-09-15T09:00:00+00:00',
      ends_at: '2026-09-15T10:00:00+00:00',
    },
  })
  expect(published.status()).toBe(201)
  const query = '/api/v1/calendar/free-driving-windows?from=2026-09-15&to=2026-09-15&duration_minutes=60&instructor_id=' + fixture.instructor.id + '&vehicle_id=' + fixture.vehicle.id + '&location_id=' + fixture.location.id + '&student_id=' + fixture.studentId
  await page.getByTestId('open-free-window-search').click()
  const panel = page.getByTestId('free-window-search-panel')
  await panel.getByTestId('free-window-from').fill('2026-09-15')
  await panel.getByTestId('free-window-to').fill('2026-09-15')
  await panel.getByTestId('free-window-duration').selectOption('60')
  await panel.getByTestId('free-window-instructor').selectOption(fixture.instructor.id)
  await panel.getByTestId('free-window-vehicle').selectOption(fixture.vehicle.id)
  await panel.getByTestId('free-window-location').selectOption(fixture.location.id)
  await panel.getByTestId('free-window-student').selectOption(fixture.studentId)
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.locator('.free-window-results > ol > li')).toHaveCount(2)
  const before = await page.request.get(query)
  expect(before.status()).toBe(200)
  const beforeData = await before.json()
  expect(beforeData).toMatchObject({ timezone: 'Europe/Warsaw', read_only: true, truncated: false })
  expect(beforeData.candidates).toHaveLength(2)
  expect(beforeData.candidates[0].published_window).toBe(false)
  expect(beforeData.candidates[1].published_window).toBe(true)
  expect(beforeData.candidates[0]).toMatchObject({ instructor_id: fixture.instructor.id, vehicle_id: fixture.vehicle.id, location_id: fixture.location.id, duration_minutes: 60, kind: 'suggested_free_window' })

  const created = await page.request.post('/api/v1/calendar/driving-lessons', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() },
    data: {
      course_enrollment_id: fixture.courseId,
      starts_at: '2026-09-15T10:00:00+02:00',
      ends_at: '2026-09-15T11:00:00+02:00',
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
      location_id: fixture.location.id,
    },
  })
  expect(created.status()).toBe(201)

  const after = await page.request.get(query)
  expect(after.status()).toBe(200)
  const afterData = await after.json()
  expect(afterData.candidates).toHaveLength(1)
  expect(afterData.blocked_windows).toHaveLength(1)
  expect(afterData.blocked_windows[0].reasons).toContain('instructor_busy')
  expect(afterData.candidates[0].starts_at).toBe('2026-09-15T09:00:00+00:00')
  expect(afterData.candidates[0].ends_at).toBe('2026-09-15T10:00:00+00:00')
  expect(afterData.candidates[0].published_window).toBe(true)
  expect(afterData.read_only).toBe(true)
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.locator('.free-window-results > ol > li')).toHaveCount(1)
  await expect(panel.getByTestId('free-window-blocked')).toContainText('Instruktor ma już zaplanowaną jazdę')
  await expect(panel).toContainText('przed zapisem system ponownie sprawdzi dostępność')
})

test('free driving window search presents bounded results and a clear empty state', async ({ page }) => {
  const fixture = await calendarFixture(page, 'free-windows-bounds')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const template = await page.request.put('/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
    data: {
      intervals: [1, 2, 3, 4, 5, 6, 7].map(day => ({ day, start: '08:00', end: '10:00' })),
    },
  })
  expect(template.status()).toBe(200)

  await page.getByTestId('open-free-window-search').click()
  const panel = page.getByTestId('free-window-search-panel')
  await panel.getByTestId('free-window-from').fill('2026-09-01')
  await panel.getByTestId('free-window-to').fill('2026-11-29')
  await panel.getByTestId('free-window-duration').selectOption('30')
  await panel.getByTestId('free-window-instructor').selectOption(fixture.instructor.id)
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.locator('.free-window-results')).toContainText('Wyniki: 100 (lista ograniczona do 100)')
  await expect(panel.locator('.free-window-results > ol > li')).toHaveCount(100)

  const emptyTemplate = await page.request.put('/api/v1/instructors/' + fixture.instructor.id + '/weekly-template', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
    data: { intervals: [] },
  })
  expect(emptyTemplate.status()).toBe(200)
  await panel.getByTestId('free-window-from').fill('2026-09-15')
  await panel.getByTestId('free-window-to').fill('2026-09-15')
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.locator('.free-window-results')).toContainText('Wyniki: 0')
  await expect(panel.locator('.free-window-results')).toContainText('Nie znaleziono okien w grafiku dla podanych filtrów.')
  await expect(panel.locator('.free-window-results > ol > li')).toHaveCount(0)
})

test('weekly dispatch drops a planned lesson onto a concrete instructor availability window without saving until confirmed', async ({ page }) => {
  const browser = page.context().browser()
  if (!browser) throw new Error('Nie można utworzyć kontekstu przeglądarki dla testu strefy czasowej.')
  const timezoneContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Pacific/Auckland',
  })
  const timezonePage = await timezoneContext.newPage()
  try {
    const fixture = await calendarFixture(timezonePage, 'weekly-dispatch-instructor-window-drop', false, '2027-01-12T08:00:00+01:00')
    const targetInstructor = await createInstructor(timezonePage, fixture.location, 'weekly-dispatch-target-instructor')

    // This regression asserts Warsaw wall-clock values. Pin the organization
    // timezone instead of inheriting the registration default, which may be
    // different (the source instant 08:00Z is 12:00 in a UTC+04 organization).
    const settings = await getJson(timezonePage, '/api/v1/organization/settings')
    const csrfToken = await timezonePage.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await timezonePage.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'Europe/Warsaw' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('Europe/Warsaw')
    expect((await getJson(timezonePage, '/api/v1/calendar/context')).timezone).toBe('Europe/Warsaw')

    // createInstructor leaves the browser on /pracownicy. Restore the calendar
    // explicitly and wait for its authoritative event projection before using
    // fillLesson's calendar-only "Dodaj wydarzenie" control.
    const calendarEvents = responseFor(timezonePage, '/api/v1/calendar/events')
    await timezonePage.goto('/kalendarz')
    expect((await calendarEvents).status()).toBe(200)

    const first = await createLesson(timezonePage, fixture, 'Jazda do okna instruktora', '10:00')
    const second = await createLesson(timezonePage, fixture, 'Jazda do krótkiego okna instruktora', '14:00')
    const providerCalls = watchProviderCalls(timezonePage)
    const writesBeforeConfirm = []
    const observeWrites = request => {
      if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/')) writesBeforeConfirm.push(request)
    }
    timezonePage.on('request', observeWrites)
    await timezonePage.route('**/api/v1/availability-slots?*', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'weekly-instructor-long-window',
          instructor_id: targetInstructor.id,
          vehicle_id: null,
          location_id: fixture.location.id,
          starts_at: '2027-01-12T08:00:00Z',
          ends_at: '2027-01-12T09:30:00Z',
          status: 'available',
        },
        {
          id: 'weekly-instructor-short-window',
          instructor_id: targetInstructor.id,
          vehicle_id: null,
          location_id: fixture.location.id,
          starts_at: '2027-01-12T11:00:00Z',
          ends_at: '2027-01-12T11:30:00Z',
          status: 'available',
        },
      ]),
    }))

    const loaded = responseFor(timezonePage, '/api/v1/availability-slots')
    await timezonePage.getByTestId('calendar-weekly-dispatch-view-button').click()
    expect((await loaded).status()).toBe(200)
    const board = timezonePage.getByTestId('calendar-weekly-dispatch')
    const instructorGroup = board.locator('#weekly-instructors-group')
    const resource = instructorGroup.locator('.weekly-dispatch-resource[data-resource-id="' + targetInstructor.id + '"]')
    const tuesday = resource.locator('[data-testid="weekly-dispatch-instructor-day"][data-date="2027-01-12"]')
    const slots = tuesday.getByTestId('weekly-dispatch-instructor-availability')
    await expect(slots).toHaveCount(2)
    await expect(slots.nth(0)).toHaveAttribute('aria-label', /Opublikowane okno instruktora.*09:00–10:30/)
    await expect(slots.nth(1)).toHaveAttribute('aria-label', /Opublikowane okno instruktora.*12:00–12:30/)

    const firstSource = board.locator('#weekly-instructors-group .weekly-dispatch-resource[data-resource-id="' + fixture.instructor.id + '"] .weekly-dispatch-lesson').filter({ hasText: first.name })
    await expect(firstSource).not.toHaveAttribute('draggable', 'true')
    await expect(firstSource.locator('button.weekly-dispatch-lesson-open')).toHaveAttribute('draggable', 'true')
    await dragLessonToTarget(firstSource, slots.nth(0))
    const editor = timezonePage.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
    await expect(editor).toBeVisible()
    await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2027-01-12T09:00')
    await expect(editor.getByLabel('Zakończenie')).toHaveValue('2027-01-12T10:00')
    await expect(editor.getByLabel('Instruktor')).toHaveValue(targetInstructor.id)
    await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
    expect(writesBeforeConfirm).toHaveLength(0)
    const update = responseFor(timezonePage, '/api/v1/training-sessions/' + first.id, 'PATCH')
    await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
    const response = await update
    expect(response.status()).toBe(200)
    expect(response.request().headers()['if-match']).toBe('"v1"')
    expect(response.headers()['etag']).toBe('"v2"')
    expect(await response.json()).toMatchObject({
      id: first.id,
      version: 2,
      status: 'planned',
      instructor_id: targetInstructor.id,
      vehicle_id: fixture.vehicle.id,
    })
    expect(writesBeforeConfirm).toHaveLength(1)
    await editor.getByLabel('Zamknij').click()
    await expect(editor).toHaveCount(0)
    // The confirmed reassignment must reach the weekly board projection before
    // the second native drag measures the same day column's drop geometry.
    await expect(tuesday.locator('.weekly-dispatch-lesson').filter({ hasText: first.name })).toBeVisible()

    const sourceInstructorDay = instructorGroup.locator('.weekly-dispatch-resource[data-resource-id="' + fixture.instructor.id + '"] [data-testid="weekly-dispatch-instructor-day"][data-date="2027-01-12"]')
    const secondSource = sourceInstructorDay.locator('.weekly-dispatch-lesson').filter({ hasText: second.name })
    await expect(secondSource).not.toHaveAttribute('draggable', 'true')
    await expect(secondSource.locator('button.weekly-dispatch-lesson-open')).toHaveAttribute('draggable', 'true')
    await dragLessonToTarget(secondSource, slots.nth(1))
    await expect(editor).toHaveCount(0)
    expect(writesBeforeConfirm).toHaveLength(1)
    expect(providerCalls).toEqual([])
    timezonePage.off('request', observeWrites)
  } finally {
    await timezoneContext.close()
  }
})

test('weekly dispatch drops an unassigned queue lesson onto instructor availability in the school timezone without saving until confirmed', async ({ page }) => {
  const browser = page.context().browser()
  if (!browser) throw new Error('Nie można utworzyć kontekstu przeglądarki dla testu strefy czasowej.')
  const timezoneContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Pacific/Auckland',
  })
  const timezonePage = await timezoneContext.newPage()
  const providerCalls = watchProviderCalls(timezonePage)
  try {
    const fixture = await calendarFixture(timezonePage, 'weekly-dispatch-unassigned-instructor-window-drop')
    const targetInstructor = await createInstructor(timezonePage, fixture.location, 'weekly-dispatch-unassigned-target-instructor')
    const settings = await getJson(timezonePage, '/api/v1/organization/settings')
    const csrfToken = await timezonePage.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await timezonePage.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'Europe/Warsaw' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await timezoneUpdate.json()).timezone).toBe('Europe/Warsaw')

    // The driving-lesson API requires an instructor. Keep this lesson in
    // the unassigned queue through its missing vehicle, then use the published
    // instructor window to reassign it without inventing an invalid API payload.
    const unassigned = await dashboardMutation(timezonePage, '/api/v1/calendar/driving-lessons', {
      course_enrollment_id: fixture.courseId,
      name: 'Nieprzypisana jazda do okna instruktora',
      starts_at: '2026-09-15T08:00:00Z',
      ends_at: '2026-09-15T09:00:00Z',
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      location_id: fixture.location.id,
    })
    expect(unassigned).toMatchObject({
      status: 'planned',
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      version: 1,
    })

    await timezonePage.route('**/api/v1/availability-slots?*', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([{
        id: 'weekly-unassigned-instructor-window',
        instructor_id: targetInstructor.id,
        vehicle_id: null,
        location_id: fixture.location.id,
        starts_at: '2026-09-15T07:00:00Z',
        ends_at: '2026-09-15T08:30:00Z',
        status: 'available',
      }]),
    }))

    const loaded = responseFor(timezonePage, '/api/v1/calendar/events')
    await timezonePage.goto('/kalendarz')
    expect((await loaded).status()).toBe(200)
    // The calendar context, not the browser locale, is the source of truth for
    // civil-time rendering after the organization timezone mutation.
    expect((await getJson(timezonePage, '/api/v1/calendar/context')).timezone).toBe('Europe/Warsaw')
    await timezonePage.getByTestId('calendar-weekly-dispatch-view-button').click()
    const board = timezonePage.getByTestId('calendar-weekly-dispatch')
    const queueCard = board.locator('[data-testid="weekly-dispatch-unassigned"][data-lesson-id="' + unassigned.id + '"]')
    const dragHandle = queueCard.getByTestId('weekly-dispatch-unassigned-drag-handle')
    const resource = board.locator('#weekly-instructors-group .weekly-dispatch-resource[data-resource-id="' + targetInstructor.id + '"]')
    const tuesday = resource.locator('[data-testid="weekly-dispatch-instructor-day"][data-date="2026-09-15"]')
    const slot = tuesday.getByTestId('weekly-dispatch-instructor-availability')
    await expect(queueCard).toHaveAttribute('draggable', 'true')
    await expect(dragHandle).toBeVisible()
    await expect(slot).toHaveCount(1)
    await expect(slot).toHaveAttribute('aria-label', /Opublikowane okno instruktora.*09:00–10:30/)

    const writes = []
    const observeWrites = request => {
      if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/')) writes.push(request)
    }
    timezonePage.on('request', observeWrites)
    await dragLessonToTarget(queueCard, slot)

    const editor = timezonePage.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
    await expect(editor).toBeVisible()
    await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T09:00')
    await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-15T10:00')
    await expect(editor.getByLabel('Instruktor')).toHaveValue(targetInstructor.id)
    await expect(editor.getByLabel('Pojazd')).toHaveValue('')
    expect(writes).toHaveLength(0)
    expect(await getJson(timezonePage, '/api/v1/calendar/driving-lessons/' + unassigned.id)).toMatchObject({
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      version: 1,
    })

    const update = responseFor(timezonePage, '/api/v1/training-sessions/' + unassigned.id, 'PATCH')
    await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
    const saved = await update
    expect(saved.status()).toBe(200)
    expect(saved.request().headers()['if-match']).toBe('"v1"')
    expect(saved.headers()['etag']).toBe('"v2"')
    expect(await saved.json()).toMatchObject({
      id: unassigned.id,
      instructor_id: targetInstructor.id,
      vehicle_id: null,
      status: 'planned',
      version: 2,
    })
    expect(writes).toHaveLength(1)
    expect(providerCalls).toEqual([])
    timezonePage.off('request', observeWrites)
  } finally {
    await timezoneContext.close()
  }
})

test('weekly dispatch exposes instructor availability loading and retry states', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-instructor-availability-retry')
  let releaseFirstResponse
  const firstResponseGate = new Promise(resolve => { releaseFirstResponse = resolve })
  let availabilityAttempts = 0

  await page.route('**/api/v1/availability-slots?*', async route => {
    availabilityAttempts += 1
    if (availabilityAttempts === 1) {
      await firstResponseGate
      await route.fulfill({
        status: 503,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Temporary availability projection failure' }),
      })
      return
    }

    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([{
        id: 'weekly-instructor-retry-window',
        instructor_id: fixture.instructor.id,
        vehicle_id: null,
        location_id: fixture.location.id,
        starts_at: '2026-09-15T07:00:00Z',
        ends_at: '2026-09-15T08:00:00Z',
        status: 'available',
      }]),
    })
  })

  try {
    const firstResponse = responseFor(page, '/api/v1/availability-slots')
    await page.getByTestId('calendar-weekly-dispatch-view-button').click()
    const instructorPerspective = page.locator('#weekly-instructors-group')
    await expect(instructorPerspective.getByTestId('weekly-dispatch-instructor-availability-loading')).toBeVisible()
    releaseFirstResponse()
    expect((await firstResponse).status()).toBe(503)

    const error = instructorPerspective.getByTestId('weekly-dispatch-instructor-availability-error')
    await expect(error).toContainText('Nie udało się pobrać opublikowanych okien dostępności instruktorów.')
    const retry = instructorPerspective.getByTestId('weekly-dispatch-instructor-availability-retry')
    await expect(retry).toBeVisible()

    const retryResponse = responseFor(page, '/api/v1/availability-slots')
    await retry.click()
    expect((await retryResponse).status()).toBe(200)
    await expect(instructorPerspective.getByTestId('weekly-dispatch-instructor-availability-loading')).toHaveCount(0)
    await expect(instructorPerspective.getByTestId('weekly-dispatch-instructor-availability-error')).toHaveCount(0)

    const day = instructorPerspective.locator(
      '.weekly-dispatch-resource[data-resource-id="' + fixture.instructor.id + '"] [data-testid="weekly-dispatch-instructor-day"][data-date="2026-09-15"]',
    )
    await expect(day.getByTestId('weekly-dispatch-instructor-availability')).toHaveCount(1)
    await expect(day.getByTestId('weekly-dispatch-instructor-availability')).toContainText('09:00–10:00')
    expect(availabilityAttempts).toBe(2)
  } finally {
    releaseFirstResponse()
    await page.unroute('**/api/v1/availability-slots?*')
  }
})



test('free driving window diagnostics expose an explicit retry and a distinct empty state', async ({ page }) => {
  await calendarFixture(page, 'free-window-diagnostics-retry')
  let attempts = 0
  await page.route('**/api/v1/calendar/free-driving-windows?*', async route => {
    attempts += 1
    if (attempts === 1) {
      await route.fulfill({
        status: 503,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Temporary availability preflight failure' }),
      })
      return
    }
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        timezone: 'Europe/Warsaw',
        range: { from: '2026-09-15', to: '2026-09-15' },
        duration_minutes: 60,
        candidates: [],
        blocked_windows: [],
        blocked_truncated: false,
        truncated: false,
        limit: 100,
        read_only: true,
      }),
    })
  })

  await page.getByTestId('open-free-window-search').click()
  const panel = page.getByTestId('free-window-search-panel')
  await panel.getByTestId('free-window-from').fill('2026-09-15')
  await panel.getByTestId('free-window-to').fill('2026-09-15')
  await panel.getByTestId('free-window-search-submit').click()
  await expect(panel.getByTestId('free-window-retry')).toBeVisible()
  await panel.getByTestId('free-window-retry').click()
  await expect(panel.locator('.free-window-results')).toContainText('Wyniki: 0')
  await expect(panel.locator('.free-window-results')).toContainText('Nie znaleziono okien w grafiku')
  expect(attempts).toBe(2)
  await page.unroute('**/api/v1/calendar/free-driving-windows?*')
})


test('weekly dispatch assigns an unassigned vehicle from the queue through a concrete published vehicle window', async ({ page }) => {
  const browser = page.context().browser()
  if (!browser) throw new Error('Nie można utworzyć kontekstu przeglądarki dla testu strefy czasowej.')
  const timezoneContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Pacific/Auckland',
  })
  const timezonePage = await timezoneContext.newPage()
  try {
    const fixture = await calendarFixture(timezonePage, 'weekly-dispatch-unassigned-window-drop')
    const settings = await getJson(timezonePage, '/api/v1/organization/settings')
    const csrfToken = await timezonePage.locator('meta[name="csrf-token"]').getAttribute('content')
    const timezoneUpdate = await timezonePage.request.patch('/api/v1/organization', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'If-Match': '"v' + settings.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { timezone: 'Europe/Warsaw' },
    })
    expect(timezoneUpdate.status()).toBe(200)
    expect((await getJson(timezonePage, '/api/v1/calendar/context')).timezone).toBe('Europe/Warsaw')

    // The persisted schema and formal-lesson create contract require an instructor.
    // Create a valid lesson with only its vehicle missing; do not bypass that invariant.
    await timezonePage.locator('.page-header').getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
    const createDialog = timezonePage.getByRole('dialog')
    await createDialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
    await createDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda bez pojazdu do okna')
    await createDialog.getByLabel('Data rozpoczęcia *').fill(fixture.day)
    await createDialog.getByLabel('Godzina *').fill('14:00')
    await createDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
    await createDialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
    await createDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
    await createDialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)
    const createdPending = responseFor(timezonePage, '/api/v1/calendar/driving-lessons', 'POST')
    await createDialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
    const createdResponse = await createdPending
    expect(createdResponse.status()).toBe(201)
    const missingVehicle = await createdResponse.json()
    expect(missingVehicle).toMatchObject({
      instructor_id: fixture.instructor.id,
      vehicle_id: null,
      status: 'planned',
      version: 1,
    })
    await expect(createDialog).toHaveCount(0)

    const writes = []
    const observeWrites = request => {
      if (request.method() === 'PATCH' && request.url().includes('/api/v1/training-sessions/')) writes.push(request)
    }
    timezonePage.on('request', observeWrites)
    await timezonePage.route('**/api/v1/availability-slots?*', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([
        {
          id: 'too-short-vehicle-window',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T08:00:00Z',
          ends_at: '2026-09-15T08:30:00Z',
          status: 'available',
        },
        {
          id: 'unassigned-vehicle-window',
          instructor_id: null,
          vehicle_id: fixture.vehicle.id,
          location_id: fixture.location.id,
          starts_at: '2026-09-15T10:00:00Z',
          ends_at: '2026-09-15T11:30:00Z',
          status: 'available',
        },
      ]),
    }))
    const loaded = responseFor(timezonePage, '/api/v1/availability-slots')
    await timezonePage.getByTestId('calendar-weekly-dispatch-view-button').click()
    expect((await loaded).status()).toBe(200)

    await timezonePage.setViewportSize({ width: 2560, height: 2400 })
    const board = timezonePage.getByTestId('calendar-weekly-dispatch')
    const vehicleDay = board.locator('#weekly-vehicles-group .weekly-dispatch-resource[data-resource-id="' + fixture.vehicle.id + '"] [data-testid="weekly-dispatch-vehicle-day"][data-date="2026-09-15"]')
    const vehicleWindows = vehicleDay.getByTestId('weekly-dispatch-vehicle-availability')
    await expect(vehicleDay).toBeVisible()
    await expect(vehicleWindows).toHaveCount(2)
    // The slot timestamps are UTC; Europe/Warsaw displays 08:00Z as 10:00.
    const shortVehicleWindow = vehicleWindows.nth(0)
    const vehicleWindow = vehicleWindows.nth(1)
    await expect(shortVehicleWindow).toHaveAttribute('aria-label', /10:00–10:30/)
    await expect(vehicleWindow).toHaveAttribute('aria-label', /12:00–13:30/)

    const queueCard = board.getByTestId('weekly-dispatch-unassigned').filter({ hasText: 'Jazda bez pojazdu do okna' })
    const queueDragHandle = queueCard.getByTestId('weekly-dispatch-unassigned-drag-handle')
    await expect(queueCard).toBeVisible()
    await expect(queueCard).toHaveAttribute('draggable', 'true')
    await expect(queueDragHandle).toBeVisible()
    await dragLessonToTarget(queueCard, shortVehicleWindow)
    await expect(timezonePage.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })).toHaveCount(0)
    expect(writes).toHaveLength(0)
    await expect(queueCard).toBeVisible()

    await dragLessonToTarget(queueCard, vehicleWindow)
    const editor = timezonePage.getByRole('dialog', { name: 'Edytuj / przesuń jazdę' })
    await expect(editor).toBeVisible()
    await expect(editor.getByLabel('Rozpoczęcie')).toHaveValue('2026-09-15T12:00')
    await expect(editor.getByLabel('Zakończenie')).toHaveValue('2026-09-15T13:00')
    await expect(editor.getByLabel('Instruktor')).toHaveValue(fixture.instructor.id)
    await expect(editor.getByLabel('Pojazd')).toHaveValue(fixture.vehicle.id)
    expect(writes).toHaveLength(0)
    const updatePending = responseFor(timezonePage, '/api/v1/training-sessions/' + missingVehicle.id, 'PATCH')
    await editor.getByRole('button', { name: 'Zapisz zmianę' }).click()
    const updateResponse = await updatePending
    expect(updateResponse.status()).toBe(200)
    expect(updateResponse.request().headers()['if-match']).toBe('"v1"')
    expect(updateResponse.headers()['etag']).toBe('"v2"')
    expect(await updateResponse.json()).toMatchObject({
      id: missingVehicle.id,
      version: 2,
      status: 'planned',
      instructor_id: fixture.instructor.id,
      vehicle_id: fixture.vehicle.id,
    })
    expect(writes).toHaveLength(1)
    await editor.getByLabel('Zamknij').click()
    await expect(editor).toHaveCount(0)
    await expect(board.getByTestId('weekly-dispatch-unassigned')).toHaveCount(0)
    timezonePage.off('request', observeWrites)
  } finally {
    await timezoneContext.close()
  }
})


test.describe('Recurring lesson series on selected weekdays', () => {
  test('previews and creates a multi-day weekly pattern only after explicit confirmation', async ({ page }) => {
    const fixture = await calendarFixture(page, 'recurring-series-selected-weekdays')
    await page.getByTestId('open-recurring-series').click()
    const dialog = page.getByRole('dialog', { name: 'Cykliczne jazdy kursanta' })
    const studentSelect = dialog.getByTestId('recurring-series-student')
    const courseSelect = dialog.getByLabel('Kurs', { exact: true })
    const coursesLoaded = responseFor(page, '/api/v1/students/' + fixture.studentId + '/course-enrollments')
    await studentSelect.selectOption(fixture.studentId)
    expect((await coursesLoaded).status()).toBe(200)
    await expect(courseSelect).toBeEnabled()
    await courseSelect.selectOption(fixture.courseId)
    await dialog.getByLabel('Instruktor').selectOption(fixture.instructor.id)
    await dialog.getByLabel('Data pierwszej jazdy').fill('2027-01-08')
    await dialog.getByLabel('Godzina rozpoczęcia').fill('10:00')
    await dialog.getByLabel('Czas trwania (min)').fill('60')
    await dialog.getByLabel('Liczba tygodni').fill('2')
    await dialog.getByRole('checkbox', { name: 'Pon' }).check()
    await dialog.getByRole('checkbox', { name: 'Śr' }).check()

    const requests = []
    page.on('request', request => {
      if (new URL(request.url()).pathname === '/api/v1/calendar/driving-lessons/preflight' && request.method() === 'POST') {
        requests.push(request.postDataJSON())
      }
    })
    await dialog.getByRole('button', { name: 'Sprawdź terminy' }).click()
    const preview = dialog.getByTestId('recurring-series-preview')
    await expect(preview).toContainText('4/4 dostępnych')
    for (const date of ['2027-01-08', '2027-01-11', '2027-01-13', '2027-01-15']) {
      await expect(preview).toContainText(date)
    }
    await expect.poll(() => requests.length).toBe(4)
    expect(requests.map(request => request.starts_at)).toEqual([
      '2027-01-08T09:00:00.000Z',
      '2027-01-11T09:00:00.000Z',
      '2027-01-13T09:00:00.000Z',
      '2027-01-15T09:00:00.000Z',
    ])

    await dialog.getByRole('checkbox', { name: 'Śr' }).uncheck()
    await expect(dialog.getByTestId('recurring-series-preview')).toHaveCount(0)
    await expect(dialog.getByRole('button', { name: 'Utwórz całą serię' })).toBeDisabled()
    await dialog.getByRole('checkbox', { name: 'Śr' }).check()
    await dialog.getByRole('button', { name: 'Sprawdź terminy' }).click()
    await expect(preview).toContainText('4/4 dostępnych')
    await expect.poll(() => requests.length).toBe(8)

    const pending = responseFor(page, '/api/v1/calendar/driving-lessons/series', 'POST')
    await dialog.getByRole('button', { name: 'Utwórz całą serię' }).click()
    const response = await pending
    expect(response.status()).toBe(201)
    const body = await response.json()
    expect(body.weeks).toBe(2)
    expect(body.created).toHaveLength(4)
    expect(body.created.map(item => new Date(item.starts_at).toISOString())).toEqual([
      '2027-01-08T09:00:00.000Z',
      '2027-01-11T09:00:00.000Z',
      '2027-01-13T09:00:00.000Z',
      '2027-01-15T09:00:00.000Z',
    ])
    await expect(dialog).toHaveCount(0)
  })
})


test('calendar downloads a read-only weekly dispatch PDF for the selected OSK week', async ({ page }) => {
  const fixture = await calendarFixture(page, 'weekly-dispatch-pdf')
  await createLesson(page, fixture, 'PDF jazda tygodniowa', '10:00')
  const link = page.getByTestId('download-weekly-dispatch-pdf')
  await expect(link).toHaveAttribute('href', /week_start=2026-09-14/)
  const writes = []
  page.on('request', request => {
    if (['POST', 'PATCH', 'PUT', 'DELETE'].includes(request.method())) writes.push(request.method() + ' ' + new URL(request.url()).pathname)
  })
  const href = await link.getAttribute('href')
  expect(href).toBeTruthy()
  const response = await page.request.get(href)
  const downloadPromise = page.waitForEvent('download')
  await link.click()
  const download = await downloadPromise
  expect(response.status()).toBe(200)
  expect(response.headers()['content-type']).toContain('application/pdf')
  expect(response.headers()['x-calendar-timezone']).toBe('Europe/Warsaw')
  expect(response.headers()['x-calendar-row-count']).toBe('1')
  expect(download.suggestedFilename()).toBe('plan-tygodnia-2026-09-14.pdf')
  expect((await response.body()).subarray(0, 8).toString()).toBe('%PDF-1.4')
  expect(writes).toEqual([])
})
