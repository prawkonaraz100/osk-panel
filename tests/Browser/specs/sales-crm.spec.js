import { readFile } from 'node:fs/promises'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'

const root = new URL('../../..', import.meta.url).pathname

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function useSimulatedServerClock(page) {
  await page.route(/\/api\/v1\/sales\/leads(?:\?.*)?$/, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    if (!response.ok()) return route.fulfill({ response })
    const body = await response.json()
    if (!body || typeof body !== 'object' || !body.meta || typeof body.meta !== 'object') {
      return route.fulfill({ response })
    }
    body.meta.as_of = new Date(await page.evaluate(() => Date.now())).toISOString()
    await route.fulfill({ response, json: body })
  })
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
  await page.getByLabel('Nazwa OSK').fill('OSK Sales CRM ' + suffix)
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
  const financeFixture = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(financeFixture.trim()).toBe('BROWSER_FINANCE_GRANTS=PASS')
  return { email, password }
}

test('dashboard shows the CRM office work queue only after explicit lead and task read grants', async ({ page }) => {
  const owner = await registerOwner(page)
  await expect(page.getByTestId('sales-work-queue')).toHaveCount(0)
  expect((await page.request.get('/api/v1/sales/report')).status()).toBe(403)

  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  const card = page.getByTestId('sales-work-queue')
  await expect(card).toBeVisible()
  const response = await page.request.get('/api/v1/sales/report')
  expect(response.status()).toBe(200)
  const report = await response.json()

  await expect(card.getByTestId('sales-queue-unassigned')).toHaveText(String(report.next_actions.unassigned_active_leads))
  await expect(card.getByTestId('sales-queue-today')).toHaveText(String(report.next_actions.today_tasks))
  await expect(card.getByTestId('sales-queue-overdue-tasks')).toHaveText(String(report.next_actions.overdue_tasks))
  await expect(card.getByTestId('sales-queue-overdue-leads')).toHaveText(String(report.next_actions.overdue_leads))
  await expect(card.getByTestId('sales-queue-unplanned')).toHaveText(String(report.next_actions.unplanned_leads))
  await expect(card.getByRole('link', { name: 'Otwórz CRM sprzedaży' })).toHaveAttribute('href', '/sprzedaz')
  await expect(card.getByRole('link', { name: 'Leady bez opiekuna — otwórz CRM' })).toHaveAttribute('href', '/sprzedaz')
})

async function loginCrmOwner(page, owner) {
  await page.goto('/login', { waitUntil: 'domcontentloaded' })
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  // The login response resolves before the SPA finishes its dashboard redirect.
  // Wait for that destination before starting the explicit CRM navigation so the
  // two navigations cannot race and abort the document request in Chromium.
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })
  await expect(page.getByRole('button', { name: 'Dodaj lead' })).toBeVisible()
}

test('student office segment panel persists private definitions and evaluates saved filters', async ({ page }) => {
  const owner = await registerOwner(page)
  const fixture = JSON.parse(execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-office-segments'], { cwd: root, env: process.env, encoding: 'utf8' }))
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  const officeWorkspace = page.getByRole('region', { name: 'Warsztat segmentacji biura' })
  await expect(officeWorkspace).toBeVisible()
  await expect(officeWorkspace.getByRole('heading', { name: 'Segmentacja biura — leady i kursanci' })).toBeVisible()
  const panel = page.getByRole('region', { name: 'Segmenty kursantów biura' })
  await expect(panel).toBeVisible()
  await panel.getByLabel('Nazwa segmentu').fill('Chromium — aktywni na praktyce')
  const createFilters = panel.locator('.sales-form-grid').first()
  await createFilters.getByLabel('Statusy kursu').selectOption(['active'])
  await createFilters.getByLabel('Etap kursu').selectOption('practice')
  await createFilters.getByLabel('Kategoria prawa jazdy').fill('B')
  await createFilters.getByLabel('ID kursu').fill(fixture.course_id)
  const created = responseFor(page, '/api/v1/sales/office-segments', 'POST')
  await panel.getByRole('button', { name: 'Zapisz segment' }).click()
  expect((await created).status()).toBe(201)
  await expect(panel.getByRole('combobox', { name: 'Zapisane segmenty' })).toContainText('Chromium — aktywni na praktyce')
  await expect(panel).toContainText('Chromium — aktywni na praktyce')

  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const saved = await page.request.get('/api/v1/sales/office-segments/saved?subject_type=student', {
    headers: { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken },
  })
  expect(saved.status()).toBe(200)
  const definition = (await saved.json()).data[0]
  expect(definition).toMatchObject({
    name: 'Chromium — aktywni na praktyce',
    subject_type: 'student',
    filters: { status: ['active'], stage: 'practice', category: 'B', course_id: fixture.course_id },
    version: 1,
  })

  const evaluated = await page.request.get('/api/v1/sales/office-segments?subject_type=student&saved_segment_id=' + definition.id, {
    headers: { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken },
  })
  expect(evaluated.status()).toBe(200)
  const evaluatedPayload = await evaluated.json()
  expect(evaluatedPayload.subject_type).toBe('student')
  expect(evaluatedPayload.meta.total).toBe(1)
  expect(evaluatedPayload.data[0]).toMatchObject({ id: fixture.student_id, course_id: fixture.course_id, stage: 'practice' })
  await expect(panel).toContainText('Kursant SegmentFixture')

  const editor = panel.locator('.sales-form-grid').nth(2)
  await editor.getByLabel('Edytuj nazwę segmentu').fill('Chromium — aktywni na praktyce — zmieniony')
  const updated = responseFor(page, '/api/v1/sales/office-segments/' + definition.id, 'PATCH')
  await editor.getByRole('button', { name: 'Zapisz zmiany' }).click()
  expect((await updated).status()).toBe(200)
  await expect(panel).toContainText('Chromium — aktywni na praktyce — zmieniony')

  const archived = responseFor(page, '/api/v1/sales/office-segments/' + definition.id + '/archive', 'POST')
  page.once('dialog', dialog => dialog.accept())
  await panel.getByRole('button', { name: 'Archiwizuj segment' }).click()
  expect((await archived).status()).toBe(200)
  await expect(panel.getByRole('combobox', { name: 'Zapisane segmenty' })).not.toContainText('Chromium — aktywni na praktyce')
})

test('office daily task workspace supports priority, snooze, history and completion in Chromium', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)
  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const headers = { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() }
  const membersResponse = await page.request.get('/api/v1/sales/members', { headers })
  expect(membersResponse.status()).toBe(200)
  const membersPayload = await membersResponse.json()
  const members = membersPayload.data ?? membersPayload
  expect(members.length).toBeGreaterThan(0)
  const leadResponse = await page.request.post('/api/v1/sales/leads', {
    headers,
    data: { first_name: 'Biuro', last_name: 'Chromium Follow-up', email: 'office.chromium@example.test' },
  })
  expect(leadResponse.status()).toBe(201)
  const lead = await leadResponse.json()
  const due = '2030-05-10T10:00:00Z'
  const createTask = await page.request.post('/api/v1/sales/office-tasks', {
    headers: { ...headers, 'Idempotency-Key': randomUUID() },
    data: {
      sales_lead_id: lead.id,
      title: 'Chromium: oddzwonić po ofercie',
      due_at: due,
      priority: 3,
      assigned_membership_id: members[0].id,
    },
  })
  expect(createTask.status()).toBe(201)
  const task = await createTask.json()
  expect(task.priority).toBe(3)
  expect(task.version).toBe(1)
  await page.reload()
  const office = page.getByTestId('office-tasks-today')
  await expect(office).toBeVisible()
  await office.getByLabel('Termin').selectOption('all')
  const row = office.getByTestId('office-task-' + task.id)
  await expect(row).toContainText('Chromium: oddzwonić po ofercie')
  await expect(row).toContainText('Priorytet: 3')
  await row.getByRole('button', { name: 'Historia' }).click()
  await expect(row).toContainText('Utworzono')
  await row.getByLabel('Nowy termin snooze').fill('2030-05-12T12:00')
  await row.getByRole('button', { name: 'Odłóż' }).click()
  await expect(office).toContainText('Termin zadania odłożono.')
  await row.getByRole('button', { name: 'Historia' }).click()
  await expect(row).toContainText('Odłożono')
  const snoozed = await page.request.get('/api/v1/sales/office-tasks/' + task.id + '/history', { headers })
  expect(snoozed.status()).toBe(200)
  const events = (await snoozed.json()).data
  expect(events.map(event => event.event_type)).toEqual(['created', 'snoozed'])
  expect(events[1].previous_due_at).not.toBe(events[1].due_at)
  await row.getByRole('button', { name: 'Zakończ' }).click()
  await expect(office.getByTestId('office-task-' + task.id)).toHaveCount(0)
  const completed = await page.request.get('/api/v1/sales/office-tasks/' + task.id + '/history', { headers })
  expect((await completed.json()).data.map(event => event.event_type)).toEqual(['created', 'snoozed', 'completed'])
})

