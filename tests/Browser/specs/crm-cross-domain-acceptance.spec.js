import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'

const root = new URL('../../..', import.meta.url).pathname
import { expect, test } from '@playwright/test'

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function registerOwner(page) {
  const suffix = randomBytes(8).toString('hex')
  const email = 'browser-sales-crm-' + randomBytes(6).toString('hex') + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')

  await page.goto('/register')
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK CRM Acceptance ' + suffix)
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
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()

  return email
}

async function createInstructor(page, email) {
  const result = await page.evaluate(async (staffEmail) => {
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
        email: staffEmail,
        first_name: 'Jan',
        last_name: 'Instruktor',
        staff_type_codes: ['Instructor'],
        category_ids: [],
        location_ids: [],
      }),
    })
    return { status: response.status, data: await response.json() }
  }, email)

  expect(result.status).toBe(201)
  return result.data.id
}

async function createStudentWithCourse(page, instructorId) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Imię *', { exact: true }).fill('Maria')
  await dialog.getByLabel('Nazwisko *', { exact: true }).fill('AkceptacjaCRM')
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await dialog.getByLabel('Data urodzenia *').fill('1999-05-17')
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill('CRM-ACCEPTANCE-PKK-8142')
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-11T10:00')
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructorId)

  const created = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await created).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)

  const studentId = new URL(page.url()).pathname.split('/').pop()
  const courses = await page.request.get('/api/v1/students/' + studentId + '/course-enrollments', {
    headers: { Accept: 'application/json' },
  })
  expect(courses.status()).toBe(200)
  const enrollments = await courses.json()
  expect(enrollments).toHaveLength(1)

  return { studentId, courseId: enrollments[0].id }
}

async function expectKeyboardFocusVisible(page) {
  await page.keyboard.press('Tab')
  const visible = await page.evaluate(() => {
    const element = document.activeElement
    if (!(element instanceof HTMLElement) || element === document.body) return false
    const rect = element.getBoundingClientRect()
    const style = window.getComputedStyle(element)
    const hasFocusIndicator = (style.outlineStyle !== 'none' && Number.parseFloat(style.outlineWidth) > 0)
      || (style.boxShadow !== 'none' && style.boxShadow !== '')
    return rect.width > 0 && rect.height > 0
      && style.visibility !== 'hidden' && style.display !== 'none'
      && hasFocusIndicator
  })
  expect(visible, 'Tab must move focus to a visible, operable control').toBe(true)
}

