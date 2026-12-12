import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'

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
  return { email, password }
}

test('sales CRM is default deny and supports enquiry through conversion', async ({ page }) => {
  const owner = await registerOwner(page)
  await expect(page.getByRole('link', { name: 'CRM sprzedaży' })).toHaveCount(0)
  await page.goto('/sprzedaz')
  await expect(page.getByRole('alert')).toContainText('Nie masz uprawnień')
  expect((await page.request.get('/api/v1/sales/leads')).status()).toBe(403)
  expect((await page.request.get('/api/v1/sales/report')).status()).toBe(403)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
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
  const createdAtLabel = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)), createdBody.created_at)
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
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Preferowany kontakt: E-mail')
  await expect(rowChannels).toHaveText(['Preferowany kontakt: E-mail'])
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Następny kontakt:')
  const leadDetails = await page.request.get('/api/v1/sales/leads/' + createdBody.id)
  expect(leadDetails.status()).toBe(200)
  const updatedLeadBody = await leadDetails.json()
  const expectedFollowUp = await page.evaluate(value => new Date(value).toISOString(), '2030-01-16T13:30')
  expect(new Date(updatedLeadBody.next_follow_up_at).toISOString()).toBe(expectedFollowUp)
  const updatedAtLabel = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)), updatedLeadBody.updated_at)
  await expect(contactDetails).toContainText('Ostatnia zmiana: ' + updatedAtLabel)
  await expect(rowUpdatedAt).toHaveText('Ostatnia zmiana: ' + updatedAtLabel)
  await expect(rowUpdatedAt.locator('time')).toHaveAttribute('datetime', updatedLeadBody.updated_at)
  await expect(rowCreatedAt.locator('time')).toHaveAttribute('datetime', createdBody.created_at)
  const rowAssignees = page.getByTestId('lead-list-assignee')
  await expect(rowAssignees).toHaveText(['Bez opiekuna'])
  await page.getByRole('region', { name: 'Szczegóły leada' }).getByLabel('Opiekun').selectOption({ label: 'Anna Testowa' })
  await page.getByRole('button', { name: 'Przypisz', exact: true }).click()
  await expect(page.getByRole('status')).toContainText('Zapisano zmianę.')
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Opiekun: Anna Testowa')
  await expect(rowAssignees).toHaveText(['Opiekun: Anna Testowa'])
  await page.getByLabel('Zadanie', { exact: true }).fill('Oddzwonić')
  await page.getByLabel('Termin', { exact: true }).fill('2030-01-15T12:00')
  await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
  await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
  const taskRegion = page.getByRole('region', { name: 'Szczegóły leada' })
  await expect(taskRegion).toContainText('Oddzwonić')
  await expect(taskRegion).toContainText('Otwarte')
  await expect(taskRegion).toContainText('Opiekun: Anna Testowa')
  const taskPath = '/api/v1/sales/leads/' + createdBody.id + '/tasks'
  await page.route(url => url.pathname === taskPath, route => route.abort('failed'), { times: 2 })
  await page.getByRole('region', { name: 'Lista leadów' }).getByRole('button', { name: 'Maria CRM Testowa' }).click()
  const retryTasks = taskRegion.getByRole('button', { name: 'Ponów pobieranie zadań' })
  await expect(retryTasks).toBeEnabled()
  await expect(taskRegion.getByRole('alert')).toContainText('Nie udało się pobrać zadań kontaktowych.')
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
  await expect(taskRegion.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
  await expect(taskDraft).toHaveValue('Zachowany szkic')
  await expect(taskRegion.getByRole('listitem').filter({ hasText: 'Oddzwonić' }).filter({ hasText: 'Otwarte' })).toHaveCount(1)
  page.off('request', observeTasks)
  expect(taskRequests).toEqual([['GET', taskPath], ['GET', taskPath]])
  await taskRegion.getByRole('button', { name: 'Zakończ' }).click()
  await expect(taskRegion).toContainText('Wykonane')
  await page.getByLabel('Zadanie', { exact: true }).fill('Potwierdzić termin')
  await page.getByLabel('Termin', { exact: true }).fill('2030-01-17T12:00')
  await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
  await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
  await expect(taskRegion).toContainText('Potwierdzić termin')
  await taskRegion.getByRole('button', { name: 'Anuluj zadanie' }).click()
  await expect(taskRegion).toContainText('Anulowane')
  await page.getByLabel('Nowy etap').selectOption('qualified')
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Zakwalifikowany')
  const activity = page.getByRole('region', { name: 'Historia aktywności' })
  await expect(activity).toContainText('Zmiana etapu: Nowy → Zakwalifikowany')
  await page.getByLabel('Nowy etap').selectOption('lost')
  await page.getByLabel('Powód').selectOption({ label: 'Cena' })
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(activity).toContainText('Zmiana etapu: Zakwalifikowany → Utracony — Powód: Cena')
  await page.getByLabel('Nowy etap').selectOption('new')
  await page.getByLabel('Powód').selectOption({ label: 'Nowe informacje' })
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(activity).toContainText('Zmiana etapu: Utracony → Nowy — Powód: Nowe informacje')
  await page.getByLabel('Nowy etap').selectOption('qualified')
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(activity).toContainText('Zmiana etapu: Nowy → Zakwalifikowany')
  await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  await expect(page.getByText('Brak pasujących kursantów.')).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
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
  const statusFilter = page.locator('form.sales-fields').first().getByRole('combobox').first()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
  expect((await clearedChannelResponse).status()).toBe(200)
  await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])
  expect((await page.request.get('/api/v1/sales/leads?preferred_contact_channel=carrier')).status()).toBe(422)
  const [earlierDate, laterDate] = await page.evaluate(() => {
    const formatter = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short' })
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
  expect((await descendingResponse).status()).toBe(200)
  await expect(leadRows).toHaveText(['Maria Ponowne zapytanie', 'Maria CRM Testowa'])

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
  })
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await leadRows.filter({ hasText: 'Maria Ponowne zapytanie' }).click()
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
  await page.getByLabel('Istniejący kursant').selectOption({ label: 'Maria CRM Testowa' })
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
  await page.getByRole('link', { name: 'Otwórz profil kursanta' }).click()
  await expect(page.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
})

