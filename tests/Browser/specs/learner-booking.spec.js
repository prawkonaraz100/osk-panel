import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { randomBytes, randomUUID } from 'node:crypto'

const root = new URL('../../..', import.meta.url).pathname

test.use({ timezoneId: 'Pacific/Auckland' })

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
  // Wait for the full document navigation, not merely the response headers:
  // page.evaluate() must run only after the browser has committed the 404 document.
  const blockedWorkspaceNavigation = page.waitForNavigation({ waitUntil: 'domcontentloaded' })
  const learnerLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await learnerLogin).status()).toBe(200)
  const blockedWorkspaceDocument = await blockedWorkspaceNavigation
  expect(blockedWorkspaceDocument?.status()).toBe(404)
  await expect(page).toHaveURL(/\/moje-jazdy$/)
  const learnerReviewQueueStatus = await page.evaluate(async () => {
    const response = await fetch('/api/v1/calendar/learner-booking-requests', { credentials: 'same-origin' })
    return response.status
  })
  expect(learnerReviewQueueStatus).toBe(403)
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
  const expectedOfferTime = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'full', timeStyle: 'short', timeZone: fixture.timezone }).format(new Date(fixture.slot_starts_at))
  await expect(offer.locator('strong')).toContainText(expectedOfferTime)

  // Upcoming formal lessons, available offers, requests and booking history must
  // all render the OSK wall time even though this browser runs in Pacific/Auckland.
  const upcomingPath = '/api/v1/learner/courses/' + fixture.course_id + '/upcoming'
  const upcomingResponse = await page.request.get(upcomingPath)
  expect(upcomingResponse.status()).toBe(200)
  expect((await upcomingResponse.json()).items[0]).toMatchObject({
    id: fixture.upcoming_lesson_id,
    starts_at: fixture.upcoming_starts_at,
  })
  const expectedUpcomingTime = new Intl.DateTimeFormat('pl-PL', { dateStyle: 'full', timeStyle: 'short', timeZone: fixture.timezone }).format(new Date(fixture.upcoming_starts_at))
  const upcomingSection = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Zaplanowane jazdy' }) })
  await expect(upcomingSection.locator('article strong')).toContainText(expectedUpcomingTime)
  const learnerCourses = await page.request.get('/api/v1/learner/courses')
  expect(learnerCourses.status()).toBe(200)
  expect((await learnerCourses.json()).items[0]).toMatchObject({ timezone: 'America/Los_Angeles' })
  await expect(offer.getByRole('button', { name: 'Wyślij wniosek do OSK' })).toBeEnabled()

  page.on('dialog', dialog => dialog.accept())
  const legacyBookPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/book'
  const legacyBookCsrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const directBookingBlocked = await page.request.post(legacyBookPath, {
    headers: {
      'X-CSRF-TOKEN': legacyBookCsrf,
      'If-Match': '"v1"',
      'Idempotency-Key': randomUUID(),
    },
    data: { publication_id: fixture.publication_id },
  })
  expect(directBookingBlocked.status()).toBe(422)

  const requestPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/booking-requests'
  const submittedResponse = responseFor(page, requestPath, 'POST')
  await offer.getByRole('button', { name: 'Wyślij wniosek do OSK' }).click()
  const submitted = await submittedResponse
  expect(submitted.status()).toBe(201)
  expect(submitted.request().headers()['idempotency-key']).toMatch(/^[0-9a-f-]{36}$/i)
  expect(submitted.request().headers()['if-match']).toBe('"v1"')
  const request = await submitted.json()
  expect(request).toMatchObject({
    slot_id: fixture.slot_id,
    course_enrollment_id: fixture.course_id,
    status: 'pending',
    slot_version: 1,
    version: 1,
  })
  await expect(page.getByTestId('learner-booking-request-receipt')).toContainText('Wniosek wysłany do biura OSK')
  await expect(page.getByTestId('learner-booking-request')).toHaveCount(1)
  await expect(page.getByTestId('learner-booking-request')).toContainText('Oczekuje na decyzję biura')
  await expect(page.getByTestId('learner-booking-request').locator('strong')).toContainText(expectedOfferTime)

  // A pending request is not a reservation: the exact same published offer remains visible.
  await expect(page.getByTestId('learner-offer')).toHaveCount(1)
  await page.reload()
  await expect(page.getByTestId('learner-booking-request')).toHaveCount(1)

  // Office review is a separate explicit permission and is exercised only after
  // the isolated fixture materializes that grant and its organization scope.
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const ownerReviewLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await ownerReviewLogin).status()).toBe(200)
  const queue = await page.request.get('/api/v1/calendar/learner-booking-requests?status=pending')
  expect(queue.status()).toBe(200)
  expect(await queue.json()).toMatchObject({
    counts: { pending: 1, approved: 0, rejected: 0, withdrawn: 0, conflict: 0, total: 1 },
    items: [{ id: request.id, status: 'pending', version: 1, history: [{ sequence: 1, from_status: null, to_status: 'pending', actor_kind: 'learner', version_after: 1 }] }],
  })
  const allQueue = await page.request.get('/api/v1/calendar/learner-booking-requests?status=all')
  expect(allQueue.status()).toBe(200)
  expect((await allQueue.json()).items).toHaveLength(1)

  await page.goto('/kalendarz')
  const officePanel = page.getByTestId('office-booking-request-panel')
  await expect(officePanel).toBeVisible()
  await expect(officePanel.getByLabel('Status wniosków')).toHaveValue('pending')
  const requestCard = officePanel.getByTestId('office-booking-request-' + request.id)
  await expect(requestCard.getByText('Historia wniosku (1)')).toBeVisible()
  // The page-level dialog handler above already accepts the approval confirmation.
  const approvedResponse = responseFor(page, '/api/v1/calendar/learner-booking-requests/' + request.id + '/approve', 'POST')
  await requestCard.getByRole('button', { name: 'Zatwierdź i zarezerwuj' }).click()
  expect((await approvedResponse).status()).toBe(200)
  await expect(requestCard).toHaveCount(0)
  await officePanel.getByLabel('Status wniosków').selectOption('approved')
  const approvedCard = officePanel.getByTestId('office-booking-request-' + request.id)
  await expect(approvedCard).toBeVisible()
  await expect(approvedCard.getByText('Historia wniosku (2)')).toBeVisible()
  await expect(approvedCard).toContainText('Biuro OSK')
  const approvedQueue = await page.request.get('/api/v1/calendar/learner-booking-requests?status=approved')
  expect(approvedQueue.status()).toBe(200)
  expect(await approvedQueue.json()).toMatchObject({ counts: { pending: 0, approved: 1, total: 1 }, items: [{ id: request.id, status: 'approved', version: 2, history: [{ sequence: 1 }, { sequence: 2, from_status: 'pending', to_status: 'approved', actor_kind: 'organization_membership', version_after: 2 }] }] })

  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const learnerAgain = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await learnerAgain).status()).toBe(200)
  await expect(page.getByTestId('learner-booking-request')).toContainText('Zaakceptowany')
  await expect(page.getByTestId('learner-booking-history-item')).toHaveCount(1)
  await expect(page.getByTestId('learner-booking-history-item').locator('strong')).toContainText(expectedOfferTime)

})