test.describe('sales CRM default-deny and enquiry lifecycle', () => {
  test.describe.configure({ mode: 'serial' })
  const scenario = {}

  test('denies by default and records an enquiry with assignment and recoverable tasks', async ({ page }) => {
    const owner = await registerOwner(page)
    await expect(page.getByRole('link', { name: 'CRM sprzedaży' })).toHaveCount(0)
    await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })
    await expect(page.getByRole('alert')).toContainText('Nie masz uprawnień')
    expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)
    expect((await page.request.get('/api/v1/sales/report')).status()).toBe(403)
    expect((await page.request.get('/api/v1/sales/office-tasks')).status()).toBe(403)
    expect((await page.request.get('/api/v1/sales/privacy-policy')).status()).toBe(403)
    expect((await page.request.get('/api/v1/sales/archived-leads')).status()).toBe(403)
    expect((await page.request.get('/api/v1/crm/communication-templates')).status()).toBe(404)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    // The fixture changes organization grants outside the authenticated HTTP request.
    // Start a fresh authenticated session so the browser cannot retain the pre-grant
    // authorization snapshot from the deliberate default-deny checks above.
    await page.context().clearCookies()
    // Reuse the canonical login flow: wait for the SPA's post-login dashboard
    // redirect to finish before navigating to the CRM. Navigating immediately
    // after the HTTP 200 races the pending redirect and Chromium aborts /sprzedaz.
    await loginCrmOwner(page, owner)
    const salesPermissions = (await page.locator('meta[name="sales-permissions"]').getAttribute('content') ?? '').split(',')
    expect(salesPermissions).toEqual(expect.arrayContaining(['sales_leads.view', 'sales_leads.create']))
    await expect(page.getByRole('button', { name: 'Dodaj lead' })).toBeVisible()
    const categoryResponse = await page.request.get('/api/v1/driving-categories')
    expect(categoryResponse.status()).toBe(200)
    const drivingCategories = await categoryResponse.json()
    const categoryB = drivingCategories.find(category => category.code === 'B')
    const categoryC = drivingCategories.find(category => category.code === 'C')
    expect(categoryB?.id).toBeTruthy()
    expect(categoryC?.id).toBeTruthy()
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await expect(page.getByLabel('Kategoria prawa jazdy')).toBeVisible()
    await page.getByLabel('Imię', { exact: true }).fill('Maria')
    await page.getByLabel('Nazwisko', { exact: true }).fill('CRM Testowa')
    await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 456')
    await page.getByLabel('E-mail', { exact: true }).fill('maria.crm@example.test')
    await page.getByLabel('Źródło zapytania').fill('web')
    await page.getByLabel('Kategoria prawa jazdy').selectOption({ label: 'B' })
    await page.getByRole('textbox', { name: 'Następny kontakt' }).fill('2030-01-15T12:00')
    await page.getByLabel('Preferowany kanał kontaktu').selectOption('sms')
    await page.getByLabel('Preferowana lokalizacja').selectOption({ label: 'Oddział CRM' })
    const created = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const createdResponse = await created
    expect(createdResponse.status()).toBe(201)
    const createdBody = await createdResponse.json()
    expect(createdBody.next_follow_up_at).not.toBeNull()
    expect(createdBody.requested_category_id).toBe(categoryB.id)
    expect(createdBody.created_at).toBeTruthy()
    expect(createdBody.updated_at).toBeTruthy()
    await expect(page.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
    const contactDetails = page.getByRole('region', { name: 'Szczegóły leada' })
    const createdAtLabel = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' }).format(new Date(value)), createdBody.created_at)
    await expect(contactDetails).toContainText('Dodano do CRM: ' + createdAtLabel)
    const rowCreatedAt = page.getByTestId('lead-list-created-at')
    const rowUpdatedAt = page.getByTestId('lead-list-updated-at')
    await expect(rowUpdatedAt.locator('time')).toHaveAttribute('datetime', createdBody.updated_at)
    await expect(rowCreatedAt).toHaveText('Dodano do CRM: ' + createdAtLabel)
    await expect(rowCreatedAt.locator('time')).toHaveAttribute('datetime', createdBody.created_at)
    await expect(contactDetails.getByRole('link', { name: 'Zadzwoń: +48 500 123 456' })).toHaveAttribute('href', 'tel:+48500123456')
    await expect(contactDetails.getByRole('link', { name: 'Wyślij e-mail: maria.crm@example.test' })).toHaveAttribute('href', 'mailto:maria.crm@example.test')
    await expect(contactDetails).toContainText('Źródło zapytania: web')
    await expect(contactDetails).toContainText('Kategoria prawa jazdy: B')
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Następny kontakt:')
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Preferowany kontakt: SMS')
    const rowChannels = page.getByTestId('lead-list-channel')
    await expect(rowChannels).toHaveText(['Preferowany kontakt: SMS'])
    await page.getByRole('button', { name: 'Edytuj dane' }).click()
    await expect(page.getByLabel('Kategoria prawa jazdy')).toHaveValue(categoryB.id)
    await expect(page.getByRole('textbox', { name: 'Następny kontakt' })).toHaveValue('2030-01-15T12:00')
    await page.getByRole('textbox', { name: 'Następny kontakt' }).fill('2030-01-16T13:30')
    await page.getByLabel('Preferowany kanał kontaktu').selectOption('email')
    const updatedLead = page.waitForResponse(response =>
      new URL(response.url()).pathname.startsWith('/api/v1/sales/leads/')
        && response.request().method() === 'PATCH',
    )
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await updatedLead).status()).toBe(200)
    const activityHistory = page.getByRole('region', { name: 'Historia aktywności' })
    await expect(activityHistory).toContainText('Utworzono zapytanie')
    await expect(activityHistory).toContainText('Zaktualizowano dane zapytania')
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Preferowany kontakt: E-mail')
    await expect(rowChannels).toHaveText(['Preferowany kontakt: E-mail'])
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Następny kontakt:')
    const leadDetails = await page.request.get('/api/v1/sales/leads/' + createdBody.id)
    expect(leadDetails.status()).toBe(200)
    let updatedLeadBody = await leadDetails.json()
    const expectedFollowUp = new Date('2030-01-16T13:30:00+01:00').toISOString()
    expect(new Date(updatedLeadBody.next_follow_up_at).toISOString()).toBe(expectedFollowUp)
    const updatedAtLabel = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' }).format(new Date(value)), updatedLeadBody.updated_at)
    await expect(contactDetails).toContainText('Ostatnia zmiana: ' + updatedAtLabel)
    await expect(rowUpdatedAt).toHaveText('Ostatnia zmiana: ' + updatedAtLabel)
    await expect(rowUpdatedAt.locator('time')).toHaveAttribute('datetime', updatedLeadBody.updated_at)
    await expect(rowCreatedAt.locator('time')).toHaveAttribute('datetime', createdBody.created_at)
    const rowAssignees = page.getByTestId('lead-list-assignee')
    await expect(rowAssignees).toHaveText(['Bez opiekuna'])
    await page.getByRole('region', { name: 'Szczegóły leada' }).getByLabel('Opiekun').selectOption({ label: 'Anna Testowa' })
    await page.getByRole('button', { name: 'Przypisz', exact: true }).click()
    await expect(page.getByText('Zapisano zmianę.', { exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Opiekun: Anna Testowa')
    await expect(rowAssignees).toHaveText(['Opiekun: Anna Testowa'])
    await page.getByLabel('Zadanie', { exact: true }).fill('Oddzwonić')
    await page.getByLabel('Termin', { exact: true }).fill('2030-01-15T12:00')
    await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
    await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
    const taskRegion = page.getByRole('region', { name: 'Szczegóły leada' })
    const taskSection = page.getByRole('region', { name: 'Zadania kontaktowe' })
    await expect(taskSection).toContainText('Oddzwonić')
    await expect(taskSection).toContainText('Otwarte')
    await expect(taskSection.getByRole('listitem').filter({ hasText: 'Oddzwonić' }).filter({ hasText: 'Otwarte' })).toHaveCount(1)
    await expect(taskSection).toContainText('Opiekun: Anna Testowa')
    await page.getByRole('button', { name: 'Kolejka kontaktów', exact: true }).click()
    const queue = page.getByRole('region', { name: 'Kolejka kontaktów' })
    await expect(queue).toContainText('Oddzwonić')
    await expect(queue).toContainText('Następny kontakt')
    await queue.getByLabel('Zakres kolejki').selectOption('mine')
    await expect(queue).toContainText('Wykonawca: Anna Testowa')
    await queue.getByLabel('Termin kontaktu').selectOption('day')
    await queue.getByLabel('Dzień kontaktu').fill('2030-01-15')
    await expect(queue.getByRole('listitem')).toHaveCount(1)
    await expect(queue).toContainText('Oddzwonić')
    await queue.getByRole('button', { name: 'Otwórz · Maria CRM Testowa' }).click()
    await expect(taskRegion).toBeFocused()
    await expect(taskRegion).toContainText('Oddzwonić')
    await page.getByRole('button', { name: 'Ukryj kolejkę kontaktów' }).click()
    const taskPath = '/api/v1/sales/leads/' + createdBody.id + '/tasks'
    await page.route(url => url.pathname === taskPath, route => route.abort('failed'), { times: 2 })
    await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria CRM Testowa' }).click()
    const retryTasks = taskRegion.getByRole('button', { name: 'Ponów pobieranie zadań' })
    await expect(retryTasks).toBeEnabled()
    await expect(taskSection.getByTestId('lead-task-counts')).toHaveCount(0)
    await expect(taskSection.getByRole('alert')).toHaveCount(1)
    await expect(taskSection.getByRole('alert')).toContainText('Nie udało się pobrać zadań kontaktowych.')
    const taskDraft = page.getByLabel('Zadanie', { exact: true })
    await taskDraft.fill('Zachowany szkic')
    const taskRequests = []
    const observeTasks = request => {
      const path = new URL(request.url()).pathname
      if (path.startsWith('/api/v1/sales/leads')) taskRequests.push([request.method(), path])
    }
    page.on('request', observeTasks)
    const failedRetry = page.waitForEvent('requestfailed', request => new URL(request.url()).pathname === taskPath)
    await retryTasks.click()
    await failedRetry
    await expect(retryTasks).toBeEnabled()
    await expect(taskDraft).toHaveValue('Zachowany szkic')
    const taskRecovery = responseFor(page, taskPath)
    await retryTasks.click()
    expect((await taskRecovery).status()).toBe(200)
    await expect(retryTasks).toHaveCount(0)
    await expect(taskSection.getByTestId('lead-task-counts')).toHaveText('Otwarte: 1 · W tym zaległe: 0')
    await expect(taskRegion.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
    await expect(taskDraft).toHaveValue('Zachowany szkic')
    await expect(taskSection.getByRole('listitem').filter({ hasText: 'Oddzwonić' }).filter({ hasText: 'Otwarte' })).toHaveCount(1)
    page.off('request', observeTasks)
    expect(taskRequests).toEqual([['GET', taskPath], ['GET', taskPath]])
    scenario.owner = owner
    scenario.categoryB = categoryB
    scenario.categoryC = categoryC
    scenario.createdBody = createdBody
    scenario.updatedLeadBody = updatedLeadBody
    scenario.expectedFollowUp = expectedFollowUp
  })

  test('audits lead transitions, converts without creating a course and preserves a second enquiry', async ({ page }) => {
    const { owner, categoryB, categoryC, createdBody, expectedFollowUp } = scenario
    let updatedLeadBody = scenario.updatedLeadBody
    await loginCrmOwner(page, owner)
    const leadList = page.getByRole('region', { name: 'Lista leadów' })
    await leadList.getByRole('button', { name: 'Maria CRM Testowa' }).click()
    const taskRegion = page.getByRole('region', { name: 'Szczegóły leada' })
    const taskSection = page.getByRole('region', { name: 'Zadania kontaktowe' })
    const rowCreatedAt = page.getByTestId('lead-list-created-at')
    await expect(taskRegion.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
    await expect(taskSection.getByRole('listitem').filter({ hasText: 'Oddzwonić' }).filter({ hasText: 'Otwarte' })).toHaveCount(1)
    await taskSection.getByRole('button', { name: 'Zakończ' }).click()
    await expect(taskSection.getByRole('listitem').filter({ hasText: 'Oddzwonić' }).filter({ hasText: 'Wykonane' })).toHaveCount(1)
    await page.getByLabel('Zadanie', { exact: true }).fill('Potwierdzić termin')
    await page.getByLabel('Termin', { exact: true }).fill('2030-01-17T12:00')
    await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
    await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
    await expect(taskSection).toContainText('Potwierdzić termin')
    await taskSection.getByRole('button', { name: 'Anuluj zadanie' }).click()
    await expect(taskSection.getByRole('listitem').filter({ hasText: 'Potwierdzić termin' }).filter({ hasText: 'Anulowane' })).toHaveCount(1)
    const transitionForm = page.getByTestId('lead-status-transition-form')
    await transitionForm.getByLabel('Nowy etap').selectOption('qualified')
    await expect(page.getByRole('button', { name: 'Zmień etap' })).toBeEnabled()
    await page.getByRole('button', { name: 'Zmień etap' }).click()
    await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Zakwalifikowany')
    const activity = page.getByRole('region', { name: 'Historia aktywności' })
    await expect(activity).toContainText('Zmiana etapu: Nowy → Zakwalifikowany')
    await page.getByLabel('Nowy etap').selectOption('lost')
    await transitionForm.getByLabel('Powód').selectOption({ label: 'Cena' })
    await page.getByRole('button', { name: 'Zmień etap' }).click()
    await expect(activity).toContainText('Zmiana etapu: Zakwalifikowany → Utracony — Powód: Cena')
    await page.getByLabel('Nowy etap').selectOption('new')
    await transitionForm.getByLabel('Powód').selectOption({ label: 'Nowe informacje' })
    await page.getByRole('button', { name: 'Zmień etap' }).click()
    await expect(activity).toContainText('Zmiana etapu: Utracony → Nowy — Powód: Nowe informacje')
    const reopenedDetails = await page.request.get('/api/v1/sales/leads/' + createdBody.id)
    expect(reopenedDetails.status()).toBe(200)
    expect((await reopenedDetails.json()).next_follow_up_at).toBeNull()
    await page.getByRole('button', { name: 'Edytuj dane' }).click()
    const reopenedFollowUp = page.getByRole('textbox', { name: 'Następny kontakt' })
    await expect(reopenedFollowUp).toHaveValue('')
    await reopenedFollowUp.fill('2030-01-16T13:30')
    const rescheduledLead = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/v1/sales/leads/' + createdBody.id
        && response.request().method() === 'PATCH',
    )
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await rescheduledLead).status()).toBe(200)
    await expect(page.getByText('Zapisano lead.', { exact: true })).toBeVisible()
    const rescheduledDetails = await page.request.get('/api/v1/sales/leads/' + createdBody.id)
    expect(rescheduledDetails.status()).toBe(200)
    updatedLeadBody = await rescheduledDetails.json()
    expect(new Date(updatedLeadBody.next_follow_up_at).toISOString()).toBe(expectedFollowUp)
    await page.getByLabel('Nowy etap').selectOption('qualified')
    await page.getByRole('button', { name: 'Zmień etap' }).click()
    await expect(activity).toContainText('Zmiana etapu: Nowy → Zakwalifikowany')
    await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
    await expect(page.getByText('Brak pasujących kursantów.')).toBeVisible()
    const categoryConfirmation = page.getByLabel('Potwierdź kategorię przy konwersji')
    await expect(categoryConfirmation).toBeVisible()
    await categoryConfirmation.selectOption(categoryC.id)
    page.once('dialog', dialog => {
      expect(dialog.message()).toContain('Kategoria wskazana w zapytaniu: B')
      expect(dialog.message()).toContain('Kategoria potwierdzona: C')
      expect(dialog.message()).toContain('Kategoria zapytania pozostanie zachowana w historii; potwierdzona kategoria będzie zapisana w audycie')
      return dialog.accept()
    })
    await page.getByRole('button', { name: 'Utwórz kursanta' }).click()
    await expect(page.getByRole('link', { name: 'Otwórz profil kursanta' })).toBeVisible()
    const studentUrl = await page.getByRole('link', { name: 'Otwórz profil kursanta' }).getAttribute('href')
    const studentId = studentUrl.split('/').pop()
    const studentResponse = await page.request.get('/api/v1/students/' + studentId)
    expect(studentResponse.status()).toBe(200)
    const student = await studentResponse.json()
    const locationsResponse = await page.request.get('/api/v1/locations')
    expect(locationsResponse.status()).toBe(200)
    const branch = (await locationsResponse.json()).find(location => location.name === 'Oddział CRM')
    expect(branch).toBeTruthy()
    expect(student.default_location_id).toBe(branch.id)
    const convertedLead = await page.request.get('/api/v1/sales/leads/' + createdBody.id)
    expect(convertedLead.status()).toBe(200)
    expect((await convertedLead.json()).requested_category_id).toBe(categoryB.id)
    const courseHandoff = page.getByRole('link', { name: 'Przejdź do formularza kursu' })
    await expect(courseHandoff).toHaveAttribute('href', `/kursanci/${studentId}?create_course=1&driving_category_code=C`)
    await courseHandoff.click()
    await expect(page.getByLabel('Kategoria *')).toHaveValue('C')
    await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Maria')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Ponowne zapytanie')
    await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 456')
    await page.getByLabel('Kategoria prawa jazdy').selectOption({ label: 'C' })
    await page.getByLabel('Preferowany kanał kontaktu').selectOption('sms')
    const secondCreated = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const secondCreatedResponse = await secondCreated
    expect(secondCreatedResponse.status()).toBe(201)
    const secondCreatedBody = await secondCreatedResponse.json()
    expect(secondCreatedBody.requested_category_id).toBe(categoryC.id)
    await expect(rowCreatedAt).toHaveCount(2)
    const secondRowTime = page.getByRole('listitem').filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-created-at').locator('time')
    await expect(secondRowTime).toHaveAttribute('datetime', secondCreatedBody.created_at)
    execFileSync('php', [
      'tests/Browser/sales-crm-fixture.php',
      owner.email,
      createdBody.id,
      '2030-01-10 12:00:00',
      secondCreatedBody.id,
      '2030-01-20 12:00:00',
    ], { cwd: root, env: process.env })
    scenario.updatedLeadBody = updatedLeadBody
    scenario.studentUrl = studentUrl
    scenario.secondCreatedBody = secondCreatedBody
  })

  test('filters the lead list consistently across ownership, source, status, category and contact channel', async ({ page }) => {
    const { owner, categoryB, categoryC, updatedLeadBody } = scenario
    await loginCrmOwner(page, owner)
    const leadList = page.getByRole('region', { name: 'Lista leadów' })
    const secondLead = leadList.getByRole('button', { name: 'Maria Ponowne zapytanie' })
    await expect(secondLead).toBeVisible()
    await secondLead.click()
    const rowAssignees = page.getByTestId('lead-list-assignee')
    const secondRowTime = page.getByRole('listitem').filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-created-at').locator('time')
    await expect(page.getByRole('heading', { name: 'Maria Ponowne zapytanie' })).toBeVisible()
    await page.getByRole('button', { name: 'Odśwież listę' }).click()
    await expect.poll(async () => Date.parse(await secondRowTime.getAttribute('datetime'))).toBe(Date.parse('2030-01-20T12:00:00Z'))
    await expect(page.getByRole('heading', { name: 'Maria Ponowne zapytanie' })).toBeVisible()
    const leadRows = page.getByRole('region', { name: 'Lista leadów' }).locator('li button')
    const leadItems = page.getByRole('region', { name: 'Lista leadów' }).getByRole('listitem')
    await expect(leadItems.filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-assignee')).toHaveText('Bez opiekuna')
    await expect(leadItems.filter({ hasText: 'Maria CRM Testowa' }).getByTestId('lead-list-assignee')).toHaveText('Opiekun: Anna Testowa')
    await expect(leadItems.filter({ hasText: 'Maria CRM Testowa' }).getByTestId('lead-list-channel')).toHaveText('Preferowany kontakt: E-mail')
    await expect(leadItems.filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-channel')).toHaveText('Preferowany kontakt: SMS')
    const rowLocations = page.getByTestId('lead-list-location')
    await expect(leadItems.filter({ hasText: 'Maria CRM Testowa' }).getByTestId('lead-list-location')).toHaveText('Preferowana lokalizacja: Oddział CRM')
    await expect(leadItems.filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-location')).toHaveCount(0)
    const webSource = leadItems.filter({ hasText: 'Maria CRM Testowa' }).getByTestId('lead-list-source')
    const missingSource = leadItems.filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-source')
    await expect(webSource).toHaveText('Źródło zapytania: web')
    await expect(missingSource).toHaveCount(0)
    const rowCategories = page.getByTestId('lead-list-category')
    const rowChannels = page.getByTestId('lead-list-channel')
    const rowCreatedAt = page.getByTestId('lead-list-created-at')
    const rowUpdatedAt = page.getByTestId('lead-list-updated-at')
    await expect(leadItems.filter({ hasText: 'Maria CRM Testowa' }).getByTestId('lead-list-category')).toHaveText('Kategoria prawa jazdy: B')
    await expect(leadItems.filter({ hasText: 'Maria Ponowne zapytanie' }).getByTestId('lead-list-category')).toHaveText('Kategoria prawa jazdy: C')
    const listedFollowUp = page.getByTestId('lead-list-follow-up')
    await expect(listedFollowUp).toHaveCount(1)
    await expect(listedFollowUp.locator('time')).toHaveAttribute('datetime', updatedLeadBody.next_follow_up_at)
    await expect(listedFollowUp).toContainText('13:30')
    await expect(listedFollowUp).not.toContainText('Po terminie')
    const currentLead = page.getByRole('region', { name: 'Lista leadów' }).locator('li button[aria-current="true"]')
    await expect(currentLead).toHaveText(['Maria Ponowne zapytanie'])
    await expect(currentLead).toHaveCSS('text-decoration-line', 'underline')
    const statusFilter = page.getByTestId('sales-lead-status-filter')
    const assigneeFilter = page.getByLabel('Przypisany opiekun')
    const assigneeId = await assigneeFilter.locator('option', { hasText: 'Anna Testowa' }).getAttribute('value')
    expect(assigneeId).toBeTruthy()
    await assigneeFilter.selectOption({ label: 'Anna Testowa' })
    const assignedResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('assigned_membership_id') === assigneeId
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await assignedResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await expect(currentLead).toHaveCount(0)
    await expect(rowAssignees).toHaveText(['Opiekun: Anna Testowa'])
    const leadRange = page.getByTestId('sales-lead-range')
    await expect(leadRange).toHaveText('1–1 z 1')
    const appliedFilters = page.getByRole('region', { name: 'Lista leadów' }).getByTestId('sales-applied-filter-count')
    await expect(appliedFilters).toHaveText('Zastosowane filtry: 1')
    await assigneeFilter.selectOption('')
    await expect(appliedFilters).toHaveText('Zastosowane filtry: 1')
    const unassignedFilterResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('assigned_membership_id')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await unassignedFilterResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    const sourceFilter = page.getByLabel('Filtruj według źródła')
    await sourceFilter.fill('WEB')
    const sourceResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('source_code') === 'WEB'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await sourceResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await expect(webSource).toHaveText('Źródło zapytania: web')
    await sourceFilter.fill('')
    const clearSourceResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('source_code')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await clearSourceResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    await expect(webSource).toHaveText('Źródło zapytania: web')
    await expect(missingSource).toHaveCount(0)
    await page.getByRole('button', { name: 'Pokaż nowe leady' }).click()
    await expect(statusFilter).toHaveValue('new')
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie'])
    await page.getByRole('button', { name: 'Pokaż wszystkie etapy' }).click()
    await expect(statusFilter).toHaveValue('')
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    const categoryFilter = page.getByLabel('Filtruj według kategorii')
    await categoryFilter.selectOption(categoryB.id)
    const categoryBResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('requested_category_id') === categoryB.id
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await categoryBResponse).status()).toBe(200)
    await expect(rowCategories).toHaveText(['Kategoria prawa jazdy: B'])
    await expect(rowLocations).toHaveText(['Preferowana lokalizacja: Oddział CRM'])
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await categoryFilter.selectOption(categoryC.id)
    const categoryCResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('requested_category_id') === categoryC.id
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await categoryCResponse).status()).toBe(200)
    await expect(rowCategories).toHaveText(['Kategoria prawa jazdy: C'])
    await expect(rowLocations).toHaveCount(0)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie'])
    await categoryFilter.selectOption('')
    const clearedCategoryResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('requested_category_id')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await clearedCategoryResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    expect((await page.request.get('/api/v1/sales/leads?requested_category_id=not-a-uuid')).status()).toBe(422)
    const contactChannelFilter = page.getByLabel('Filtruj według kanału kontaktu')
    await contactChannelFilter.selectOption('email')
    const emailChannelResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('preferred_contact_channel') === 'email'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await emailChannelResponse).status()).toBe(200)
    await expect(rowChannels).toHaveText(['Preferowany kontakt: E-mail'])
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await contactChannelFilter.selectOption('sms')
    const smsChannelResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('preferred_contact_channel') === 'sms'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await smsChannelResponse).status()).toBe(200)
    await expect(rowChannels).toHaveText(['Preferowany kontakt: SMS'])
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie'])
    await contactChannelFilter.selectOption('')
    const clearedChannelResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('preferred_contact_channel')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await clearedChannelResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    expect((await page.request.get('/api/v1/sales/leads?preferred_contact_channel=carrier')).status()).toBe(422)
    const [earlierDate, laterDate] = await page.evaluate(() => {
      const formatter = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' })
      return ['2030-01-10T12:00:00Z', '2030-01-20T12:00:00Z'].map(value => 'Dodano do CRM: ' + formatter.format(new Date(value)))
    })
    await expect(rowCreatedAt).toHaveText([laterDate, earlierDate])
    await expect(rowUpdatedAt).toHaveCount(2)
    const createdFromFilter = page.getByLabel('Dodano od', { exact: true })
    const createdToFilter = page.getByLabel('Dodano do', { exact: true })
    await createdFromFilter.fill('2030-01-15')
    await createdToFilter.fill('2030-01-31')
    const boundedDateResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('created_from') === '2030-01-15'
        && url.searchParams.get('created_to') === '2030-01-31'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await boundedDateResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie'])
    await expect(rowCreatedAt).toHaveText([laterDate])
    await createdToFilter.fill('')
    const lowerBoundResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('created_from') === '2030-01-15'
        && !url.searchParams.has('created_to')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await lowerBoundResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie'])
    await createdFromFilter.fill('')
    await createdToFilter.fill('2030-01-10')
    const upperBoundResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('created_from')
        && url.searchParams.get('created_to') === '2030-01-10'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await upperBoundResponse).status()).toBe(200)
    await expect(rowCreatedAt).toHaveText([earlierDate])
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await createdToFilter.fill('')
    const clearedDateResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('created_from')
        && !url.searchParams.has('created_to')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await clearedDateResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    expect((await page.request.get('/api/v1/sales/leads?created_from=2030-01-31&created_to=2030-01-01')).status()).toBe(422)
    expect((await page.request.get('/api/v1/sales/leads?created_from=2030-02-30')).status()).toBe(422)
    const followUpFilter = page.getByLabel('Termin kontaktu')
    const activeShortcut = page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { pressed: true })
    await expect(activeShortcut).toHaveText(['Wszystkie terminy'])
    await expect(activeShortcut).toHaveCSS('font-weight', '700')
    await followUpFilter.selectOption('upcoming')
    const upcomingResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('overdue') === 'false'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await upcomingResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await expect(activeShortcut).toHaveText(['Pokaż nadchodzące kontakty'])
    await followUpFilter.selectOption('overdue')
    await expect(activeShortcut).toHaveText(['Pokaż nadchodzące kontakty'])
    const overdueResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('overdue') === 'true'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await overdueResponse).status()).toBe(200)
    await expect(leadRows).toHaveCount(0)
    const noMatches = page.getByRole('region', { name: 'Lista leadów' }).getByText('Brak leadów spełniających kryteria. Zmień lub wyczyść filtry.', { exact: true })
    await expect(noMatches).toBeVisible()
    await followUpFilter.selectOption('all')
    await expect(activeShortcut).toHaveText(['Pokaż zaległe kontakty'])
    await expect(noMatches).toBeVisible()
    const allFollowUpsResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !url.searchParams.has('overdue')
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await allFollowUpsResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    await page.getByRole('button', { name: 'Pokaż nadchodzące kontakty' }).click()
    await expect(followUpFilter).toHaveValue('upcoming')
    await expect(leadRows).toHaveText(['Maria CRM Testowa'])
    await followUpFilter.selectOption('all')
    await page.getByLabel('Sortuj według').selectOption('last_name')
    await page.getByLabel('Kierunek sortowania').selectOption('asc')
    const ascendingResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('sort') === 'last_name'
        && url.searchParams.get('direction') === 'asc'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await ascendingResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria CRM Testowa', 'Maria Ponowne zapytanie'])
    await page.getByLabel('Kierunek sortowania').selectOption('desc')
    const descendingResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('sort') === 'last_name'
        && url.searchParams.get('direction') === 'desc'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await descendingResponse).status()).toBe(200)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
  
  })

  test('resets compound filters and verifies duplicate controls, reporting and contact history', async ({ page }) => {
    const { owner, categoryB, categoryC, studentUrl } = scenario
    await loginCrmOwner(page, owner)
    const leadRows = page.getByRole('region', { name: 'Lista leadów' }).locator('li button')
    const rowAssignees = page.getByTestId('lead-list-assignee')
    const leadRange = page.getByTestId('sales-lead-range')
    const appliedFilters = page.getByRole('region', { name: 'Lista leadów' }).getByTestId('sales-applied-filter-count')
    const currentLead = page.getByRole('region', { name: 'Lista leadów' }).locator('li button[aria-current="true"]')
    const statusFilter = page.getByTestId('sales-lead-status-filter')
    const assigneeFilter = page.getByLabel('Przypisany opiekun')
    const assigneeId = await assigneeFilter.locator('option', { hasText: 'Anna Testowa' }).getAttribute('value')
    expect(assigneeId).toBeTruthy()
    const sourceFilter = page.getByLabel('Filtruj według źródła')
    const categoryFilter = page.getByLabel('Filtruj według kategorii')
    const contactChannelFilter = page.getByLabel('Filtruj według kanału kontaktu')
    const followUpFilter = page.getByLabel('Termin kontaktu')
    const activeShortcut = page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { pressed: true })
    const noMatches = page.getByRole('region', { name: 'Lista leadów' }).getByText('Brak leadów spełniających kryteria. Zmień lub wyczyść filtry.', { exact: true })
    const taskRegion = page.getByRole('region', { name: 'Szczegóły leada' })
    await page.getByLabel('Sortuj według').selectOption('last_name')
    await page.getByLabel('Kierunek sortowania').selectOption('desc')
    await leadRows.filter({ hasText: 'Maria Ponowne zapytanie' }).click()
    await expect(currentLead).toHaveText(['Maria Ponowne zapytanie'])
    await page.getByLabel('Szukaj leadów').fill('brak-takiego-leada')
    await statusFilter.selectOption('lost')
    await assigneeFilter.selectOption(assigneeId)
    await sourceFilter.fill('no-such-source')
    await categoryFilter.selectOption(categoryC.id)
    await contactChannelFilter.selectOption('sms')
    await page.getByLabel('Dodano od', { exact: true }).fill('2030-01-01')
    await page.getByLabel('Dodano do', { exact: true }).fill('2030-12-31')
    await followUpFilter.selectOption('overdue')
    await expect(appliedFilters).toHaveCount(0)
    const filteredResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && url.searchParams.get('q') === 'brak-takiego-leada'
        && url.searchParams.get('status') === 'lost'
        && url.searchParams.get('assigned_membership_id') === assigneeId
        && url.searchParams.get('source_code') === 'no-such-source'
        && url.searchParams.get('requested_category_id') === categoryC.id
        && url.searchParams.get('preferred_contact_channel') === 'sms'
        && url.searchParams.get('created_from') === '2030-01-01'
        && url.searchParams.get('created_to') === '2030-12-31'
        && url.searchParams.get('overdue') === 'true'
        && url.searchParams.get('sort') === 'last_name'
        && url.searchParams.get('direction') === 'desc'
    })
    await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
    expect((await filteredResponse).status()).toBe(200)
    await expect(leadRows).toHaveCount(0)
  
    await expect(noMatches).toBeVisible()
    await expect(leadRange).toHaveCount(0)
    await expect(appliedFilters).toHaveText('Zastosowane filtry: 9')
    const filterGroup = page.getByRole('group', { name: 'Aktywne filtry' })
    await expect(filterGroup.getByRole('button')).toHaveCount(9)
    for (const label of ['Fraza: brak-takiego-leada', 'Etap: Utracony', 'Opiekun: Anna Testowa', 'Źródło: no-such-source', 'Kategoria: C', 'Kontakt: SMS', 'Dodano od: 2030-01-01', 'Dodano do: 2030-12-31', 'Zaległe kontakty']) {
      await expect(filterGroup.getByRole('button', { name: 'Usuń filtr: ' + label, exact: true })).toBeVisible()
    }
    const resetFiltersResponse = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/sales/leads'
        && response.request().method() === 'GET'
        && !['q', 'status', 'assigned_membership_id', 'source_code', 'requested_category_id', 'preferred_contact_channel', 'created_from', 'created_to', 'overdue'].some(key => url.searchParams.has(key))
        && url.searchParams.get('page') === '1'
        && url.searchParams.get('sort') === 'last_name'
        && url.searchParams.get('direction') === 'desc'
    })
    await page.getByRole('button', { name: 'Wyczyść filtry' }).click()
    expect((await resetFiltersResponse).status()).toBe(200)
    await expect(filterGroup).toHaveCount(0)
    await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
    await expect(page.getByLabel('Szukaj leadów')).toHaveValue('')
    await expect(noMatches).toHaveCount(0)
    await expect(currentLead).toHaveText(['Maria Ponowne zapytanie'])
    await leadRows.filter({ hasText: 'Maria CRM Testowa' }).click()
    await expect(currentLead).toHaveText(['Maria CRM Testowa'])
    const stageSelector = taskRegion.getByLabel('Stan zadań')
    await stageSelector.selectOption('completed')
    await expect(stageSelector).toHaveValue('completed')
    await leadRows.filter({ hasText: 'Maria Ponowne zapytanie' }).click()
    await expect(stageSelector).toHaveValue('all')
    await expect(currentLead).toHaveText(['Maria Ponowne zapytanie'])
    await expect(leadRange).toHaveText('1–2 z 2')
    await expect(appliedFilters).toHaveCount(0)
    await expect(statusFilter).toHaveValue('')
    await expect(assigneeFilter).toHaveValue('')
    await expect(sourceFilter).toHaveValue('')
    await expect(categoryFilter).toHaveValue('')
    await expect(contactChannelFilter).toHaveValue('')
    await expect(page.getByLabel('Dodano od', { exact: true })).toHaveValue('')
    await expect(page.getByLabel('Dodano do', { exact: true })).toHaveValue('')
    await expect(followUpFilter).toHaveValue('all')
    await expect(activeShortcut).toHaveText(['Wszystkie terminy'])
    await expect(page.getByLabel('Sortuj według')).toHaveValue('last_name')
    await expect(page.getByLabel('Kierunek sortowania')).toHaveValue('desc')
  
    await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
    await expect(page.getByRole('button', { name: 'Utwórz kursanta' })).toBeDisabled()
    const distinct = page.getByLabel('Potwierdzam, że to inna osoba')
    await distinct.check()
    await expect(page.getByRole('button', { name: 'Utwórz kursanta' })).toBeEnabled()
    await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
    await expect(distinct).not.toBeChecked()
    await expect(page.getByRole('button', { name: 'Utwórz kursanta' })).toBeDisabled()
    await page.getByLabel('Istniejący kursant').selectOption({ label: 'Maria CRM Testowa' })
    await page.getByLabel('Potwierdź kategorię przy konwersji').selectOption(categoryC.id)
    page.once('dialog', dialog => dialog.accept())
    await page.getByRole('button', { name: 'Powiąż kursanta' }).click()
    await expect(page.getByRole('link', { name: 'Otwórz profil kursanta' })).toHaveAttribute('href', studentUrl)
    await page.getByRole('button', { name: 'Pokaż raport sprzedaży' }).click()
    await expect(page.getByTestId('sales-report-total')).toHaveText('2')
    await expect(page.getByTestId('sales-report-converted')).toHaveText('2')
    await expect(page.getByTestId('sales-report-overdue')).toHaveText('0')
    await expect(page.getByRole('region', { name: 'Raport sprzedaży' })).toContainText('web: 1')
    await expect(page.getByRole('region', { name: 'Raport sprzedaży' })).toContainText('E-mail: 1')
    await expect(page.getByRole('region', { name: 'Raport sprzedaży' })).toContainText('Nie podano: 1')
    await expect(page.getByRole('region', { name: 'Raport sprzedaży' })).toContainText(categoryB.label + ': 1')
    await expect(page.getByRole('region', { name: 'Raport sprzedaży' })).toContainText(categoryC.label + ': 1')
    const sourceDrilldown = page.getByTestId('sales-report-drilldown-source-web')
    await expect(sourceDrilldown).toBeVisible()
    await expect(sourceDrilldown).toBeEnabled()
    const sourceLeads = responseFor(page, '/api/v1/sales/leads')
    await sourceDrilldown.click()
    const sourceResponse = await sourceLeads
    expect(sourceResponse.status()).toBe(200)
    expect(new URL(sourceResponse.url()).searchParams.get('source_code')).toBe('web')
    expect((await sourceResponse.json()).data).toHaveLength(1)
    await expect(page.getByRole('region', { name: 'Lista leadów' })).toContainText('Maria')
    const funnel = page.getByRole('region', { name: 'Lejek i czas etapów' })
    await expect(funnel).toContainText('Dotarcie do etapu')
    await expect(funnel).toContainText('Średni czas na bieżącym etapie')
    await expect(funnel).toContainText('Przejścia między etapami')
    const cohorts = page.getByRole('region', { name: 'Kohorty pozyskania' })
    await expect(cohorts).toContainText('Przepływ kohort od pozyskania do konwersji')
    await expect(cohorts.getByRole('table')).toBeVisible()
    const nextActions = page.getByRole('region', { name: 'Kontrola następnych czynności' })
    await expect(nextActions).toContainText('Bez zaplanowanego kontaktu')
    await expect(nextActions).toContainText('Leady po terminie')
    await expect(nextActions).toContainText('Zaplanowane kontakty')
    const contacts = page.getByRole('region', { name: 'Historia kontaktów' })
    await contacts.getByRole('button', { name: 'Historia kontaktów' }).click()
    await expect(contacts).toContainText('Brak wpisów kontaktu.')
    await contacts.getByRole('button', { name: 'Dodaj wpis kontaktu' }).click()
    await contacts.getByLabel('Czas zdarzenia').fill('2026-09-11T09:10')
    await contacts.getByLabel('Kanał zdarzenia').selectOption('phone')
    await contacts.getByLabel('Kierunek').selectOption('outbound')
    await contacts.getByLabel('Wynik kontaktu').selectOption('no_answer')
    await contacts.getByRole('button', { name: 'Zapisz wpis' }).click()
    await expect(contacts.getByRole('listitem')).toContainText('Brak odpowiedzi')
    await contacts.getByRole('button', { name: 'Skoryguj wpis' }).click()
    await contacts.getByLabel('Wynik kontaktu').selectOption('message_left')
    await contacts.getByLabel('Powód korekty').selectOption('classification')
    await contacts.getByRole('button', { name: 'Zapisz wpis' }).click()
    await expect(contacts.getByRole('listitem')).toHaveCount(2)
    await expect(contacts.getByRole('listitem').first()).toContainText('Zostawiono wiadomość')
    await expect(contacts.getByRole('listitem').last()).toContainText('Zastąpiono wpisem')
    await page.getByRole('link', { name: 'Otwórz profil kursanta' }).click()
    const caseHistory = page.getByRole('region', { name: 'Oś sprawy' })
    await caseHistory.getByRole('button', { name: 'Pokaż oś sprawy' }).click()
    await expect(caseHistory).toContainText('Biuro · oczekiwanie na zapis na kurs')
    await expect(caseHistory).toContainText('Sprzedaż · historia osoby')
    await expect(caseHistory).toContainText('Zapisany')
    await expect(caseHistory).toContainText('Kontakt po korekcie')
    await expect(caseHistory).toContainText('Telefon · Wychodzący · Zostawiono wiadomość')
    await expect(caseHistory).not.toContainText('Brak odpowiedzi')
    await expect(caseHistory).toContainText('Opiekun sprzedaży: Bez przypisania → Anna Testowa')
    await expect(caseHistory).toContainText('Operator: Anna Testowa')
    await expect(page.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
  })
})

