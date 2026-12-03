import { expect, test } from '@playwright/test'
import { randomBytes } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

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

function watchProviderCalls(page) {
  const calls = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.pathname.startsWith('/api/v1/pkk') || /pwpw/i.test(url.hostname)) calls.push(url.pathname)
  })
  return calls
}

async function getJson(page, path) {
  const response = await page.request.get(path, { headers: { Accept: 'application/json' } })
  expect(response.status()).toBe(200)
  return response.json()
}

function money(amount, currency) {
  return new Intl.NumberFormat('pl-PL', { style: 'currency', currency }).format(amount / 100)
}

async function submitOrder(page, path, payload, expectedTotal) {
  const pending = responseFor(page, path, 'POST')
  await page.getByRole('button', { name: 'Kup teraz', exact: true }).click()
  const response = await pending
  expect(response.status()).toBe(201)
  const request = response.request()
  expect(request.postDataJSON()).toEqual(payload)
  const headers = request.headers()
  expect(headers['idempotency-key']).toBeTruthy()
  expect(headers['x-csrf-token']).toBeTruthy()
  const order = await response.json()
  expect(order).toMatchObject({ status: 'payment_pending', total: expectedTotal, booked_at: null })
  await expect(page.locator('.created-order-card')).toContainText(order.display_number)
  await expect(page.locator('.created-order-card')).toContainText(money(expectedTotal.amount_minor, expectedTotal.currency))
  // Deliberate transport replay of the actual browser command, not a second UI purchase.
  const replay = await page.request.post(path, {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': headers['x-csrf-token'],
      'Idempotency-Key': headers['idempotency-key'],
    },
    data: payload,
  })
  expect(replay.status()).toBe(201)
  expect(await replay.json()).toEqual(order)
  return order
}

async function checkHistory(page, order) {
  await page.getByRole('link', { name: 'Przejdź do historii zakupów' }).click()
  await expect(page).toHaveURL('/historia-zakupow')
  await expect(page.getByRole('heading', { name: 'Historia zakupów' })).toBeVisible()
  const row = page.getByRole('row').filter({
    has: page.getByRole('cell', { name: order.display_number, exact: true }),
  })
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('Płatność w toku')
  await expect(row).toContainText(money(order.total.amount_minor, order.total.currency))
  for (const item of order.items) {
    await expect(row.locator('.order-item').filter({ hasText: item.display_name_snapshot })).toContainText('ilość: ' + item.quantity)
  }
  await expect(row.getByRole('button', { name: 'Opłać' })).toHaveCount(0)
  const history = await getJson(page, '/api/v1/purchase-history?per_page=25')
  expect(history.meta.total).toBe(1)
  expect(history.data).toHaveLength(1)
  expect(history.data[0]).toMatchObject({
    id: order.id, status: 'payment_pending', booked_at: null, total: order.total, items: order.items,
  })
  await page.reload()
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('Płatność w toku')
  const persisted = await getJson(page, '/api/v1/orders/' + order.id)
  expect(persisted).toMatchObject({ id: order.id, status: 'payment_pending', booked_at: null, total: order.total, items: order.items })
}

