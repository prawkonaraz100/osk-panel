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
  const email = 'browser-owner-cockpit-' + suffix + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Właścicielska')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Owner Cockpit ' + suffix)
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
  await expect(page.getByRole('link', { name: 'Pulpit właściciela' })).toHaveCount(0)
  return email
}

test('owner cockpit is default-deny, period-comparable and independently retryable', async ({ page }) => {
  const email = await registerOwner(page)
  await page.goto('/raporty/wlasciciela')
  await expect(page.getByRole('heading', { name: 'Pulpit właściciela' })).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-sales')).toHaveCount(0)
  await expect(page.getByTestId('owner-cockpit-finance')).toHaveCount(0)
  const denied = await page.request.get('/api/v1/owner-cockpit')
  expect(denied.status()).toBe(200)
  expect(await denied.json()).toMatchObject({ sales: null, finance: null, capacity: null, training_outcomes: null, receivables: null, formal_document_freshness: { available: true, population_count: 0 }, course_costs: null })

  const fixture = execFileSync('php', ['tests/Browser/owner-cockpit-fixture.php', email], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(fixture.trim()).toBe('BROWSER_OWNER_COCKPIT_GRANTS=PASS')
  await page.goto('/')
  await expect(page.getByRole('link', { name: 'Pulpit właściciela' })).toBeVisible()
  await page.goto('/raporty/wlasciciela')
  const sales = page.getByTestId('owner-cockpit-sales')
  const finance = page.getByTestId('owner-cockpit-finance')
  await expect(sales).toBeVisible()
  await expect(finance).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-capacity')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-outcomes')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-receivables')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-document-freshness')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-course-costs')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-course-costs')).toContainText('Koszty przypisane do kursów')
  await expect(page.getByTestId('owner-cockpit-document-freshness')).toContainText('Świeżość dokumentów formalnych')
  await expect(page.getByTestId('owner-cockpit-document-freshness')).toContainText('Aktywne kursy: 0')
  await expect(page.getByTestId('owner-cockpit-receivables')).toContainText('Należności — stan na koniec okresu')
  await expect(page.getByTestId('owner-cockpit-outcomes')).toContainText('Brak ważnych pierwszych podejść w okresie.')
  await expect(sales).toContainText('Brak zapytań w okresie.')
  await expect(finance).toContainText('Brak wydatków w okresie.')
  await expect(sales.getByRole('link', { name: 'Otwórz CRM' })).toHaveAttribute('href', '/sprzedaz')
  await expect(finance.getByRole('link', { name: 'Raport finansowy' })).toHaveAttribute('href', '/raporty-finansowe')

  await page.getByLabel('Od dnia').fill('2026-12-01')
  await page.getByLabel('Do dnia').fill('2026-12-07')
  const selected = responseFor(page, '/api/v1/owner-cockpit')
  await page.getByRole('button', { name: 'Pokaż raport' }).click()
  expect((await selected).status()).toBe(200)
  await expect(page.locator('.cockpit-meta')).toContainText('2026-12-01 – 2026-12-07')
  await expect(page.locator('.cockpit-meta')).toContainText('2026-11-24 – 2026-11-30')
  await expect(page.getByLabel('Od dnia')).toHaveValue('2026-12-01')
  await expect(page.getByLabel('Do dnia')).toHaveValue('2026-12-07')

  let freshnessFailure = true
  const freshnessRoute = async route => {
    const response = await route.fetch()
    const body = await response.json()
    if (freshnessFailure) {
      freshnessFailure = false
      body.formal_document_freshness.available = false
    }
    await route.fulfill({ response, json: body })
  }
  await page.route('**/api/v1/owner-cockpit?*', freshnessRoute)
  await page.getByRole('button', { name: 'Pokaż raport' }).click()
  const freshnessUnavailable = page.getByTestId('owner-cockpit-document-freshness-unavailable')
  await expect(freshnessUnavailable).toBeVisible()
  await expect(freshnessUnavailable).toContainText('Dane świeżości dokumentów formalnych są chwilowo niedostępne.')
  await freshnessUnavailable.getByRole('button', { name: 'Ponów' }).click()
  await expect(page.getByTestId('owner-cockpit-document-freshness')).toBeVisible()
  await page.unroute('**/api/v1/owner-cockpit?*', freshnessRoute)

  let salesFailure = true
  await page.route('**/api/v1/owner-cockpit?*', async route => {
    const response = await route.fetch()
    const body = await response.json()
    if (salesFailure) {
      salesFailure = false
      body.sales.current.available = false
      body.sales.comparison.available = false
    }
    await route.fulfill({ response, json: body })
  })
  await page.getByRole('button', { name: 'Pokaż raport' }).click()
  await expect(page.getByRole('heading', { name: 'Lejek CRM' })).toBeVisible()
  await expect(page.getByRole('status').filter({ hasText: 'Dane CRM są chwilowo niedostępne.' })).toBeVisible()
  await expect(finance).toBeVisible()
  await page.getByRole('button', { name: 'Ponów' }).click()
  await expect(page.getByTestId('owner-cockpit-sales')).toBeVisible()
  await expect(finance).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-capacity')).toBeVisible()
  await expect(page.getByTestId('owner-cockpit-outcomes')).toBeVisible()
})