test('sales CRM shows the actual lead range on full and partial pages', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  async function seedRangeLead(index) {
    const created = await page.request.post('/api/v1/sales/leads', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken,
        'Idempotency-Key': randomUUID(),
      },
      data: {
        first_name: 'Anna',
        last_name: (index === 51 ? 'Inna' : 'Testowa') + String.fromCharCode(65 + index % 26) + (index < 26 ? 'A' : 'B'),
        email: 'range' + index + '@example.test',
      },
    })
    expect(created.status()).toBe(201)
  }
  for (let index = 0; index < 26; index++) await seedRangeLead(index)
  const firstRangeRefresh = responseFor(page, '/api/v1/sales/leads')
  await page.getByRole('button', { name: 'Odśwież listę' }).click()
  expect((await firstRangeRefresh).status()).toBe(200)
  const list = page.getByRole('region', { name: 'Lista leadów' })
  const range = list.getByTestId('sales-lead-range')
  const rows = list.locator('li button')
  const next = list.getByRole('button', { name: 'Następna' })
  await expect(range).toHaveText('1–25 z 26')
  await expect(rows).toHaveCount(25)
  await next.click()
  await expect(range).toHaveText('26–26 z 26')
  await expect(rows).toHaveCount(1)
  await expect(next).toBeDisabled()
  await list.getByRole('button', { name: 'Poprzednia' }).click()
  await expect(range).toHaveText('1–25 z 26')
  await expect(rows).toHaveCount(25)

  for (let index = 26; index < 52; index++) await seedRangeLead(index)
  const secondRangeRefresh = responseFor(page, '/api/v1/sales/leads')
  await page.getByRole('button', { name: 'Odśwież listę' }).click()
  expect((await secondRangeRefresh).status()).toBe(200)
  await expect(range).toHaveText('1–25 z 52')
  const search = page.getByLabel('Szukaj leadów')
  await search.fill('Testowa')
  await page.getByLabel('Sortuj według').selectOption('last_name')
  await page.getByLabel('Kierunek sortowania').selectOption('asc')
  await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
  await expect(range).toHaveText('1–25 z 51')
  const first = list.getByRole('button', { name: 'Pierwsza strona' })
  const last = list.getByRole('button', { name: 'Ostatnia strona' })
  await expect(first).toBeDisabled()
  await search.fill('Inna')
  await page.getByLabel('Kierunek sortowania').selectOption('desc')
  async function jump(button, target) {
    const response = responseFor(page, '/api/v1/sales/leads')
    await button.click()
    const result = await response
    expect(result.status()).toBe(200)
    const params = new URL(result.url()).searchParams
    expect(params.get('page')).toBe(target)
    expect(params.get('q')).toBe('Testowa')
    expect(params.get('sort')).toBe('last_name')
    expect(params.get('direction')).toBe('asc')
    return result.url()
  }
  await jump(last, '3')
  await expect(range).toHaveText('51–51 z 51')
  await expect(rows).toHaveCount(1)
  await expect(last).toBeDisabled()
  await jump(first, '1')
  await expect(range).toHaveText('1–25 z 51')
  await expect(rows).toHaveCount(25)
  await expect(first).toBeDisabled()
  await expect(search).toHaveValue('Inna')

  const pageSize = list.getByLabel('Leadów na stronie')
  await expect(pageSize).toHaveValue('25')
  async function resize(size) {
    const response = responseFor(page, '/api/v1/sales/leads')
    await pageSize.selectOption(String(size))
    const result = await response
    expect(result.status()).toBe(200)
    const params = new URL(result.url()).searchParams
    expect(params.get('page')).toBe('1')
    expect(params.get('per_page')).toBe(String(size))
    expect(params.get('q')).toBe('Testowa')
    expect(params.get('sort')).toBe('last_name')
    expect(params.get('direction')).toBe('asc')
    await expect(range).toHaveText('1–' + size + ' z 51')
    await expect(rows).toHaveCount(size)
    await expect(first).toBeDisabled()
    await expect(pageSize).toHaveValue(String(size))
  }
  await resize(10)
  await jump(last, '6')
  await expect(range).toHaveText('51–51 z 51')
  await expect(rows).toHaveCount(1)
  await resize(50)
  await jump(last, '2')
  await expect(range).toHaveText('51–51 z 51')
  await resize(25)
  await expect(search).toHaveValue('Inna')
  await resize(10)
  await jump(last, '6')
  await expect(range).toHaveText('51–51 z 51')
  const pressedShortcut = list.getByRole('button', { pressed: true })
  const allDates = list.getByRole('button', { name: 'Wszystkie terminy', exact: true })
  await expect(allDates).toBeDisabled()
  const shortcut = list.getByRole('button', { name: 'Pokaż zaległe kontakty' })
  const overdueRequest = responseFor(page, '/api/v1/sales/leads')
  await shortcut.click()
  const overdueResult = await overdueRequest
  expect(overdueResult.status()).toBe(200)
  const applied = new URL(overdueResult.url()).searchParams
  expect(applied.get('overdue')).toBe('true')
  expect(applied.get('page')).toBe('1')
  expect(applied.get('per_page')).toBe('10')
  expect(applied.get('q')).toBe('Testowa')
  expect(applied.get('sort')).toBe('last_name')
  expect(applied.get('direction')).toBe('asc')
  await expect(page.getByLabel('Termin kontaktu')).toHaveValue('overdue')
  await expect(allDates).toBeEnabled()
  await expect(pressedShortcut).toHaveText(['Pokaż zaległe kontakty'])
  await expect(search).toHaveValue('Inna')
  await expect(rows).toHaveCount(0)
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: 2')
  const repeated = responseFor(page, '/api/v1/sales/leads')
  await shortcut.click()
  expect((await repeated).status()).toBe(200)
  await expect(shortcut).toBeEnabled()
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: 2')
  const upcomingRequest = responseFor(page, '/api/v1/sales/leads')
  await list.getByRole('button', { name: 'Pokaż nadchodzące kontakty' }).click()
  const upcomingResult = await upcomingRequest
  expect(upcomingResult.status()).toBe(200)
  const upcoming = new URL(upcomingResult.url()).searchParams
  expect(upcoming.get('overdue')).toBe('false')
  expect(upcoming.get('page')).toBe('1')
  for (const key of ['q', 'per_page', 'sort', 'direction']) {
    expect(upcoming.get(key)).toBe(applied.get(key))
  }
  await expect(page.getByLabel('Termin kontaktu')).toHaveValue('upcoming')
  await expect(search).toHaveValue('Inna')
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: 2')
  await expect(pressedShortcut).toHaveText(['Pokaż nadchodzące kontakty'])
  const allDatesRequest = responseFor(page, '/api/v1/sales/leads')
  await allDates.click()
  const allDatesResult = await allDatesRequest
  expect(allDatesResult.status()).toBe(200)
  const restored = new URL(allDatesResult.url()).searchParams
  expect(restored.has('overdue')).toBe(false)
  expect(restored.get('page')).toBe('1')
  for (const key of ['q', 'per_page', 'sort', 'direction']) {
    expect(restored.get(key)).toBe(applied.get(key))
  }
  await expect(page.getByLabel('Termin kontaktu')).toHaveValue('all')
  await expect(search).toHaveValue('Inna')
  await expect(range).toHaveText('1–10 z 51')
  await expect(rows).toHaveCount(10)
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: 1')
  await expect(allDates).toBeDisabled()
  await expect(pressedShortcut).toHaveText(['Wszystkie terminy'])
  await jump(last, '6')
  await expect(range).toHaveText('51–51 z 51')
  for (const [label, status] of [['Pokaż nowe leady', 'new'], ['Pokaż wszystkie etapy', null]]) {
    const request = responseFor(page, '/api/v1/sales/leads')
    await list.getByRole('button', { name: label }).click()
    const result = await request
    expect(result.status()).toBe(200)
    const params = new URL(result.url()).searchParams
    expect(params.get('status')).toBe(status)
    expect(params.get('page')).toBe('1')
    for (const key of ['q', 'per_page', 'sort', 'direction']) {
      expect(params.get(key)).toBe(restored.get(key))
    }
    await expect(range).toHaveText('1–10 z 51')
    await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: ' + (status ? 2 : 1))
    await expect(search).toHaveValue('Inna')
  }
  const newLeadsResponse = responseFor(page, '/api/v1/sales/leads')
  await list.getByRole('button', { name: 'Pokaż nowe leady' }).click()
  const newLeadsResult = await newLeadsResponse
  expect(newLeadsResult.status()).toBe(200)
  const chips = list.getByRole('group', { name: 'Aktywne filtry' })
  const removeStage = chips.getByRole('button', { name: 'Usuń filtr: Etap: Nowy' })
  await expect(removeStage).toBeVisible()
  const sixthPageUrl = await jump(last, '6')
  await expect(range).toHaveText('51–51 z 51')
  const timeOrigin = await page.evaluate(() => performance.timeOrigin)
  const refreshResponse = responseFor(page, '/api/v1/sales/leads')
  const refresh = list.getByRole('button', { name: 'Odśwież listę' })
  await refresh.click()
  const refreshed = await refreshResponse
  expect(refreshed.status()).toBe(200)
  expect(refreshed.url()).toBe(sixthPageUrl)
  await expect(refresh).toBeEnabled()
  await expect(range).toHaveText('51–51 z 51')
  await expect(search).toHaveValue('Inna')
  expect(await page.evaluate(() => performance.timeOrigin)).toBe(timeOrigin)
  const [targetLead] = (await refreshed.json()).data
  const detailPath = '/api/v1/sales/leads/' + targetLead.id
  const listRequests = []
  const detailRequests = []
  const observeRetry = request => {
    const path = new URL(request.url()).pathname
    if (path === '/api/v1/sales/leads') listRequests.push(request.method())
    if (path === detailPath) detailRequests.push(request.method())
  }
  page.on('request', observeRetry)
  await page.route(url => url.pathname === detailPath, route => route.abort('failed'), { times: 1 })
  const targetName = targetLead.first_name + ' ' + targetLead.last_name
  const targetRow = list.locator('li').filter({ hasText: targetName }).getByRole('button')
  await expect(targetRow).toBeVisible()
  await targetRow.click()
  await expect.poll(() => detailRequests).toEqual(['GET'])
  const detailFailure = page.getByRole('region', { name: 'Błąd pobierania szczegółów leada' })
  await expect(detailFailure.getByRole('alert')).toContainText(targetName)
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toHaveCount(0)
  await expect(list.getByTestId('lead-list-stale')).toHaveCount(0)
  const detailRetry = responseFor(page, detailPath)
  await detailFailure.getByRole('button', { name: 'Ponów pobieranie szczegółów' }).click()
  const recoveredDetail = await detailRetry
  expect(recoveredDetail.status()).toBe(200)
  expect((await recoveredDetail.json()).id).toBe(targetLead.id)
  await expect(page.getByRole('region', { name: 'Szczegóły leada' }).getByRole('heading', { name: targetName, exact: true })).toBeVisible()
  await expect(detailFailure).toHaveCount(0)
  await expect(rows).toHaveAttribute('aria-current', 'true')
  await expect(refresh).toBeEnabled()
  await expect(range).toHaveText('51–51 z 51')
  await expect(search).toHaveValue('Inna')
  await expect(chips.getByRole('button')).toHaveCount(2)
  expect(await page.evaluate(() => performance.timeOrigin)).toBe(timeOrigin)
  page.off('request', observeRetry)
  expect(detailRequests).toEqual(['GET', 'GET'])
  expect(listRequests).toEqual([])
  const removeRequest = responseFor(page, '/api/v1/sales/leads')
  await removeStage.click()
  const removed = await removeRequest
  expect(removed.status()).toBe(200)
  const remaining = new URL(removed.url()).searchParams
  expect(remaining.has('status')).toBe(false)
  expect(remaining.get('page')).toBe('1')
  for (const key of ['q', 'per_page', 'sort', 'direction']) {
    expect(remaining.get(key)).toBe(restored.get(key))
  }
  await expect(range).toHaveText('1–10 z 51')
  await expect(search).toHaveValue('Inna')
  await expect(chips.getByRole('button')).toHaveCount(1)
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveText('Zastosowane filtry: 1')
  await chips.getByRole('button', { name: 'Usuń filtr: Fraza: Testowa' }).click()
  await expect(range).toHaveText('1–10 z 52')
  await expect(search).toHaveValue('')
  await expect(chips).toHaveCount(0)
  await expect(list.getByTestId('sales-applied-filter-count')).toHaveCount(0)
})

test('sales CRM marks an elapsed follow-up in the list without a reload', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  const before = await page.evaluate(() => new Date('2030-01-15T11:58:00').getTime())
  await page.clock.install({ time: before })
  await useSimulatedServerClock(page)
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Terminowa')
  await page.getByLabel('E-mail', { exact: true }).fill('termin@example.test')
  await page.getByRole('textbox', { name: 'Następny kontakt' }).fill('2030-01-15T12:00')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const followUp = page.getByTestId('lead-list-follow-up')
  await expect(followUp).toContainText('12:00')
  await expect(page.getByTestId('lead-list-category')).toHaveCount(0)
  await expect(page.getByTestId('lead-list-channel')).toHaveCount(0)
  await expect(followUp).not.toContainText('Po terminie')
  const lastRefresh = page.getByTestId('lead-list-last-refresh')
  await expect(lastRefresh).toBeVisible()
  const previous = await lastRefresh.getAttribute('datetime')
  expect(previous).toBeTruthy()
  await page.clock.fastForward(180_000)
  await expect(followUp.getByText('Po terminie', { exact: true })).toBeVisible()
  await expect(lastRefresh).toHaveAttribute('datetime', previous)
  await page.getByLabel('Dodano od', { exact: true }).fill('2030-01-31')
  await page.getByLabel('Dodano do', { exact: true }).fill('2030-01-01')
  const invalid = responseFor(page, '/api/v1/sales/leads')
  await page.getByTestId('sales-lead-filters').getByRole('button', { name: 'Szukaj' }).click()
  expect((await invalid).status()).toBe(422)
  const refresh = page.getByRole('button', { name: 'Odśwież listę' })
  await expect(refresh).toBeEnabled()
  await expect(lastRefresh).toHaveAttribute('datetime', previous)
  const retry = responseFor(page, '/api/v1/sales/leads')
  await refresh.click()
  expect((await retry).status()).toBe(200)
  await expect(lastRefresh).not.toHaveAttribute('datetime', previous)
  const current = await lastRefresh.getAttribute('datetime')
  expect(Date.parse(current)).toBeGreaterThanOrEqual(Date.parse(previous) + 180_000)
  const display = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' }).format(new Date(value)), current)
  await expect(lastRefresh).toHaveText(display)
  const stale = page.getByTestId('lead-list-stale')
  await expect(stale).toHaveCount(0)
  await page.unroute(/\/api\/v1\/sales\/leads(?:\?.*)?$/)
  await page.context().setOffline(true)
  try {
    await refresh.click()
    await expect(stale.getByRole('alert')).toContainText('Wyświetlone dane mogą być nieaktualne.')
    await expect(followUp).toBeVisible()
    await expect(lastRefresh).toHaveAttribute('datetime', current)
  } finally {
    await page.context().setOffline(false)
  await useSimulatedServerClock(page)
  }
  await expect(stale).toBeVisible()
  const recovery = responseFor(page, '/api/v1/sales/leads')
  await stale.getByRole('button', { name: 'Ponów odświeżanie' }).click()
  const recovered = await recovery
  expect(recovered.status()).toBe(200)
  expect(recovered.url()).toBe((await retry).url())
  await expect(stale).toHaveCount(0)
  await expect(followUp).toBeVisible()
})

test('sales CRM retries the first failed lead list request without reloading the panel', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  let initialUrl
  await page.route(url => url.pathname === '/api/v1/sales/leads', async route => {
    initialUrl = route.request().url()
    await route.abort('failed')
  }, { times: 1 })
  await page.goto('/sprzedaz')
  const list = page.getByRole('region', { name: 'Lista leadów' })
  const failure = list.getByTestId('lead-list-initial-error')
  await expect(failure.getByRole('alert')).toHaveText('Nie udało się pobrać listy leadów.')
  await expect(list.getByRole('heading', { name: 'Leady', exact: true })).toBeVisible()
  await expect(list.getByText('Brak leadów.', { exact: true })).toHaveCount(0)
  await expect(list.getByTestId('lead-list-stale')).toHaveCount(0)
  await expect(list.getByTestId('lead-list-last-refresh')).toHaveCount(0)
  const origin = await page.evaluate(() => performance.timeOrigin)
  const search = page.getByLabel('Szukaj leadów')
  await search.fill('niezatwierdzona fraza')
  const request = responseFor(page, '/api/v1/sales/leads')
  await failure.getByRole('button', { name: 'Ponów pobieranie' }).click()
  const response = await request
  expect(response.status()).toBe(200)
  expect(response.url()).toBe(initialUrl)
  await expect(failure).toHaveCount(0)
  await expect(list.getByTestId('lead-list-last-refresh')).toBeVisible()
  await expect(list.getByText('Brak leadów.', { exact: true })).toBeVisible()
  await expect(search).toHaveValue('niezatwierdzona fraza')
  await expect(page.getByLabel('Filtruj według kategorii').locator('option', { hasText: /^B$/ })).toHaveCount(1)
  await expect(page.getByLabel('Przypisany opiekun').locator('option', { hasText: 'Anna Testowa' })).toHaveCount(1)
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await expect(page.getByLabel('Preferowana lokalizacja').locator('option', { hasText: 'Oddział CRM' })).toHaveCount(1)
  expect(await page.evaluate(() => performance.timeOrigin)).toBe(origin)
})

test('sales CRM retries only the chosen failed lookup and retains the draft', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  const paths = ['/api/v1/driving-categories', '/api/v1/sales/members', '/api/v1/locations']
  const counts = [0, 0, 0, 0]
  page.on('request', request => {
    const index = [...paths, '/api/v1/sales/leads'].indexOf(new URL(request.url()).pathname)
    if (index >= 0) counts[index]++
  })
  for (const path of paths) {
    await page.route(url => url.pathname === path, route => route.abort('failed'), { times: path === paths[0] ? 2 : 1 })
  }
  await page.goto('/sprzedaz')
  const errors = page.getByTestId('sales-lookup-error')
  await expect(errors).toHaveCount(3)
  await expect(page.getByTestId('lead-list-stale')).toHaveCount(0)
  const timestamp = page.getByTestId('lead-list-last-refresh')
  const previous = await timestamp.getAttribute('datetime')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  const draft = page.getByLabel('Imię', { exact: true })
  await draft.fill('Alicja')
  const retry = name => page.getByRole('button', { name: 'Ponów pobieranie: ' + name, exact: true })
  await retry('Kategorie prawa jazdy').click()
  await expect(retry('Kategorie prawa jazdy')).toBeEnabled()
  await expect(errors).toHaveCount(3)
  expect(counts).toEqual([2, 1, 1, 1])
  await retry('Opiekunowie').click()
  await expect(errors).toHaveCount(2)
  await expect(page.getByLabel('Przypisany opiekun').locator('option', { hasText: 'Anna Testowa' })).toHaveCount(1)
  expect(counts).toEqual([2, 2, 1, 1])
  await retry('Lokalizacje').click()
  await expect(errors).toHaveCount(1)
  await expect(page.getByLabel('Preferowana lokalizacja').locator('option', { hasText: 'Oddział CRM' })).toHaveCount(1)
  expect(counts).toEqual([2, 2, 2, 1])
  await retry('Kategorie prawa jazdy').click()
  await expect(errors).toHaveCount(0)
  await expect(page.getByLabel('Kategoria prawa jazdy').locator('option', { hasText: /^B$/ })).toHaveCount(1)
  await expect(draft).toHaveValue('Alicja')
  await expect(timestamp).toHaveAttribute('datetime', previous)
  expect(counts).toEqual([3, 2, 2, 1])
})

test('sales CRM highlights only overdue open contact tasks', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  const before = await page.evaluate(() => new Date('2030-01-15T11:58:00').getTime())
  await page.clock.install({ time: before })
  await useSimulatedServerClock(page)
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Zadaniowa')
  await page.getByLabel('E-mail', { exact: true }).fill('zadania@example.test')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  const counts = details.getByTestId('lead-task-counts')
  await expect(counts).toHaveText('Otwarte: 0 · W tym zaległe: 0')
  const results = details.getByTestId('lead-task-results')
  await expect(results).toHaveCount(0)
  const showAllTasks = details.getByRole('button', { name: 'Wyczyść wszystkie filtry zadań', exact: true })
  await expect(showAllTasks).toHaveCount(0)
  const tasks = details.getByRole('listitem').filter({ hasText: 'Opiekun:' })
  for (const [title, due] of [['Oddzwonić', '2030-01-15T12:00'], ['Wysłać ofertę', '2030-01-15T12:05']]) {
    await page.getByLabel('Zadanie', { exact: true }).fill(title)
    await page.getByLabel('Termin', { exact: true }).fill(due)
    await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
    await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
    const time = tasks.filter({ hasText: title }).locator('time')
    const expected = await page.evaluate(value => ({
      timestamp: Date.parse(value),
      label: new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Warsaw' }).format(new Date(value)),
    }), due)
    await expect(time).toHaveText(expected.label)
    expect(Date.parse(await time.getAttribute('datetime'))).toBe(expected.timestamp)
  }
  const taskFilter = details.getByLabel('Stan zadań')
  const expectStateCounts = async (open, overdue, completed, cancelled) => {
    await expect(taskFilter.locator('option[value="all"]')).toHaveText('Wszystkie (2)')
    await expect(taskFilter.locator('option[value="open"]')).toHaveText(`Otwarte (${open})`)
    await expect(taskFilter.locator('option[value="overdue"]')).toHaveText(`Zaległe (${overdue})`)
    await expect(taskFilter.locator('option[value="completed"]')).toHaveText(`Wykonane (${completed})`)
    await expect(taskFilter.locator('option[value="cancelled"]')).toHaveText(`Anulowane (${cancelled})`)
  }
  await expectStateCounts(2, 0, 0, 0)
  const noMatches = details.getByText('Brak zadań w wybranym widoku.', { exact: true })
  await expect(taskFilter).toHaveValue('all')
  await expect(tasks).toHaveCount(2)
  const order = details.getByLabel('Kolejność zadań')
  await expect(order).toHaveValue('urgent')
  await expect(tasks).toContainText(['Oddzwonić', 'Wysłać ofertę'])
  await order.selectOption('desc')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await expect(taskFilter).toHaveValue('all')
  const call = tasks.filter({ hasText: 'Oddzwonić' })
  const offer = tasks.filter({ hasText: 'Wysłać ofertę' })
  await expect(counts).toHaveText('Otwarte: 2 · W tym zaległe: 0')
  await expect(tasks.getByText('Po terminie', { exact: true })).toHaveCount(0)
  await taskFilter.selectOption('overdue')
  await expect(tasks).toHaveCount(0)
  await expect(noMatches).toBeVisible()
  await showAllTasks.click()
  await expect(taskFilter).toHaveValue('all')
  await expect(order).toHaveValue('desc')
  await expect(tasks).toHaveCount(2)
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await expect(noMatches).toHaveCount(0)
  await expect(showAllTasks).toHaveCount(0)
  const search = details.getByRole('searchbox', { name: 'Szukaj w zadaniach' })
  await expect(results).toHaveText('Wyświetlono 2 z 2 zadań')
  const clearSearch = details.getByRole('button', { name: 'Wyczyść wyszukiwanie', exact: true })
  const emptySearch = phrase => details.getByText(`W tym widoku nie znaleziono zadań dla frazy „${phrase}”.`, { exact: true })
  await expect(clearSearch).toHaveCount(0)
  await search.fill('   ')
  await expect(showAllTasks).toHaveCount(0)
  await expect(clearSearch).toHaveCount(0)
  await search.fill('  ŁAĆ OFER  ')
  await expect(showAllTasks).toBeVisible()
  await expect(clearSearch).toBeVisible()
  await expect(results).toHaveText('Wyświetlono 1 z 2 zadań')
  await expect(tasks).toHaveCount(1)
  await expect(offer).toBeVisible()
  await expectStateCounts(2, 0, 0, 0)
  await taskFilter.selectOption('completed')
  await expect(results).toHaveText('Wyświetlono 0 z 2 zadań')
  await expect(emptySearch('ŁAĆ OFER')).toBeVisible()
  await expect(noMatches).toHaveCount(0)
  await taskFilter.selectOption('open')
  await expect(emptySearch('ŁAĆ OFER')).toHaveCount(0)
  await expect(results).toHaveText('Wyświetlono 1 z 2 zadań')
  await expect(tasks).toHaveCount(1)
  await expect(offer).toBeVisible()
  await clearSearch.click()
  await expect(search).toHaveValue('')
  await expect(clearSearch).toHaveCount(0)
  await expect(taskFilter).toHaveValue('open')
  await expect(order).toHaveValue('desc')
  await expect(results).toHaveText('Wyświetlono 2 z 2 zadań')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await search.fill('  O  ')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await taskFilter.selectOption('all')
  await search.fill('nieistniejące zadanie')
  await expect(results).toHaveText('Wyświetlono 0 z 2 zadań')
  await expect(emptySearch('nieistniejące zadanie')).toBeVisible()
  await expect(clearSearch).toBeVisible()
  await expect(noMatches).toHaveCount(0)
  await showAllTasks.click()
  await expect(emptySearch('nieistniejące zadanie')).toHaveCount(0)
  await expect(results).toHaveText('Wyświetlono 2 z 2 zadań')
  await expect(search).toHaveValue('')
  await expect(order).toHaveValue('desc')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await taskFilter.selectOption('overdue')
  await expect(noMatches).toBeVisible()
  await page.clock.fastForward(180_000)
  await expect(results).toHaveText('Wyświetlono 1 z 2 zadań')
  await expect(tasks).toHaveCount(1)
  await expect(call).toContainText('Po terminie')
  await expect(counts).toHaveText('Otwarte: 2 · W tym zaległe: 1')
  await expect(offer).toHaveCount(0)
  await expect(showAllTasks).toBeVisible()
  await search.fill('ofertę')
  await expect(emptySearch('ofertę')).toBeVisible()
  await clearSearch.click()
  await expect(emptySearch('ofertę')).toHaveCount(0)
  await expect(search).toHaveValue('')
  await expect(taskFilter).toHaveValue('overdue')
  await expect(results).toHaveText('Wyświetlono 1 z 2 zadań')
  await expect(call).toBeVisible()
  await expect(offer).toHaveCount(0)
  await search.fill('ofertę')
  await expect(emptySearch('ofertę')).toBeVisible()
  await search.fill('')
  await expect(taskFilter).toHaveValue('overdue')
  await expect(call).toBeVisible()
  await expectStateCounts(2, 1, 0, 0)
  await taskFilter.selectOption('open')
  await expect(tasks).toHaveCount(2)
  await expect(order).toHaveValue('desc')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await order.selectOption('asc')
  await expect(tasks).toContainText(['Oddzwonić', 'Wysłać ofertę'])
  await expect(taskFilter).toHaveValue('open')
  await expect(counts).toHaveText('Otwarte: 2 · W tym zaległe: 1')
  await expect(offer).not.toContainText('Po terminie')
  await call.getByRole('button', { name: 'Zakończ' }).click()
  await expect(call).toHaveCount(0)
  await expect(offer).toBeVisible()
  await expect(taskFilter).toHaveValue('open')
  await expect(order).toHaveValue('asc')
  await taskFilter.selectOption('all')
  await expect(tasks).toContainText(['Oddzwonić', 'Wysłać ofertę'])
  await order.selectOption('urgent')
  await expect(tasks).toContainText(['Wysłać ofertę', 'Oddzwonić'])
  await expect(counts).toHaveText('Otwarte: 1 · W tym zaległe: 0')
  await expectStateCounts(1, 0, 1, 0)
  await taskFilter.selectOption('completed')
  await expect(tasks).toHaveCount(1)
  await expect(call).toContainText('Wykonane')
  await expect(counts).toHaveText('Otwarte: 1 · W tym zaległe: 0')
  await expect(call).not.toContainText('Po terminie')
  await taskFilter.selectOption('overdue')
  await expect(noMatches).toBeVisible()
  await page.clock.fastForward(300_000)
  await expect(offer).toContainText('Po terminie')
  await expect(counts).toHaveText('Otwarte: 1 · W tym zaległe: 1')
  await offer.getByRole('button', { name: 'Anuluj zadanie' }).click()
  await expect(noMatches).toBeVisible()
  await expect(taskFilter).toHaveValue('overdue')
  await expectStateCounts(0, 0, 1, 1)
  await taskFilter.selectOption('cancelled')
  await expect(tasks).toHaveCount(1)
  await expect(offer).toContainText('Anulowane')
  await taskFilter.selectOption('all')
  await expect(tasks).toHaveCount(2)
  await expect(tasks).toContainText(['Oddzwonić', 'Wysłać ofertę'])
  await expect(counts).toHaveText('Otwarte: 0 · W tym zaległe: 0')
  await expect(tasks.getByText('Po terminie', { exact: true })).toHaveCount(0)
  await taskFilter.selectOption('today')
  await expect(tasks).toHaveCount(0)
  await expect(noMatches).toBeVisible()
})