test('learner instantly books a published slot under the OSK policy', async ({ page }) => {
  const owner = await registerOwner(page)
  await page.goto('/ustawienia')
  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enabled).status()).toBe(200)

  const currentSettings = await page.request.get('/api/v1/organization/settings')
  expect(currentSettings.status()).toBe(200)
  const version = (await currentSettings.json()).version
  const csrfToken = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const policyUpdate = await page.request.patch('/api/v1/organization/settings', {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'If-Match': '"v' + version + '"', 'Idempotency-Key': randomUUID() },
    data: {
      learner_booking_enabled: true,
      learner_booking_mode: 'instant',
      learner_booking_max_upcoming_bookings: 2,
      learner_booking_minimum_booking_notice_hours: 12,
      learner_booking_cancellation_cutoff_hours: 24,
      learner_booking_reschedule_cutoff_hours: 24,
    },
  })
  expect(policyUpdate.status()).toBe(200)
  expect((await policyUpdate.json()).learner_booking).toMatchObject({ mode: 'instant', max_upcoming_bookings: 2 })

  const fixture = createLearnerFixture(owner.email)
  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Moje jazdy' })).toBeVisible()

  const offer = page.getByTestId('learner-offer')
  await expect(offer.getByRole('button', { name: 'Zarezerwuj termin' })).toBeEnabled()
  await expect(page.locator('.policy-summary')).toContainText('Limit: 2')
  page.once('dialog', dialog => dialog.accept())
  const bookingPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/book'
  const bookedResponse = responseFor(page, bookingPath, 'POST')
  await offer.getByRole('button', { name: 'Zarezerwuj termin' }).click()
  const booked = await bookedResponse
  expect(booked.status()).toBe(201)
  expect(await booked.json()).toMatchObject({ status: 'booked', course_enrollment_id: fixture.course_id, slot_version: 2 })
  await expect(page.getByTestId('learner-booking-receipt')).toContainText('Jazda zarezerwowana')
  await expect(page.getByTestId('learner-booking-history-item')).toHaveCount(1)
})