test('CRM cross-domain operator screens remain navigable by keyboard without viewport overflow', async ({ page }) => {
  const ownerEmail = await registerOwner(page)
  let dashboardReads = 0
  await page.route('**/api/v1/dashboard', async route => {
    dashboardReads++
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        licenses: { active_count: 0, available_count: 0 },
        internal_exams: { available_count: 0 },
        activity: [],
        calendar: { period_start: '2026-12-15T00:00:00+01:00', period_end: '2027-01-15T00:00:00+01:00', events: [] },
        course_attention: {
          available: true,
          as_of: '2026-12-15T18:00:00+00:00',
          timezone: 'Europe/Warsaw',
          metrics: {
            no_upcoming_practical_lesson: { state: 'available', count: 4 },
            unfinished_past_sessions: { state: 'available', count: 2 },
            no_confirmed_attendance: { state: 'available', count: 3 },
            exam_requirements_outstanding: { state: 'available', count: 1 },
            exam_evidence_unavailable: { state: 'available', count: 1 },
            requirements_profile_needs_review: { state: 'available', count: 2 },
          },
        },
      }),
    })
  })
  await page.reload()
  const officeHub = page.getByTestId('office-attention-hub')
  await expect(officeHub).toBeVisible()
  const attention = officeHub.getByTestId('course-attention')
  await expect(attention).toBeVisible()
  await expect(officeHub.getByTestId('sales-work-queue')).toHaveCount(0)
  await expect(attention.getByTestId('attention-no-upcoming')).toHaveText('4')
  await expect(attention.getByTestId('attention-unfinished')).toHaveText('2')
  await expect(attention.getByTestId('attention-no-attendance')).toHaveText('3')
  await expect(attention.getByTestId('attention-exams-outstanding')).toHaveText('1')
  await expect(attention.getByTestId('attention-exam-evidence-unavailable')).toHaveText('1')
  await expect(attention.getByTestId('attention-profile-review')).toHaveText('2')
  await expect(attention).toContainText('Europe/Warsaw')
  await attention.getByRole('button', { name: 'Odśwież' }).click()
  await expect.poll(() => dashboardReads).toBe(2)
  await page.unroute('**/api/v1/dashboard')
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', ownerEmail], { cwd: root, env: process.env })
  const instructorId = await createInstructor(page, 'instructor-crm-acceptance@example.test')
  const { studentId, courseId } = await createStudentWithCourse(page, instructorId)

  await page.goto('/kursanci/' + studentId)
  await expect(page.getByRole('heading', { name: 'Finanse kursanta' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()
  await expect(page.locator('.course-row')).toHaveCount(1)
  await page.goto('/kursanci')
  const studentRow = page.locator('.student-table tbody tr').filter({ hasText: 'AkceptacjaCRM' })
  await expect(studentRow).toBeVisible()
  await studentRow.getByRole('button', { name: 'Podgląd' }).click()
  await page.getByRole('button', { name: 'Wymagania kursu B', exact: true }).click()
  await expect(page.getByRole('region', { name: 'Realizacja kursu' })).toBeVisible()

  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  const longLastName = 'Nazwisko' + ' BardzoDlugie'.repeat(7)
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill(longLastName)
  await page.getByLabel('E-mail', { exact: true }).fill('long-value-crm@example.test')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  await expect(page.getByRole('region', { name: 'Szczegóły leada' }).getByRole('heading', { name: 'Anna ' + longLastName })).toBeVisible()

  const routes = [
    { path: '/sprzedaz', label: 'Sales CRM' },
    { path: '/kursanci', label: 'Students' },
    { path: '/kursanci/' + studentId + '?progress_course=' + courseId, label: 'Student progress and course' },
    { path: '/kalendarz', label: 'Training calendar' },
    { path: '/egzamin-wewnetrzny/panel', label: 'Internal exams' },
    { path: '/wydatki', label: 'Organization expenses' },
    { path: '/historia-zakupow', label: 'Purchase history' },
    { path: '/ustawienia', label: 'Organization settings and permissions' },
  ]

  await page.setViewportSize({ width: 1280, height: 900 })
  for (const route of routes) {
    await page.goto(route.path)
    if (route.path === '/sprzedaz') await page.reload()
    await expect(page.locator('main'), route.label + ' must expose a main landmark').toBeVisible()
    await expectKeyboardFocusVisible(page)

    const overflow = await page.evaluate(() =>
      Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth,
    )
    expect(overflow, route.label + ' must not create page-level horizontal overflow at 1280px').toBeLessThanOrEqual(1)
  }

  const responsiveRoutes = [
    { width: 320, routes: routes.filter(route => ['/sprzedaz', '/kursanci', '/wydatki'].includes(route.path)) },
    { width: 768, routes: routes.filter(route => ['/kalendarz', '/egzamin-wewnetrzny/panel', '/ustawienia'].includes(route.path)) },
  ]

  for (const viewport of responsiveRoutes) {
    await page.setViewportSize({ width: viewport.width, height: 900 })
    for (const route of viewport.routes) {
      await page.goto(route.path)
      await expect(page.locator('main'), route.label + ' must expose a main landmark').toBeVisible()
      await expectKeyboardFocusVisible(page)

      const overflow = await page.evaluate(() =>
        Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth,
      )
      expect(overflow, route.label + ' must not create page-level horizontal overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(1)
    }
  }

  // A 640 CSS-pixel viewport reproduces the reflow pressure of 200% zoom
  // on a 1280 CSS-pixel desktop viewport without browser-specific zoom APIs.
  await page.setViewportSize({ width: 640, height: 900 })
  for (const route of routes.filter(item => ['/sprzedaz', '/kursanci', '/wydatki'].includes(item.path))) {
    await page.goto(route.path)
    await expect(page.locator('main'), route.label + ' must expose a main landmark at 200% zoom equivalent').toBeVisible()
    const overflow = await page.evaluate(() =>
      Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - window.innerWidth,
    )
    expect(overflow, route.label + ' must reflow without horizontal overflow at 200% zoom equivalent').toBeLessThanOrEqual(1)
  }

  await page.goto('/kursanci/' + studentId)
  const documents = page.getByRole('heading', { name: 'Dokumenty formalne' })
  const finance = page.getByRole('heading', { name: 'Finanse kursanta' })
  await expect(documents).toBeVisible()
  await expect(finance).toBeVisible()
})


test('CRM list recovery remains keyboard reachable with a visible focus indicator', async ({ page }) => {
  const ownerEmail = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', ownerEmail], { cwd: root, env: process.env })
  await page.route(url => url.pathname === '/api/v1/sales/leads' && url.searchParams.has('page'), route =>
    route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'Temporary CRM read failure.' }) }),
    { times: 1 },
  )
  await page.goto('/sprzedaz')
  const error = page.getByTestId('lead-list-initial-error')
  await expect(error.getByRole('alert')).toBeVisible()
  const retry = error.getByRole('button', { name: 'Ponów pobieranie' })
  await expect(retry).toBeVisible()

  for (let index = 0; index < 40; index++) {
    await page.keyboard.press('Tab')
    if (await retry.evaluate(element => document.activeElement === element)) break
  }
  await expect(retry).toBeFocused()
  const focusIndicator = await retry.evaluate(element => {
    const style = window.getComputedStyle(element)
    return (style.outlineStyle !== 'none' && Number.parseFloat(style.outlineWidth) > 0)
      || (style.boxShadow !== 'none' && style.boxShadow !== '')
  })
  expect(focusIndicator, 'The failed-list recovery action must have a visible keyboard focus indicator').toBe(true)
})