test.describe('sales CRM local task dates', () => {
  test.use({ timezoneId: 'Europe/Warsaw' })

  test('today includes overdue open tasks and switches at local midnight', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    await page.clock.install({ time: new Date('2030-01-15T23:56:00+01:00') })
    await useSimulatedServerClock(page)
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Dzienna')
    await page.getByLabel('E-mail', { exact: true }).fill('dzisiaj@example.test')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const details = page.getByRole('region', { name: 'Szczegóły leada' })
    const tasks = details.getByRole('listitem').filter({ hasText: 'Opiekun:' })
    for (const [title, due] of [['Telefon', '2030-01-15T23:57'], ['Oferta', '2030-01-15T23:58'], ['Przypomnienie', '2030-01-16T00:00']]) {
      await page.getByLabel('Zadanie', { exact: true }).fill(title)
      await page.getByLabel('Termin', { exact: true }).fill(due)
      await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
      await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
      await expect(tasks.filter({ hasText: title })).toBeVisible()
    }
    const filter = details.getByLabel('Stan zadań')
    await filter.selectOption({ label: 'Na dziś (2)' })
    await expect(tasks).toHaveCount(2)
    await expect(tasks).toContainText(['Telefon', 'Oferta'])
    await details.getByLabel('Kolejność zadań').selectOption('desc')
    await expect(tasks).toContainText(['Oferta', 'Telefon'])
    await page.clock.fastForward(180_000)
    await expect(tasks.getByText('Po terminie', { exact: true })).toHaveCount(2)
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 3 · W tym zaległe: 2')
    await page.clock.fastForward(120_000)
    await expect(filter).toHaveValue('today')
    await expect(tasks).toHaveCount(1)
    await expect(tasks).toContainText('Przypomnienie')
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 3 · W tym zaległe: 3')
  })

  test('tomorrow follows the Warsaw calendar across a 23-hour day', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    await page.clock.install({ time: new Date('2030-03-30T23:57:00+01:00') })
    await useSimulatedServerClock(page)
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Planowa')
    await page.getByLabel('E-mail', { exact: true }).fill('jutro@example.test')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const details = page.getByRole('region', { name: 'Szczegóły leada' })
    const tasks = details.getByRole('listitem').filter({ hasText: 'Opiekun:' })
    for (const [title, due] of [
      ['Dzisiaj', '2030-03-30T23:59'],
      ['Początek dnia', '2030-03-31T00:00'],
      ['Koniec dnia', '2030-03-31T23:59'],
      ['Kwiecień', '2030-04-01T00:00'],
    ]) {
      await page.getByLabel('Zadanie', { exact: true }).fill(title)
      await page.getByLabel('Termin', { exact: true }).fill(due)
      await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
      await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
      await expect(tasks.filter({ hasText: title })).toBeVisible()
    }
    const filter = details.getByLabel('Stan zadań')
    await filter.selectOption({ label: 'Na jutro (2)' })
    await expect(tasks).toHaveCount(2)
    await expect(tasks).toContainText(['Początek dnia', 'Koniec dnia'])
    await details.getByLabel('Kolejność zadań').selectOption('desc')
    await expect(tasks).toContainText(['Koniec dnia', 'Początek dnia'])
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 4 · W tym zaległe: 0')
    await tasks.first().getByRole('button', { name: 'Zakończ' }).click()
    await expect(tasks).toHaveCount(1)
    await expect(tasks).toContainText('Początek dnia')
    await tasks.getByRole('button', { name: 'Anuluj zadanie' }).click()
    await expect(details.getByText('Brak zadań w wybranym widoku.')).toBeVisible()
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 2 · W tym zaległe: 0')
    await page.clock.fastForward(240_000)
    await expect(filter).toHaveValue('tomorrow')
    await expect(tasks).toHaveCount(1)
    await expect(tasks).toContainText('Kwiecień')
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 2 · W tym zaległe: 1')
  })

  test('next seven days includes today and six more local dates across Warsaw DST', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    await page.clock.install({ time: new Date('2030-03-30T23:57:00+01:00') })
    await useSimulatedServerClock(page)
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Tygodniowa')
    await page.getByLabel('E-mail', { exact: true }).fill('tydzien@example.test')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const details = page.getByRole('region', { name: 'Szczegóły leada' })
    const tasks = details.getByRole('listitem').filter({ hasText: 'Opiekun:' })
    for (const [title, due] of [
      ['Wczoraj', '2030-03-29T23:59'],
      ['Dzisiaj', '2030-03-30T00:00'],
      ['Telefon', '2030-03-31T12:00'],
      ['Oferta', '2030-04-01T10:00'],
      ['Siódmy dzień', '2030-04-05T23:59'],
      ['Ósmy dzień', '2030-04-06T00:00'],
    ]) {
      await page.getByLabel('Zadanie', { exact: true }).fill(title)
      await page.getByLabel('Termin', { exact: true }).fill(due)
      await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
      await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
      await expect(tasks.filter({ hasText: title })).toBeVisible()
    }
    const filter = details.getByLabel('Stan zadań')
    const expectDateCounts = async (today, tomorrow, week) => {
      await expect(filter.locator('option[value="today"]')).toHaveText(`Na dziś (${today})`)
      await expect(filter.locator('option[value="tomorrow"]')).toHaveText(`Na jutro (${tomorrow})`)
      await expect(filter.locator('option[value="next7"]')).toHaveText(`Najbliższe 7 dni (${week})`)
    }
    await expectDateCounts(1, 1, 4)
    await filter.selectOption({ label: 'Najbliższe 7 dni (4)' })
    await expect(tasks).toHaveCount(4)
    await expect(tasks).toContainText(['Dzisiaj', 'Telefon', 'Oferta', 'Siódmy dzień'])
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 6 · W tym zaległe: 2')
    await tasks.filter({ hasText: 'Telefon' }).getByRole('button', { name: 'Zakończ' }).click()
    await expect(tasks).toHaveCount(3)
    await expectDateCounts(1, 0, 3)
    await tasks.filter({ hasText: 'Oferta' }).getByRole('button', { name: 'Anuluj zadanie' }).click()
    await expect(tasks).toHaveCount(2)
    await expectDateCounts(1, 0, 2)
    await details.getByLabel('Kolejność zadań').selectOption('desc')
    await expect(tasks).toContainText(['Siódmy dzień', 'Dzisiaj'])
    await page.clock.fastForward(240_000)
    await expect(filter).toHaveValue('next7')
    await expectDateCounts(0, 0, 2)
    await expect(tasks).toHaveCount(2)
    await expect(tasks).toContainText(['Ósmy dzień', 'Siódmy dzień'])
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 4 · W tym zaległe: 2')
  })

  test('task employee scopes dates and counts while preserving search and order', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    await page.clock.install({ time: new Date('2030-01-15T12:00:00+01:00') })
    await useSimulatedServerClock(page)
    const members = [{ id: 'a', label: 'Anna Testowa' }, { id: 'b', label: 'Jan Testowy' }]
    await page.route('**/api/v1/sales/members', route => route.fulfill({ json: { data: members } }))
    const data = [
      ['a', 'Telefon rano', '15T09:00'],
      ['a', 'Oferta', '15T15:00'],
      ['a', 'Spotkanie', '16T10:00'],
      ['b', 'Telefon wieczorem', '15T18:00'],
    ].map(([employee, title, due], index) => ({
      id: String(index), title, due_at: '2030-01-' + due + ':00+01:00',
      assigned_membership_id: employee, status: 'open', version: 1,
    }))
    await page.route('**/api/v1/sales/leads/*/tasks', route => route.fulfill({ json: { data } }))
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Ewa')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Kontaktowa')
    await page.getByLabel('E-mail', { exact: true }).fill('kontaktowa@example.test')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const details = page.getByRole('region', { name: 'Szczegóły leada' })
    const tasks = details.getByRole('listitem').filter({ hasText: 'Opiekun:' })
    const employee = details.getByLabel('Filtruj według pracownika')
    const state = details.getByLabel('Stan zadań')
    const order = details.getByLabel('Kolejność zadań')
    const search = details.getByRole('searchbox', { name: 'Szukaj w zadaniach' })
    await expect(tasks).toHaveCount(4)
    const expectEmployeeCounts = async () => {
      await expect(employee.locator('option[value="a"]')).toHaveText('Anna Testowa (3)')
      await expect(employee.locator('option[value="b"]')).toHaveText('Jan Testowy (1)')
    }
    await expectEmployeeCounts()
    const clearEmployee = details.getByRole('button', { name: 'Wyczyść filtr pracownika', exact: true })
    await expect(clearEmployee).toHaveCount(0)
    await employee.selectOption({ label: 'Anna Testowa (3)' })
    await expect(tasks).toHaveCount(3)
    await expect(details.getByTestId('lead-task-counts')).toHaveText('Otwarte: 3 · W tym zaległe: 1')
    const clearState = details.getByRole('button', { name: 'Wyczyść filtr stanu lub terminu', exact: true })
    await expect(clearState).toHaveCount(0)
    await state.selectOption({ label: 'Na dziś (2)' })
    await order.selectOption('desc')
    await expect(tasks).toContainText(['Oferta', 'Telefon rano'])
    await search.fill('spotkanie')
    await expect(tasks).toHaveCount(0)
    await clearState.click()
    await expect(clearState).toHaveCount(0)
    await expect(state).toHaveValue('all')
    await expect(employee).toHaveValue('a')
    await expect(search).toHaveValue('spotkanie')
    await expect(order).toHaveValue('desc')
    await expect(tasks).toContainText(['Spotkanie'])
    await expect(details.getByTestId('lead-task-results')).toHaveText('Wyświetlono 1 z 4 zadań')
    await state.selectOption('completed')
    await expect(tasks).toHaveCount(0)
    await clearState.click()
    await expect(state).toHaveValue('all')
    await expect(tasks).toContainText(['Spotkanie'])
    await state.selectOption('today')
    await search.fill('oferta')
    await expect(details.getByTestId('lead-task-results')).toHaveText('Wyświetlono 1 z 4 zadań')
    await expectEmployeeCounts()
    await employee.selectOption({ label: 'Jan Testowy (1)' })
    await expectEmployeeCounts()
    await expect(tasks).toHaveCount(0)
    await expect(state.locator('option[value="today"]')).toHaveText('Na dziś (1)')
    await clearEmployee.click()
    await expect(clearEmployee).toHaveCount(0)
    await expect(employee).toHaveValue('')
    await expect(search).toHaveValue('oferta')
    await expect(state).toHaveValue('today')
    await expect(order).toHaveValue('desc')
    await expect(state.locator('option[value="today"]')).toHaveText('Na dziś (3)')
    await expect(details.getByTestId('lead-task-results')).toHaveText('Wyświetlono 1 z 4 zadań')
    await expect(tasks).toContainText(['Oferta'])
    await employee.selectOption('b')
    await expect(tasks).toHaveCount(0)
    await details.getByRole('button', { name: 'Wyczyść wyszukiwanie' }).click()
    await expect(employee).toHaveValue('b')
    await expect(tasks).toHaveCount(1)
    await expect(tasks).toContainText(['Telefon wieczorem'])
    await state.selectOption('overdue')
    const reset = details.getByRole('button', { name: 'Wyczyść wszystkie filtry zadań', exact: true })
    await reset.click()
    await expect(reset).toHaveCount(0)
    await expect(employee).toHaveValue('')
    await expectEmployeeCounts()
    await expect(state).toHaveValue('all')
    await expect(order).toHaveValue('desc')
    await expect(tasks).toHaveCount(4)
    await employee.selectOption('a')
    await expect(reset).toBeVisible()
    await state.selectOption('today')
    await search.fill('oferta')
    await expect(details.getByTestId('lead-task-results')).toHaveText('Wyświetlono 1 z 4 zadań')
    await reset.click()
    await expect(reset).toHaveCount(0)
    await expect(search).toHaveValue('')
    await expect(details.getByTestId('lead-task-results')).toHaveText('Wyświetlono 4 z 4 zadań')
    await expect(tasks).toContainText(['Spotkanie', 'Telefon wieczorem', 'Oferta', 'Telefon rano'])
    await expect(employee).toHaveValue('')
    await expectEmployeeCounts()
    await expect(state).toHaveValue('all')
    await expect(order).toHaveValue('desc')
    await expect(tasks).toHaveCount(4)
  })
})

async function prepareOfficeVehicle(page) {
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
  await dialog.getByRole('checkbox', { name: 'Oddział CRM', exact: true }).check()
  const saved = responseFor(page, '/api/v1/vehicles', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await saved
  expect(response.status()).toBe(201)
  const data = await response.json()
  expect(data).toMatchObject({ make: 'Toyota', model: 'Yaris', production_year: 2024, category_ids: [categoryId], location_ids: [expect.any(String)] })
  await expect(page.getByRole('row').filter({ hasText: 'Toyota Yaris' })).toHaveCount(1)
  return data
}

async function verifyOfficeTraining(page, studentId, courseId, instructor, vehicle) {
  const coursePath = '/api/v1/course-enrollments/' + courseId
  await page.getByRole('tab', { name: 'Sesje teorii', exact: true }).click()
  const panel = page.getByTestId('theory-sessions-panel')
  // With multiple courses, the panel defaults to the first active course;
  // select the intended B enrollment before creating its theory session.
  await panel.getByLabel('Kurs').selectOption(courseId)
  await expect(panel.getByLabel('Kurs')).toHaveValue(courseId)
  await panel.getByRole('button', { name: 'Zaplanuj sesję teorii', exact: true }).click()
  const form = panel.getByTestId('theory-plan')
  await expect(form.getByLabel('Instruktor sesji')).toHaveValue(instructor.id)
  await form.getByLabel('Lokalizacja sesji').selectOption(vehicle.location_ids[0])
  await form.getByLabel('Początek sesji').fill('2026-09-14T12:00')
  await form.getByLabel('Koniec sesji').fill('2026-09-14T12:45')
  const planned = responseFor(page, coursePath + '/training-sessions', 'POST')
  await form.getByRole('button', { name: 'Zapisz sesję' }).click()
  const response = await planned
  expect(response.status()).toBe(201)
  const theory = await response.json()
  expect(theory).toMatchObject({ session_type: 'theory', duration_minutes: 45 })
  await panel.getByTestId('theory-session-row').getByRole('button', { name: 'Szczegóły', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const checked = responseFor(page, '/api/v1/training-sessions/' + theory.id + '/attendance', 'PUT')
  await dialog.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
  expect((await checked).status()).toBe(200)
  await dialog.getByRole('button', { name: 'Zakończ sesję teorii', exact: true }).click()
  await expect(dialog.getByTestId('current-theory-minutes')).toHaveText('45 min')
  await dialog.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.clock.setFixedTime(new Date('2026-09-15T08:00:00+02:00'))
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const lessonDialog = page.getByRole('dialog')
  await lessonDialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await lessonDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda biurowa')
  await lessonDialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await lessonDialog.getByLabel('Godzina *').fill('10:00')
  await lessonDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await lessonDialog.getByLabel('Kursant (opcjonalnie)').selectOption(studentId)
  await lessonDialog.getByLabel('Kurs *').selectOption(courseId)
  await lessonDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(instructor.id)
  await lessonDialog.getByLabel('Pojazd (opcjonalnie)').selectOption(vehicle.id)
  await lessonDialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(vehicle.location_ids[0])
  const lessonPending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await lessonDialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const lessonResponse = await lessonPending
  expect(lessonResponse.status()).toBe(201)
  expect(lessonResponse.request().headers()['idempotency-key']).toBeTruthy()
  expect(lessonResponse.request().postDataJSON()).toMatchObject({ student_id: studentId, course_enrollment_id: courseId })
  const lesson = await lessonResponse.json()
  expect(lesson).toMatchObject({
    event_type: 'driving_lesson',
    source_kind: 'training_session',
    course_enrollment_id: courseId,
    student_id: studentId,
    status: 'planned',
    version: 1,
  })

  await page.locator('.calendar-chip').filter({ hasText: 'Jazda biurowa' }).click()
  const lessonDetails = page.getByRole('dialog')
  const sessionPath = '/api/v1/training-sessions/' + lesson.source_id
  await lessonDetails.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendancePending = responseFor(page, sessionPath + '/attendance', 'PUT')
  await lessonDetails.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
  const attendance = await attendancePending
  expect(attendance.status()).toBe(200)
  expect(attendance.request().headers()['if-match']).toBe('"v1"')
  expect(attendance.request().postDataJSON()).toEqual({ status: 'present' })
  const attendanceTag = attendance.headers()['etag']
  expect(attendanceTag).toBe('"v2"')
  const completionPending = responseFor(page, sessionPath + '/complete', 'POST')
  await lessonDetails.getByRole('button', { name: 'Zakończ jazdę', exact: true }).click()
  const completion = await completionPending
  expect(completion.status()).toBe(200)
  expect(completion.request().headers()['if-match']).toBe(attendanceTag)
  expect(completion.request().headers()['idempotency-key']).toBeTruthy()
  expect(await completion.json()).toMatchObject({ status: 'completed', duration_minutes: 60, version: 3 })

  const hoursResponse = await page.request.get(coursePath + '/training-hours')
  expect(hoursResponse.status()).toBe(200)
  expect((await hoursResponse.json()).current_osk).toEqual({ theory_minutes: 45, practical_minutes: 60 })
  await page.goto('/kursanci/' + studentId)
  await expect(page.getByRole('heading', { name: 'Ewa Biurowa' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()


  const formalPanel = page.locator('.formal-documents-panel')
  const formalCourse = formalPanel.getByLabel('Kurs')
  const listPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  const previewPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents/preview'
  const list = responseFor(page, listPath)
  const preview = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === previewPath
      && response.request().method() === 'GET'
      && url.searchParams.get('document_type') === 'training_record_card'
  })
  // The formal-document panel has its own course selector. Do not rely on
  // whichever enrollment happened to be first in the profile projection.
  if (await formalCourse.inputValue() !== courseId) {
    await formalCourse.selectOption(courseId)
  } else {
    await formalPanel.getByRole('button', { name: 'Odśwież status' }).click()
  }
  expect((await list).status()).toBe(200)
  const previewResponse = await preview
  expect(previewResponse.status()).toBe(200)
  expect(new URL(previewResponse.url()).searchParams.get('document_type')).toBe('training_record_card')
  const initialPreview = await previewResponse.json()
  expect(initialPreview).toMatchObject({ course_enrollment_id: courseId, document_type: 'training_record_card' })

  const trainingCard = page.locator('article.formal-doc-card').filter({
    has: page.getByRole('heading', { name: 'Karta szkolenia', exact: true }),
  })
  await expect(trainingCard).toHaveCount(1)

  const approvePath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  page.once('dialog', dialog => dialog.accept())
  const approved = responseFor(page, approvePath, 'POST')
  await trainingCard.getByRole('button', { name: 'Zatwierdź i wygeneruj' }).click()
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
  expect(await downloaded.failure()).toBeNull()
  expect(file.headers()['content-type']).toContain('application/pdf')
  expect((await readFile(await downloaded.path())).subarray(0, 5).toString()).toBe('%PDF-')
}

async function createConvertedOfficeStudent(page) {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-student-attention'], { cwd: root, env: process.env })
  const vehicle = await prepareOfficeVehicle(page)
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const staff = page.getByRole('dialog')
  await staff.getByLabel('E-mail *').fill('instruktor-' + owner.email)
  await staff.getByLabel('Imię *').fill('Jan')
  await staff.getByLabel('Nazwisko *').fill('Instruktor')
  await staff.locator('input[type="checkbox"][value="Instructor"]').check()
  await staff.getByRole('checkbox', { name: 'B', exact: true }).check()
  await staff.getByRole('checkbox', { name: 'C', exact: true }).check()
  await staff.getByRole('checkbox', { name: 'Oddział CRM', exact: true }).check()
  const staffCreated = responseFor(page, '/api/v1/staff', 'POST')
  await staff.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const staffResponse = await staffCreated
  expect(staffResponse.status()).toBe(201)
  const instructor = await staffResponse.json()
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Ewa')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Biurowa')
  await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 456')
  await page.getByLabel('E-mail', { exact: true }).fill('biuro@example.test')
  await page.getByLabel('Kategoria prawa jazdy').selectOption({ label: 'B' })
  await page.getByLabel('Preferowana lokalizacja').selectOption({ label: 'Oddział CRM' })
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  const transitionForm = details.getByTestId('lead-status-transition-form')
  const history = page.getByRole('region', { name: 'Historia aktywności' })
  await details.getByLabel('Opiekun').selectOption({ label: 'Anna Testowa' })
  await details.getByRole('button', { name: 'Przypisz', exact: true }).click()
  await expect(details).toContainText('Opiekun: Anna Testowa')
  await transitionForm.getByLabel('Nowy etap').selectOption('contacted')
  await details.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(history).toContainText('Zmiana etapu: Nowy → Kontakt')
  await details.getByLabel('Zadanie', { exact: true }).fill('Uzgodnić termin')
  await details.getByLabel('Termin', { exact: true }).fill('2030-01-15T12:00')
  await details.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
  await details.getByRole('button', { name: 'Dodaj zadanie' }).click()
  const task = details.getByRole('listitem').filter({ hasText: 'Uzgodnić termin' })
  await task.getByRole('button', { name: 'Zakończ' }).click()
  await expect(task).toContainText('Wykonane')
  await transitionForm.getByLabel('Nowy etap').selectOption('qualified')
  await details.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(history).toContainText('Zmiana etapu: Kontakt → Zakwalifikowany')
  await details.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  await expect(details).toContainText('Brak pasujących kursantów.')
  page.once('dialog', dialog => dialog.accept())
  await details.getByRole('button', { name: 'Utwórz kursanta' }).click()
  const profile = details.getByRole('link', { name: 'Otwórz profil kursanta' })
  await expect(profile).toBeVisible()
  const href = await profile.getAttribute('href')
  await profile.click()
  await expect(page).toHaveURL(new URL(href, page.url()).href)
  await expect(page.getByRole('heading', { name: 'Ewa Biurowa' })).toBeVisible()
  const studentId = new URL(page.url()).pathname.split('/').pop()
  const studentPath = '/api/v1/students/' + studentId
  const dialog = page.getByRole('dialog')
  await page.getByRole('button', { name: 'Edytuj dane', exact: true }).click()
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await dialog.getByLabel('Data urodzenia *').fill('1999-05-17')
  const updated = responseFor(page, studentPath, 'PATCH')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await updated).status()).toBe(200)
  await expect(dialog).toHaveCount(0)
  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill('BROWSER-CRM-PKK-7814')
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-11T10:00')
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructor.id)
  const enrolled = responseFor(page, studentPath + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const courseResponse = await enrolled
  expect(courseResponse.status()).toBe(201)
  const course = await courseResponse.json()
  expect(course).toMatchObject({
    student_id: studentId, driving_category_code: 'B', lead_instructor_id: instructor.id,
    declared_theory_minutes: 1350, declared_practical_minutes: 1800,
  })
  await expect(dialog).toHaveCount(0)
  await expect(page.locator('.course-row')).toHaveCount(1)

  // A single converted student may hold multiple independent courses. Keep the
  // second category on the same instructor so the test exercises the canonical
  // enrollment path rather than a fixture-only shortcut.
  await page.getByRole('button', { name: 'Dodaj kurs', exact: true }).click()
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('C')
  await dialog.getByLabel(/^PKK \*/).fill('BROWSER-CRM-PKK-7815')
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill('2026-09-12T10:00')
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructor.id)
  const secondEnrollment = responseFor(page, studentPath + '/course-enrollments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz kurs' }).click()
  const secondCourseResponse = await secondEnrollment
  expect(secondCourseResponse.status()).toBe(201)
  const secondCourse = await secondCourseResponse.json()
  expect(secondCourse).toMatchObject({
    student_id: studentId, driving_category_code: 'C', lead_instructor_id: instructor.id,
    declared_theory_minutes: 1350, declared_practical_minutes: 1800,
  })
  await expect(dialog).toHaveCount(0)
  await expect(page.locator('.course-row')).toHaveCount(2)
  return { studentId, studentPath, course, secondCourse, instructor, vehicle }
}