test('learner withdraws a pending request and office rejects another with a required reason', async ({ page }) => {
  const owner = await registerOwner(page)
  await page.goto('/ustawienia')
  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enabled).status()).toBe(200)

  const fixture = createLearnerFixture(owner.email)
  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const learnerLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await learnerLogin).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Moje jazdy' })).toBeVisible()

  const offer = page.getByTestId('learner-offer')
  await expect(offer).toHaveCount(1)
  const requestPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/booking-requests'
  page.once('dialog', dialog => dialog.accept())
  const firstSubmission = responseFor(page, requestPath, 'POST')
  await offer.getByRole('button', { name: 'Wyślij wniosek do OSK' }).click()
  const firstRequest = await firstSubmission
  expect(firstRequest.status()).toBe(201)
  const withdrawnRequest = await firstRequest.json()

  await expect(page.getByTestId('learner-booking-request')).toContainText('Oczekuje na decyzję biura')
  page.once('dialog', dialog => dialog.accept())
  const withdrawalPath = '/api/v1/learner/courses/' + fixture.course_id + '/booking-requests/' + withdrawnRequest.id + '/withdraw'
  const withdrawal = responseFor(page, withdrawalPath, 'POST')
  await page.getByTestId('learner-booking-request').getByRole('button', { name: 'Wycofaj wniosek' }).click()
  expect((await withdrawal).status()).toBe(200)
  await expect(page.getByTestId('learner-booking-request')).toContainText('Wycofany')
  await expect(page.getByTestId('learner-offer')).toHaveCount(1)

  // Withdrawal leaves the published slot available; the learner may make a new explicit request.
  page.once('dialog', dialog => dialog.accept())
  const secondSubmission = responseFor(page, requestPath, 'POST')
  await page.getByTestId('learner-offer').getByRole('button', { name: 'Wyślij wniosek do OSK' }).click()
  const secondRequest = await secondSubmission
  expect(secondRequest.status()).toBe(201)
  const rejectionTarget = await secondRequest.json()
  expect(rejectionTarget.id).not.toBe(withdrawnRequest.id)

  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(owner.email)
  await page.getByLabel('Hasło', { exact: true }).fill(owner.password)
  const ownerLogin = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await ownerLogin).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()

  await page.goto('/kalendarz')
  const officePanel = page.getByTestId('office-booking-request-panel')
  await expect(officePanel).toBeVisible()
  const pendingCard = officePanel.getByTestId('office-booking-request-' + rejectionTarget.id)
  await expect(pendingCard).toBeVisible()
  page.once('dialog', async dialog => {
    expect(dialog.type()).toBe('prompt')
    expect(dialog.message()).toContain('Powód odrzucenia')
    await dialog.accept('Brak możliwości obsługi w wybranym terminie.')
  })
  const rejectionPath = '/api/v1/calendar/learner-booking-requests/' + rejectionTarget.id + '/reject'
  const rejection = responseFor(page, rejectionPath, 'POST')
  await pendingCard.getByRole('button', { name: 'Odrzuć' }).click()
  expect((await rejection).status()).toBe(200)
  await expect(pendingCard).toHaveCount(0)

  await officePanel.getByLabel('Status wniosków').selectOption('rejected')
  const officeRejectedCard = officePanel.getByTestId('office-booking-request-' + rejectionTarget.id)
  await expect(officeRejectedCard).toBeVisible()
  await expect(officeRejectedCard).toContainText('Brak możliwości obsługi w wybranym terminie.')
  await expect(officeRejectedCard.getByText('Historia wniosku (2)')).toBeVisible()
  const rejectedQueue = await page.request.get('/api/v1/calendar/learner-booking-requests?status=rejected')
  expect(rejectedQueue.status()).toBe(200)
  expect(await rejectedQueue.json()).toMatchObject({
    counts: { pending: 0, rejected: 1, total: 2 },
    items: [{ id: rejectionTarget.id, status: 'rejected', version: 2, decision_reason: 'Brak możliwości obsługi w wybranym terminie.' }],
  })

  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const learnerAgain = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await learnerAgain).status()).toBe(200)
  const learnerRequests = page.getByTestId('learner-booking-request')
  await expect(learnerRequests).toHaveCount(2)
  const withdrawnCard = learnerRequests.filter({ hasText: 'Wycofany' })
  const learnerRejectedCard = learnerRequests.filter({ hasText: 'Odrzucony' })
  await expect(withdrawnCard).toHaveCount(1)
  await expect(withdrawnCard).toContainText('Wycofany')
  await expect(learnerRejectedCard).toHaveCount(1)
  await expect(learnerRejectedCard).toContainText('Odrzucony')
  await expect(learnerRejectedCard).toContainText('Brak możliwości obsługi w wybranym terminie.')
})


