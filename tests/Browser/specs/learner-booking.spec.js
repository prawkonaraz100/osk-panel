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