test('office records contact, completes a task, converts the lead and enrolls two courses', async ({ page }) => {
  const { studentId, studentPath, course, secondCourse, instructor, vehicle } = await createConvertedOfficeStudent(page)
  const dialog = page.getByRole('dialog')

  await page.getByRole('button', { name: 'Dodaj należność' }).click()
  await dialog.getByLabel('Tytuł *').fill('Kurs biurowy B')
  await dialog.getByLabel('Kwota *').fill('2500,00')
  await dialog.getByLabel('Termin płatności').fill('2099-12-31')
  await dialog.getByLabel('Powiązany kurs').selectOption(course.id)
  const charged = responseFor(page, studentPath + '/charges', 'POST')
  await dialog.getByRole('button', { name: 'Dodaj należność' }).click()
  const chargeResponse = await charged
  expect(chargeResponse.status()).toBe(201)
  const charge = await chargeResponse.json()
  expect(charge).toMatchObject({ student_id: studentId, course_enrollment_id: course.id })

  await page.getByRole('button', { name: 'Dodaj należność' }).click()
  await dialog.getByLabel('Tytuł *').fill('Kurs biurowy C')
  await dialog.getByLabel('Kwota *').fill('1800,00')
  await dialog.getByLabel('Termin płatności').fill('2099-12-31')
  await dialog.getByLabel('Powiązany kurs').selectOption(secondCourse.id)
  const chargedSecond = responseFor(page, studentPath + '/charges', 'POST')
  await dialog.getByRole('button', { name: 'Dodaj należność' }).click()
  const secondChargeResponse = await chargedSecond
  expect(secondChargeResponse.status()).toBe(201)
  const secondCharge = await secondChargeResponse.json()
  expect(secondCharge).toMatchObject({ student_id: studentId, course_enrollment_id: secondCourse.id })
  const row = page.getByRole('row').filter({ hasText: 'Kurs biurowy B' })
  const secondRow = page.getByRole('row').filter({ hasText: 'Kurs biurowy C' })
  await expect(secondRow).toContainText('Kurs kat. C')
  await expect(secondRow).toContainText('Do zapłaty')
  await row.getByRole('button', { name: 'Dodaj wpłatę' }).click()
  await dialog.getByLabel('Kwota wpłaty *').fill('750,00')
  await dialog.getByLabel('Metoda płatności').selectOption('bank_transfer')
  const payment = responseFor(page, studentPath + '/payments', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz wpłatę' }).click()
  const paid = await payment
  expect(paid.status()).toBe(201)
  expect(await paid.json()).toMatchObject({ student_id: studentId, charge_id: charge.id })
  await expect(row).toContainText('Częściowo opłacona')
  await page.reload()
  await expect(page.locator('.course-row')).toHaveCount(2)
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('Kurs kat. B')
  await expect(row).toContainText('Częściowo opłacona')
  await expect(secondRow).toContainText('Kurs kat. C')
  await expect(secondRow).toContainText('Do zapłaty')
  await expect(page.locator('.finance-summary-grid')).toContainText('3550,00 zł')

  // A09: the converted lead's course, its charge and the received payment stay
  // linked across replay, overpayment rejection, reversal and corrected charge.
  const paidPayment = await paid.json()
  const paymentKey = paid.request().headers()['idempotency-key']
  expect(paymentKey).toBeTruthy()
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const replayedPayment = await page.request.post(studentPath + '/payments', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'X-Request-Id': randomUUID(),
      'Idempotency-Key': paymentKey,
    },
    data: paid.request().postDataJSON(),
  })
  expect(replayedPayment.status()).toBe(201)
  expect((await replayedPayment.json()).id).toBe(paidPayment.id)

  const overpayment = await page.request.post(studentPath + '/payments', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'X-Request-Id': randomUUID(),
      'Idempotency-Key': randomUUID(),
    },
    data: {
      charge_id: charge.id,
      amount: { amount_minor: 180000, currency: 'PLN' },
      paid_at: '2026-09-11T12:00:00+02:00',
    },
  })
  expect(overpayment.status()).toBe(409)
  const paymentsAfterReplay = await page.request.get(studentPath + '/payments')
  expect(paymentsAfterReplay.status()).toBe(200)
  expect(await paymentsAfterReplay.json()).toHaveLength(1)

  const reversalKey = randomUUID()
  const reversalPayload = { reason: 'Korekta A09 — błędnie przypisana wpłata' }
  const reversed = await page.request.post(studentPath + '/payments/' + paidPayment.id + '/reverse', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'X-Request-Id': randomUUID(),
      'Idempotency-Key': reversalKey,
    },
    data: reversalPayload,
  })
  expect(reversed.status()).toBe(200)
  expect((await reversed.json()).reversed_at).toBeTruthy()
  const reversalReplay = await page.request.post(studentPath + '/payments/' + paidPayment.id + '/reverse', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'X-Request-Id': randomUUID(),
      'Idempotency-Key': reversalKey,
    },
    data: reversalPayload,
  })
  expect(reversalReplay.status()).toBe(200)
  expect((await reversalReplay.json()).id).toBe(paidPayment.id)

  const cancelledCharge = await page.request.post(studentPath + '/charges/' + charge.id + '/cancel', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'X-Request-Id': randomUUID(),
      'Idempotency-Key': randomUUID(),
    },
    data: { reason: 'Korekta A09 — zastąpienie należności' },
  })
  expect(cancelledCharge.status()).toBe(200)
  expect((await cancelledCharge.json()).status).toBe('cancelled')

  await page.getByRole('button', { name: 'Dodaj należność' }).click()
  await dialog.getByLabel('Tytuł *').fill('Kurs biurowy B — korekta')
  await dialog.getByLabel('Kwota *').fill('2600,00')
  await dialog.getByLabel('Termin płatności').fill('2099-12-31')
  await dialog.getByLabel('Powiązany kurs').selectOption(course.id)
  const correctedChargeResponse = responseFor(page, studentPath + '/charges', 'POST')
  await dialog.getByRole('button', { name: 'Dodaj należność' }).click()
  const correctedChargeResult = await correctedChargeResponse
  expect(correctedChargeResult.status()).toBe(201)
  const correctedCharge = await correctedChargeResult.json()
  expect(correctedCharge).toMatchObject({ course_enrollment_id: course.id, original_amount: { amount_minor: 260000, currency: 'PLN' } })

  await page.reload()
  const finalChargesResponse = await page.request.get(studentPath + '/charges')
  expect(finalChargesResponse.status()).toBe(200)
  const finalCharges = await finalChargesResponse.json()
  expect(finalCharges).toEqual(expect.arrayContaining([
    expect.objectContaining({ id: charge.id, course_enrollment_id: course.id, status: 'cancelled' }),
    expect.objectContaining({ id: correctedCharge.id, course_enrollment_id: course.id }),
    expect.objectContaining({ id: secondCharge.id, course_enrollment_id: secondCourse.id }),
  ]))
  const finalPaymentsResponse = await page.request.get(studentPath + '/payments')
  expect(finalPaymentsResponse.status()).toBe(200)
  const finalPayments = await finalPaymentsResponse.json()
  expect(finalPayments).toHaveLength(1)
  expect(finalPayments[0]).toMatchObject({ id: paidPayment.id, charge_id: charge.id })
  expect(finalPayments[0].reversed_at).toBeTruthy()
  const financeDashboardResponse = await page.request.get('/api/v1/finance/summary')
  expect(financeDashboardResponse.status()).toBe(200)
  expect(await financeDashboardResponse.json()).toMatchObject({
    total_charged_minor: 440000,
    total_paid_minor: 0,
    balance_minor: 440000,
  })
  await expect(page.locator('.finance-summary-grid')).toContainText('4400,00 zł')
  await verifyOfficeTraining(page, studentId, course.id, instructor, vehicle)
  const secondCourseHoursResponse = await page.request.get('/api/v1/course-enrollments/' + secondCourse.id + '/training-hours')
  expect(secondCourseHoursResponse.status()).toBe(200)
  expect((await secondCourseHoursResponse.json()).current_osk).toEqual({ theory_minutes: 0, practical_minutes: 0 })
  const firstCourseHoursResponse = await page.request.get('/api/v1/course-enrollments/' + course.id + '/training-hours')
  expect(firstCourseHoursResponse.status()).toBe(200)
  expect((await firstCourseHoursResponse.json()).current_osk).toEqual({ theory_minutes: 45, practical_minutes: 60 })
  const persistedChargesResponse = await page.request.get(studentPath + '/charges')
  expect(persistedChargesResponse.status()).toBe(200)
  const persistedCharges = await persistedChargesResponse.json()
  expect(persistedCharges).toEqual(expect.arrayContaining([
    expect.objectContaining({ id: charge.id, course_enrollment_id: course.id }),
    expect.objectContaining({ id: secondCharge.id, course_enrollment_id: secondCourse.id }),
  ]))

})

test('converted student scheduling handoff keeps the CRM attention queue consistent', async ({ page }) => {
  const { studentId, course, secondCourse, instructor, vehicle } = await createConvertedOfficeStudent(page)

  await page.goto('/sprzedaz')
  const convertedLead = page.getByRole('region', { name: 'Lista leadów' })
    .getByRole('listitem')
    .filter({ hasText: 'Ewa Biurowa' })
  await convertedLead.getByRole('button').click()
  const scheduleLink = page.getByRole('link', { name: 'Zaplanuj jazdy' })
  await expect(scheduleLink).toHaveAttribute('href', '/kalendarz?student=' + studentId + '#driving-schedule-proposals')
  const scheduleWrites = []
  const writePaths = new Set([
    '/api/v1/calendar/driving-schedule-proposals/preview',
    '/api/v1/calendar/driving-schedule-proposals/accept',
    '/api/v1/calendar/driving-lessons',
    '/api/v1/course-enrollments/' + course.id + '/training-sessions',
  ])
  page.on('request', request => {
    if (request.method() === 'POST' && writePaths.has(new URL(request.url()).pathname)) {
      scheduleWrites.push(new URL(request.url()).pathname)
    }
  })
  await scheduleLink.click()
  await expect(page).toHaveURL(new RegExp('/kalendarz\\?student=' + studentId + '#driving-schedule-proposals'))
  const generator = page.getByTestId('driving-schedule-proposals')
  await expect(generator).toBeVisible()
  await expect(generator.getByLabel('Kursant')).toHaveValue(studentId)
  await generator.getByLabel('Aktywny kurs').selectOption(course.id)
  await expect(generator.getByLabel('Aktywny kurs')).toHaveValue(course.id)
  expect(scheduleWrites).toEqual([])

  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const studentAttention = page.getByTestId('student-attention-queue')
  await expect(studentAttention).toBeVisible()
  await studentAttention.getByRole('button', { name: 'Dokumenty do przygotowania' }).click()
  await expect(studentAttention).toContainText('brak dokumentu')
  await studentAttention.getByRole('button', { name: 'Brak następnej jazdy' }).click()
  await expect(studentAttention).toContainText('Brak zaplanowanej kolejnej jazdy praktycznej')
  const categoryBCourseRow = studentAttention.getByRole('listitem').filter({ hasText: 'Kategoria B' })
  await expect(categoryBCourseRow).toHaveCount(1)
  const scheduleNoProgressCourse = categoryBCourseRow.getByRole('button', { name: 'Zaplanuj kolejną jazdę' })
  const queueScheduleWrites = []
  page.on('request', request => {
    const path = new URL(request.url()).pathname
    if (request.method() === 'POST' && (
      path === '/api/v1/calendar/driving-schedule-proposals/preview'
      || path === '/api/v1/calendar/driving-schedule-proposals/accept'
      || path === '/api/v1/calendar/driving-lessons'
    )) queueScheduleWrites.push(path)
  })
  await scheduleNoProgressCourse.click()
  await expect(page).toHaveURL(new RegExp('/kalendarz\\?schedule_student=' + studentId + '&schedule_course=' + course.id))
  const quickPlanner = page.getByRole('dialog', { name: 'Umów kolejną jazdę' })
  await expect(quickPlanner).toBeVisible()
  await expect(quickPlanner.getByLabel('Aktywny kurs')).toHaveValue(course.id)
  expect(queueScheduleWrites).toEqual([])

  // Complete the operator workflow: the preview/handoff itself did not write,
  // but an explicit calendar save creates one planned practical session.
  await quickPlanner.getByLabel('Zamknij').click()
  const calendarEmptyState = page.getByTestId('calendar-empty-state')
  await expect(calendarEmptyState).toBeVisible()
  await calendarEmptyState.getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const nextLessonDialog = page.getByRole('dialog', { name: 'Dodaj wydarzenie' })
  await nextLessonDialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await nextLessonDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda po kolejce CRM')
  // The attention-queue projection is explicitly about upcoming lessons.
  // Keep this browser fixture in the future instead of relying on a historical
  // hard-coded date that eventually becomes an unfinished/past planned session.
  const plannedLessonDate = new Date(Date.now() + 14 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10)
  await nextLessonDialog.getByLabel('Data rozpoczęcia *').fill(plannedLessonDate)
  await nextLessonDialog.getByLabel('Godzina *').fill('10:00')
  await nextLessonDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await nextLessonDialog.getByLabel('Kursant (opcjonalnie)').selectOption(studentId)
  await expect(nextLessonDialog.getByLabel('Kurs *')).toBeEnabled()
  await nextLessonDialog.getByLabel('Kurs *').selectOption(course.id)
  await nextLessonDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(instructor.id)
  await nextLessonDialog.getByLabel('Pojazd (opcjonalnie)').selectOption(vehicle.id)
  await nextLessonDialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(vehicle.location_ids[0])
  const resourcePreflight = nextLessonDialog.getByTestId('calendar-resource-preflight')
  await expect(resourcePreflight).toContainText('Serwer nie wykrył obecnie konfliktu', { timeout: 10000 })
  const plannedLessonResponse = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await nextLessonDialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const plannedLessonResult = await plannedLessonResponse
  expect(plannedLessonResult.status()).toBe(201)
  const plannedLesson = await plannedLessonResult.json()
  expect(plannedLesson).toMatchObject({
    event_type: 'driving_lesson',
    source_kind: 'training_session',
    course_enrollment_id: course.id,
    student_id: studentId,
    status: 'planned',
  })
  const plannedSessionsResponse = await page.request.get('/api/v1/course-enrollments/' + course.id + '/training-sessions')
  expect(plannedSessionsResponse.status()).toBe(200)
  expect(await plannedSessionsResponse.json()).toEqual(expect.arrayContaining([
    expect.objectContaining({ id: plannedLesson.source_id, session_type: 'practical', status: 'planned' }),
  ]))

  // Returning from the calendar can restore the CRM document from BFCache
  // or load a fresh document. In the first case pageshow refreshes the mounted
  // queue; in the second, opening the initially collapsed queue performs its
  // normal mount refresh. Both paths must show the persisted server projection.
  const restoredQueueResponse = responseFor(page, '/api/v1/sales/student-attention-queue')
  await page.goBack()
  await expect(page).toHaveURL(/\/sprzedaz(?:\?.*)?$/)
  const restoredQueue = page.getByTestId('student-attention-queue')
  if (!(await restoredQueue.isVisible())) {
    await page.getByRole('button', { name: 'Kolejka kontaktów', exact: true }).click()
  }
  const restoredResponse = await restoredQueueResponse
  expect(restoredResponse.status()).toBe(200)
  await expect(restoredQueue).toBeVisible()
  const needsScheduleFilter = restoredQueue.getByRole('button', { name: 'Brak następnej jazdy' })
  if (await needsScheduleFilter.getAttribute('aria-pressed') !== 'true') {
    const filteredQueueResponse = responseFor(page, '/api/v1/sales/student-attention-queue')
    await needsScheduleFilter.click()
    expect((await filteredQueueResponse).status()).toBe(200)
  }
  const needsScheduleResponse = await page.request.get('/api/v1/sales/student-attention-queue?per_page=50&kind=needs_schedule')
  expect(needsScheduleResponse.status()).toBe(200)
  const needsScheduleItems = (await needsScheduleResponse.json()).data
  expect(needsScheduleItems.map(item => item.course_id)).not.toContain(course.id)
  expect(needsScheduleItems.map(item => item.course_id)).toContain(secondCourse.id)
  await expect(restoredQueue.getByRole('listitem').filter({ hasText: 'Kategoria B' })).toHaveCount(0)
  await expect(restoredQueue.getByRole('listitem').filter({ hasText: 'Kategoria C' })).toHaveCount(1)

  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const contactQueue = page.getByRole('region', { name: 'Kolejka kontaktów' })
  await contactQueue.getByLabel('Termin kontaktu').selectOption('needs_schedule')
  await expect(contactQueue).toContainText('Kursanci po konwersji')
  const firstLessonLink = contactQueue.getByRole('link', { name: 'Zaplanuj jazdy' })
  await expect(firstLessonLink).toHaveAttribute('href', '/kalendarz?student=' + studentId + '#driving-schedule-proposals')
  await firstLessonLink.click()
  await expect(page).toHaveURL(new RegExp('/kalendarz\\?student=' + studentId + '#driving-schedule-proposals'))
  await expect(page.getByTestId('driving-schedule-proposals').getByLabel('Kursant')).toHaveValue(studentId)})

test('task draft and duplicate check belong only to the current enquiry', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  const title = details.getByLabel('Zadanie', { exact: true })
  const due = details.getByLabel('Termin', { exact: true })
  const member = details.getByLabel('Wykonawca')
  async function createLead(lastName, email) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Ewa')
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('E-mail', { exact: true }).fill(email)
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    await expect(details.getByRole('heading', { name: 'Ewa ' + lastName })).toBeVisible()
  }
  await createLead('Pierwsza', 'pierwsza@example.test')
  await details.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  await expect(details).toContainText('Brak pasujących kursantów.')
  await title.fill('Szkic pierwszej osoby')
  await due.fill('2030-01-15T12:00')
  await member.selectOption({ label: 'Anna Testowa' })
  await createLead('Druga', 'druga@example.test')
  await expect(details).not.toContainText('Brak pasujących kursantów.')
  await expect(title).toHaveValue('')
  await expect(due).toHaveValue('')
  await expect(member).toHaveValue('')
  await title.fill('Drugi kontakt')
  await due.fill('2030-01-16T12:00')
  await member.selectOption({ label: 'Anna Testowa' })
  await details.getByRole('button', { name: 'Dodaj zadanie' }).click()
  await expect(details.getByRole('listitem').filter({ hasText: 'Drugi kontakt' })).toHaveCount(1)
  await expect(title).toHaveValue('')
  await expect(due).toHaveValue('')
  await expect(member).toHaveValue('')
})

test('withdrawal removes contact shortcuts and scheduling without losing the enquiry', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Ewa')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Wycofana')
  await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 456')
  await page.getByLabel('E-mail', { exact: true }).fill('wycofana@example.test')
  await page.getByRole('textbox', { name: 'Następny kontakt' }).fill('2030-01-15T12:00')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  const contactLinks = details.locator('a[href^="tel:"], a[href^="mailto:"]')
  const transitionForm = details.getByTestId('lead-status-transition-form')
  await expect(contactLinks).toHaveCount(2)
  await expect(details).toContainText('Następny kontakt:')
  await details.getByLabel('Nowy etap').selectOption('withdrawn')
  await transitionForm.getByLabel('Powód').selectOption('requested_no_contact')
  await details.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(details).toContainText('Zapytanie wycofane. Nie kontaktuj się')
  await expect(page.getByTestId('lead-list-follow-up')).toHaveCount(0)
  await expect(details).toContainText('Prośba o brak kontaktu')
  await expect(contactLinks).toHaveCount(0)
  await expect(details).not.toContainText('Następny kontakt:')
  await expect(details.getByRole('button', { name: 'Dodaj zadanie' })).toHaveCount(0)
  await details.getByRole('button', { name: 'Edytuj dane' }).click()
  await expect(page.getByLabel('Nazwisko', { exact: true })).toHaveValue('Wycofana')
  await expect(page.getByRole('textbox', { name: 'Następny kontakt' })).toHaveCount(0)
  await page.getByLabel('Nazwisko', { exact: true }).fill('Poprawiona')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  await expect(details.getByRole('heading', { name: 'Ewa Poprawiona' })).toBeVisible()
  await expect(contactLinks).toHaveCount(0)
})

test('two sessions reconcile conflicting lead edits without losing the draft or overwriting other fields', async ({ page, browser }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const button = (tab, name) => tab.getByRole('button', { name, exact: true })
  const field = (tab, name) => tab.getByLabel(name, { exact: true })
  await button(page, 'Dodaj lead').click()
  await field(page, 'Imię').fill('Ewa')
  await field(page, 'Nazwisko').fill('Pierwsza')
  await field(page, 'Telefon').fill('500111222')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await button(page, 'Zapisz lead').click()
  const path = '/api/v1/sales/leads/' + (await (await created).json()).id
  await button(page, 'Edytuj dane').click()
  await field(page, 'Nazwisko').fill('Szkic')
  await field(page, 'E-mail').fill('draft@example.test')

  const context = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const other = await context.newPage()
    await other.goto('/login')
    await other.getByLabel('Login lub e-mail').fill(owner.email)
    await field(other, 'Hasło').fill(owner.password)
    await button(other, 'Zaloguj się').click()
    await expect(other.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
    await other.goto('/sprzedaz')
    await button(other, 'Ewa Pierwsza').click()
    await button(other, 'Edytuj dane').click()
    await field(other, 'Nazwisko').fill('Aktualna')
    await field(other, 'Telefon').fill('600333444')
    const saved = responseFor(other, path, 'PATCH')
    await button(other, 'Zapisz lead').click()
    expect((await saved).status()).toBe(200)
  } finally {
    await context.close()
  }

  const missing = await page.request.patch(path, {
    headers: { 'X-CSRF-TOKEN': await page.locator('meta[name="csrf-token"]').getAttribute('content') },
    data: { last_name: 'BezWersji' },
  })
  expect(missing.status()).toBe(409)
  expect((await missing.json()).error.code).toBe('RESOURCE_VERSION_CONFLICT')
  const save = button(page, 'Zapisz lead')
  const stale = responseFor(page, path, 'PATCH')
  await save.click()
  expect((await stale).status()).toBe(409)
  await expect(save).toBeDisabled()
  await expect(field(page, 'Nazwisko')).toHaveValue('Szkic')
  await button(page, 'Porównaj z aktualnymi danymi').click()
  const keep = button(page, 'Zachowaj aktualną wartość (Aktualna)')
  await expect(keep).toBeVisible()
  await expect(button(page, 'Użyj mojej wartości (Szkic)')).toBeVisible()
  await expect(save).toBeDisabled()
  await expect(field(page, 'Telefon')).toHaveValue('600333444')
  await expect(field(page, 'E-mail')).toHaveValue('draft@example.test')
  expect(await (await page.request.get(path)).json()).toMatchObject({ version: 2, last_name: 'Aktualna', email: null })
  await keep.click()
  const retry = responseFor(page, path, 'PATCH')
  await save.click()
  const success = await retry
  expect(success.status()).toBe(200)
  expect(success.request().headers()['if-match']).toBe('"v2"')
  expect(success.request().postDataJSON()).toEqual({ email: 'draft@example.test' })
  expect(await (await page.request.get(path)).json()).toMatchObject({
    version: 3, last_name: 'Aktualna', phone: '600333444', email: 'draft@example.test',
  })
})

test('private lead views survive reload, replace filters and delete', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const panel = page.getByRole('region', { name: 'Moje widoki · zapytania' })
  const click = name => panel.getByRole('button', { name }).click()
  const channel = page.getByLabel('Filtruj według kanału kontaktu')
  await channel.selectOption('sms')
  await click('Moje widoki')
  await panel.getByLabel('Nazwa widoku').fill('Wiadomości')
  await click('Zapisz jako nowy')
  await expect(panel).toContainText('Zapisano widok.')
  await page.reload()
  await click('Moje widoki')
  await panel.getByRole('combobox').selectOption({ label: 'Wiadomości' })
  await click('Zastosuj widok')
  await expect(channel).toHaveValue('sms')
  await channel.selectOption('phone')
  await panel.getByLabel('Nazwa widoku').fill('Telefony')
  await click('Zastąp nazwę i filtry')
  await expect(panel.getByRole('combobox')).toHaveValue('0')
  await expect(panel.locator('option').last()).toHaveText('Telefony')
  await channel.selectOption('')
  await click('Zastosuj widok')
  await expect(channel).toHaveValue('phone')
  page.once('dialog', dialog => dialog.accept())
  await click('Usuń widok')
  await expect(panel).toContainText('Usunięto widok.')
  await expect(panel.locator('option')).toHaveCount(1)
})

test('stale CRM tab stops before writing to a changed office context', async ({ page }) => {
  const owner = await registerOwner(page)
  const fixture = ['tests/Browser/sales-crm-fixture.php', owner.email]
  execFileSync('php', fixture, { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('StaraKarta')
  await page.getByLabel('Telefon', { exact: true }).fill('500111222')
  const staleContextWrites = []
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/v1/sales/leads' && request.method() === 'POST') {
      staleContextWrites.push(request)
    }
  })
  execFileSync('php', [...fixture, 'change-authorization-version'], { cwd: root, env: process.env })
  await expect(page.getByRole('heading', { name: 'Zmieniła się szkoła lub dostęp' })).toBeVisible()
  await expect(page.getByLabel('Nazwisko', { exact: true })).toHaveCount(0)
  expect(staleContextWrites).toHaveLength(0)
  await page.reload()
  await expect(page.getByRole('button', { name: 'Dodaj lead' })).toBeVisible()
  const fresh = await page.request.get('/api/v1/sales/leads')
  expect(fresh.status()).toBe(200)
  expect((await fresh.json()).meta.total).toBe(0)
})


test.describe('sales CRM OSK timezone independent of device', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('lead and task wall times remain in Warsaw time on a Los Angeles browser', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'set-timezone=Europe/Warsaw'], { cwd: root, env: process.env })
    const listResponse = await page.request.get('/api/v1/sales/leads')
    expect(listResponse.status()).toBe(200)
    const listBody = await listResponse.json()
    expect(listBody.meta.timezone).toBe('Europe/Warsaw')

    await page.clock.install({ time: new Date('2020-01-15T11:00:00Z') })
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Strefa')
    await page.getByLabel('E-mail', { exact: true }).fill('timezone@example.test')
    await page.getByRole('textbox', { name: 'Następny kontakt' }).fill('2030-01-15T12:30')
    const created = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
    const lead = await (await page.request.get('/api/v1/sales/leads')).json()
    const row = lead.data.find(item => item.email === 'timezone@example.test')
    expect(row).toBeTruthy()
    expect(new Date(row.next_follow_up_at).toISOString()).toBe('2030-01-15T11:30:00.000Z')
    await expect(page.getByTestId('lead-list-follow-up').filter({ hasText: '12:30' })).toBeVisible()

    const details = page.getByRole('region', { name: 'Szczegóły leada' })
    await page.getByLabel('Zadanie', { exact: true }).fill('Telefon OSK')
    await page.getByLabel('Termin', { exact: true }).fill('2030-01-15T13:15')
    await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
    const taskCreated = responseFor(page, '/api/v1/sales/leads/' + row.id + '/tasks', 'POST')
    await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
    expect((await taskCreated).status()).toBe(201)
    const tasks = await (await page.request.get('/api/v1/sales/leads/' + row.id + '/tasks')).json()
    expect(new Date(tasks.data[0].due_at).toISOString()).toBe('2030-01-15T12:15:00.000Z')
    await expect(details).toContainText('Telefon OSK')
    await expect(details).toContainText('13:15')
  })
})

