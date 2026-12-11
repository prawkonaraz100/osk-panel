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
  execFileSync('php', ['tests/Browser/sales-crm-fixture.php', owner.email], { cwd: root, env: process.env })
  await page.reload()
  await page.getByRole('button', { name: 'Dodaj lead' }).click()
  await page.getByLabel('Imię', { exact: true }).fill('Maria')
  await page.getByLabel('Nazwisko', { exact: true }).fill('CRM Testowa')
  await page.getByLabel('Telefon', { exact: true }).fill('+48 500 123 456')
  const created = responseFor(page, '/api/v1/sales/leads', 'POST')
  await page.getByRole('button', { name: 'Zapisz lead' }).click()
  expect((await created).status()).toBe(201)
  await expect(page.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
  await page.getByLabel('Opiekun').selectOption({ label: 'Anna Testowa' })
  await page.getByRole('button', { name: 'Przypisz', exact: true }).click()
  await expect(page.getByRole('status')).toContainText('Zapisano zmianę.')
  await page.getByLabel('Zadanie', { exact: true }).fill('Oddzwonić')
  await page.getByLabel('Termin', { exact: true }).fill('2030-01-15T12:00')
  await page.getByLabel('Wykonawca').selectOption({ label: 'Anna Testowa' })
  await page.getByRole('button', { name: 'Dodaj zadanie' }).click()
  await expect(page.getByText('Oddzwonić', { exact: false })).toBeVisible()
  await page.getByLabel('Nowy etap').selectOption('qualified')
  await page.getByRole('button', { name: 'Zmień etap' }).click()
  await expect(page.getByRole('region', { name: 'Szczegóły leada' })).toContainText('Zakwalifikowany')
  await page.getByRole('button', { name: 'Sprawdź duplikaty' }).click()
  await expect(page.getByText('Brak pasujących kursantów.')).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
  await page.getByRole('button', { name: 'Utwórz kursanta' }).click()
  await expect(page.getByRole('link', { name: 'Otwórz profil kursanta' })).toBeVisible()
  await page.getByRole('link', { name: 'Otwórz profil kursanta' }).click()
  await expect(page.getByRole('heading', { name: 'Maria CRM Testowa' })).toBeVisible()
})