test('main dashboard renders aggregate formal document freshness with an isolated retry', async ({ page }) => {
  await registerOwner(page)
  let dashboardReads = 0
  await page.route('**/api/v1/dashboard', async route => {
    dashboardReads++
    const available = dashboardReads > 1
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        licenses: { active_count: 0, available_count: 0 },
        internal_exams: { available_count: 0 },
        activity: [],
        calendar: { period_start: '2026-12-15T00:00:00+01:00', period_end: '2027-01-15T00:00:00+01:00', events: [] },
        course_attention: {
          available: true,
          as_of: '2026-12-15T18:00:00+00:00',
          timezone: 'Europe/Warsaw',
          metrics: {
            no_upcoming_practical_lesson: { state: 'available', count: 4 },
            unfinished_past_sessions: { state: 'available', count: 2 },
            no_confirmed_attendance: { state: 'available', count: 3 },
            exam_requirements_outstanding: { state: 'available', count: 1 },
            exam_evidence_unavailable: { state: 'available', count: 1 },
            requirements_profile_needs_review: { state: 'available', count: 2 },
          },
        },
        formal_document_freshness: available ? {
          available: true,
          as_of: '2026-12-15T18:00:00+00:00',
          timezone: 'Europe/Warsaw',
          counts_are_non_additive: true,
          population_count: 3,
          document_types: {
            training_record_card: { fresh: 2, missing: 1, regeneration_required: 0, unavailable: 0 },
            theory_delivery_journal: { fresh: 1, missing: 1, regeneration_required: 1, unavailable: 0 },
          },
          courses_requiring_regeneration: 2,
          courses_both_fresh: 1,
          courses_freshness_unavailable: 0,
        } : {
          available: false,
          as_of: '2026-12-15T18:00:00+00:00',
          timezone: 'Europe/Warsaw',
          counts_are_non_additive: true,
          population_count: null,
          document_types: {
            training_record_card: { fresh: null, missing: null, regeneration_required: null, unavailable: null },
            theory_delivery_journal: { fresh: null, missing: null, regeneration_required: null, unavailable: null },
          },
          courses_requiring_regeneration: null,
          courses_both_fresh: null,
          courses_freshness_unavailable: null,
        },
      }),
    })
  })

  await page.reload()
  const card = page.getByTestId('formal-document-freshness')
  await expect(card).toBeVisible()
  await expect(card).toContainText('Nie można ustalić świeżości dokumentów')
  await card.getByRole('button', { name: 'Odśwież' }).click()
  await expect.poll(() => dashboardReads).toBe(2)
  await expect(card).toContainText('Karty szkolenia — aktualne')
  await expect(card).toContainText('Dzienniki teorii — wymagają ponownego wygenerowania')
  await expect(card).toContainText('Aktywne kursy z dokumentem do przeglądu lub regeneracji')
  await expect(card).toContainText('Europe/Warsaw')
  await expect(page.getByTestId('attention-no-upcoming')).toHaveText('4')
  await expect(card).not.toContainText('evidence_bundle_hash')
  await expect(card).not.toContainText('course_enrollment_id')
})
