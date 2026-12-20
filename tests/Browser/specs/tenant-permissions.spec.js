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
  return { email, password }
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

const activationFixture = fileURLToPath(new URL('../activate-restricted-staff.php', import.meta.url))
const restrictedEmail = 'browser-isolation-reader@example.test'
const locationsPath = '/api/v1/locations'
const studentsPath = '/api/v1/students'

async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

async function assertDeniedRead(page, path, status, code, forbiddenValue) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(status)
  const body = await response.json()
  expect(body).toMatchObject({ error: { code } })
  expect(JSON.stringify(body)).not.toContain(forbiddenValue)
}

async function loginAs(page, credentials, returnUrl) {
  // The actual login command revokes the previous durable session and regenerates
  // its framework session. Do not clear cookies, storage, or replace session IDs.
  await page.goto('/login?return_url=' + encodeURIComponent(returnUrl))
  await page.getByLabel('Login lub e-mail').fill(credentials.email)
  await page.getByLabel('Hasło', { exact: true }).fill(credentials.password)
  const pending = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się', exact: true }).click()
  expect((await pending).status()).toBe(200)
  await expect(page).toHaveURL(returnUrl)
}

async function enableSalesCrmForOrganization(page) {
  const current = await page.request.get('/api/v1/organization/settings/sales-crm-access', {
    headers: { Accept: 'application/json' },
  })
  expect(current.status()).toBe(200)
  expect(await current.json()).toMatchObject({ enabled: false, version: 0, can_manage: true })

  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const response = await page.request.put('/api/v1/organization/settings/sales-crm-access', {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': csrfToken,
      'If-Match': '"v0"',
      'Idempotency-Key': randomUUID(),
    },
    data: { enabled: true },
  })
  expect(response.status()).toBe(200)
  expect(await response.json()).toMatchObject({ enabled: true, version: 1, can_manage: true })
}

async function createStudent(page, surname) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  const pending = responseFor(page, studentsPath, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().postDataJSON().initial_license ?? null).toBeNull()
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const id = new URL(page.url()).pathname.split('/').pop()
  const student = await getJson(page, studentsPath + '/' + id)
  expect(student).toMatchObject({ id, first_name: 'Maria', last_name: surname })
  return student
}