test('multi-product license order uses authoritative prices and pending payment never grants inventory', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'license-purchase')
  const before = await getJson(page, '/api/v1/license-inventory')
  expect(before).toEqual([])
  await page.goto('/licencje/wykup')
  await expect(page.getByRole('heading', { name: 'Wykup licencje' })).toBeVisible()
  await expect(page.locator('.purchase-warning')).toContainText('Nie jest to cennik produkcyjny')
  const products = await getJson(page, '/api/v1/license-products')
  const one = products.find(product => product.code === 'SAMPLE-LICENSE-1M')
  const three = products.find(product => product.code === 'SAMPLE-LICENSE-3M')
  expect(one).toMatchObject({ duration_days: 30, sample_data: true, available_count: 0 })
  expect(three).toMatchObject({ duration_days: 90, sample_data: true, available_count: 0 })
  expect(one.price.amount_minor).toBeGreaterThan(0)
  expect(three.price.currency).toBe(one.price.currency)
  await expect(page.getByRole('button', { name: 'Kup teraz' })).toBeDisabled()
  await page.getByRole('button', { name: 'Zwiększ liczbę licencji 1 miesiąc', exact: true }).click()
  await page.getByRole('button', { name: 'Zwiększ liczbę licencji 1 miesiąc', exact: true }).click()
  await page.getByRole('button', { name: 'Zwiększ liczbę licencji 3 miesiące', exact: true }).click()
  await expect(page.getByRole('spinbutton', { name: 'Liczba licencji 1 miesiąc', exact: true })).toHaveValue('2')
  await expect(page.getByRole('spinbutton', { name: 'Liczba licencji 3 miesiące', exact: true })).toHaveValue('1')
  const total = { amount_minor: 2 * one.price.amount_minor + three.price.amount_minor, currency: one.price.currency }
  await expect(page.locator('.summary-total')).toContainText(money(total.amount_minor, total.currency))
  const payload = { items: [{ product_id: one.id, quantity: 2 }, { product_id: three.id, quantity: 1 }], payment_method: 'bank_transfer' }
  const order = await submitOrder(page, '/api/v1/license-orders', payload, total)
  expect(order.items).toHaveLength(2)
  for (const [product, quantity] of [[one, 2], [three, 1]]) {
    expect(order.items.find(item => item.display_name_snapshot === product.display_name)).toMatchObject({
      product_kind: 'license', quantity, unit_amount_minor: product.price.amount_minor,
      line_total_minor: quantity * product.price.amount_minor,
      pricing_snapshot: { pricing_revision: product.pricing_revision },
    })
  }
  await expect(page.getByRole('button', { name: 'Kup teraz' })).toBeDisabled()
  await checkHistory(page, order)
  expect(await getJson(page, '/api/v1/license-inventory')).toEqual(before)
  const after = await getJson(page, '/api/v1/license-products')
  expect(after.map(product => [product.id, product.available_count, product.active_count])).toEqual(products.map(product => [product.id, product.available_count, product.active_count]))
  expect(providerCalls).toEqual([])
})

test('exam order uses server offer and pending payment does not grant exam units', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'exam-purchase')
  const before = await getJson(page, '/api/v1/internal-exam/inventory')
  await page.goto('/egzamin-wewnetrzny/wykup')
  await expect(page.getByRole('heading', { name: 'Wykup egzaminy wewnętrzne' })).toBeVisible()
  await expect(page.locator('.purchase-warning')).toContainText('Nie jest to cena produkcyjna')
  const offer = await getJson(page, '/api/v1/internal-exam/purchase-offer')
  expect(offer.sample_data).toBe(true)
  expect(offer.unit_price.amount_minor).toBeGreaterThan(0)
  await expect(page.getByRole('button', { name: 'Zmniejsz liczbę egzaminów' })).toBeDisabled()
  await page.getByRole('button', { name: 'Zwiększ liczbę egzaminów' }).click()
  await page.getByRole('button', { name: 'Zwiększ liczbę egzaminów' }).click()
  await expect(page.getByRole('spinbutton', { name: 'Liczba egzaminów' })).toHaveValue('3')
  const total = { amount_minor: 3 * offer.unit_price.amount_minor, currency: offer.unit_price.currency }
  await expect(page.locator('.summary-total')).toContainText(money(total.amount_minor, total.currency))
  const order = await submitOrder(page, '/api/v1/internal-exam/orders', { quantity: 3, payment_method: 'bank_transfer' }, total)
  expect(order.items).toHaveLength(1)
  expect(order.items[0]).toMatchObject({
    product_kind: 'internal_exam', quantity: 3,
    unit_amount_minor: offer.unit_price.amount_minor, line_total_minor: total.amount_minor,
    pricing_snapshot: { pricing_revision: offer.pricing_revision },
  })
  await checkHistory(page, order)
  expect(await getJson(page, '/api/v1/internal-exam/inventory')).toEqual(before)
  expect(providerCalls).toEqual([])
})

