import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'
import { readFile } from 'node:fs/promises'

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
  return email
}

async function studentFields(dialog, surname) {
  await dialog.getByLabel('Imię *', { exact: true }).fill('Maria')
  await dialog.getByLabel('Nazwisko *', { exact: true }).fill(surname)
  await dialog.getByRole('checkbox', { name: 'Kursant nie posiada numeru PESEL' }).check()
  await expect(dialog.getByLabel('PESEL', { exact: true })).toBeDisabled()
  await dialog.getByLabel('Data urodzenia *').fill('1999-05-17')
}

async function courseFields(dialog, instructorId, pkk, courseStart = '2026-09-11T10:00') {
  await dialog.getByLabel('Rodzaj *').selectOption('basic')
  await dialog.getByLabel('Kategoria *').selectOption('B')
  await dialog.getByLabel(/^PKK \*/).fill(pkk)
  await dialog.getByLabel('Data i godzina rozpoczęcia *').fill(courseStart)
  await dialog.getByLabel(/^Godzin teorii/).fill('30')
  await dialog.getByLabel(/^Godzin praktyki/).fill('30')
  await dialog.getByLabel('Instruktor *').selectOption(instructorId)
}


async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

async function submitResource(page, path, method = 'POST') {
  const dialog = page.getByRole('dialog')
  const pending = responseFor(page, path, method)
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(method === 'POST' ? 201 : 200)
  if (method === 'POST') expect(response.request().headers()['idempotency-key']).toBeTruthy()
  const data = await response.json()
  await expect(dialog).toHaveCount(0)
  return { data, response }
}

