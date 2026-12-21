import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'

const root = new URL('../../..', import.meta.url).pathname

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response => {
    const pathname = new URL(response.url()).pathname
    return (typeof path === 'string' ? pathname === path : path.test(pathname))
      && response.request().method() === method
  })
}

async function registerOwner(page) {
  const suffix = randomBytes(6).toString('hex')
  const email = 'browser-public-inquiry-' + suffix + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Public Inquiry ' + suffix)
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
  const financeFixture = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(financeFixture.trim()).toBe('BROWSER_FINANCE_GRANTS=PASS')
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', email], { cwd: root, env: process.env })
}

test('public form queues an enquiry and only explicit office acceptance creates a lead', async ({ page }) => {
  await registerOwner(page)
  await page.goto('/zapytania')
  await expect(page.getByRole('heading', { name: 'Publiczne zapytania' })).toBeVisible()
  await expect(page.getByTestId('public-inquiry-gate')).toContainText('Wyłączony')

  const enableRequest = responseFor(page, '/api/v1/organization/settings/public-inquiries', 'PUT')
  await page.getByRole('button', { name: 'Włącz formularz i utwórz link' }).click()
  expect((await enableRequest).status()).toBe(200)
  const publicUrl = await page.getByTestId('public-inquiry-token').inputValue()
  expect(publicUrl).toMatch(/^http:\/\/127\.0\.0\.1:8123\/zapytanie\/[A-Za-z0-9]{48}$/)

  await page.goto(publicUrl)
  await expect(page.getByRole('heading', { name: 'Wyślij zapytanie' })).toBeVisible()
  await page.getByLabel('Imię').fill('Marta')
  await page.getByLabel('Nazwisko').fill('Publiczna')
  await page.getByLabel('Telefon').fill('500 222 333')
  await page.getByLabel('E-mail').fill('marta.publiczna@example.test')
  await page.getByLabel('Wiadomość (opcjonalnie)').fill('Proszę o ofertę kursu kategorii B.')
  await page.getByRole('checkbox').check()
  const token = new URL(publicUrl).pathname.split('/').pop()
  const submitRequest = responseFor(page, '/api/v1/public/inquiries/' + token, 'POST')
  await page.getByRole('button', { name: 'Wyślij zapytanie do biura' }).click()
  expect((await submitRequest).status()).toBe(202)
  await expect(page.getByRole('heading', { name: 'Dziękujemy za zapytanie' })).toBeVisible()
  await expect(page.getByText('nie oznacza zapisu na kurs', { exact: false })).toBeVisible()

  const leadsBefore = await page.request.get('/api/v1/sales/leads')
  expect(leadsBefore.status()).toBe(200)
  expect((await leadsBefore.json()).meta.total).toBe(0)

  await page.goto('/zapytania')
  const inquiry = page.locator('.public-inquiry-item').filter({ hasText: 'Marta Publiczna' })
  await expect(inquiry).toBeVisible()
  const approve = responseFor(page, /\/api\/v1\/public-inquiries\/[0-9a-f-]+\/approve$/, 'POST')
  await inquiry.getByRole('button', { name: 'Zweryfikuj i utwórz lead' }).click()
  expect((await approve).status()).toBe(200)
  await expect(page.getByText('Zgłoszenie zaakceptowane.', { exact: false })).toBeVisible()
  const leadsAfter = await page.request.get('/api/v1/sales/leads')
  expect(leadsAfter.status()).toBe(200)
  expect((await leadsAfter.json()).meta.total).toBe(1)
});
