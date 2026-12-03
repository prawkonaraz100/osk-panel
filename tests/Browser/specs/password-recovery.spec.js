import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { readFileSync } from 'node:fs'

// The reset token and new password must not be persisted in browser artifacts.
// This applies only to the recovery test, not the existing suite or its CI gate.
test.use({ trace: 'off', screenshot: 'off', video: 'off' })

const baseURL = 'http://127.0.0.1:8123'
const email = 'browser-reset-owner@example.test'
const eligibilityScript = fileURLToPath(new URL('../verify-reset-owner.php', import.meta.url))

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function login(page, password, expectedStatus) {
  await page.getByLabel('Login lub e-mail').fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  const pending = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się', exact: true }).click()
  expect((await pending).status()).toBe(expectedStatus)
}

async function openReset(page, link) {
  try {
    await page.goto(link)
  } catch {
    throw new Error('Could not open the delivered local reset link.')
  }
  await expect(page.getByRole('heading', { name: 'Nowe hasło' })).toBeVisible()
}

async function submitReset(page, password, expectedStatus) {
  await page.getByLabel('Nowe hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz nowe hasło', { exact: true }).fill(password)
  const pending = responseFor(page, '/api/v1/auth/password/reset', 'POST')
  await page.getByRole('button', { name: 'Ustaw nowe hasło', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(expectedStatus)
  return response
}

test('verified synthetic owner receives reset mail, changes password and signs in with new password', async ({ page, browser }) => {
  const oldPassword = 'Aa1!' + randomBytes(18).toString('hex')
  const newPassword = 'Bb2!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Resetowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(oldPassword)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(oldPassword)
  await page.getByLabel('Nazwa OSK').fill('OSK browser-reset-owner')
  await page.getByRole('checkbox').check()
  const registration = responseFor(page, '/api/v1/auth/register', 'POST')
  await page.getByRole('button', { name: 'Utwórz konto' }).click()
  expect((await registration).status()).toBe(201)
  await expect(page.getByRole('status')).toContainText('Konto i organizacja zostały utworzone')

  // Registration intentionally leaves email unverified. Only this test-only fixture
  // supplies the pre-existing verification evidence required for reset eligibility.
  const fixture = execFileSync('php', [eligibilityScript], { encoding: 'utf8' })
  expect(fixture.trim()).toBe('BROWSER_RESET_ELIGIBILITY=PASS')
  await page.goto('/login')
  await login(page, oldPassword, 200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()

  const recoveryContext = await browser.newContext({ baseURL, locale: 'pl-PL', timezoneId: 'Europe/Warsaw' })
  try {
    const recovery = await recoveryContext.newPage()
    await recovery.goto('/login')
    await recovery.getByRole('link', { name: 'Nie pamiętasz hasła?' }).click()
    await expect(recovery).toHaveURL('/forgot-password')
    await recovery.getByLabel('Login lub e-mail').fill(email)
    const request = responseFor(recovery, '/api/v1/auth/password/forgot', 'POST')
    await recovery.getByRole('button', { name: 'Wyślij instrukcję' }).click()
    const forgot = await request
    expect(forgot.status()).toBe(202)
    expect(await forgot.text()).toBe('')
    await expect(recovery.getByRole('status')).toContainText('Jeśli konto kwalifikuje się')

    // Synchronous real SMTP delivery; the sink exposes exactly one captured link.
    const mail = await fetch('http://127.0.0.1:8125/reset-link', { signal: AbortSignal.timeout(5000) })
    if (mail.status !== 200) {
      const diagnostics = await (await fetch('http://127.0.0.1:8125/diagnostics')).json()
      let deliveryErrors = 0
      let urlErrors = 0
      try {
        const logs = readFileSync(new URL('../../../storage/logs/laravel.log', import.meta.url), 'utf8')
        deliveryErrors = (logs.match(/Password reset delivery failed\./g) ?? []).length
        urlErrors = (logs.match(/Password reset URL configuration is invalid\./g) ?? []).length
      } catch { /* No application log file. */ }
      throw new Error('Reset mail missing; sanitized diagnostic: ' + JSON.stringify({ ...diagnostics, deliveryErrors, urlErrors }))
    }
    expect(mail.status).toBe(200)
    const delivered = new URL(await mail.text())
    expect(delivered.origin).toBe(baseURL)
    expect(delivered.pathname).toBe('/reset-password')
    expect(/^[A-Za-z0-9_-]{43}$/.test(delivered.searchParams.get('token') ?? '')).toBe(true)
    expect((await fetch('http://127.0.0.1:8125/reset-link')).status).toBe(404)

    await openReset(recovery, delivered.href)
    const reset = await submitReset(recovery, newPassword, 200)
    expect(await reset.text()).toBe('')
    await expect(recovery.getByRole('status')).toContainText('Hasło zostało zmienione')
    await expect(recovery).toHaveURL('/reset-password')

    // Previously authenticated browser must be revoked by the real reset transaction.
    // Use this same browser context's cookie jar for the exact response body.
    // Chromium can discard a fetch response body when the UI immediately navigates.
    const denied = await page.request.get('/api/v1/dashboard', { headers: { Accept: 'application/json' } })
    expect(denied.status()).toBe(401)
    expect(await denied.json()).toMatchObject({ error: { code: 'UNAUTHENTICATED' } })
    const staleDashboard = responseFor(page, '/api/v1/dashboard')
    await page.goto('/')
    expect((await staleDashboard).status()).toBe(401)
    await expect(page).toHaveURL(/\/login\?return_url=%2F$/)
    await expect(page.getByRole('heading', { name: 'Zaloguj się' })).toBeVisible()

    // The emailed link must be one-time. A second reset attempt must not change the password.
    await openReset(recovery, delivered.href)
    const replay = await submitReset(recovery, 'Cc3!' + randomBytes(18).toString('hex'), 422)
    expect((await replay.json()).error.code).toBe('PASSWORD_RESET_INVALID')
    await expect(recovery.getByRole('alert')).toBeVisible()
    await recovery.getByRole('link', { name: 'Przejdź do logowania' }).click()
    await login(recovery, oldPassword, 401)
    await expect(recovery.getByRole('alert')).toBeVisible()
    await login(recovery, newPassword, 200)
    await expect(recovery).toHaveURL('/')
    await expect(recovery.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
    await expect(recovery.getByRole('heading', { name: 'Licencje' })).toBeVisible()
  } finally {
    await recoveryContext.close()
  }
})