test('sales CRM shows the actual lead range on full and partial pages', async ({ page }) => {
  const owner = await registerOwner(page)
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.goto('/sprzedaz')
  async function addRangeLead(index) {
    await page.getByRole('button', { name: 'Dodaj lead' }).click()
    await page.getByLabel('Imię', { exact: true }).fill('Anna')
    await page.getByLabel('Nazwisko', { exact: true }).fill((index === 51 ? 'Inna' : 'Testowa') + String.fromCharCode(65 + index % 26) + (index < 26 ? 'A' : 'B'))
    await page.getByLabel('E-mail', { exact: true }).fill('range' + index + '@example.test')
    const created = responseFor(page, '/api/v1/sales/leads', 'POST')
    await page.getByRole('button', { name: 'Zapisz lead' }).click()
    expect((await created).status()).toBe(201)
    await expect(page.getByText('Zapisano lead.', { exact: true })).toBeVisible()
  }
  for (let index = 0; index < 26; index++) await addRangeLead(index)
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

  for (let index = 26; index < 52; index++) await addRangeLead(index)
  await expect(range).toHaveText('1–25 z 52')
  const search = page.getByLabel('Szukaj leadów')
  await search.fill('Testowa')
  await page.getByLabel('Sortuj według').selectOption('last_name')
  await page.getByLabel('Kierunek sortowania').selectOption('asc')
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  await list.getByRole('button', { name: 'Pokaż nowe leady' }).click()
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
  await rows.click()
  const detailFailure = page.getByRole('region', { name: 'Błąd pobierania szczegółów leada' })
  const targetName = targetLead.first_name + ' ' + targetLead.last_name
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
  await page.getByRole('button', { name: 'Szukaj' }).click()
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
  const display = await page.evaluate(value => new Intl.DateTimeFormat('pl-PL', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)), current)
  await expect(lastRefresh).toHaveText(display)
  const stale = page.getByTestId('lead-list-stale')
  await expect(stale).toHaveCount(0)
  await page.context().setOffline(true)
  try {
    await refresh.click()
    await expect(stale.getByRole('alert')).toContainText('Wyświetlone dane mogą być nieaktualne.')
    await expect(followUp).toBeVisible()
    await expect(lastRefresh).toHaveAttribute('datetime', current)
  } finally {
    await page.context().setOffline(false)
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