async function fillLocation(page, name) {
  await page.getByRole('button', { name: 'Dodaj lokalizację', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj *').selectOption('branch')
  await dialog.getByLabel('Nazwa *').fill(name)
  await dialog.getByLabel('Ulica i numer *').fill('Syntetyczna 1')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  return dialog
}

async function submitLocation(page, name) {
  const dialog = await fillLocation(page, name)
  const pending = responseFor(page, locationsPath, 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const location = await response.json()
  expect(location).toMatchObject({ name, type_code: 'branch', street_and_number: 'Syntetyczna 1' })
  await expect(dialog).toHaveCount(0)
  await expect(page.getByRole('row').filter({ hasText: name })).toBeVisible()
  return { location, payload: response.request().postDataJSON() }
}

async function assertStudentList(page, own, foreign) {
  await expect(page.getByRole('row').filter({ hasText: own.last_name })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: foreign.last_name })).toHaveCount(0)
  const list = await getJson(page, studentsPath)
  expect(list.data.map(student => student.id)).toEqual([own.id])
  expect(JSON.stringify(list)).not.toContain(foreign.last_name)
}

async function assertLocationList(page, own, foreign) {
  for (const location of own) {
    await expect(page.getByRole('row').filter({ hasText: location.name })).toBeVisible()
  }
  for (const location of foreign) {
    await expect(page.getByRole('row').filter({ hasText: location.name })).toHaveCount(0)
  }
  const list = await getJson(page, locationsPath)
  expect(list.map(location => location.id).sort()).toEqual(own.map(location => location.id).sort())
  for (const location of foreign) expect(JSON.stringify(list)).not.toContain(location.name)
}

async function configureReader(page) {
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('E-mail *').fill(restrictedEmail)
  await dialog.getByLabel('Imię *').fill('Jan')
  await dialog.getByLabel('Nazwisko *').fill('SyntetycznyCzytelnik')
  await dialog.locator('input[type="checkbox"][value="Instructor"]').check()
  await dialog.getByRole('checkbox', { name: 'Utwórz konto do logowania' }).check()
  const pending = responseFor(page, '/api/v1/staff', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const created = await pending
  expect(created.status()).toBe(201)
  expect(created.request().postDataJSON().create_login_account).toBe(true)
  const staff = await created.json()
  expect(staff).toMatchObject({ email: restrictedEmail, has_login_account: true })
  await expect(dialog).toHaveCount(0)
  await page.getByRole('row').filter({ hasText: restrictedEmail }).getByRole('link', { name: 'Zobacz' }).click()
  await expect(page).toHaveURL('/pracownicy/' + staff.id)
  await page.getByRole('button', { name: 'Uprawnienia', exact: true }).click()
  const permissions = page.getByRole('dialog')
  await expect(permissions.getByRole('heading', { name: 'Uprawnienia pracownika' })).toBeVisible()
  await permissions.getByRole('checkbox', { name: 'locations.view', exact: true }).check()
  await expect(permissions.getByRole('checkbox', { name: 'sales_leads.view', exact: true })).not.toBeChecked()
  await expect(permissions.getByRole('checkbox', { name: 'sales_lead_tasks.manage', exact: true })).not.toBeChecked()
  await permissions.getByRole('checkbox', { name: 'sales_leads.view', exact: true }).check()
  await expect(permissions.getByRole('checkbox', { name: 'locations.create', exact: true })).not.toBeChecked()
  await expect(permissions.getByRole('checkbox', { name: 'locations.edit', exact: true })).not.toBeChecked()
  const path = '/api/v1/staff/' + staff.id + '/permissions'
  const save = responseFor(page, path, 'PUT')
  await permissions.getByRole('button', { name: 'Zapisz uprawnienia' }).click()
  const saved = await save
  expect(saved.status()).toBe(200)
  expect(saved.request().postDataJSON()).toEqual({ permissions: ['locations.view', 'sales_leads.view'] })
  expect(await saved.json()).toEqual({ permissions: ['locations.view', 'sales_leads.view'] })
  await expect(permissions).toHaveCount(0)
  expect(await getJson(page, path)).toEqual({ permissions: ['locations.view', 'sales_leads.view'] })

  // Staff provisioning creates a pending account. Activation is fixture-only:
  // real owner UI above assigned the permission; the fixture must not grant any.
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  const result = execFileSync('php', [activationFixture], { input: password, encoding: 'utf8' })
  expect(result.trim()).toBe('BROWSER_RESTRICTED_ACTIVATION=PASS')
  return { email: restrictedEmail, password, staffId: staff.id }
}

test('same browser changes OSK login without data leakage and read-only staff cannot create a location', async ({ page, browser }) => {
  const providerCalls = watchProviderCalls(page)
  const ownerA = await registerOwner(page, 'isolation-a')
  const studentA = await createStudent(page, 'SyntetycznyOSKA')
  await page.goto('/lokalizacje')
  const { location: locationA } = await submitLocation(page, 'Filia Syntetyczna OSK A')
  await page.goto('/kursanci')
  await expect(page.getByRole('row').filter({ hasText: studentA.last_name })).toBeVisible()

  // Second context provisions OSK B, then is closed. All authorization checks
  // below are made in the original OSK A browser context using ordinary logins.
  const setup = await browser.newContext({ baseURL: 'http://127.0.0.1:8123', locale: 'pl-PL', timezoneId: 'Europe/Warsaw' })
  let ownerB, studentB, locationB, reader
  try {
    const other = await setup.newPage()
    const otherProviderCalls = watchProviderCalls(other)
    ownerB = await registerOwner(other, 'isolation-b')
    await enableSalesCrmForOrganization(other)
    studentB = await createStudent(other, 'SyntetycznyOSKB')
    await other.goto('/lokalizacje')
    locationB = (await submitLocation(other, 'Filia Syntetyczna OSK B')).location
    reader = await configureReader(other)
    expect(otherProviderCalls).toEqual([])
  } finally {
    await setup.close()
  }
  expect(studentA.id).not.toBe(studentB.id)
  expect(locationA.id).not.toBe(locationB.id)

  await loginAs(page, ownerB, '/kursanci')
  await assertStudentList(page, studentB, studentA)
  await page.reload()
  await assertStudentList(page, studentB, studentA)
  // Previous tenant's exact bookmark is not an authorized route to its data.
  const forbiddenDetail = responseFor(page, studentsPath + '/' + studentA.id)
  await page.goto('/kursanci/' + studentA.id)
  const detail = await forbiddenDetail
  expect(detail.status()).toBe(404)
  expect(await detail.json()).toMatchObject({ error: { code: 'RESOURCE_NOT_FOUND' } })
  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Maria ' + studentA.last_name })).toHaveCount(0)
  await assertDeniedRead(page, studentsPath + '/' + studentA.id, 404, 'RESOURCE_NOT_FOUND', studentA.last_name)
  await page.goto('/lokalizacje')
  await assertLocationList(page, [locationB], [locationA])
  await assertDeniedRead(page, locationsPath + '/' + locationA.id, 404, 'RESOURCE_NOT_FOUND', locationA.name)

  await loginAs(page, reader, '/lokalizacje')
  // Positive read controls: only the two explicitly granted capabilities are available.
  await assertLocationList(page, [locationB], [locationA])
  const crmRead = await page.request.get('/api/v1/sales/leads', { headers: { Accept: 'application/json' } })
  expect(crmRead.status()).toBe(200)
  const crmCreateDenied = await page.request.post('/api/v1/sales/leads', {
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': await page.locator('meta[name="csrf-token"]').getAttribute('content'), 'Idempotency-Key': randomUUID() },
    data: { first_name: 'Jan', last_name: 'BezGrantu', phone: '+48500123456' },
  })
  expect(crmCreateDenied.status()).toBe(403)
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const bookingSettingDenied = await page.request.patch('/api/v1/organization/settings', {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'If-Match': '"v1"', 'Idempotency-Key': randomUUID() },
    data: { learner_booking_enabled: true },
  })
  expect(bookingSettingDenied.status()).toBe(403)
  expect(await bookingSettingDenied.json()).toMatchObject({ error: { code: 'FORBIDDEN' } })
  const before = await getJson(page, locationsPath)
  const forbiddenName = 'Filia Syntetyczna Kontrola Uprawnien'
  const drawer = await fillLocation(page, forbiddenName)
  const denying = responseFor(page, locationsPath, 'POST')
  await drawer.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const denial = await denying
  expect(denial.status()).toBe(403)
  expect(await denial.json()).toMatchObject({ error: { code: 'FORBIDDEN', message: 'Operation is not permitted.' } })
  expect(denial.request().headers()['idempotency-key']).toBeTruthy()
  const rejectedPayload = denial.request().postDataJSON()
  await expect(page.getByRole('alert')).toContainText('Operation is not permitted.')
  await expect(drawer).toBeVisible()
  expect(await getJson(page, locationsPath)).toEqual(before)
  await drawer.getByRole('button', { name: 'Anuluj', exact: true }).click()
  await page.reload()
  await assertLocationList(page, [locationB], [locationA])
  await expect(page.getByRole('row').filter({ hasText: forbiddenName })).toHaveCount(0)
  await assertDeniedRead(page, locationsPath + '/' + locationA.id, 404, 'RESOURCE_NOT_FOUND', locationA.name)

  const deniedStudents = responseFor(page, studentsPath)
  await page.goto('/kursanci')
  const deniedList = await deniedStudents
  expect(deniedList.status()).toBe(403)
  expect(await deniedList.json()).toMatchObject({ error: { code: 'FORBIDDEN' } })
  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: studentB.last_name })).toHaveCount(0)

  // Same UI, exact same requested location data, same tenant: owner is allowed.
  await loginAs(page, ownerB, '/lokalizacje')
  await assertLocationList(page, [locationB], [locationA])
  const positive = await submitLocation(page, forbiddenName)
  expect(positive.payload).toEqual(rejectedPayload)
  await assertLocationList(page, [locationB, positive.location], [locationA])
  await page.reload()
  await assertLocationList(page, [locationB, positive.location], [locationA])

  // CRM read access is revoked explicitly by the owner; a fresh login must deny it.
  await loginAs(page, ownerB, '/pracownicy/' + reader.staffId)
  await page.getByRole('button', { name: 'Uprawnienia', exact: true }).click()
  const revokeDialog = page.getByRole('dialog')
  await expect(revokeDialog.getByRole('checkbox', { name: 'sales_leads.view', exact: true })).toBeChecked()
  await revokeDialog.getByRole('checkbox', { name: 'sales_leads.view', exact: true }).uncheck()
  const revoke = responseFor(page, '/api/v1/staff/' + reader.staffId + '/permissions', 'PUT')
  await revokeDialog.getByRole('button', { name: 'Zapisz uprawnienia' }).click()
  expect((await revoke).status()).toBe(200)
  await loginAs(page, reader, '/lokalizacje')
  const crmReadAfterRevoke = await page.request.get('/api/v1/sales/leads', { headers: { Accept: 'application/json' } })
  expect(crmReadAfterRevoke.status()).toBe(403)

  // Switch back in the same context; neither of B's records may remain visible.
  await loginAs(page, ownerA, '/kursanci')
  await assertStudentList(page, studentA, studentB)
  await assertDeniedRead(page, studentsPath + '/' + studentB.id, 404, 'RESOURCE_NOT_FOUND', studentB.last_name)
  await page.goto('/lokalizacje')
  await assertLocationList(page, [locationA], [locationB, positive.location])
  await assertDeniedRead(page, locationsPath + '/' + positive.location.id, 404, 'RESOURCE_NOT_FOUND', positive.location.name)
  expect(providerCalls).toEqual([])
})


