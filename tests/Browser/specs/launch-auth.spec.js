import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

test('anonymous dashboard redirects to login', async ({ page }) => {
  const dashboard = responseFor(page, '/api/v1/dashboard')
  await page.goto('/')
  expect((await dashboard).status()).toBe(401)
  await expect(page).toHaveURL(/\/login\?return_url=%2F$/)
  await expect(page.getByRole('heading', { name: 'Zaloguj się' })).toBeVisible()
})

test('discover Terms, register, authenticate and render real dashboard', async ({ page }) => {
  const email = 'browser-owner@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  const termsLink = page.getByRole('link', { name: 'aktualny regulamin' })
  await expect(termsLink).toBeVisible()
  await expect(page.getByText('To środowisko używa przykładowego regulaminu developerskiego.', { exact: false })).toBeVisible()
  const popupPromise = page.waitForEvent('popup')
  await termsLink.click()
  const popup = await popupPromise
  await expect(popup.getByText('WERSJA PRZYKŁADOWA / DEWELOPERSKA', { exact: false })).toBeVisible()
  await popup.close()

  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Browser Test')
  await page.getByRole('checkbox').check()
  const registration = responseFor(page, '/api/v1/auth/register', 'POST')
  await page.getByRole('button', { name: 'Utwórz konto' }).click()
  expect((await registration).status()).toBe(201)
  await expect(page.getByRole('status')).toContainText('Konto i organizacja zostały utworzone')

  // Registration must not silently authenticate the new owner.
  const anonymousDashboard = responseFor(page, '/api/v1/dashboard')
  await page.goto('/')
  expect((await anonymousDashboard).status()).toBe(401)
  await expect(page.getByRole('heading', { name: 'Zaloguj się' })).toBeVisible()

  await page.getByLabel('Login lub e-mail').fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  const dashboard = responseFor(page, '/api/v1/dashboard')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  const data = await dashboard
  expect(data.status()).toBe(200)
  expect(await data.json()).toMatchObject({
    licenses: { active_count: 0, available_count: 0 },
    internal_exams: { available_count: 0 },
  })
  await expect(page).toHaveURL('/')
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Licencje' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Egzaminy' })).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
})

test('password recovery request remains enumeration-neutral for unknown account', async ({ page }) => {
  await page.goto('/login')
  await page.getByRole('link', { name: 'Nie pamiętasz hasła?' }).click()
  await expect(page).toHaveURL('/forgot-password')
  await page.getByLabel('Login lub e-mail').fill('browser-unknown@example.test')
  const request = responseFor(page, '/api/v1/auth/password/forgot', 'POST')
  await page.getByRole('button', { name: 'Wyślij instrukcję' }).click()
  expect((await request).status()).toBe(202)
  await expect(page.getByRole('status')).toContainText('Jeśli konto kwalifikuje się')
})

test('registration fails closed when Terms discovery is unavailable', async ({ page }) => {
  const terms = responseFor(page, '/api/v1/development/sample/legal/terms/current')
  await page.goto('http://127.0.0.1:8124/register')
  expect((await terms).status()).toBe(404)
  await expect(page.getByRole('alert')).toContainText('Rejestracja online jest chwilowo niedostępna')
  await expect(page.getByRole('button', { name: 'Utwórz konto' })).toBeDisabled()
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toHaveCount(0)
})


test('learner workspace requires login and exposes a network-only install shell', async ({ page, request }) => {
  const pageResponse = await page.goto('/moje-jazdy')
  expect(pageResponse.status()).toBe(200)
  await expect(page).toHaveURL(/\/login\?return_url=%2Fmoje-jazdy$/)
  await expect(page.getByRole('heading', { name: 'Zaloguj się' })).toBeVisible()

  const manifest = await request.get('/learner.webmanifest')
  expect(manifest.status()).toBe(200)
  expect(await manifest.json()).toMatchObject({
    start_url: '/moje-jazdy',
    display: 'standalone',
    lang: 'pl',
  })
  const worker = await request.get('/learner-sw.js')
  expect(worker.status()).toBe(200)
  expect(await worker.text()).toContain('never cache authenticated HTML, API data, or session responses')
})