async function createLocation(page) {
  await page.goto('/lokalizacje')
  await page.getByRole('button', { name: 'Dodaj lokalizację' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Rodzaj *').selectOption('branch')
  await dialog.getByLabel('Nazwa *').fill('Filia Browser')
  await dialog.getByLabel('Ulica i numer *').fill('Testowa 7')
  await dialog.getByLabel('Kod pocztowy *').fill('00-001')
  await dialog.getByLabel(/^Miasto/).fill('Warszawa')
  const { data } = await submitResource(page, '/api/v1/locations')
  expect(data).toMatchObject({ name: 'Filia Browser', type_code: 'branch', street_and_number: 'Testowa 7', postal_code: '00-001', city_name: 'Warszawa' })
  await expect(page.getByRole('row').filter({ hasText: 'Filia Browser' })).toContainText('Testowa 7')
  return data
}

async function createInstructor(page, location, name) {
  await page.goto('/pracownicy')
  await page.getByRole('button', { name: 'Dodaj pracownika' }).click()
  const dialog = page.getByRole('dialog')
  const email = 'staff-' + name + '@example.test'
  await dialog.getByLabel('E-mail *').fill(email)
  await dialog.getByLabel('Imię *').fill('Jan')
  await dialog.getByLabel('Nazwisko *').fill('Instruktor')
  await dialog.locator('input[type="checkbox"][value="Instructor"]').check()
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  await expect(dialog.getByRole('checkbox', { name: 'Utwórz konto do logowania' })).not.toBeChecked()
  const { data } = await submitResource(page, '/api/v1/staff')
  expect(data).toMatchObject({ email, first_name: 'Jan', last_name: 'Instruktor', staff_type_codes: ['Instructor'], category_ids: [categoryId], location_ids: [location.id], has_login_account: false })
  await expect(page.getByRole('row').filter({ hasText: email })).toContainText('Jan Instruktor')
  return data
}

async function createVehicle(page, location) {
  await page.goto('/pojazdy')
  await page.getByRole('button', { name: 'Dodaj pojazd' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nr rejestracyjny *').fill('WZ 12345')
  await dialog.getByLabel('Marka *').fill('Toyota')
  await dialog.getByLabel('Model *').fill('Yaris')
  await dialog.getByLabel('Rok produkcji').fill('2024')
  const category = dialog.getByRole('checkbox', { name: 'B', exact: true })
  await category.check()
  const categoryId = await category.getAttribute('value')
  await dialog.getByRole('checkbox', { name: location.name, exact: true }).check()
  const { data } = await submitResource(page, '/api/v1/vehicles')
  expect(data).toMatchObject({ make: 'Toyota', model: 'Yaris', production_year: 2024, category_ids: [categoryId], location_ids: [location.id] })
  await expect(page.getByRole('row').filter({ hasText: 'Toyota Yaris' })).toHaveCount(1)
  return data
}

async function createStudentCourse(page, instructor, surname, courseStart) {
  await page.goto('/kursanci')
  await page.getByRole('button', { name: 'Dodaj ręcznie' }).click()
  const dialog = page.getByRole('dialog')
  await studentFields(dialog, surname)
  await dialog.getByRole('checkbox', { name: 'Dodaj pierwszy kurs razem z kursantem' }).check()
  await courseFields(dialog, instructor.id, 'BROWSER-CALENDAR-PKK-' + surname, courseStart)
  const pending = responseFor(page, '/api/v1/students', 'POST')
  await dialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  expect((await pending).status()).toBe(201)
  await expect(page).toHaveURL(/\/kursanci\/[0-9a-f-]{36}$/)
  const studentId = new URL(page.url()).pathname.split('/').pop()
  await expect(page.locator('.course-row')).toHaveCount(1)
  const courses = await getJson(page, '/api/v1/students/' + studentId + '/course-enrollments')
  expect(courses).toHaveLength(1)
  return { studentId, courseId: courses[0].id }
}

async function calendarFixture(page, name, secondStudent = false) {
  await registerOwner(page, name)
  const location = await createLocation(page)
  const instructor = await createInstructor(page, location, name)
  const vehicle = await createVehicle(page, location)
  const student = await createStudentCourse(page, instructor, 'Kalendarzowa')
  const other = secondStudent ? await createStudentCourse(page, instructor, 'Kolizyjna') : null
  // Fix only the browser clock, so the calendar month/date and DST assertions are reproducible.
  await page.clock.setFixedTime(new Date('2026-09-15T08:00:00+02:00'))
  const pending = responseFor(page, '/api/v1/calendar/events')
  await page.goto('/kalendarz')
  expect((await pending).status()).toBe(200)
  return { location, instructor, vehicle, ...student, other }
}

test('formal training card: signed scan is revision-bound, recoverable and leaves canonical R1 immutable through R2', async ({ page }) => {
  const fixture = await calendarFixture(page, 'formal-documents-paper')
  await page.goto('/kursanci/' + fixture.studentId)
  await expect(page.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()

  const courseId = fixture.courseId
  const listPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  const list = responseFor(page, listPath)
  const previewPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents/preview'
  const preview = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === previewPath
      && response.request().method() === 'GET'
      && url.searchParams.get('document_type') === 'training_record_card'
  })
  await page.getByRole('button', { name: 'Odśwież status' }).click()
  expect((await list).status()).toBe(200)
  const previewResponse = await preview
  expect(previewResponse.status()).toBe(200)
  expect(new URL(previewResponse.url()).searchParams.get('document_type')).toBe('training_record_card')
  const initialPreview = await previewResponse.json()
  expect(initialPreview).toMatchObject({ course_enrollment_id: courseId, document_type: 'training_record_card' })

  const trainingCard = page.locator('article.formal-doc-card').filter({
    has: page.getByRole('heading', { name: 'Karta szkolenia', exact: true }),
  })
  await expect(trainingCard).toHaveCount(1)

  const approvePath = '/api/v1/course-enrollments/' + courseId + '/formal-documents'
  page.once('dialog', dialog => dialog.accept())
  const approved = responseFor(page, approvePath, 'POST')
  await trainingCard.getByRole('button', { name: 'Zatwierdź i wygeneruj' }).click()
  const approveResponse = await approved
  expect(approveResponse.status()).toBe(201)
  const document = await approveResponse.json()
  expect(document).toMatchObject({
    course_enrollment_id: courseId,
    document_type: 'training_record_card',
    revision: 1,
    document_mode_snapshot: 'paper',
  })

  await expect(page.getByText('R1', { exact: true })).toBeVisible()
  const fileResponse = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/formal-training-documents/' + document.id + '/file'
    && response.request().method() === 'GET',
  )
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Pobierz PDF' }).first().click()
  const [file, downloaded] = await Promise.all([fileResponse, download])
  expect(file.status()).toBe(200)
  const path = await downloaded.path()
  expect(path).toBeTruthy()
  const bytes = await readFile(path)
  expect(bytes.subarray(0, 5).toString()).toBe('%PDF-')
  expect(file.headers()['content-type']).toContain('application/pdf')
  expect(file.headers()['etag']).toContain(document.content_hash)

  page.once('dialog', dialog => dialog.accept())
  const deliveryPath = '/api/v1/formal-training-documents/' + document.id + '/delivery-events'
  const printed = responseFor(page, deliveryPath, 'POST')
  await page.getByRole('button', { name: 'Potwierdź wydruk' }).click()
  const printResponse = await printed
  expect(printResponse.status()).toBe(201)
  expect(await printResponse.json()).toMatchObject({ event_type: 'printed', formal_training_document_id: document.id })

  const historyPath = '/api/v1/formal-training-documents/' + document.id + '/events'

  // Upload a real PDF as the signed scan for this exact R1 revision.
  // Force only the final attachment command to fail once, after storage completion.
  let failFirstAttachment = true
  const attachmentRequests = []
  const presignRequests = []
  const completionRequests = []
  const storagePutRequests = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname === '/api/v1/uploads/presign' && request.method() === 'POST') presignRequests.push(request)
    if (/\/api\/v1\/uploads\/[^/]+\/complete$/.test(url.pathname) && request.method() === 'POST') completionRequests.push(request)
    if (request.method() === 'PUT' && url.pathname.includes('/')) storagePutRequests.push(request)
  })
  await page.route('**/api/v1/formal-training-documents/' + document.id + '/delivery-events', async route => {
    const body = route.request().postDataJSON()
    if (body.event_type === 'signed_scan_attached') {
      attachmentRequests.push(body)
      if (failFirstAttachment) {
        failFirstAttachment = false
        await route.fulfill({
          status: 503,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Synthetic one-time attachment outage' }),
        })
        return
      }
    }
    await route.continue()
  })

  const signedScanInput = trainingCard.locator('input[type="file"]')
  const presignPending = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/uploads/presign' && response.request().method() === 'POST',
  )
  const uploadCompletionPending = page.waitForResponse(response =>
    /\/api\/v1\/uploads\/[^/]+\/complete$/.test(new URL(response.url()).pathname)
      && response.request().method() === 'POST',
  )
  const failedAttachmentPending = page.waitForResponse(response =>
    new URL(response.url()).pathname === '/api/v1/formal-training-documents/' + document.id + '/delivery-events'
      && response.request().method() === 'POST'
      && response.status() === 503,
  )
  await signedScanInput.setInputFiles({
    name: 'signed-training-card-r1.pdf',
    mimeType: 'application/pdf',
    buffer: bytes,
  })
  const [presignResponse, completionResponse] = await Promise.all([
    presignPending,
    uploadCompletionPending,
    failedAttachmentPending,
  ])
  expect(presignResponse.status()).toBe(201)
  const presignBody = presignResponse.request().postDataJSON()
  expect(presignBody).toMatchObject({
    purpose: 'formal_training_signed_scan',
    filename: 'signed-training-card-r1.pdf',
    declared_mime: 'application/pdf',
    size_bytes: bytes.length,
    parent_type: 'formal_training_document',
    parent_id: document.id,
  })
  expect(presignBody.sha256).toMatch(/^[a-f0-9]{64}$/)
  const presignData = await presignResponse.json()
  expect(presignData.upload_id).toBeTruthy()
  expect(presignData.upload_url).toBeTruthy()
  expect(storagePutRequests).toHaveLength(1)
  expect(storagePutRequests[0].url()).toBe(presignData.upload_url)
  expect(completionResponse.status()).toBe(200)
  const readyAsset = await completionResponse.json()
  expect(readyAsset).toMatchObject({
    id: presignData.upload_id,
    purpose: 'formal_training_signed_scan',
    media_type: 'application/pdf',
    size_bytes: bytes.length,
    status: 'ready',
  })
  expect(completionResponse.request().postDataJSON()).toEqual({ sha256: presignBody.sha256 })
  expect(attachmentRequests).toEqual([{ event_type: 'signed_scan_attached', optional_asset_id: readyAsset.id }])
  await expect(page.getByRole('button', { name: 'Ponów podpięcie' })).toBeVisible()
  await expect(page.getByText(/nie przesyłaj pliku drugi raz/i)).toBeVisible()

  const failedHistory = await (await page.request.get(historyPath)).json()
  expect(failedHistory).not.toEqual(expect.arrayContaining([
    expect.objectContaining({ event_type: 'signed_scan_attached', optional_asset_id: readyAsset.id }),
  ]))

  const retryAttachment = responseFor(page, '/api/v1/formal-training-documents/' + document.id + '/delivery-events', 'POST')
  await page.getByRole('button', { name: 'Ponów podpięcie' }).click()
  const retryResponse = await retryAttachment
  expect(retryResponse.status()).toBe(201)
  expect(retryResponse.request().postDataJSON()).toEqual({
    event_type: 'signed_scan_attached',
    optional_asset_id: readyAsset.id,
  })
  expect(await retryResponse.json()).toMatchObject({
    event_type: 'signed_scan_attached',
    formal_training_document_id: document.id,
    optional_asset_id: readyAsset.id,
  })
  expect(presignRequests).toHaveLength(1)
  expect(completionRequests).toHaveLength(1)
  expect(attachmentRequests).toEqual([
    { event_type: 'signed_scan_attached', optional_asset_id: readyAsset.id },
    { event_type: 'signed_scan_attached', optional_asset_id: readyAsset.id },
  ])
  await expect(page.getByRole('button', { name: 'Ponów podpięcie' })).toHaveCount(0)
  const attachedHistory = await (await page.request.get(historyPath)).json()
  expect(attachedHistory).toEqual(expect.arrayContaining([
    expect.objectContaining({
      event_type: 'signed_scan_attached',
      formal_training_document_id: document.id,
      optional_asset_id: readyAsset.id,
    }),
    expect.objectContaining({ event_type: 'printed', formal_training_document_id: document.id }),
  ]))

  // The attachment is revision-scoped: R1's canonical PDF remains byte-for-byte unchanged.
  const canonicalR1AfterScan = await page.request.get('/api/v1/formal-training-documents/' + document.id + '/file', {
    headers: { Accept: 'application/pdf' },
  })
  expect(canonicalR1AfterScan.status()).toBe(200)
  expect(canonicalR1AfterScan.headers()['etag']).toContain(document.content_hash)
  expect(Buffer.from(await canonicalR1AfterScan.body()).equals(bytes)).toBe(true)

  const historyButton = trainingCard.getByRole('button', { name: 'Historia', exact: true })
  const history = responseFor(page, historyPath)
  await historyButton.click()
  expect((await history).status()).toBe(200)
  await expect(page.getByText('Wydrukowano')).toBeVisible()

  const reload = responseFor(page, listPath)
  await page.reload()
  expect((await reload).status()).toBe(200)
  const persistedHistory = responseFor(page, historyPath)
  await historyButton.click()
  expect((await persistedHistory).status()).toBe(200)
  await expect(page.getByText('Wydrukowano')).toBeVisible()
  const r1HistoryBefore = await (await page.request.get(historyPath)).json()

  // Create and complete a real practical lesson through the calendar UI.
  await page.getByRole('button', { name: 'Zamknij', exact: true }).click()
  await page.goto('/kalendarz')
  await page.getByRole('button', { name: 'Dodaj wydarzenie', exact: true }).click()
  const lessonDialog = page.getByRole('dialog')
  await lessonDialog.getByLabel('Rodzaj wydarzenia *').selectOption('driving_lesson')
  await lessonDialog.getByLabel('Nazwa wydarzenia (opcjonalnie)').fill('Jazda zmieniająca kartę')
  await lessonDialog.getByLabel('Data rozpoczęcia *').fill('2026-09-15')
  await lessonDialog.getByLabel('Godzina *').fill('10:00')
  await lessonDialog.getByPlaceholder('01:00', { exact: true }).fill('01:00')
  await lessonDialog.getByLabel('Kursant (opcjonalnie)').selectOption(fixture.studentId)
  await lessonDialog.getByLabel('Instruktor (opcjonalnie)').selectOption(fixture.instructor.id)
  await lessonDialog.getByLabel('Pojazd (opcjonalnie)').selectOption(fixture.vehicle.id)
  await lessonDialog.getByLabel('Miejsce spotkania (opcjonalnie)').selectOption(fixture.location.id)
  const lessonPending = responseFor(page, '/api/v1/calendar/driving-lessons', 'POST')
  await lessonDialog.getByRole('button', { name: 'Zapisz', exact: true }).click()
  const lessonResponse = await lessonPending
  expect(lessonResponse.status()).toBe(201)
  expect(lessonResponse.request().headers()['idempotency-key']).toBeTruthy()
  const lesson = await lessonResponse.json()
  expect(lesson).toMatchObject({
    event_type: 'driving_lesson',
    source_kind: 'training_session',
    course_enrollment_id: courseId,
    student_id: fixture.studentId,
    status: 'planned',
    version: 1,
  })

  await page.locator('.calendar-chip').filter({ hasText: 'Jazda zmieniająca kartę' }).click()
  const lessonDetails = page.getByRole('dialog')
  const sessionPath = '/api/v1/training-sessions/' + lesson.source_id
  await lessonDetails.getByRole('radio', { name: 'Obecny', exact: true }).check()
  const attendancePending = responseFor(page, sessionPath + '/attendance', 'PUT')
  await lessonDetails.getByRole('button', { name: 'Potwierdź obecność', exact: true }).click()
  const attendance = await attendancePending
  expect(attendance.status()).toBe(200)
  expect(attendance.request().headers()['if-match']).toBe('"v1"')
  expect(attendance.request().postDataJSON()).toEqual({ status: 'present' })
  const attendanceTag = attendance.headers()['etag']
  expect(attendanceTag).toBe('"v2"')
  const completionPending = responseFor(page, sessionPath + '/complete', 'POST')
  await lessonDetails.getByRole('button', { name: 'Zakończ jazdę', exact: true }).click()
  const completion = await completionPending
  expect(completion.status()).toBe(200)
  expect(completion.request().headers()['if-match']).toBe(attendanceTag)
  expect(completion.request().headers()['idempotency-key']).toBeTruthy()
  expect(await completion.json()).toMatchObject({ status: 'completed', duration_minutes: 60, version: 3 })

  await page.goto('/kursanci/' + fixture.studentId)
  await expect(page.getByRole('heading', { name: 'Dokumenty formalne' })).toBeVisible()
  const freshnessPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents/freshness'
  const refreshedPreviewPath = '/api/v1/course-enrollments/' + courseId + '/formal-documents/preview'
  const refreshedList = responseFor(page, listPath)
  const refreshedFreshness = responseFor(page, freshnessPath)
  const refreshedPreview = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === refreshedPreviewPath
      && url.searchParams.get('document_type') === 'training_record_card'
      && response.request().method() === 'GET'
  })
  await page.getByRole('button', { name: 'Odśwież status' }).click()
  expect((await refreshedList).status()).toBe(200)
  const freshnessResponse = await refreshedFreshness
  expect(freshnessResponse.status()).toBe(200)
  const freshness = await freshnessResponse.json()
  expect(freshness.documents.find(item => item.document_type === 'training_record_card').freshness)
    .toBe('regeneration_required')
  const stalePreviewResponse = await refreshedPreview
  expect(stalePreviewResponse.status()).toBe(200)
  const stalePreview = await stalePreviewResponse.json()
  expect(stalePreview.evidence_bundle_hash).not.toBe(initialPreview.evidence_bundle_hash)
  await expect(trainingCard.getByText('Wymaga regeneracji')).toBeVisible()
  await expect(trainingCard.getByRole('button', { name: 'Zatwierdź nową rewizję' })).toBeEnabled()
  await expect(trainingCard.getByRole('button', { name: 'Potwierdź wydruk' })).toBeDisabled()

  page.once('dialog', dialog => dialog.accept())
  const approvedR2 = responseFor(page, approvePath, 'POST')
  await trainingCard.getByRole('button', { name: 'Zatwierdź nową rewizję' }).click()
  const r2Response = await approvedR2
  expect(r2Response.status()).toBe(201)
  const r2 = await r2Response.json()
  expect(r2).toMatchObject({
    course_enrollment_id: courseId,
    document_type: 'training_record_card',
    revision: 2,
    document_mode_snapshot: 'paper',
  })
  expect(r2.id).not.toBe(document.id)
  expect(r2.content_hash).not.toBe(document.content_hash)
  expect(r2.evidence_bundle_hash).not.toBe(document.evidence_bundle_hash)
  await expect(trainingCard.getByText('R2', { exact: true })).toBeVisible()
  const historicalR1 = trainingCard.locator('.formal-doc-revision-row').filter({ hasText: 'R1' })
  await expect(historicalR1).toHaveCount(1)

  const historicalFilePending = responseFor(
    page,
    '/api/v1/formal-training-documents/' + document.id + '/file',
  )
  const historicalDownload = page.waitForEvent('download')
  await historicalR1.getByRole('button', { name: 'Pobierz', exact: true }).click()
  const [historicalFile, historicalDownloaded] = await Promise.all([historicalFilePending, historicalDownload])
  expect(historicalFile.status()).toBe(200)
  expect(historicalFile.headers()['etag']).toContain(document.content_hash)
  const historicalPath = await historicalDownloaded.path()
  expect(historicalPath).toBeTruthy()
  const historicalBytes = await readFile(historicalPath)
  expect(historicalBytes.equals(bytes)).toBe(true)
  expect(historicalBytes.subarray(0, 5).toString()).toBe('%PDF-')

  const r1HistoryAfter = await (await page.request.get(historyPath)).json()
  expect(r1HistoryAfter).toEqual(r1HistoryBefore)
  const r2HistoryPath = '/api/v1/formal-training-documents/' + r2.id + '/events'
  const r2History = await getJson(page, r2HistoryPath)
  expect(r2History).toEqual(expect.arrayContaining([
    expect.objectContaining({ event_type: 'generated', formal_training_document_id: r2.id }),
    expect.objectContaining({ event_type: 'approved', formal_training_document_id: r2.id }),
  ]))

  const reloadedList = responseFor(page, listPath)
  await page.reload()
  expect((await reloadedList).status()).toBe(200)
  await expect(trainingCard.getByText('R2', { exact: true })).toBeVisible()
  const historicalHistoryPending = responseFor(page, historyPath)
  await historicalR1.getByRole('button', { name: 'Historia', exact: true }).click()
  expect((await historicalHistoryPending).status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Karta szkolenia · R1' })).toBeVisible()
  await expect(page.getByText('Wydrukowano')).toBeVisible()

  const timelinePath = '/api/v1/students/' + fixture.studentId + '?include_case_timeline=true&course_id=' + courseId
  const timeline = (await getJson(page, timelinePath)).case_timeline
  expect(timeline.documents_visible).toBe(true)
  const documents = timeline.events.filter(event => event.department === 'documents')
  expect(documents).toEqual(expect.arrayContaining([
    expect.objectContaining({ type: 'approved', revision: 1, document_type: 'training_record_card' }),
    expect.objectContaining({ type: 'signed_scan_attached', revision: 1, is_self: true }),
    expect.objectContaining({ type: 'approved', revision: 2, document_type: 'training_record_card' }),
  ]))
  expect(documents.some(event => event.type === 'signed_scan_attached' && event.revision === 2)).toBe(false)
  expect(JSON.stringify(documents)).not.toContain(readyAsset.id)
  await page.goto('/kursanci/' + fixture.studentId + '?progress_course=' + courseId)
  const caseHistory = page.getByRole('region', { name: 'Oś sprawy' })
  await caseHistory.getByRole('button', { name: 'Pokaż oś sprawy' }).click()
  const scanEntry = caseHistory.getByRole('listitem').filter({ hasText: 'Dołączono podpisany skan' })
  await expect(scanEntry).toContainText('Karta szkolenia · R1')
  await expect(scanEntry).toContainText('Ty')
  await expect(caseHistory).toContainText('Karta szkolenia · R2')
})