for (const status of [401, 403]) {
  test(`sales CRM does not offer a read retry after HTTP ${status}`, async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Jan')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Odmowa')
    await page.getByLabel('E-mail', { exact: true }).fill('denied-' + status + '@example.test')
    const created = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)

    const list = page.getByRole('region', { name: 'Lista leadów' })
    const leadButton = list.getByRole('button', { name: 'Jan Odmowa', exact: true })
    await expect(leadButton).toBeVisible()
    const leadId = (await (await page.request.get('/api/v1/sales/leads')).json()).data
      .find(lead => lead.email === 'denied-' + status + '@example.test').id
    const detailPath = '/api/v1/sales/leads/' + leadId
    await page.route(url => url.pathname === detailPath, async route => {
      if (route.request().method() !== 'GET') return route.continue()
      await route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Read denied by test fixture.' }),
      })
    }, { times: 1 })
    if (status === 401) {
      await page.route(url => url.pathname === '/login', route => route.fulfill({
        status: 200,
        contentType: 'text/html; charset=utf-8',
        body: '<!doctype html><html lang="pl"><body><h1>Zaloguj się</h1></body></html>',
      }))
    }

    await leadButton.click()
    if (status === 401) {
      await expect(page.getByRole('heading', { name: 'Zaloguj się', exact: true })).toBeVisible()
      await expect(page.getByRole('region', { name: 'Lista leadów' })).toHaveCount(0)
    } else {
      const failure = page.getByRole('region', { name: 'Błąd pobierania szczegółów leada' })
      await expect(failure.getByRole('alert')).toHaveText('Nie masz uprawnień do odczytu: szczegółów leada Jan Odmowa.')
      await expect(failure.getByRole('button', { name: 'Ponów pobieranie szczegółów' })).toHaveCount(0)
      await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toHaveCount(0)
    }
  })
}

test('sales CRM retries a failed projection refresh without repeating the confirmed lead write', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Ewa')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Potwierdzona')
  await page.getByLabel('E-mail', { exact: true }).fill('projection@example.test')

  let failedListRead = false
  let writes = 0
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/v1/sales/leads' && request.method() === 'POST') writes++
  })
  await page.route(url => url.pathname === '/api/v1/sales/leads', async route => {
    if (route.request().method() === 'GET' && !failedListRead) {
      failedListRead = true
      await route.abort('failed')
      return
    }
    await route.continue()
  })

  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)
  const staleProjection = page.getByTestId('sales-projection-refresh-failed')
  await expect(staleProjection).toBeVisible()
  await expect(staleProjection.getByRole('alert')).toContainText('Zmiana została zapisana')
  await expect(page.getByText('Zapisano lead.', { exact: true })).toBeVisible()
  expect(writes).toBe(1)

  const refreshedList = responseFor(page, '/api/v1/sales/leads')
  await staleProjection.getByRole('button', { name: 'Odśwież widok bez ponawiania zapisu' }).click()
  expect((await refreshedList).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Ewa Potwierdzona', exact: true })).toBeVisible()
  await expect(page.getByTestId('sales-projection-refresh-failed')).toHaveCount(0)
  expect(writes).toBe(1)
})


test('sales CRM requires explicit marketing consent and offers per-OSK retention controls', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await expect(page.getByRole('heading', { name: 'Retencja i anonimizacja leadów' })).toBeVisible()
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Ewa')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Prywatność')
  await page.getByLabel('Telefon', { exact: true }).fill('500777888')
  await page.getByLabel('E-mail', { exact: true }).fill('ewa.privacy@example.test')
  await page.getByLabel('Źródło zapytania').fill('web')
  await page.getByLabel('Kategoria prawa jazdy').selectOption({ label: 'B' })
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  const createdResponse = await created
  expect(createdResponse.status()).toBe(201)
  const createdLead = await createdResponse.json()

  const consentPanel = page.getByRole('region', { name: 'Zgody marketingowe' })
  await expect(consentPanel).toContainText('Brak zgody')
  await page.getByLabel('Wersja treści zgody').fill('marketing-pl-2026-01')
  await page.getByLabel('Źródło dowodu').fill('signed_form')
  const grant = responseFor(page, '/api/v1/sales/leads/' + createdLead.id + '/marketing-consents', 'POST')
  await consentPanel.getByRole('button', { name: 'Zapisz zgodę' }).first().click()
  expect((await grant).status()).toBe(201)
  await expect(consentPanel).toContainText('Zgoda udzielona')

  const revoke = responseFor(page, '/api/v1/sales/leads/' + createdLead.id + '/marketing-consents/revoke', 'POST')
  await consentPanel.getByRole('button', { name: 'Wycofaj zgodę' }).first().click()
  expect((await revoke).status()).toBe(201)
  await expect(consentPanel).toContainText('Brak zgody')

  await page.getByLabel('Okres retencji (miesiące; puste = wyłączone)').fill('12')
  await page.getByLabel('Referencja polityki OSK').fill('OSK-PRIVACY-POLICY-2026')
  await page.getByLabel('Obowiązuje od').fill('2026-01-01T00:00')
  const policy = responseFor(page, '/api/v1/sales/privacy-policy', 'PUT')
  await page.getByRole('button', { name: 'Zapisz politykę' }).click()
  expect((await policy).status()).toBe(200)
  await expect(page.getByRole('status')).toContainText('Zapisano politykę retencji tej szkoły.')
  await expect(page.getByRole('button', { name: 'Podgląd rekordów do anonimizacji' })).toBeEnabled()

  const holdPanel = page.getByTestId('lead-privacy-hold-panel')
  await expect(holdPanel).toBeVisible()
  const holdPath = '/api/v1/sales/leads/' + createdLead.id + '/privacy-holds'
  const createdHold = responseFor(page, holdPath, 'POST')
  await holdPanel.getByLabel('Rodzaj wstrzymania').selectOption('legal_hold')
  await holdPanel.getByLabel('Powód wstrzymania').fill('Weryfikacja reklamacji')
  await holdPanel.getByRole('button', { name: 'Wstrzymaj anonimizację' }).click()
  expect((await createdHold).status()).toBe(201)
  await expect(holdPanel.getByTestId('active-privacy-hold')).toContainText('Weryfikacja reklamacji')
  await expect(holdPanel).toContainText('Utworzono wstrzymanie')
  const holdList = await page.request.get(holdPath)
  expect(holdList.status()).toBe(200)
  expect(await holdList.json()).toMatchObject({
    active: { hold_code: 'legal_hold', reason: 'Weryfikacja reklamacji' },
    history: [{ event_type: 'created', reason_code: 'legal_hold' }],
  })
  const releasedHold = responseFor(page, holdPath + '/' + (await holdList.json()).active.id + '/release', 'POST')
  page.once('dialog', dialog => dialog.accept())
  await holdPanel.getByRole('button', { name: 'Zwolnij wstrzymanie' }).click()
  expect((await releasedHold).status()).toBe(200)
  await expect(holdPanel).not.toContainText('Weryfikacja reklamacji')
  await expect(holdPanel).toContainText('Zwolniono wstrzymanie')

  const archive = responseFor(page, '/api/v1/sales/leads/' + createdLead.id + '/archive', 'POST')
  page.once('dialog', dialog => dialog.accept())
  await page.getByRole('button', { name: 'Archiwizuj lead' }).click()
  expect((await archive).status()).toBe(200)
  const archivePanel = page.getByRole('region', { name: 'Archiwum leadów' })
  await expect(archivePanel).toContainText('Ewa Prywatność')

  const restore = responseFor(page, '/api/v1/sales/leads/' + createdLead.id + '/restore', 'POST')
  await archivePanel.getByRole('button', { name: 'Przywróć' }).click()
  expect((await restore).status()).toBe(200)
  await expect(archivePanel).not.toContainText('Ewa Prywatność')
})


test('sales CRM archived register searches and paginates beyond the first ten records', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  for (let index = 1; index <= 11; index++) {
    const created = await page.request.post('/api/v1/sales/leads', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken ?? '',
        'Idempotency-Key': randomUUID(),
      },
      data: { first_name: 'Archiwum', last_name: 'Rekord ' + index, email: 'archiwum-' + index + '@example.test' },
    })
    expect(created.status(), 'lead create ' + index).toBe(201)
    const lead = await created.json()
    const archived = await page.request.post('/api/v1/sales/leads/' + lead.id + '/archive', {
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': csrfToken ?? '',
        'If-Match': '"v' + lead.version + '"',
        'Idempotency-Key': randomUUID(),
      },
      data: { reason_code: 'archive_browser_test' },
    })
    expect(archived.status(), 'lead archive ' + index).toBe(200)
  }

  const archive = page.getByRole('region', { name: 'Archiwum leadów' })
  await archive.getByRole('button', { name: 'Odśwież archiwum' }).click()
  await expect(archive).toContainText('11 zarchiwizowanych leadów')
  await archive.getByLabel('Liczba leadów w archiwum').selectOption('10')
  await expect(archive.getByTestId('archived-lead-row')).toHaveCount(10)
  await archive.getByLabel('Szukaj w archiwum').fill('archiwum-11@example.test')
  await archive.getByRole('button', { name: 'Szukaj' }).click()
  await expect(archive.getByTestId('archived-lead-row')).toHaveCount(1)
  await expect(archive).toContainText('Rekord 11')
  await archive.getByRole('button', { name: 'Wyczyść wyszukiwanie' }).click()
  await archive.getByLabel('Liczba leadów w archiwum').selectOption('10')
  await expect(archive.getByTestId('archived-lead-row')).toHaveCount(10)
  await archive.getByRole('button', { name: 'Następna strona archiwum' }).click()
  await expect(archive.getByTestId('archived-lead-row')).toHaveCount(1)
  await expect(archive).toContainText('Strona 2 z 2')
})

test('sales CRM distinguishes successful empty projections from populated results', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')

  const list = page.getByRole('region', { name: 'Lista leadów' })
  await expect(list).toContainText('Brak leadów.')
  await expect(list.getByTestId('lead-list-initial-error')).toHaveCount(0)

  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const queue = page.getByRole('region', { name: 'Kolejka kontaktów' })
  await expect(queue).toContainText('Brak kontaktów w tym zakresie.')
  await expect(queue.getByRole('alert')).toHaveCount(0)

  await page.getByRole('button', { name: 'Pokaż raport sprzedaży' }).click()
  const report = page.getByRole('region', { name: 'Raport sprzedaży' })
  await expect(report).toContainText('Brak leadów do zestawienia.')
  await expect(report.getByRole('alert')).toHaveCount(0)

  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Ewa')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Wynik')
  await page.getByLabel('E-mail', { exact: true }).fill('empty-to-populated@example.test')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)

  await expect(list).toContainText('Ewa Wynik')
  const queueRefresh = queue.getByRole('button', { name: 'Odśwież kolejkę' })
  await queueRefresh.click()
  await expect(queue).toContainText('Ewa Wynik')
  await report.getByRole('button', { name: 'Odśwież raport' }).click()
  await expect(report.getByTestId('sales-report-total')).toHaveText('1')
  await expect(report).not.toContainText('Brak leadów do zestawienia.')
})

test('sales CRM ignores a late consent projection from a previously selected lead', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')

  async function createLead(lastName, email) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Ewa')
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('E-mail', { exact: true }).fill(email)
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    await expect(page.getByRole('region', { name: 'Szczegóły leada' }).getByRole('heading', { name: 'Ewa ' + lastName })).toBeVisible()
  }

  await createLead('Pierwsza', 'zgoda-pierwsza@example.test')
  await createLead('Druga', 'zgoda-druga@example.test')
  const rows = await page.request.get('/api/v1/sales/leads')
  const leadRows = (await rows.json()).data
  const first = leadRows.find(lead => lead.email === 'zgoda-pierwsza@example.test')
  const second = leadRows.find(lead => lead.email === 'zgoda-druga@example.test')
  expect(first).toBeTruthy()
  expect(second).toBeTruthy()

  const firstPath = '/api/v1/sales/leads/' + first.id + '/marketing-consents'
  let consentReads = 0
  await page.route(url => url.pathname === firstPath, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    consentReads++
    if (consentReads === 1) {
      await route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'Temporary read failure.' }) })
      return
    }
    await new Promise(resolve => { releaseFirstConsent = resolve })
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        current: { email: { granted: true, wording_version: 'STALE-FIRST-LEAD', evidence_recorded_at: '2026-12-14T10:00:00Z' } },
        history: [],
      }),
    })
  })
  let releaseFirstConsent
  const list = page.getByRole('region', { name: 'Lista leadów' })
  await list.getByRole('button', { name: 'Ewa Pierwsza', exact: true }).click()
  const consent = page.getByRole('region', { name: 'Zgody marketingowe' })
  await expect(consent.getByRole('alert')).toBeVisible()

  const delayedRequest = page.waitForRequest(request => request.url().includes(firstPath) && request.method() === 'GET')
  await consent.getByRole('button', { name: 'Ponów odczyt zgód' }).click()
  await delayedRequest

  await list.getByRole('button', { name: 'Ewa Druga', exact: true }).click()
  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  await expect(details.getByRole('heading', { name: 'Ewa Druga' })).toBeVisible()
  const secondConsent = page.getByRole('region', { name: 'Zgody marketingowe' })
  await expect(secondConsent).toContainText('E-mail:')
  await expect(secondConsent).toContainText('Brak zgody')

  const lateResponse = page.waitForResponse(response => response.url().includes(firstPath) && response.status() === 200)
  releaseFirstConsent()
  expect((await lateResponse).status()).toBe(200)
  await expect(secondConsent).not.toContainText('STALE-FIRST-LEAD')
  await expect(secondConsent).toContainText('Brak zgody')
})


test('sales CRM treats permission-denied reads as non-retryable across every operator panel', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  const denied = route => route.fulfill({
    status: 403,
    contentType: 'application/json',
    body: JSON.stringify({ message: 'Read denied by A18 fixture.' }),
  })

  await page.goto('/sprzedaz')

  async function createLead(lastName, email) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Jan')
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('E-mail', { exact: true }).fill(email)
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
  }

  await createLead('Odmowa', 'a18-denied@example.test')
  const lead = (await (await page.request.get('/api/v1/sales/leads')).json()).data
    .find(item => item.email === 'a18-denied@example.test')
  expect(lead).toBeTruthy()

  // Creating a second record changes the selected lead. The 403 routes are
  // installed before selecting the first record again, so every read below
  // is guaranteed to exercise the intended request path.
  await createLead('Kontrolna', 'a18-control@example.test')

  // Create the fixture leads while the category dictionary is available; then
  // deny its next read independently so the form's required lookup cannot
  // block the setup writes being exercised by this permission-boundary test.
  await page.route(url => url.pathname === '/api/v1/driving-categories', denied, { times: 1 })
  await page.reload()
  const lookup = page.getByTestId('sales-lookup-error').filter({ hasText: 'Kategorie prawa jazdy' })
  await expect(lookup.getByRole('alert')).toContainText('Nie masz uprawnień do odczytu')
  await expect(lookup.getByRole('button', { name: /Ponów pobieranie/ })).toHaveCount(0)

  const base = '/api/v1/sales/leads/' + lead.id
  await page.route(url => url.pathname === base + '/tasks', denied, { times: 1 })
  await page.route(url => url.pathname === base + '/marketing-consents', denied, { times: 1 })
  await page.route(url => url.pathname === base + '/contacts', denied, { times: 1 })
  await page.route(url => url.pathname === base + '/duplicate-candidates', denied, { times: 1 })
  await page.route(url => url.pathname === '/api/v1/sales/report', denied, { times: 1 })
  await page.route(url => url.pathname === '/api/v1/sales/leads' && url.searchParams.has('contact_queue'), denied, { times: 1 })

  const list = page.getByRole('region', { name: 'Lista leadów' })
  const taskDenied = page.waitForResponse(response => response.url().includes(base + '/tasks') && response.status() === 403)
  const consentDenied = page.waitForResponse(response => response.url().includes(base + '/marketing-consents') && response.status() === 403)
  await list.getByRole('button', { name: 'Jan Odmowa', exact: true }).click()
  expect((await taskDenied).status()).toBe(403)
  expect((await consentDenied).status()).toBe(403)

  const details = page.getByRole('region', { name: 'Szczegóły leada' })
  const taskFailure = details.getByText('Nie masz uprawnień do odczytu: zadań kontaktowych.')
  await expect(taskFailure).toBeVisible()
  await expect(details.getByRole('button', { name: 'Ponów pobieranie zadań' })).toHaveCount(0)

  const consent = page.getByRole('region', { name: 'Zgody marketingowe' })
  await expect(consent.getByRole('alert')).toContainText('Nie masz uprawnień do odczytu: historii zgód.')
  await expect(consent.getByRole('button', { name: 'Ponów odczyt zgód' })).toHaveCount(0)

  const historyDenied = page.waitForResponse(response => response.url().includes(base + '/contacts') && response.status() === 403)
  await details.getByRole('button', { name: 'Historia kontaktów' }).click()
  expect((await historyDenied).status()).toBe(403)
  const history = details.getByRole('region', { name: 'Historia kontaktów' })
  await expect(history.getByRole('alert')).toContainText('Nie masz uprawnień do odczytu: historii kontaktów.')
  await expect(history.getByRole('button', { name: 'Ponów odczyt historii' })).toHaveCount(0)

  const duplicatesDenied = page.waitForResponse(response => response.url().includes(base + '/duplicate-candidates') && response.status() === 403)
  await details.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  expect((await duplicatesDenied).status()).toBe(403)
  await expect(details.getByText('Nie masz uprawnień do odczytu: kandydatów na duplikaty.', { exact: true })).toBeVisible()
  await expect(details.getByRole('button', { name: 'Ponów sprawdzanie duplikatów' })).toHaveCount(0)

  const reportDenied = page.waitForResponse(response => response.url().includes('/api/v1/sales/report') && response.status() === 403)
  await page.getByRole('button', { name: 'Pokaż raport sprzedaży' }).click()
  expect((await reportDenied).status()).toBe(403)
  const report = page.getByRole('region', { name: 'Raport sprzedaży' })
  await expect(report.getByRole('alert')).toContainText('Nie masz uprawnień do odczytu: raportu sprzedaży.')
  await expect(report.getByRole('button', { name: 'Ponów pobieranie raportu' })).toHaveCount(0)

  const queueDenied = page.waitForResponse(response => response.url().includes('/api/v1/sales/leads') && response.url().includes('contact_queue') && response.status() === 403)
  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  expect((await queueDenied).status()).toBe(403)
  const queue = page.getByRole('region', { name: 'Kolejka kontaktów' })
  await expect(queue.getByRole('alert')).toContainText('Nie masz uprawnień do odczytu: kolejki kontaktów.')
  await expect(queue.getByRole('button', { name: 'Ponów pobieranie kolejki' })).toHaveCount(0)
})



test('sales CRM bulk follow-up planning creates one audited task per selected open lead only', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  await page.goto('/sprzedaz')

  for (const [firstName, lastName, phone] of [
    ['Alicja', 'Zadanie', '+48 500 333 001'],
    ['Barbara', 'Zadanie', '+48 500 333 002'],
    ['Celina', 'Pominieta', '+48 500 333 003'],
  ]) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill(firstName)
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('Telefon', { exact: true }).fill(phone)
    const created = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/v1/sales/leads' && response.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
  }

  const bulk = page.getByTestId('sales-bulk-assignment')
  await expect(bulk).toBeVisible()
  await bulk.getByRole('checkbox', { name: 'Zaznacz wszystkie leady na tej stronie' }).check()
  await page.getByRole('checkbox', { name: 'Zaznacz lead: Celina Pominieta' }).uncheck()
  await bulk.getByLabel('Treść zadania').fill('Oddzwonić i potwierdzić zainteresowanie')
  await bulk.getByLabel('Termin kontaktu').fill('2026-12-18T10:00')
  await bulk.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })

  const taskRequests = []
  page.on('request', request => {
    if (/\/api\/v1\/sales\/leads\/[0-9a-f-]+\/tasks$/.test(new URL(request.url()).pathname)
      && request.method() === 'POST') {
      taskRequests.push(request)
    }
  })
  page.on('dialog', dialog => dialog.accept())
  await bulk.getByRole('button', { name: 'Utwórz zadania dla wybranych' }).click()
  await expect.poll(() => taskRequests.length).toBe(2)
  expect(taskRequests.map(request => request.headers()['idempotency-key']).every(Boolean)).toBe(true)
  expect(new Set(taskRequests.map(request => request.headers()['idempotency-key'])).size).toBe(2)

  await expect(page.getByTestId('sales-bulk-task-result')).toContainText('Zapisano zadania: 2 · Do ręcznej weryfikacji: 0')
  const list = await page.request.get('/api/v1/sales/leads?per_page=50')
  expect(list.status()).toBe(200)
  const leads = (await list.json()).data
  const byName = Object.fromEntries(leads.map(lead => [lead.first_name, lead.id]))
  const membersResponse = await page.request.get('/api/v1/sales/members')
  expect(membersResponse.status()).toBe(200)
  const assigneeId = (await membersResponse.json()).data.find(member => member.label === 'Anna Testowa').id
  for (const name of ['Alicja', 'Barbara']) {
    const tasks = await page.request.get('/api/v1/sales/leads/' + byName[name] + '/tasks')
    expect(tasks.status()).toBe(200)
    const taskData = (await tasks.json()).data
    expect(taskData).toHaveLength(1)
    expect(taskData[0]).toMatchObject({
      title: 'Oddzwonić i potwierdzić zainteresowanie',
      status: 'open',
      assigned_membership_id: assigneeId,
    })
    expect(new Date(taskData[0].due_at).getTime()).toBe(Date.UTC(2026, 11, 18, 9, 0))
  }
  const untouched = await page.request.get('/api/v1/sales/leads/' + byName.Celina + '/tasks')
  expect(untouched.status()).toBe(200)
  expect((await untouched.json()).data).toHaveLength(0)
})

test('sales CRM bulk lifecycle transition applies only selected eligible leads with versioned audited commands', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  await page.goto('/sprzedaz')

  for (const [firstName, lastName, phone] of [
    ['Alicja', 'Etap', '+48 500 444 001'],
    ['Barbara', 'Etap', '+48 500 444 002'],
    ['Celina', 'BezZmian', '+48 500 444 003'],
  ]) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill(firstName)
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('Telefon', { exact: true }).fill(phone)
    const created = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/v1/sales/leads' && response.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
  }

  const bulk = page.getByTestId('sales-bulk-assignment')
  await bulk.getByRole('checkbox', { name: 'Zaznacz wszystkie leady na tej stronie' }).check()
  await page.getByRole('checkbox', { name: 'Zaznacz lead: Celina BezZmian' }).uncheck()
  const transition = page.getByTestId('sales-bulk-lifecycle')
  await transition.getByLabel('Nowy etap').selectOption('contacted')

  const responses = []
  page.on('response', response => {
    if (/\/api\/v1\/sales\/leads\/[0-9a-f-]+\/transitions$/.test(new URL(response.url()).pathname)
      && response.request().method() === 'POST') responses.push(response)
  })
  page.on('dialog', dialog => dialog.accept())
  await transition.getByRole('button', { name: 'Zmień etap wybranych' }).click()
  await expect.poll(() => responses.length).toBe(2)
  expect(responses.map(response => response.status())).toEqual([200, 200])
  expect(responses.every(response => Boolean(response.request().headers()['if-match']))).toBe(true)
  expect(responses.every(response => Boolean(response.request().headers()['idempotency-key']))).toBe(true)
  await expect(page.getByTestId('sales-bulk-lifecycle-result')).toContainText('Zapisano: 2 · Niepowodzenia: 0')

  const list = await page.request.get('/api/v1/sales/leads?per_page=50')
  expect(list.status()).toBe(200)
  const leads = (await list.json()).data
  expect(leads.find(lead => lead.first_name === 'Alicja').status).toBe('contacted')
  expect(leads.find(lead => lead.first_name === 'Barbara').status).toBe('contacted')
  expect(leads.find(lead => lead.first_name === 'Celina').status).toBe('new')
})

test('sales CRM bulk assignment targets only selected visible leads and records each command', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  await page.goto('/sprzedaz')

  for (const [firstName, lastName, phone] of [
    ['Alicja', 'Masowa', '+48 500 222 001'],
    ['Barbara', 'Masowa', '+48 500 222 002'],
    ['Celina', 'BezZmian', '+48 500 222 003'],
  ]) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill(firstName)
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('Telefon', { exact: true }).fill(phone)
    const created = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/v1/sales/leads' && response.request().method() === 'POST',
    )
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
  }

  const bulk = page.getByTestId('sales-bulk-assignment')
  await expect(bulk).toBeVisible()
  await expect(page.locator('.sales-list li')).toHaveCount(3)
  await bulk.getByRole('checkbox', { name: 'Zaznacz wszystkie leady na tej stronie' }).check()
  await expect(bulk).toContainText('Wybrane: 3 z 3')
  await page.getByRole('checkbox', { name: 'Zaznacz lead: Celina BezZmian' }).uncheck()
  await expect(bulk).toContainText('Wybrane: 2 z 3')
  await bulk.getByLabel('Nowy opiekun').selectOption({ label: 'Anna Testowa' })

  const assignmentResponses = []
  page.on('response', response => {
    if (/\/api\/v1\/sales\/leads\/[0-9a-f-]+\/assign$/.test(new URL(response.url()).pathname)
      && response.request().method() === 'POST') {
      assignmentResponses.push(response)
    }
  })
  page.on('dialog', dialog => dialog.accept())
  await bulk.getByRole('button', { name: 'Przypisz wybrane leady' }).click()
  await expect.poll(() => assignmentResponses.length).toBe(2)
  expect(assignmentResponses.map(response => response.status())).toEqual([200, 200])
  await expect(bulk).toContainText('Zapisano: 2 · Niepowodzenia: 0')
  await expect(page.locator('.sales-list li').filter({ hasText: 'Alicja Masowa' }).getByTestId('lead-list-assignee')).toHaveText('Opiekun: Anna Testowa')
  await expect(page.locator('.sales-list li').filter({ hasText: 'Barbara Masowa' }).getByTestId('lead-list-assignee')).toHaveText('Opiekun: Anna Testowa')
  await expect(page.locator('.sales-list li').filter({ hasText: 'Celina BezZmian' }).getByTestId('lead-list-assignee')).toHaveText('Bez opiekuna')
})