test('learner sees stale-slot feedback after a version conflict and can recover by keyboard on mobile', async ({ page }) => {
  const owner = await registerOwner(page)
  await page.goto('/ustawienia')
  page.once('dialog', dialog => dialog.accept())
  const enabled = responseFor(page, '/api/v1/organization/settings', 'PATCH')
  await page.getByRole('button', { name: 'Włącz rezerwacje kursantów' }).click()
  expect((await enabled).status()).toBe(200)

  const fixture = createLearnerFixture(owner.email)
  await page.goto('/login?return_url=%2Fmoje-jazdy')
  await page.getByLabel('Login lub e-mail').fill(fixture.login)
  await page.getByLabel('Hasło', { exact: true }).fill(fixture.password)
  const login = responseFor(page, '/api/v1/auth/login', 'POST')
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Moje jazdy' })).toBeVisible()

  await page.setViewportSize({ width: 320, height: 900 })
  const overflow = await page.evaluate(() => {
    const width = window.innerWidth
    const offenders = [...document.querySelectorAll<HTMLElement>('*')]
      .map(element => ({
        tag: element.tagName.toLowerCase(),
        className: typeof element.className === 'string' ? element.className : '',
        testId: element.dataset.testid ?? '',
        text: (element.innerText ?? '').slice(0, 80),
        left: Math.round(element.getBoundingClientRect().left),
        right: Math.round(element.getBoundingClientRect().right),
        scrollWidth: element.scrollWidth,
      }))
      .filter(element => element.right > width + 1 || element.left < -1)
      .slice(0, 12)
    return {
      amount: Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - width,
      offenders,
    }
  })
  expect(overflow.amount, 'Learner booking must reflow at 320 CSS pixels: ' + JSON.stringify(overflow.offenders)).toBeLessThanOrEqual(1)

  const offer = page.getByTestId('learner-offer')
  const submit = offer.getByRole('button', { name: 'Wyślij wniosek do OSK' })
  await expect(submit).toBeEnabled()
  await page.evaluate(() => {
    if (document.activeElement instanceof HTMLElement) document.activeElement.blur()
  })
  for (let index = 0; index < 60; index++) {
    await page.keyboard.press('Tab')
    if (await submit.evaluate(element => document.activeElement === element)) break
  }
  await expect(submit).toBeFocused()
  const focusIndicator = await submit.evaluate(element => {
    const style = window.getComputedStyle(element)
    return (style.outlineStyle !== 'none' && Number.parseFloat(style.outlineWidth) > 0)
      || (style.boxShadow !== 'none' && style.boxShadow !== '')
  })
  expect(focusIndicator, 'The learner request action must expose visible keyboard focus').toBe(true)

  const requestPath = '/api/v1/learner/courses/' + fixture.course_id + '/slots/' + fixture.slot_id + '/booking-requests'
  await page.route('**' + requestPath, async route => {
    if (route.request().method() !== 'POST') return route.continue()
    await route.fulfill({
      status: 409,
      contentType: 'application/json',
      body: JSON.stringify({ message: 'The published slot version is no longer current.' }),
    })
  })
  page.once('dialog', dialog => dialog.accept())
  const staleSubmission = responseFor(page, requestPath, 'POST')
  await submit.press('Enter')
  expect((await staleSubmission).status()).toBe(409)
  await expect(page.getByRole('alert')).toContainText('Termin uległ zmianie. Odśwież dostępne terminy.')
  await expect(page.getByTestId('learner-offer')).toHaveCount(1)

  const refresh = page.getByRole('button', { name: 'Odśwież terminy' })
  await expect(refresh).toBeEnabled()
  await refresh.click()
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect(page.getByTestId('learner-offer')).toHaveCount(1)
})
