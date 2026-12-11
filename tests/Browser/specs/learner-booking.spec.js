import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'

const root = new URL('../../..', import.meta.url).pathname

function responseFor(page, path, method = 'GET') {
  return page.waitForResponse(response =>
    new URL(response.url()).pathname === path && response.request().method() === method,
  )
}

async function registerOwner(page) {
  const suffix = randomBytes(6).toString('hex')
  const email = 'browser-learner-booking-' + suffix + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Testowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Learner Booking ' + suffix)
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

function createLearnerFixture(ownerEmail) {
  const output = execFileSync('php', ['tests/Browser/learner-booking-fixture.php', ownerEmail], {
    cwd: root,
    encoding: 'utf8',
    // The browser web server receives this feature flag independently; the
    // CLI fixture must receive the same isolated test-only setting explicitly.
    env: { ...process.env, LEARNER_BOOKING_ENABLED: 'true' },
    stdio: ['ignore', 'pipe', 'pipe'],
  })
  return JSON.parse(output.trim())
}

test('learner books and cancels a published slot through the real self-service UI', async ({ page }) => {
  const owner = await registerOwner(page)

  // The tenant-level switch is default-off and must be explicitly enabled by
  // the owner before learner self-service can be exercised.
  await page.goto('/ustawienia')
  await expect(page.getByRole('heading', { name: 'Rezerwacja jazd przez kursantów' })).toBeVisible()
  await expect(page.locator('.settings-booking-card').getByText('Wyłączone', { exact: true })).toBeVisible()
  page.once('dialog', dialog => dialog.accept())
  const enablement = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enablement).status()).toBe(200)
  await expect(page.locator('.settings-booking-card').getByText('Włączone', { exact: true })).toBeVisible()

  const fixture = createLearnerFixture(owner.email)

  // A learner must not reach the workspace or receive its PWA manifest when
  // their own OSK turns the feature back off, even while the global switch is on.
  await page.goto('/ustawienia')
  const disablement = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Wyłącz rezerwacje kursantów' }).click()
  expect((await disablement).status()).toBe(200)
  await expect(page.locator('.settings-booking-card').getByText('Wyłączone', { exact: true })).toBeVisible()

  // Switch identity through the real login UI; learner credentials are independent
  // from the OSK owner's account and are emitted only by this isolated fixture.
  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const blockedWorkspaceResponse = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/moje-jazdy' && response.request().resourceType() === 'document',
  )
  const learnerLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await learnerLogin).status()).toBe(200)
  expect((await blockedWorkspaceResponse).status()).toBe(404)
  await expect(page.locator('link[rel="manifest"]')).toHaveCount(0)
  const blockedCourses = await page.request.get('/api/v1/learner/courses')
  expect(blockedCourses.status()).toBe(200)
  expect(await blockedCourses.json()).toMatchObject({ items: [], next_cursor: null })
  expect((await page.request.get('/learner.webmanifest')).status()).toBe(404)
  expect((await page.request.get('/learner-sw.js')).status()).toBe(404)

  // The owner re-enables this OSK only; the same learner session can then open
  // the workspace and receive the PWA manifest.
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const ownerLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await ownerLogin).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  await page.goto('/ustawienia')
  page.once('dialog', dialog => dialog.accept())
  const reenablement = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await reenablement).status()).toBe(200)

  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const allowedWorkspaceResponse = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/moje-jazdy' && response.request().resourceType() === 'document',
  )
  const reLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await reLogin).status()).toBe(200)
  expect((await allowedWorkspaceResponse).status()).toBe(200)
  await expect(page.locator('link[rel="manifest"]')).toHaveAttribute('href', '/learner.webmanifest')
  await expect(page.locator('meta[name="learner-booking-enabled"]')).toHaveAttribute('content', 'true')
  expect((await page.request.get('/learner.webmanifest')).status()).toBe(200)
  expect((await page.request.get('/learner-sw.js')).status()).toBe(200)

  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const learnerCannotChangeOskSetting = await page.request.patch('/api/v1/organization/settings', {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'If-Match': '"v2"', 'Idempotency-Key': randomUUID() },
    data: { learner_booking_enabled: false },
  })
  expect(learnerCannotChangeOskSetting.status()).toBe(403)

  await expect(page.getByRole('heading', { name: 'Moje jazdy' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Dostępne terminy' })).toBeVisible()
  const offer = page.getByTestId('learner-offer')
  await expect(offer).toHaveCount(1)
  await expect(offer.getByRole('button', { name: 'Zarezerwuj jazdę' })).toBeEnabled()

  page.on('dialog', dialog => dialog.accept())
  const bookPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/book'
  const bookedResponse = responseFor(page, bookPath, 'POST')
  await offer.getByRole('button', { name: 'Zarezerwuj jazdę' }).click()
  const booked = await bookedResponse
  expect(booked.status()).toBe(201)
  expect(booked.request().headers()['idempotency-key']).toMatch(/^[0-9a-f-]{36}$/i)
  expect(booked.request().headers()['if-match']).toBe('"v1"')
  const receipt = await booked.json()
  expect(receipt).toMatchObject({
    slot_id: fixture.slot_id,
    course_enrollment_id: fixture.course_id,
    status: 'booked',
    slot_version: 2,
  })
  await expect(page.getByTestId('learner-booking-receipt')).toContainText('Rezerwacja przyjęta')
  await expect(page.getByTestId('learner-booking-history-item')).toHaveCount(1)
  await expect(page.getByTestId('learner-booking-history-item')).toContainText('Zarezerwowana')
  await expect(page.getByText('Brak dostępnych terminów w najbliższych 30 dniach.')).toBeVisible()

  // Reload proves the booking is read from the persisted server projection.
  await page.reload()
  await expect(page.getByTestId('learner-booking-history-item')).toHaveCount(1)
  await expect(page.getByTestId('learner-booking-history-item')).toContainText('Zarezerwowana')

  const cancelPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/cancel'
  const cancelledResponse = responseFor(page, cancelPath, 'POST')
  await page.getByRole('button', { name: 'Anuluj rezerwację' }).click()
  const cancelled = await cancelledResponse
  expect(cancelled.status()).toBe(200)
  expect(cancelled.request().headers()['idempotency-key']).toMatch(/^[0-9a-f-]{36}$/i)
  expect(cancelled.request().headers()['if-match']).toBe('"v2"')
  expect(await cancelled.json()).toMatchObject({
    slot_id: fixture.slot_id,
    status: 'cancelled',
    slot_version: 3,
  })
  await expect(page.getByTestId('learner-booking-history-item')).toContainText('cancelled')
  await page.reload()
  await expect(page.getByTestId('learner-booking-history-item')).toHaveCount(1)
  await expect(page.getByTestId('learner-booking-history-item')).toContainText('cancelled')
  await expect(page.getByText('Brak zaplanowanych formalnych jazd.')).toBeVisible()
})