test.describe('A17 CRM contact history uses the OSK timezone independently of the device', () => {
  test.use({ timezoneId: 'America/Los_Angeles' })

  test('records and displays contact times in Warsaw and rejects DST gaps and repeats', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'set-timezone=Europe/Warsaw'], { cwd: root, env: process.env })
    await page.clock.install({ time: new Date('2020-01-15T11:00:00Z') })
    await page.goto('/sprzedaz')
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill('Historia czasu')
    await page.getByLabel('E-mail', { exact: true }).fill('contact-timezone@example.test')
    const leadCreated = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    const leadResponse = await leadCreated
    expect(leadResponse.status()).toBe(201)
    const lead = await leadResponse.json()

    const history = page.getByRole('region', { name: 'Historia kontaktów' })
    await history.getByRole('button', { name: 'Historia kontaktów' }).click()
    await expect(history).toContainText('w strefie czasowej OSK: Europe/Warsaw')
    await expect(history).toContainText('Brak wpisów kontaktu.')
    await history.getByRole('button', { name: 'Dodaj wpis kontaktu' }).click()
    await expect(history.getByLabel('Czas zdarzenia')).toHaveValue('2020-01-15T12:00')
    await history.getByLabel('Czas zdarzenia').fill('2020-01-15T12:30:45')
    await history.getByLabel('Dalszy termin po zdarzeniu').fill('2020-01-15T13:15:30')
    await history.getByLabel('Kanał zdarzenia').selectOption('phone')
    await history.getByLabel('Kierunek').selectOption('outbound')
    await history.getByLabel('Wynik kontaktu').selectOption('reached')
    const contactCreated = responseFor(page, '/api/v1/sales/leads/' + lead.id + '/contacts', 'POST')
    await history.getByRole('button', { name: 'Zapisz wpis' }).click()
    const contactResponse = await contactCreated
    expect(contactResponse.status()).toBe(200)
    expect(contactResponse.request().postDataJSON().occurred_at).toBe('2020-01-15T11:30:45.000Z')
    expect(contactResponse.request().postDataJSON().follow_up_at).toBe('2020-01-15T12:15:30.000Z')
    await expect(history).toContainText('12:30')
    await expect(history).toContainText('13:15')
    await expect(history).toContainText('GMT+1')

    let contactWrites = 0
    page.on('request', request => {
      if (request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/contacts')) contactWrites++
    })
    await history.getByRole('button', { name: 'Dodaj wpis kontaktu' }).click()
    await history.getByLabel('Czas zdarzenia').fill('2030-03-31T02:30')
    await history.getByLabel('Kanał zdarzenia').selectOption('phone')
    await history.getByLabel('Kierunek').selectOption('outbound')
    await history.getByLabel('Wynik kontaktu').selectOption('no_answer')
    await history.getByRole('button', { name: 'Zapisz wpis' }).click()
    await expect(history.getByRole('alert')).toContainText('nie istnieje lub występuje dwukrotnie')
    expect(contactWrites).toBe(0)

    await history.getByLabel('Czas zdarzenia').fill('2030-10-27T02:30')
    await history.getByRole('button', { name: 'Zapisz wpis' }).click()
    await expect(history.getByRole('alert')).toContainText('nie istnieje lub występuje dwukrotnie')
    expect(contactWrites).toBe(0)
  })
})

test('Sales CRM requires explicit OSK opt-in independently from named staff grants and can be switched off', async ({ page }) => {
  const owner = await registerOwner(page)
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)

  await page.goto('/ustawienia')
  const crmAccess = page.getByRole('region', { name: 'Dostęp do Sales CRM' })
  await expect(crmAccess).toBeVisible()
  await expect(crmAccess).toContainText('Wyłączony')
  await expect(crmAccess).toContainText('nie nadaje żadnych uprawnień użytkownikom')

  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, '/api/v1/organization/settings/sales-crm-access', 'PUT')
  await crmAccess.getByRole('button', { name: 'Jawnie dopuść Sales CRM dla tej szkoły' }).click()
  expect((await enabled).status()).toBe(200)
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)

  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(200)

  await page.goto('/ustawienia')
  const enabledCard = page.getByRole('region', { name: 'Dostęp do Sales CRM' })
  await expect(enabledCard).toContainText('Dopuszczony')
  page.once('dialog', dialog => dialog.accept())
  const disabled = responseFor(page, '/api/v1/organization/settings/sales-crm-access', 'PUT')
  await enabledCard.getByRole('button', { name: 'Wyłącz Sales CRM dla tej szkoły' }).click()
  expect((await disabled).status()).toBe(200)
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)
})


test('student attention queue filters missing next practical lesson and unfinished past sessions', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-student-attention'], { cwd: root, env: process.env })
  const requests = []
  await page.route('**/api/v1/sales/student-attention-queue*', async route => {
    const url = new URL(route.request().url())
    requests.push(url.searchParams.get('kind') || 'all')
    const kind = url.searchParams.get('kind') || 'all'
    const base = {
      course_id: '00000000-0000-4000-8000-000000000101', student_id: '00000000-0000-4000-8000-000000000102',
      student_name: 'Jan Testowy', category_code: 'B', training_stage: 'practical', started_at: '2026-01-01T10:00:00Z',
      no_credited_training_minutes: false, upcoming_practical_count: 0, no_upcoming_practical_lesson: true,
      unfinished_past_practical_count: 2, document_issues: [], documents_check_unavailable: false,
    }
    const item = kind === 'needs_schedule' || kind === 'unfinished_sessions' ? base : null
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({
      data: item ? [base] : [], meta: { page: 1, per_page: 50, total: item ? 1 : 0, last_page: 1, documents_check_unavailable: 0, timezone: 'Europe/Warsaw', as_of: '2026-12-20T12:00:00+00:00' },
    }) })
  })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const queue = page.getByTestId('student-attention-queue')
  await expect(queue).toBeVisible()
  await queue.getByRole('button', { name: 'Brak następnej jazdy' }).click()
  await expect(queue).toContainText('Brak zaplanowanej kolejnej jazdy praktycznej')
  await queue.getByRole('button', { name: 'Niezakończone jazdy' }).click()
  await expect(queue).toContainText('Niezakończone jazdy z przeszłości: 2')
  expect(requests).toContain('needs_schedule')
  expect(requests).toContain('unfinished_sessions')
})


test('sales CRM CSV import dialog traps keyboard focus, closes on Escape and restores its trigger', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')

  const trigger = page.getByRole('button', { name: 'Importuj CSV' })
  await trigger.click()
  const dialog = page.getByRole('dialog', { name: 'Import leadów z CSV' })
  const fileInput = dialog.getByLabel('Plik CSV')
  const close = dialog.getByRole('button', { name: 'Zamknij' })

  await expect(dialog).toBeVisible()
  await expect(fileInput).toBeFocused()

  await page.keyboard.press('Shift+Tab')
  await expect(close).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(fileInput).toBeFocused()

  await page.keyboard.press('Escape')
  await expect(dialog).toBeHidden()
  await expect(trigger).toBeFocused()
})

test('sales CRM CSV import previews server duplicates and creates only explicitly selected rows', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Duplikat')
  await page.getByLabel('Nazwisko', { exact: true }).fill('ImportTest')
  await page.getByLabel('Telefon', { exact: true }).fill('500777111')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)
  await page.getByRole('button', { name: 'Importuj CSV' }).click()
  await page.locator('input[type="file"]').setInputFiles({ name: 'leady.csv', mimeType: 'text/csv', buffer: Buffer.from('first_name,last_name,phone,email,preferred_contact_channel,source_code\nDuplikat,ImportTest,500777111,,phone,arkusz\nNowy,Importowany,500777222,nowy@example.test,email,arkusz\n') })
  const dialog = page.getByRole('dialog', { name: 'Import leadów z CSV' })
  await expect(dialog).toContainText('Duplikat / podobny kontakt')
  await expect(dialog).toContainText('Preflight serwera zakończony')
  const rows = dialog.locator('tbody tr')
  await expect(rows).toHaveCount(2)
  await expect(rows.nth(0).getByRole('checkbox')).not.toBeChecked()
  await expect(rows.nth(1).getByRole('checkbox')).toBeChecked()
  const imported = responseFor(page, '/api/v1/sales/leads', 'POST')
  await dialog.getByRole('button', { name: 'Importuj wybrane (1)' }).click()
  const importedResponse = await imported
  expect(importedResponse.status()).toBe(201)
  expect(importedResponse.request().headers()['idempotency-key']).toBeTruthy()
  await expect(dialog).toContainText('Utworzono: 1. Błędy: 0.')
  await expect(rows.nth(1)).toContainText('Zaimportowano')
  await expect(page.getByRole('button', { name: 'Nowy Importowany', exact: true })).toBeVisible()
})


test('sales CRM exports only the visible lead page as formula-safe UTF-8 CSV', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Jan')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Eksportowy')
  await page.getByLabel('Telefon', { exact: true }).fill('500888111')
  await page.getByLabel('Źródło zapytania').fill('=2+2')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)

  const downloadPromise = page.waitForEvent('download')
  await page.getByTestId('sales-leads-export-csv').click()
  const download = await downloadPromise
  expect(download.suggestedFilename()).toBe('osk-crm-leady-widoczna-strona.csv')
  const csv = await readFile(await download.path(), 'utf8')
  expect(csv.charCodeAt(0)).toBe(0xFEFF)
  expect(csv).toContain('"Jan"')
  expect(csv).toContain('"\'=2+2"')
  expect(csv).toContain('"Nowy"')
})


test('CRM lead notes are visible only after explicit grants and support audited redaction', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  // Wait for the authenticated landing navigation to settle before navigating
  // directly to CRM; otherwise the pending post-login redirect can abort this goto.
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })
  const permissions = (await page.locator('meta[name="sales-permissions"]').getAttribute('content') ?? '').split(',')
  expect(permissions).toEqual(expect.arrayContaining(['crm_notes.view', 'crm_notes.manage']))
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Notatka')
  await page.getByLabel('Nazwisko', { exact: true }).fill('A28')
  await page.getByLabel('Telefon', { exact: true }).fill('500 111 222')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)
  const panel = page.getByRole('region', { name: 'Notatki i załączniki' })
  await expect(panel).toBeVisible()
  await panel.getByLabel('Dodaj notatkę').fill('Oddzwonić po zakończeniu jazd.')
  const added = page.waitForResponse(response =>
    new URL(response.url()).pathname.startsWith('/api/v1/crm/records/sales_lead/')
      && response.request().method() === 'POST'
      && new URL(response.url()).pathname.endsWith('/notes'),
  )
  await panel.getByRole('button', { name: 'Dodaj notatkę' }).click()
  expect((await added).status()).toBe(201)
  await expect(panel).toContainText('Oddzwonić po zakończeniu jazd.')
  page.once('dialog', dialog => dialog.accept('Żądanie operatora'))
  await panel.getByRole('button', { name: 'Anonimizuj notatkę' }).click()
  await expect(panel).toContainText('[Treść zanonimizowana]')
  await expect(panel).not.toContainText('Oddzwonić po zakończeniu jazd.')
})


test('CRM communication templates validate placeholders and render a preview without delivery', async ({ page }) => {
  const owner = await registerOwner(page)
  expect((await page.request.get('/api/v1/crm/communication-templates')).status()).toBe(404)

  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const refreshedLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await refreshedLogin).status()).toBe(200)
  // Wait for the authenticated landing navigation to settle before navigating
  // directly to CRM; otherwise the pending post-login redirect can abort this goto.
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await page.goto('/sprzedaz', { waitUntil: 'domcontentloaded' })

  const permissions = (await page.locator('meta[name="sales-permissions"]').getAttribute('content') ?? '').split(',')
  expect(permissions).toEqual(expect.arrayContaining([
    'crm_communication_templates.view',
    'crm_communication_templates.manage',
  ]))

  await page.getByRole('button', { name: 'Szablony komunikacji' }).click()
  const panel = page.getByTestId('crm-communication-templates')
  await expect(panel).toBeVisible()
  await panel.getByRole('button', { name: 'Nowy szablon' }).click()
  await panel.getByLabel('Nazwa').fill('Powitanie kursanta')
  await panel.getByLabel('Kanał szablonu').selectOption('email')
  await panel.getByLabel('Temat').fill('Witaj {{first_name}}')
  await panel.getByLabel('Treść', { exact: true }).fill('Cześć {{first_name}}, zapraszamy do {{organization_name}}.')
  await panel.getByLabel('first_name').fill('Maria')
  await panel.getByLabel('organization_name').fill('OSK Testowa')
  await panel.getByRole('button', { name: 'Podgląd' }).click()
  const preview = panel.getByRole('region', { name: 'Podgląd szablonu' })
  await expect(preview).toContainText('Witaj Maria')
  await expect(preview).toContainText('Cześć Maria, zapraszamy do OSK Testowa.')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const invalidPreview = await page.request.post('/api/v1/crm/communication-templates/preview', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
    },
    data: { body: 'Nieznany placeholder {{unsupported_field}}' },
  })
  expect(invalidPreview.status()).toBe(409)

  const created = responseFor(page, '/api/v1/crm/communication-templates', 'POST')
  await panel.getByRole('button', { name: 'Zapisz szablon' }).click()
  expect((await created).status()).toBe(201)
  await expect(panel.getByText('Powitanie kursanta')).toBeVisible()
  await expect(panel).toContainText('Nie wysyła SMS, e-maili ani powiadomień push')

  page.once('dialog', dialog => dialog.accept())
  await panel.getByRole('button', { name: 'Archiwizuj' }).click()
  await expect(panel.getByText('Powitanie kursanta')).toHaveCount(0)
})


test('sales CRM bulk follow-up continues after one selected lead becomes ineligible', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  await page.goto('/sprzedaz')

  for (const [firstName, lastName, phone] of [
    ['Alicja', 'Czesciowy', '+48 500 555 001'],
    ['Barbara', 'Czesciowy', '+48 500 555 002'],
    ['Celina', 'Zamknieta', '+48 500 555 003'],
  ]) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill(firstName)
    await page.getByLabel('Nazwisko', { exact: true }).fill(lastName)
    await page.getByLabel('Telefon', { exact: true }).fill(phone)
    const created = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
  }

  const list = await page.request.get('/api/v1/sales/leads?per_page=50')
  expect(list.status()).toBe(200)
  const leads = (await list.json()).data
  const staleLead = leads.find(lead => lead.first_name === 'Celina')
  expect(staleLead?.status).toBe('new')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const transition = await page.request.post('/api/v1/sales/leads/' + staleLead.id + '/transitions', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken ?? '',
      'If-Match': '"v1"',
      'Idempotency-Key': randomUUID(),
    },
    data: { target_status: 'lost', reason_code: 'price' },
  })
  expect(transition.status()).toBe(200)

  const bulk = page.getByTestId('sales-bulk-assignment')
  await expect(bulk).toBeVisible()
  await bulk.getByRole('checkbox', { name: 'Zaznacz wszystkie leady na tej stronie' }).check()
  await expect(bulk).toContainText('Wybrane: 3 z 3')
  await bulk.getByLabel('Treść zadania').fill('Oddzwonić i potwierdzić zainteresowanie')
  await bulk.getByLabel('Termin kontaktu').fill('2026-12-18T10:00')
  await bulk.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })

  const taskResponses = []
  page.on('response', response => {
    if (/\/api\/v1\/sales\/leads\/[0-9a-f-]+\/tasks$/.test(new URL(response.url()).pathname)
      && response.request().method() === 'POST') taskResponses.push(response)
  })
  page.on('dialog', dialog => dialog.accept())
  await bulk.getByRole('button', { name: 'Utwórz zadania dla wybranych' }).click()
  await expect.poll(() => taskResponses.length).toBe(3)
  expect(taskResponses.map(response => response.status()).sort()).toEqual([201, 201, 422])
  const keys = taskResponses.map(response => response.request().headers()['idempotency-key'])
  expect(keys.every(Boolean)).toBe(true)
  expect(new Set(keys).size).toBe(3)

  await expect(page.getByTestId('sales-bulk-task-result')).toContainText('Zapisano zadania: 2 · Do ręcznej weryfikacji: 1')
  await expect(page.getByTestId('sales-bulk-task-result')).toContainText('Celina Zamknieta')
  const refreshed = await page.request.get('/api/v1/sales/leads?per_page=50')
  expect(refreshed.status()).toBe(200)
  const refreshedLeads = (await refreshed.json()).data
  for (const name of ['Alicja', 'Barbara']) {
    const lead = refreshedLeads.find(item => item.first_name === name)
    const tasks = await page.request.get('/api/v1/sales/leads/' + lead.id + '/tasks')
    expect(tasks.status()).toBe(200)
    expect((await tasks.json()).data).toHaveLength(1)
  }
  const closed = refreshedLeads.find(item => item.first_name === 'Celina')
  expect(closed.status).toBe('lost')
  const closedTasks = await page.request.get('/api/v1/sales/leads/' + closed.id + '/tasks')
  expect(closedTasks.status()).toBe(200)
  expect((await closedTasks.json()).data).toHaveLength(0)
})

test('sales CRM atomically completes only explicitly selected contact queue tasks', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const headers = () => ({
    Accept: 'application/json',
    'X-CSRF-TOKEN': csrfToken ?? '',
    'Idempotency-Key': randomUUID(),
  })
  const membersResponse = await page.request.get('/api/v1/sales/members')
  expect(membersResponse.status()).toBe(200)
  const assigneeId = (await membersResponse.json()).data[0].id
  const createdTasks = []
  for (const [firstName, lastName, phone] of [
    ['Alicja', 'DoZamkniecia', '+48 500 555 101'],
    ['Barbara', 'DoZamkniecia', '+48 500 555 102'],
  ]) {
    const leadResponse = await page.request.post('/api/v1/sales/leads', {
      headers: headers(),
      data: { first_name: firstName, last_name: lastName, phone },
    })
    expect(leadResponse.status()).toBe(201)
    const lead = await leadResponse.json()
    const taskResponse = await page.request.post('/api/v1/sales/leads/' + lead.id + '/tasks', {
      headers: headers(),
      data: {
        title: 'Oddzwonić — ' + firstName,
        due_at: '2026-12-24T10:00:00+01:00',
        assigned_membership_id: assigneeId,
      },
    })
    expect(taskResponse.status()).toBe(201)
    createdTasks.push({ leadId: lead.id, task: await taskResponse.json() })
  }

  const reminder = await page.request.post('/api/v1/sales/leads', {
    headers: headers(),
    data: { first_name: 'Celina', last_name: 'TylkoTermin', phone: '+48 500 555 103', next_follow_up_at: '2026-12-24T11:00:00+01:00' },
  })
  expect(reminder.status()).toBe(201)

  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const queue = page.getByRole('region', { name: 'Kolejka kontaktów' })
  const taskCheckboxes = queue.getByRole('checkbox', { name: /Zaznacz zadanie:/ })
  await expect(taskCheckboxes).toHaveCount(2)
  await expect(queue).toContainText('Celina TylkoTermin')
  await taskCheckboxes.nth(0).check()
  await taskCheckboxes.nth(1).check()
  await expect(queue).toContainText('Wybrane zadania: 2 / 20')
  await queue.getByRole('button', { name: 'Przygotuj zakończenie' }).click()
  await expect(queue).toContainText('Potwierdź zakończenie dokładnie 2 wybranych zadań')
  const completion = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/sales/lead-tasks/bulk-complete' && response.request().method() === 'POST',
  )
  await queue.getByRole('button', { name: 'Potwierdź zakończenie' }).click()
  const completed = await completion
  expect(completed.status()).toBe(200)
  expect(await completed.json()).toMatchObject({ completed_count: 2 })

  for (const entry of createdTasks) {
    const response = await page.request.get('/api/v1/sales/leads/' + entry.leadId + '/tasks')
    expect(response.status()).toBe(200)
    expect((await response.json()).data[0]).toMatchObject({ id: entry.task.id, status: 'completed', version: 2 })
  }
  await expect(queue).toContainText('Zakończono 2 zadań')
  await expect(queue.getByRole('checkbox', { name: /Zaznacz zadanie:/ })).toHaveCount(0)
})

test('sales CRM bulk task completion rejects a stale selected task without partial completion', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const headers = () => ({
    Accept: 'application/json',
    'X-CSRF-TOKEN': csrfToken ?? '',
    'Idempotency-Key': randomUUID(),
  })
  const membersResponse = await page.request.get('/api/v1/sales/members')
  expect(membersResponse.status()).toBe(200)
  const assigneeId = (await membersResponse.json()).data[0].id
  const created = []
  for (const [firstName, phone] of [['Alicja', '+48 500 555 201'], ['Barbara', '+48 500 555 202']]) {
    const leadResponse = await page.request.post('/api/v1/sales/leads', {
      headers: headers(),
      data: { first_name: firstName, last_name: 'Konflikt', phone },
    })
    expect(leadResponse.status()).toBe(201)
    const lead = await leadResponse.json()
    const taskResponse = await page.request.post('/api/v1/sales/leads/' + lead.id + '/tasks', {
      headers: headers(),
      data: { title: 'Zadanie ' + firstName, due_at: '2026-12-24T10:00:00+01:00', assigned_membership_id: assigneeId },
    })
    expect(taskResponse.status()).toBe(201)
    created.push({ lead, task: await taskResponse.json() })
  }

  await page.getByRole('button', { name: 'Kolejka kontaktów' }).click()
  const queue = page.getByRole('region', { name: 'Kolejka kontaktów' })
  const checkboxes = queue.getByRole('checkbox', { name: /Zaznacz zadanie:/ })
  await expect(checkboxes).toHaveCount(2)
  await checkboxes.nth(0).check()
  await checkboxes.nth(1).check()
  await queue.getByRole('button', { name: 'Przygotuj zakończenie' }).click()

  const concurrentCompletion = await page.request.post('/api/v1/sales/leads/' + created[0].lead.id + '/tasks', {
    headers: headers(),
    data: { action: 'complete', task_id: created[0].task.id, expected_version: 1 },
  })
  expect(concurrentCompletion.status()).toBe(200)

  const bulkResponse = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/sales/lead-tasks/bulk-complete' && response.request().method() === 'POST',
  )
  await queue.getByRole('button', { name: 'Potwierdź zakończenie' }).click()
  expect((await bulkResponse).status()).toBe(409)
  await expect(queue.getByRole('alert')).toContainText('selected follow-up tasks changed')
  const firstTasks = await page.request.get('/api/v1/sales/leads/' + created[0].lead.id + '/tasks')
  const secondTasks = await page.request.get('/api/v1/sales/leads/' + created[1].lead.id + '/tasks')
  expect((await firstTasks.json()).data[0]).toMatchObject({ status: 'completed', version: 2 })
  expect((await secondTasks.json()).data[0]).toMatchObject({ status: 'open', version: 1 })
  await expect(queue).not.toContainText('Zakończono 2 zadań')
  await expect(queue.getByRole('checkbox', { name: /Zaznacz zadanie:/ })).toHaveCount(2)
})


test('team saved views are separate from personal views in the real CRM panel', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-team-views'], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  const teamButton = page.getByRole('button', { name: 'Widoki zespołowe', exact: true })
  await expect(teamButton).toBeVisible()
  const opened = responseFor(page, '/api/v1/private-views/leads/team', 'GET')
  await teamButton.click()
  expect((await opened).status()).toBe(200)
  await expect(page.getByText('Współdzielone w tej szkole')).toBeVisible()

  await page.getByLabel('Nazwa widoku').fill('Chromium — wspólny widok')
  const saved = responseFor(page, '/api/v1/private-views/leads/team', 'PUT')
  await page.getByRole('button', { name: 'Zapisz jako nowy' }).click()
  expect((await saved).status()).toBe(200)
  const teamViewSelect = page.getByRole('combobox', { name: 'Widok' })
  await expect(teamViewSelect.locator('option', { hasText: 'Chromium — wspólny widok' })).toHaveCount(1)
  await teamViewSelect.selectOption({ label: 'Chromium — wspólny widok' })
  await expect(teamViewSelect).toHaveValue('0')
  await expect(page.getByRole('button', { name: 'Zastosuj widok' })).toBeEnabled()

  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const privateResponse = await page.request.get('/api/v1/private-views/leads', {
    headers: { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken },
  })
  expect(privateResponse.status()).toBe(200)
  expect((await privateResponse.json()).items).toEqual([])
})


test('team-view readers can apply shared views but cannot manage them without the explicit manage grant', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-team-view-only'], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  const teamButton = page.getByRole('button', { name: 'Widoki zespołowe', exact: true })
  await expect(teamButton).toBeVisible()
  const opened = responseFor(page, '/api/v1/private-views/leads/team', 'GET')
  await teamButton.click()
  expect((await opened).status()).toBe(200)
  await expect(page.getByText('Współdzielone w tej szkole')).toBeVisible()
  await expect(page.getByLabel('Nazwa widoku')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Zapisz jako nowy' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Zastąp nazwę i filtry' })).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Usuń widok' })).toHaveCount(0)
})


