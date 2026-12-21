import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'
import { execFileSync } from 'node:child_process'

const root = new URL('../../..', import.meta.url).pathname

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
  const fixture = execFileSync('php', ['tests/Browser/owner-finance-fixture.php', email], {
    cwd: root,
    env: { ...process.env, BROWSER_FINANCE_INCLUDE_COURSE_ID: '1' },
    encoding: 'utf8',
  })
  expect(fixture).toContain('BROWSER_FINANCE_GRANTS=PASS')
  const courseId = fixture.match(/BROWSER_FINANCE_COURSE_ID=([0-9a-f-]+)/)?.[1]
  expect(courseId).toBeTruthy()
  return courseId
}

test('organization owner records, filters and reason-cancels OSK expenses', async ({ page }) => {
  const courseId = await registerOwner(page, 'expenses')
  await page.goto('/wydatki')
  await expect(page.getByRole('heading', { name: 'Wydatki OSK' })).toBeVisible()
  await expect(page.getByRole('table')).toBeVisible()

  await page.getByRole('button', { name: 'Dodaj wydatek' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Kategoria *').selectOption('fuel')
  await dialog.getByLabel('Opis *').fill('Tankowanie auta szkoleniowego')
  await dialog.getByLabel('Kwota w złotych').fill('1 250,50')
  await expect(dialog.getByLabel('Przypisanie do kursu')).toHaveValue('')
  await expect(dialog.getByLabel('Przypisanie do kursu').locator('option').first()).toContainText('Koszt wspólny / ogólny')
  await dialog.getByLabel('Data poniesienia wydatku *').fill('2026-12-10')
  const create = responseFor(page, '/api/v1/organization-expenses', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz wydatek' }).click()
  const created = await create
  expect(created.status()).toBe(201)
  expect(created.request().headers()['idempotency-key']).toBeTruthy()
  expect(created.request().postDataJSON()).toEqual({
    category: 'fuel',
    description: 'Tankowanie auta szkoleniowego',
    amount_minor: 125050,
    incurred_on: '2026-12-10',
  })
  const expense = await created.json()
  expect(expense).toMatchObject({
    id: expect.any(String),
    category: 'fuel',
    course_enrollment_id: null,
    description: 'Tankowanie auta szkoleniowego',
    amount: { amount_minor: 125050, currency: 'PLN' },
    incurred_on: '2026-12-10',
  })
  await expect(dialog).toHaveCount(0)
  const row = page.getByTestId('expense-row-' + expense.id)
  await expect(row).toBeVisible()
  await expect(row).toContainText('Paliwo')
  await expect(row).toContainText('1 250,50 zł')
  await expect(page.getByTestId('expense-total')).toContainText('1 250,50 zł')

  await page.getByRole('button', { name: 'Dodaj wydatek' }).click()
  const courseDialog = page.getByRole('dialog')
  await courseDialog.getByLabel('Kategoria *').selectOption('fuel')
  await courseDialog.getByLabel('Opis *').fill('Paliwo przypisane do kursu')
  await courseDialog.getByLabel('Kwota w złotych').fill('500,00')
  await expect(courseDialog.getByLabel('Przypisanie do kursu').locator('option')).toHaveCount(2)
  await courseDialog.getByLabel('Przypisanie do kursu').selectOption(courseId)
  await courseDialog.getByLabel('Data poniesienia wydatku *').fill('2026-12-10')
  const courseCreate = responseFor(page, '/api/v1/organization-expenses', 'POST')
  await courseDialog.getByRole('button', { name: 'Zapisz wydatek' }).click()
  const courseCreated = await courseCreate
  expect(courseCreated.status()).toBe(201)
  expect(courseCreated.request().postDataJSON().course_enrollment_id).toBe(courseId)
  const courseExpense = await courseCreated.json()
  expect(courseExpense.course_enrollment_id).toBe(courseId)

  const filtered = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/organization-expenses'
      && response.request().method() === 'GET'
      && url.searchParams.get('category') === 'rent'
  })
  await page.getByTestId('expense-category-filter').selectOption('rent')
  await page.getByRole('button', { name: 'Zastosuj filtry' }).click()
  const filterResponse = await filtered
  expect(filterResponse.url()).toContain('category=rent')
  expect(await filterResponse.json()).toEqual([])
  await expect(page.getByText('Brak wydatków spełniających wybrane kryteria.')).toBeVisible()

  const reload = responseFor(page, '/api/v1/organization-expenses')
  await page.getByRole('button', { name: 'Wyczyść' }).click()
  expect((await reload).status()).toBe(200)
  await expect(page.getByTestId('expense-row-' + expense.id)).toBeVisible()
  await expect(page.getByTestId('expense-row-' + courseExpense.id)).toBeVisible()

  await page.goto('/raporty-finansowe')
  await expect(page.getByRole('heading', { name: 'Raport finansowy OSK' })).toBeVisible()
  const courseReport = page.getByTestId('course-expense-report')
  const reportResponse = responseFor(page, '/api/v1/organization/financial-report/courses/' + courseId + '/expenses')
  await courseReport.getByLabel('Wybierz kurs').selectOption(courseId)
  const report = await reportResponse
  expect(report.status()).toBe(200)
  expect(await report.json()).toMatchObject({
    direct_expenses: { amount_minor: 50000, entries: 1 },
    shared_expenses: { amount_minor: 125050, entries: 1 },
    allocation: 'forbidden',
  })
  await expect(courseReport).toContainText('500,00 zł')
  await expect(courseReport).toContainText('1 250,50 zł')

  await page.goto('/wydatki')
  await expect(page.getByTestId('expense-row-' + expense.id)).toBeVisible()
  page.once('dialog', dialogEvent => dialogEvent.accept('Błędnie wprowadzony koszt'))
  const cancel = responseFor(page, '/api/v1/organization-expenses/' + expense.id + '/cancel', 'POST')
  await page.getByTestId('expense-row-' + expense.id).getByRole('button', { name: 'Anuluj' }).click()
  const cancelled = await cancel
  expect(cancelled.status()).toBe(200)
  expect(cancelled.request().headers()['idempotency-key']).toBeTruthy()
  expect(cancelled.request().postDataJSON()).toEqual({ reason: 'Błędnie wprowadzony koszt' })
  await expect(page.getByTestId('expense-row-' + expense.id)).toHaveCount(0)
  await expect(page.locator('.notice.success')).toContainText('Wydatek został anulowany')
})