// E2E-022 — new coverage is the post-payment read model, not another pending-order case.
test('settled purchase history and fulfilled stock are projected together without premature grants', async ({ page }) => {
  const providerCalls = watchProviderCalls(page)
  await registerOwner(page, 'settled-projection')
  const fixtureScript = fileURLToPath(new URL('../settled-purchase-fixture.php', import.meta.url))
  const licenseInventory = '/api/v1/license-inventory'
  const examInventory = '/api/v1/internal-exam/inventory'
  const beforeExams = await getJson(page, examInventory)
  expect(beforeExams.summary).toMatchObject({ available_total: 0, reserved_total: 0, consumed_total: 0 })
  expect(beforeExams.entries).toEqual([])
  expect(await getJson(page, licenseInventory)).toEqual([])

  // Existing real checkout helpers establish the two orders and exact snapshots.
  await page.goto('/licencje/wykup')
  const products = await getJson(page, '/api/v1/license-products')
  const product = products.find(item => item.code === 'SAMPLE-LICENSE-1M')
  expect(product).toMatchObject({ sample_data: true, available_count: 0, active_count: 0 })
  await page.getByRole('button', { name: 'Zwiększ liczbę licencji 1 miesiąc', exact: true }).click()
  await page.getByRole('button', { name: 'Zwiększ liczbę licencji 1 miesiąc', exact: true }).click()
  const license = await submitOrder(page, '/api/v1/license-orders', {
    items: [{ product_id: product.id, quantity: 2 }], payment_method: 'bank_transfer',
  }, { amount_minor: 2 * product.price.amount_minor, currency: product.price.currency })
  await page.goto('/egzamin-wewnetrzny/wykup')
  const offer = await getJson(page, '/api/v1/internal-exam/purchase-offer')
  expect(offer.sample_data).toBe(true)
  await page.getByRole('button', { name: 'Zwiększ liczbę egzaminów' }).click()
  await page.getByRole('button', { name: 'Zwiększ liczbę egzaminów' }).click()
  const exam = await submitOrder(page, '/api/v1/internal-exam/orders', {
    quantity: 3, payment_method: 'bank_transfer',
  }, { amount_minor: 3 * offer.unit_price.amount_minor, currency: offer.unit_price.currency })
  expect(license.id).not.toBe(exam.id)
  expect(license.items).toHaveLength(1)
  expect(exam.items).toHaveLength(1)
  const orders = [license, exam]
  const applyFixture = action => JSON.parse(execFileSync('php', [fixtureScript, action, license.id, exam.id], { encoding: 'utf8' }))

  async function checkProjection(status, licenseCount, examCount, bookingDates = null) {
    await page.goto('/historia-zakupow')
    await expect(page.getByRole('heading', { name: 'Historia zakupów' })).toBeVisible()
    await expect(page.locator('.purchase-toolbar')).toContainText('2 rekordów')
    const labels = { payment_pending: 'Płatność w toku', paid_processing: 'Opłacone · realizacja', completed: 'Zrealizowane' }
    const dates = {}
    const history = await getJson(page, '/api/v1/purchase-history?per_page=25')
    expect(history.meta.total).toBe(2)
    expect(history.data.map(order => order.id).sort()).toEqual(orders.map(order => order.id).sort())
    for (const order of orders) {
      const row = page.getByRole('row').filter({ has: page.getByRole('cell', { name: order.display_number, exact: true }) })
      await expect(row).toHaveCount(1)
      await expect(row.locator('.purchase-status')).toHaveText(labels[status])
      await expect(row).toContainText(money(order.total.amount_minor, order.total.currency))
      await expect(row.locator('.order-item')).toHaveCount(1)
      await expect(row.locator('.order-item')).toContainText(order.items[0].display_name_snapshot)
      await expect(row.locator('.order-item')).toContainText('ilość: ' + order.items[0].quantity)
      await expect(row.getByRole('button', { name: 'Opłać' })).toHaveCount(0)
      const persisted = await getJson(page, '/api/v1/orders/' + order.id)
      expect(persisted).toEqual({ ...order, status, booked_at: persisted.booked_at })
      expect(history.data.find(item => item.id === order.id)).toEqual(persisted)
      if (status === 'payment_pending') {
        expect(persisted.booked_at).toBeNull()
        await expect(row.locator('td').nth(3)).toHaveText('—')
      } else {
        expect(persisted.booked_at).toBeTruthy()
        expect(Number.isFinite(Date.parse(persisted.booked_at))).toBe(true)
        expect(Date.parse(persisted.booked_at)).toBeGreaterThanOrEqual(Date.parse(order.ordered_at))
        if (bookingDates) expect(persisted.booked_at).toBe(bookingDates[order.id])
        await expect(row.locator('td').nth(3)).toHaveText(new Intl.DateTimeFormat('pl-PL', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'Europe/Warsaw' }).format(new Date(persisted.booked_at)))
      }
      dates[order.id] = persisted.booked_at
    }
    await page.getByRole('link', { name: 'Panel główny', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Panel główny' })).toBeVisible()
    const licenses = page.locator('.dashboard-card').filter({ has: page.getByRole('heading', { name: 'Licencje', exact: true }) })
    await expect(licenses.locator('.metric-pair > div').filter({ hasText: 'Dostępne licencje' }).locator('strong')).toHaveText(String(licenseCount))
    await expect(licenses.locator('.metric-pair > div').filter({ hasText: 'Aktywne licencje' }).locator('strong')).toHaveText('0')
    await expect(page.locator('.exam-metric strong')).toHaveText(String(examCount))
    const dashboard = await getJson(page, '/api/v1/dashboard')
    expect(dashboard.licenses).toEqual({ active_count: 0, available_count: licenseCount })
    expect(dashboard.internal_exams).toEqual({ available_count: examCount })
    const inventory = await getJson(page, licenseInventory)
    expect(inventory).toHaveLength(licenseCount)
    expect(inventory.every(item => item.product_id === product.id && item.status === 'available')).toBe(true)
    const exams = await getJson(page, examInventory)
    expect(exams.entries).toHaveLength(examCount)
    expect(exams.summary).toMatchObject({ available_total: examCount, reserved_total: 0, consumed_total: 0 })
    return { dates, inventory, exams }
  }

  await checkProjection('payment_pending', 0, 0)
  // Provider reconciliation/fulfillment execution is not implemented. Supply canonical
  // synthetic facts, not a mock API, a browser return, or a production payment action.
  const settled = applyFixture('settle')
  expect(settled.settlements).toHaveLength(2)
  expect(settled.fulfillments.map(item => item.state)).toEqual(['pending', 'pending'])
  expect(settled.license_grants).toEqual([])
  expect(settled.exam_grants).toEqual([])
  expect(settled.ledger).toEqual([])
  const processing = await checkProjection('paid_processing', 0, 0)
  const fulfilled = applyFixture('fulfill')
  expect(fulfilled.settlements).toEqual(settled.settlements)
  expect(fulfilled.fulfillments.map(item => item.state)).toEqual(['fulfilled', 'fulfilled'])
  expect(fulfilled.license_grants.map(item => Number(item.source_order_item_grant_ordinal))).toEqual([1, 2])
  expect(fulfilled.license_grants.every(item => item.source_order_item_id === license.items[0].id)).toBe(true)
  expect(fulfilled.exam_grants.map(item => Number(item.source_order_item_grant_ordinal))).toEqual([1, 2, 3])
  expect(fulfilled.exam_grants.every(item => item.source_order_item_id === exam.items[0].id && item.source_type === 'paid')).toBe(true)
  expect(fulfilled.ledger).toHaveLength(3)
  expect(fulfilled.ledger.every(item => item.event_type === 'unit_granted' && Number(item.available_delta) === 1)).toBe(true)
  expect(fulfilled.ledger.map(item => item.internal_exam_inventory_entry_id).sort()).toEqual(fulfilled.exam_grants.map(item => item.id).sort())

  const completed = await checkProjection('completed', 2, 3, processing.dates)
  expect(completed.inventory.map(item => item.id).sort()).toEqual(fulfilled.license_grants.map(item => item.id).sort())
  expect(completed.exams.entries.map(item => item.id).sort()).toEqual(fulfilled.exam_grants.map(item => item.id).sort())
  await page.reload()
  const repeated = await checkProjection('completed', 2, 3, processing.dates)
  expect(repeated).toEqual(completed)
  expect(applyFixture('inspect')).toEqual(fulfilled)
  expect(providerCalls).toEqual([])
})