for (const scenario of [
  { mode: 'with-office-student-bulk-actions-without-courses-edit', permission: 'courses.edit' },
  { mode: 'with-office-student-bulk-actions-without-staff-view', permission: 'staff.view' },
  { mode: 'with-office-student-bulk-actions-without-execute-students', permission: 'crm_office_segment_actions.execute_students' },
  { mode: 'with-office-student-bulk-actions-without-student-owner-assign', permission: 'students.owner.assign' },
  { mode: 'with-office-student-bulk-actions-without-courses-interrupt', permission: 'courses.interrupt' },
  { mode: 'with-office-student-bulk-actions-without-courses-resume', permission: 'courses.resume' },
]) {
  test('student owner bulk actions respect explicit grants without ' + scenario.permission + ' in Chromium', async ({ page }) => {
    const owner = await registerOwner(page)
    execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, scenario.mode], { cwd: root, env: process.env })
    await page.context().clearCookies()
    await loginCrmOwner(page, owner)

    const permissions = (await page.locator('meta[name="sales-permissions"]').getAttribute('content') ?? '').split(',')
    expect(permissions).not.toContain(scenario.permission)
    for (const required of ['courses.edit', 'staff.view', 'crm_office_segment_actions.execute_students', 'courses.interrupt', 'courses.resume']) {
      if (required !== scenario.permission) expect(permissions).toContain(required)
    }

    await page.getByRole('button', { name: 'Segmentacja biura', exact: true }).click()
    const officeWorkspace = page.getByRole('region', { name: 'Warsztat segmentacji biura' })
    const panel = officeWorkspace.getByRole('region', { name: 'Segmenty kursantów biura' })
    await expect(panel).toBeVisible()
    await panel.getByLabel('Nazwa segmentu').fill('Chromium — brak grantu ' + scenario.permission)
    const created = responseFor(page, '/api/v1/sales/office-segments', 'POST')
    await panel.getByRole('button', { name: 'Zapisz segment' }).click()
    expect((await created).status()).toBe(201)
    const savedSegmentPicker = panel.getByRole('combobox', { name: 'Zapisane segmenty' })
    await expect(savedSegmentPicker).toContainText('Chromium — brak grantu ' + scenario.permission)
    expect(await savedSegmentPicker.inputValue()).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i)

    const sharedActions = officeWorkspace.getByTestId('office-bulk-actions')
    await expect(sharedActions).toBeVisible()
    const subjectPicker = sharedActions.getByLabel('Typ segmentu')
    if (await subjectPicker.count()) await subjectPicker.selectOption('student')
    const sharedSegmentPicker = sharedActions.getByLabel('Segment', { exact: true })
    await expect(sharedSegmentPicker).toContainText('Chromium — brak grantu ' + scenario.permission)
    await sharedSegmentPicker.selectOption({ label: 'Chromium — brak grantu ' + scenario.permission })
    expect(await sharedSegmentPicker.inputValue()).toBe(await savedSegmentPicker.inputValue())
    const actionValues = await sharedActions.getByLabel('Operacja').locator('option').evaluateAll(options => options.map(option => option.value))
    if (scenario.permission === 'courses.edit') {
      expect(actionValues).not.toContain('assign_student_owner')
      expect(actionValues).toContain('assign_student_record_owner')
    } else if (scenario.permission === 'students.owner.assign') {
      expect(actionValues).toContain('assign_student_owner')
      expect(actionValues).not.toContain('assign_student_record_owner')
    } else if (scenario.permission === 'courses.interrupt' || scenario.permission === 'courses.resume') {
      // Removing one course lifecycle grant must not hide independent student-owner actions.
      expect(actionValues).toContain('assign_student_owner')
      expect(actionValues).toContain('assign_student_record_owner')
    } else {
      expect(actionValues).not.toContain('assign_student_owner')
      expect(actionValues).not.toContain('assign_student_record_owner')
    }
    if (scenario.permission === 'courses.interrupt') expect(actionValues).not.toContain('interrupt_course')
    if (scenario.permission === 'courses.resume') expect(actionValues).not.toContain('resume_course')
    if (scenario.permission === 'courses.edit') {
      // The record-owner action is independent of the course-enrollment owner grant.
      await sharedActions.getByLabel('Operacja').selectOption('assign_student_record_owner')
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela zapisu' })).toHaveCount(0)
      await expect(sharedActions.getByLabel('Właściciel zapisu (aktywny członek OSK)')).toHaveCount(0)
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela kursanta' })).toBeVisible()
      await expect(sharedActions.getByLabel('Właściciel kursanta (aktywny członek OSK)').locator('option').nth(1)).toBeAttached()
    } else if (scenario.permission === 'students.owner.assign') {
      // Course-enrollment ownership remains independently available.
      await sharedActions.getByLabel('Operacja').selectOption('assign_student_owner')
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela kursanta' })).toHaveCount(0)
      await expect(sharedActions.getByLabel('Właściciel kursanta (aktywny członek OSK)')).toHaveCount(0)
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela zapisu' })).toBeVisible()
      await expect(sharedActions.getByLabel('Właściciel zapisu (aktywny członek OSK)').locator('option').nth(1)).toBeAttached()
    } else if (scenario.permission === 'courses.interrupt' || scenario.permission === 'courses.resume') {
      // Select each independent owner operation before checking its conditional editor.
      await sharedActions.getByLabel('Operacja').selectOption('assign_student_record_owner')
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela kursanta' })).toBeVisible()
      await expect(sharedActions.getByLabel('Właściciel kursanta (aktywny członek OSK)').locator('option').nth(1)).toBeAttached()
      await sharedActions.getByLabel('Operacja').selectOption('assign_student_owner')
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela zapisu' })).toBeVisible()
      await expect(sharedActions.getByLabel('Właściciel zapisu (aktywny członek OSK)').locator('option').nth(1)).toBeAttached()
    } else {
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela kursanta' })).toHaveCount(0)
      await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela zapisu' })).toHaveCount(0)
      await expect(sharedActions.getByLabel('Właściciel kursanta (aktywny członek OSK)')).toHaveCount(0)
      await expect(sharedActions.getByLabel('Właściciel zapisu (aktywny członek OSK)')).toHaveCount(0)
    }
  })
}

test('chromium shared office bulk panel runs student owner and stage actions with mixed per-record outcomes', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-office-student-bulk-actions'], { cwd: root, env: process.env })
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  const salesPermissionHints = (await page.locator('meta[name="sales-permissions"]').getAttribute('content') ?? '').split(',')
  expect(salesPermissionHints).toContain('courses.edit')
  expect(salesPermissionHints).toContain('staff.view')
  expect(salesPermissionHints).toContain('crm_office_segment_actions.execute_students')
  expect(salesPermissionHints).toContain('courses.stage.change')
  expect(salesPermissionHints).toContain('courses.cancel')
  expect(salesPermissionHints).toContain('courses.restore')
  expect(salesPermissionHints).toContain('courses.interrupt')
  expect(salesPermissionHints).toContain('courses.resume')
  expect(salesPermissionHints).toContain('students.owner.assign')

  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const headers = { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken, 'Idempotency-Key': randomUUID() }
  const staffResponse = await page.request.post('/api/v1/staff', {
    headers,
    data: {
      email: 'browser-student-owner-' + randomBytes(6).toString('hex') + '@example.test',
      first_name: 'Instruktor',
      last_name: 'Niezmienny',
      staff_type_codes: ['Instructor'],
      category_ids: [],
      location_ids: [],
    },
  })
  expect(staffResponse.status()).toBe(201)
  const instructor = await staffResponse.json()
  const courseIds = []
  const studentIds = []
  const studentNames = ['Kursant OwnerFirst', 'Kursant OwnerSecond']
  for (let index = 0; index < studentNames.length; index += 1) {
    const studentResponse = await page.request.post('/api/v1/students', {
      headers: { ...headers, 'Idempotency-Key': randomUUID() },
      data: { first_name: 'Kursant', last_name: index === 0 ? 'OwnerFirst' : 'OwnerSecond', birth_date: '1990-01-01', no_pesel: true },
    })
    expect(studentResponse.status()).toBe(201)
    const student = await studentResponse.json()
    studentIds.push(student.id)
    const courseResponse = await page.request.post('/api/v1/students/' + student.id + '/course-enrollments', {
      headers: { ...headers, 'Idempotency-Key': randomUUID() },
      data: {
        training_type: 'basic',
        driving_category_code: 'B',
        pkk_number: 'BROWSER-OWNER-' + randomBytes(6).toString('hex'),
        started_at: '2026-12-01T08:00:00+01:00',
        lead_instructor_id: instructor.id,
      },
    })
    expect(courseResponse.status()).toBe(201)
    courseIds.push((await courseResponse.json()).id)
  }


  const noCourseStudentResponse = await page.request.post('/api/v1/students', {
    headers: { ...headers, 'Idempotency-Key': randomUUID() },
    data: { first_name: 'Kursant', last_name: 'BezZapisu', birth_date: '1990-01-01', no_pesel: true },
  })
  expect(noCourseStudentResponse.status()).toBe(201)
  const noCourseStudent = await noCourseStudentResponse.json()
  studentIds.push(noCourseStudent.id)

  // The student segment panel is intentionally mounted whenever its view grants are present;
  // opening office segmentation activates (and refreshes) its owner picker without remounting it.
  await expect(page.getByRole('region', { name: 'Segmenty kursantów biura' })).toBeVisible()
  await page.getByRole('button', { name: 'Segmentacja biura', exact: true }).click()
  const officeWorkspace = page.getByRole('region', { name: 'Warsztat segmentacji biura' })
  await expect(officeWorkspace.getByRole('region', { name: 'Prywatne segmenty CRM' })).toBeVisible()
  const panel = officeWorkspace.getByRole('region', { name: 'Segmenty kursantów biura' })
  await expect(panel).toBeVisible()
  await panel.getByLabel('Nazwa segmentu').fill('Chromium — mieszane wyniki kursantów')
  const created = responseFor(page, '/api/v1/sales/office-segments', 'POST')
  await panel.getByRole('button', { name: 'Zapisz segment' }).click()
  expect((await created).status()).toBe(201)
  await expect(panel).toContainText('Kursant OwnerFirst')
  await expect(panel).toContainText('Kursant OwnerSecond')

  const savedSegments = await page.request.get('/api/v1/sales/office-segments/saved?subject_type=student', { headers })
  expect(savedSegments.status()).toBe(200)
  const segmentId = (await savedSegments.json()).data[0].id
  const sharedActions = officeWorkspace.getByTestId('office-bulk-actions')
  await expect(sharedActions).toBeVisible()
  const studentSubjectPicker = sharedActions.getByLabel('Typ segmentu')
  if (await studentSubjectPicker.count()) await studentSubjectPicker.selectOption('student')
  await sharedActions.getByLabel('Segment', { exact: true }).selectOption({ label: 'Chromium — mieszane wyniki kursantów' })
  await sharedActions.getByLabel('Operacja').selectOption('assign_student_owner')
  await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela zapisu' })).toBeVisible()
  const courseOwnerPicker = sharedActions.getByLabel('Właściciel zapisu (aktywny członek OSK)')
  await expect(courseOwnerPicker.locator('option').nth(1)).toBeAttached()
  await courseOwnerPicker.selectOption({ index: 1 })

  const preview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await preview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 2 rekordów')
  await expect(sharedActions.getByRole('dialog')).toContainText('Pominięto 1 kursantów bez zapisu na kurs.')

  const bumpedCourseVersion = execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'bump-course-version', courseIds[1]], { cwd: root, env: process.env, encoding: 'utf8' })
  const [, concurrentOwnerMembershipId] = bumpedCourseVersion.trim().split('|CONCURRENT_OWNER=')
  expect(bumpedCourseVersion.trim()).toBe('COURSE_VERSION_BUMPED=2|CONCURRENT_OWNER=' + concurrentOwnerMembershipId)
  expect(concurrentOwnerMembershipId).toMatch(/^[0-9a-f-]{36}$/i)
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const executed = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  const executionResponse = await executed
  expect(executionResponse.status()).toBe(200)
  const report = await executionResponse.json()
  expect(report).toMatchObject({ total_count: 2, success_count: 1, conflict_count: 1, status: 'completed', processed_count: 2 })
  expect(report.results.map(result => result.status).sort()).toEqual(['conflict', 'success'])
  const reportStatus = sharedActions.getByRole('status', { name: 'Trwały raport masowej akcji' })
  await expect(reportStatus).toHaveCount(1)
  await expect(reportStatus).toContainText('sukces: 1')
  await expect(reportStatus).toContainText('konflikty: 1')

  const firstCourse = await page.request.get('/api/v1/course-enrollments/' + courseIds[0], { headers })
  const secondCourse = await page.request.get('/api/v1/course-enrollments/' + courseIds[1], { headers })
  expect(firstCourse.status()).toBe(200)
  expect(secondCourse.status()).toBe(200)
  expect((await firstCourse.json()).owner_membership_id).toBeTruthy()
  expect((await secondCourse.json()).owner_membership_id).toBe(concurrentOwnerMembershipId)
  expect((await firstCourse.json()).lead_instructor_id).toBe(instructor.id)
  expect((await secondCourse.json()).lead_instructor_id).toBe(instructor.id)

  // Course-level ownership above excluded the student without an enrollment.
  // Record-level ownership is stored on Student and includes all three students.
  await sharedActions.getByLabel('Operacja').selectOption('assign_student_record_owner')
  await expect(sharedActions.getByRole('region', { name: 'Masowe przypisanie właściciela kursanta' })).toBeVisible()
  const studentOwnerPicker = sharedActions.getByLabel('Właściciel kursanta (aktywny członek OSK)')
  await expect(studentOwnerPicker.locator('option').nth(1)).toBeAttached()
  await studentOwnerPicker.selectOption({ index: 1 })
  const studentOwnerPreview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await studentOwnerPreview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 3 rekordów')
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 3 rekordów/ }).check()
  const studentOwnerExecution = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await studentOwnerExecution).status()).toBe(200)
  const studentOwnerReport = await (await studentOwnerExecution).json()
  expect(studentOwnerReport, 'Student owner per-record outcomes: ' + JSON.stringify(studentOwnerReport.results)).toMatchObject({ total_count: 3, success_count: 3, conflict_count: 0, status: 'completed' })
  const ownerAuditEvidence = execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'assert-student-owner-audit', ...studentIds], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(ownerAuditEvidence.trim()).toBe('STUDENT_OWNER_AUDITS=3')
  for (const studentId of studentIds) {
    const student = await page.request.get('/api/v1/students/' + studentId, { headers })
    expect(student.status()).toBe(200)
    expect((await student.json()).owner_membership_id).toBeTruthy()
  }

  await sharedActions.getByLabel('Operacja').selectOption('transition_course_stage')
  await sharedActions.getByLabel('Docelowy etap').selectOption('theory')
  const stagePreview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await stagePreview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 2 rekordów')
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const stageExecution = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await stageExecution).status()).toBe(200)
  const stageReport = await (await stageExecution).json()
  expect(stageReport).toMatchObject({ total_count: 2, success_count: 2, conflict_count: 0, status: 'completed', processed_count: 2 })
  const firstCourseAfterStage = await page.request.get('/api/v1/course-enrollments/' + courseIds[0], { headers })
  const secondCourseAfterStage = await page.request.get('/api/v1/course-enrollments/' + courseIds[1], { headers })
  expect((await firstCourseAfterStage.json()).lead_instructor_id).toBe(instructor.id)
  expect((await secondCourseAfterStage.json()).lead_instructor_id).toBe(instructor.id)
  const refreshedSegment = await page.request.get('/api/v1/sales/office-segments?subject_type=student&saved_segment_id=' + segmentId, { headers })
  expect(refreshedSegment.status()).toBe(200)
  const refreshedRows = (await refreshedSegment.json()).data
  // The unfiltered segment deliberately retains the student without an enrollment;
  // course-stage actions affect the two enrollments and must not invent a stage for that student.
  expect(refreshedRows).toHaveLength(3)
  expect(refreshedRows.find(row => row.id === noCourseStudent.id)).toMatchObject({ course_id: null, stage: null })
  expect(refreshedRows.filter(row => courseIds.includes(row.course_id)).map(row => row.stage)).toEqual(['theory', 'theory'])


  // Interrupt and resume are explicit, separately granted lifecycle commands in this same panel.
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'interrupt-course', courseIds[1]], { cwd: root, env: process.env })
  await sharedActions.getByLabel('Operacja').selectOption('interrupt_course')
  await sharedActions.getByLabel('Powód zmiany statusu kursu (wymagany)').fill('Przerwanie po decyzji biura')
  const interruptPreview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await interruptPreview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 2 rekordów')
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const interruptExecution = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await interruptExecution).status()).toBe(200)
  const interruptReport = await (await interruptExecution).json()
  expect(interruptReport).toMatchObject({ total_count: 2, success_count: 1, conflict_count: 1, status: 'completed', processed_count: 2 })
  expect(interruptReport.results.map(result => result.status).sort()).toEqual(['conflict', 'success'])
  for (const courseId of courseIds) {
    const course = await page.request.get('/api/v1/course-enrollments/' + courseId, { headers })
    expect((await course.json()).interrupted_at).toBeTruthy()
  }

  await sharedActions.getByLabel('Operacja').selectOption('resume_course')
  await sharedActions.getByLabel('Powód zmiany statusu kursu (wymagany)').fill('Wznowienie po decyzji biura')
  const resumePreview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await resumePreview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 2 rekordów')
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const resumeExecution = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await resumeExecution).status()).toBe(200)
  expect(await (await resumeExecution).json()).toMatchObject({ total_count: 2, success_count: 2, conflict_count: 0, status: 'completed' })
  for (const courseId of courseIds) {
    const course = await page.request.get('/api/v1/course-enrollments/' + courseId, { headers })
    expect((await course.json()).interrupted_at).toBeFalsy()
  }

  // Exercise the course lifecycle status action through the same shared office panel.
  // One course is cancelled before preview, so the confirmed batch must persist one
  // success and one per-record conflict rather than failing atomically.
  const secondCourseBeforeCancel = await page.request.get('/api/v1/course-enrollments/' + courseIds[1], { headers })
  expect(secondCourseBeforeCancel.status()).toBe(200)
  const secondCourseVersion = (await secondCourseBeforeCancel.json()).version
  const preCancelled = await page.request.post('/api/v1/course-enrollments/' + courseIds[1] + '/cancel', {
    headers: { ...headers, 'Idempotency-Key': randomUUID(), 'If-Match': '"v' + secondCourseVersion + '"' },
    data: { reason: 'Konflikt przygotowany do testu mieszanych wyników' },
  })
  expect(preCancelled.status()).toBe(200)

  await sharedActions.getByLabel('Operacja').selectOption('cancel_course')
  await sharedActions.getByLabel('Powód zmiany statusu kursu (wymagany)').fill('Masowe anulowanie po kontroli biura')
  const cancelPreview = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions/preview', 'POST')
  await sharedActions.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await cancelPreview).status()).toBe(200)
  await expect(sharedActions.getByRole('dialog')).toContainText('Dokładny zakres: 2 rekordów')
  await sharedActions.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const cancelExecution = responseFor(page, '/api/v1/sales/office-segments/' + segmentId + '/bulk-actions', 'POST')
  await sharedActions.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await cancelExecution).status()).toBe(200)
  const cancelReport = await (await cancelExecution).json()
  expect(cancelReport).toMatchObject({ total_count: 2, success_count: 1, conflict_count: 1, failure_count: 0, status: 'completed', processed_count: 2 })
  expect(cancelReport.results.map(result => result.status).sort()).toEqual(['conflict', 'success'])
  for (const courseId of courseIds) {
    const course = await page.request.get('/api/v1/course-enrollments/' + courseId, { headers })
    expect(course.status()).toBe(200)
    expect((await course.json()).cancelled_at).toBeTruthy()
  }
})

test('chromium shared office bulk panel executes whole-segment lead follow-up with exact preview', async ({ page }) => {
  const owner = await registerOwner(page)
  const fixture = JSON.parse(execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-office-bulk-actions'], { cwd: root, env: process.env, encoding: 'utf8' }))
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  await page.getByRole('button', { name: 'Segmentacja biura', exact: true }).click()
  const panel = page.getByTestId('office-bulk-actions')
  await expect(panel).toBeVisible()
  const subjectPicker = panel.getByLabel('Typ segmentu')
  if (await subjectPicker.count()) await subjectPicker.selectOption('lead')
  await panel.getByLabel('Segment', { exact: true }).selectOption({ label: 'Chromium — mieszane wyniki biura' })
  await panel.getByLabel('Operacja').selectOption('create_follow_up_task')
  await panel.getByLabel('Zakres operacji').selectOption('all_segment')
  await panel.getByLabel('Tytuł zadania').fill('Kontakt z całym segmentem')
  await panel.getByLabel('Termin follow-up (czas OSK)').fill('2026-12-27T12:00')

  const preview = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions/preview', 'POST')
  await panel.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await preview).status()).toBe(200)
  await expect(panel.getByRole('heading', { name: 'Podgląd: 2 leadów' })).toBeVisible()
  await expect(panel.getByText(/Serwer wykona całość w partiach po 50 rekordów/)).toBeVisible()
  await panel.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()

  const executed = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions', 'POST')
  await panel.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await executed).status()).toBe(200)
  const report = await (await executed).json()
  expect(report).toMatchObject({ total_count: 2, success_count: 2, status: 'completed', processed_count: 2, remaining_count: 0 })
  await expect(panel.getByText(/Zakończono operację dla całego wskazanego zakresu/)).toBeVisible()
  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const headers = { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken }
  for (const leadId of [fixture.first_lead_id, fixture.second_lead_id]) {
    const tasks = await page.request.get('/api/v1/sales/leads/' + leadId + '/tasks', { headers })
    expect(tasks.status()).toBe(200)
    expect((await tasks.json()).data).toEqual(expect.arrayContaining([expect.objectContaining({ title: 'Kontakt z całym segmentem' })]))
  }
})

test('chromium shared office bulk panel runs lead owner and status actions with mixed outcomes', async ({ page }) => {
  const owner = await registerOwner(page)
  const fixture = JSON.parse(execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'with-office-bulk-actions'], { cwd: root, env: process.env, encoding: 'utf8' }))
  await page.context().clearCookies()
  await loginCrmOwner(page, owner)

  await page.getByRole('button', { name: 'Segmentacja biura', exact: true }).click()
  const leadPanel = page.getByTestId('crm-private-segments')
  await expect(leadPanel.getByLabel('Wybierz Ada OfficeBulkFirst')).toBeVisible()
  await expect(leadPanel.getByLabel('Wybierz Ewa OfficeBulkSecond')).toBeVisible()
  await leadPanel.getByLabel('Wybierz Ada OfficeBulkFirst').check()
  await leadPanel.getByLabel('Wybierz Ewa OfficeBulkSecond').check()

  const panel = page.getByTestId('office-bulk-actions')
  await expect(panel).toBeVisible()
  const subjectPicker = panel.getByLabel('Typ segmentu')
  if (await subjectPicker.count()) await subjectPicker.selectOption('lead')
  await panel.getByLabel('Segment', { exact: true }).selectOption({ label: 'Chromium — mieszane wyniki biura' })
  await expect(panel.getByLabel('Zakres operacji')).toContainText('Zaznaczone rekordy (2)')
  await panel.getByLabel('Zakres operacji').selectOption('selected')
  await panel.getByLabel('Operacja').selectOption('assign_lead_owner')
  const ownerPicker = panel.getByLabel('Nowy właściciel')
  await expect(ownerPicker.locator('option').nth(1)).toBeAttached()
  await ownerPicker.selectOption({ index: 1 })

  const preview = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions/preview', 'POST')
  await panel.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await preview).status()).toBe(200)
  await expect(panel.getByRole('heading', { name: 'Podgląd: 2 leadów' })).toBeVisible()

  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email, 'bump-lead-version', fixture.second_lead_id], { cwd: root, env: process.env })
  await panel.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const executed = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions', 'POST')
  await panel.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await executed).status()).toBe(200)
  await expect(panel.getByRole('status', { name: 'Trwały raport masowej akcji' })).toContainText('sukces: 1')
  await expect(panel.getByRole('status', { name: 'Trwały raport masowej akcji' })).toContainText('konflikty: 1')
  await expect(panel.getByRole('status', { name: 'Trwały raport masowej akcji' })).toContainText('success')
  await expect(panel.getByRole('status', { name: 'Trwały raport masowej akcji' })).toContainText('conflict')

  const reportStatus = panel.getByRole('status', { name: 'Trwały raport masowej akcji' })
  const reportText = await reportStatus.innerText()
  const batchId = reportText.match(/Raport: ([0-9a-f-]{36})/)?.[1]
  expect(batchId).toBeTruthy()
  const officeContext = await page.locator('meta[name="office-context"]').getAttribute('content')
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const reportResponse = await page.request.get('/api/v1/sales/office-segments/bulk-action-reports/' + batchId, {
    headers: { 'X-Office-Context': officeContext, 'X-CSRF-TOKEN': csrfToken },
  })
  expect(reportResponse.status()).toBe(200)
  const report = await reportResponse.json()
  expect(report).toMatchObject({ total_count: 2, success_count: 1, conflict_count: 1, failure_count: 0, denied_count: 0 })
  expect(report.results.map(result => result.status).sort()).toEqual(['conflict', 'success'])

  await panel.getByLabel('Operacja').selectOption('transition_lead_status')
  await panel.getByLabel('Zakres operacji').selectOption('all_segment')
  await panel.getByLabel('Nowy status').selectOption('contacted')
  const statusPreview = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions/preview', 'POST')
  await panel.getByRole('button', { name: 'Przygotuj podgląd operacji' }).click()
  expect((await statusPreview).status()).toBe(200)
  await expect(panel.getByRole('heading', { name: 'Podgląd: 2 leadów' })).toBeVisible()
  await panel.getByRole('checkbox', { name: /Potwierdzam operację dla dokładnie 2 rekordów/ }).check()
  const statusExecution = responseFor(page, '/api/v1/sales/office-segments/' + fixture.segment_id + '/bulk-actions', 'POST')
  await panel.getByRole('button', { name: 'Potwierdź i wykonaj', exact: true }).click()
  expect((await statusExecution).status()).toBe(200)
  expect(await (await statusExecution).json()).toMatchObject({ total_count: 2, success_count: 2, status: 'completed' })
  const leadsAfterStatus = (await (await page.request.get('/api/v1/sales/leads?per_page=50')).json()).data
  expect(leadsAfterStatus.find(lead => lead.id === fixture.first_lead_id).status).toBe('contacted')
  expect(leadsAfterStatus.find(lead => lead.id === fixture.second_lead_id).status).toBe('contacted')
})
