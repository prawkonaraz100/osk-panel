import { expect, test } from '@playwright/test'
import { randomBytes, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'

const root = new URL('../../..', import.meta.url).pathname

function responseHeaders(csrf, key) {
  return {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'X-CSRF-TOKEN': csrf,
    'X-Request-Id': randomUUID(),
    'Idempotency-Key': key,
  }
}

async function registerOwner(page, name) {
  const email = 'browser-' + name + '@example.test'
  const password = 'Aa1!' + randomBytes(18).toString('hex')
  await page.goto('/register')
  await expect(page.getByRole('link', { name: 'aktualny regulamin' })).toBeVisible()
  await page.getByLabel('Imię', { exact: true }).fill('Anna')
  await page.getByLabel('Nazwisko', { exact: true }).fill('Egzaminowa')
  await page.getByLabel('E-mail', { exact: true }).fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  await page.getByLabel('Powtórz hasło', { exact: true }).fill(password)
  await page.getByLabel('Nazwa OSK').fill('OSK Egzaminy ' + name)
  await page.getByRole('checkbox').check()
  const registered = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/auth/register' && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Utwórz konto' }).click()
  expect((await registered).status()).toBe(201)
  await expect(page.getByRole('status')).toContainText('Konto i organizacja zostały utworzone')
  await page.goto('/login')
  await page.getByLabel('Login lub e-mail').fill(email)
  await page.getByLabel('Hasło', { exact: true }).fill(password)
  const login = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/auth/login' && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Zaloguj się' }).click()
  expect((await login).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
  return { email, password }
}
async function revokeExamViewPermission(page, email) {
  const output = execFileSync('php', [
    'tests/Browser/internal-exam-revoke-view-permission.php', email,
  ], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(output.trim()).toBe('BROWSER_INTERNAL_EXAM_PERMISSION_REVOKED=PASS')
}

async function seedExamCourse(page, email) {
  const output = execFileSync('bash', [
    '-c',
    'php "$1" "$2" 3>&1 1>&2',
    'internal-exam-fixture',
    'tests/Browser/internal-exam-course-fixture.php',
    email,
  ], {
    cwd: root,
    env: {
      ...process.env,
      INTERNAL_EXAM_STATION_HEARTBEAT_FRESH_SECONDS:
        process.env.INTERNAL_EXAM_STATION_HEARTBEAT_FRESH_SECONDS || '90',
    },
    encoding: 'utf8',
  })
  // fd 1 is redirected to stderr before Laravel boots; the fixture writes its
  // one JSON document through fd 3, the original stdout pipe.
  const fixture = JSON.parse(output)
  expect(fixture).toMatchObject({
    student_id: expect.any(String),
    course_id: expect.any(String),
    station_id: expect.any(String),
    station_credential: expect.any(String),
    owner_email: email,
  })
  return fixture
}

async function runAttempt(page, fixture, csrf, part, passed) {
  const coursePath = '/api/v1/course-enrollments/' + fixture.course_id + '/internal-exam-attempts'
  const created = await page.request.post(coursePath, {
    headers: responseHeaders(csrf, randomUUID()),
    data: { exam_part: part, language_code: fixture.language_code },
  })
  expect(created.status()).toBe(201)
  const attempt = await created.json()
  expect(attempt).toMatchObject({
    course_enrollment_id: fixture.course_id,
    student_id: fixture.student_id,
    exam_part: part,
    status: 'created',
    course_attempt_sequence: expect.any(Number),
  })

  const beforeStart = await page.request.post('/api/v1/internal-exam-attempts/' + attempt.id + '/submit', {
    headers: responseHeaders(csrf, randomUUID()),
    data: { answers: [{ ordinal: 1, answer: 'A' }, { ordinal: 2, answer: true }] },
  })
  expect(beforeStart.status()).toBe(409)

  const accessResponse = await page.request.post('/api/v1/internal-exam-attempts/' + attempt.id + '/accesses', {
    headers: {
      ...responseHeaders(csrf, randomUUID()),
      'X-Exam-Station-Credential': fixture.station_credential,
    },
    data: { mode: 'local_current_workstation' },
  })
  expect(accessResponse.status()).toBe(201)
  const access = await accessResponse.json()

  const started = await page.request.post('/api/v1/internal-exam-accesses/' + access.id + '/start', {
    headers: {
      ...responseHeaders(csrf, randomUUID()),
      'X-Exam-Station-Credential': fixture.station_credential,
    },
    data: {},
  })
  expect(started.status()).toBe(200)
  expect((await started.json()).status).toBe('in_progress')

  const answers = passed
    ? [{ ordinal: 1, answer: 'A' }, { ordinal: 2, answer: true }]
    : [{ ordinal: 1, answer: 'B' }, { ordinal: 2, answer: false }]
  const submitKey = randomUUID()
  const submitPath = '/api/v1/internal-exam-attempts/' + attempt.id + '/submit'
  const submitted = await page.request.post(submitPath, {
    headers: responseHeaders(csrf, submitKey),
    data: { answers },
  })
  expect(submitted.status()).toBe(200)
  const result = await submitted.json()
  expect(result.passed).toBe(passed)
  expect(result.score).toBe(passed ? 5 : 0)

  const replay = await page.request.post(submitPath, {
    headers: responseHeaders(csrf, submitKey),
    data: { answers },
  })
  expect(replay.status()).toBe(200)
  expect(await replay.json()).toMatchObject({ passed, score: result.score })

  const freshDuplicate = await page.request.post(submitPath, {
    headers: responseHeaders(csrf, randomUUID()),
    data: { answers },
  })
  expect(freshDuplicate.status()).toBe(409)

  const persisted = await page.request.get('/api/v1/internal-exam-attempts/' + attempt.id, {
    headers: { Accept: 'application/json' },
  })
  expect(persisted.status()).toBe(200)
  expect((await persisted.json()).status).toBe(passed ? 'passed' : 'failed')
  return { attempt, result }
}

async function courseAssessment(page, courseId) {
  const response = await page.request.get(
    '/api/v1/course-enrollments/' + courseId + '/training-hours?include_assessment=true',
    { headers: { Accept: 'application/json' } },
  )
  expect(response.status()).toBe(200)
  return response.json()
}

test('Chromium records theory and practical exam outcomes, retries, course blockers and formal readiness', async ({ page, browser }) => {
  const suffix = randomBytes(6).toString('hex')
  const owner = await registerOwner(page, 'exams-' + suffix)
  // Registered owners receive baseline permissions. Revoke this explicit scope
  // in the isolated database to verify that the API enforces a missing grant.
  await revokeExamViewPermission(page, owner.email)
  const deniedWithoutGrant = await page.request.get('/api/v1/internal-exam/subjects', {
    headers: { Accept: 'application/json' },
  })
  expect(deniedWithoutGrant.status()).toBe(403)

  const fixture = await seedExamCourse(page, owner.email)
  const providerCalls = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname.startsWith('/api/v1/pkk') || /pwpw/i.test(url.hostname)) providerCalls.push(url.pathname)
  })

  // The isolated fixture has now granted the exact organization permissions.
  const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  await page.goto('/egzamin-wewnetrzny/panel')
  await expect(page.getByRole('heading', { name: 'Zarządzaj egzaminami' })).toBeVisible()

  const firstTheory = await runAttempt(page, fixture, csrf, 'theory', false)
  let assessment = await courseAssessment(page, fixture.course_id)
  expect(assessment.assessment.blockers).toEqual(expect.arrayContaining(['theory_exam', 'practical_exam']))

  const courseBefore = await page.request.get('/api/v1/course-enrollments/' + fixture.course_id, {
    headers: { Accept: 'application/json' },
  })
  expect(courseBefore.status()).toBe(200)
  const blockedStage = await page.request.post(
    '/api/v1/course-enrollments/' + fixture.course_id + '/stage-transitions',
    {
      headers: {
        ...responseHeaders(csrf, randomUUID()),
        'If-Match': courseBefore.headers()['etag'],
      },
      data: { target_stage: 'training_completed', reason: 'Wymagane egzaminy niezaliczone' },
    },
  )
  expect(blockedStage.status()).toBe(409)

  const theoryRetry = await runAttempt(page, fixture, csrf, 'theory', true)
  assessment = await courseAssessment(page, fixture.course_id)
  expect(assessment.assessment.blockers).toEqual(['practical_exam'])

  const firstPractical = await runAttempt(page, fixture, csrf, 'practical', false)
  assessment = await courseAssessment(page, fixture.course_id)
  expect(assessment.assessment.blockers).toEqual(['practical_exam'])

  const practicalRetry = await runAttempt(page, fixture, csrf, 'practical', true)
  assessment = await courseAssessment(page, fixture.course_id)
  expect(assessment.assessment.blockers).toEqual([])

  const historyResponse = await page.request.get(
    '/api/v1/course-enrollments/' + fixture.course_id + '/internal-exam-attempts',
    { headers: { Accept: 'application/json' } },
  )
  expect(historyResponse.status()).toBe(200)
  const history = await historyResponse.json()
  expect(history.map(row => row.status)).toEqual(['passed', 'failed', 'passed', 'failed'])
  expect(history.map(row => row.exam_part)).toEqual(['practical', 'practical', 'theory', 'theory'])

  const managementResponse = await page.request.get(
    '/api/v1/internal-exam/subjects?student_id=' + fixture.student_id,
    { headers: { Accept: 'application/json' } },
  )
  expect(managementResponse.status()).toBe(200)
  const subjects = (await managementResponse.json()).data
  expect(subjects).toHaveLength(2)
  for (const part of ['theory', 'practical']) {
    const row = subjects.find(item => item.exam_part === part)
    expect(row).toMatchObject({
      exam_count: 2,
      passed_count: 1,
      failed_count: 1,
      status: 'passed',
      latest_attempt_status: 'passed',
    })
  }

  const courseReady = await page.request.get('/api/v1/course-enrollments/' + fixture.course_id, {
    headers: { Accept: 'application/json' },
  })
  expect(courseReady.status()).toBe(200)
  const transition = await page.request.post(
    '/api/v1/course-enrollments/' + fixture.course_id + '/stage-transitions',
    {
      headers: {
        ...responseHeaders(csrf, randomUUID()),
        'If-Match': courseReady.headers()['etag'],
      },
      data: { target_stage: 'training_completed', reason: 'Obie wymagane części egzaminu zaliczone' },
    },
  )
  expect(transition.status()).toBe(200)
  expect((await transition.json()).training_stage).toBe('training_completed')

  await page.goto('/kursanci/' + fixture.student_id)
  await page.getByRole('tab', { name: 'Egzamin wewnętrzny' }).click()
  await expect(page.getByText('Wszystkie próby', { exact: true })).toBeVisible()
  await expect(page.getByText('Zaliczone', { exact: true })).toBeVisible()
  await expect(page.getByText('Niezaliczone', { exact: true })).toBeVisible()

  const foreignContext = await browser.newContext({
    baseURL: 'http://127.0.0.1:8123',
    locale: 'pl-PL',
    timezoneId: 'Europe/Warsaw',
  })
  try {
    const foreignPage = await foreignContext.newPage()
    const foreignOwner = await registerOwner(foreignPage, 'foreign-exams-' + suffix)
    const foreignRead = await foreignPage.request.get(
      '/api/v1/internal-exam-attempts/' + firstTheory.attempt.id,
      { headers: { Accept: 'application/json' } },
    )
    expect([403, 404]).toContain(foreignRead.status())
    expect(foreignOwner.email).not.toBe(owner.email)
  } finally {
    await foreignContext.close()
  }

  const assertion = execFileSync('php', [
    'tests/Browser/internal-exam-course-assertion.php',
    owner.email,
    fixture.course_id,
  ], { cwd: root, env: process.env, encoding: 'utf8' })
  expect(assertion.trim()).toBe('BROWSER_INTERNAL_EXAM_COURSE_ASSERTION=PASS')
  expect(providerCalls).toEqual([])
})
