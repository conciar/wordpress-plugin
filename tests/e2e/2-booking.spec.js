import { test, expect } from '@playwright/test'
import { connect, openConciar, wp } from './wordpress.js'

test.describe.configure({ mode: 'serial' })

const pages = {}

/** The widget's window inside the page. */
const widget = (page) => page.frameLocator('.conciar-widget iframe')

test('the site connects to a business', async ({ page }) => {
  await connect(page, process.env.CONCIAR_VENUE)
  await expect(page.getByText('Studio').first()).toBeVisible()
  await expect(page.getByText('Hotel').first()).toBeVisible()
})

test('the Conciar screen makes a page for every booking type', async ({ page }) => {
  for (const type of ['hotel', 'studio', 'restaurant', 'form']) {
    await openConciar(page)
    await page.locator(`form:has(input[name="type"][value="${type}"])`).getByRole('button', { name: 'Create page' }).click()
    await expect(page).toHaveURL(/post=\d+/)
    const id = new URL(page.url()).searchParams.get('post')
    wp('post', 'update', id, '--post_status=publish', `--post_name=${type}-page`)
    pages[type] = `/${type}-page/`
  }
})

for (const [device, viewport] of Object.entries({ desktop: { width: 1280, height: 900 }, phone: { width: 390, height: 844 } })) {
  test(`the lead form fits on a ${device}`, async ({ page }) => {
    await page.setViewportSize(viewport)
    await page.goto(pages.form)
    const send = widget(page).getByRole('button', { name: 'Send' })
    await expect(send).toBeVisible()

    // The button is inside the form's frame, not below its edge.
    const frame = await page.locator('.conciar-widget iframe').boundingBox()
    const button = await send.boundingBox()
    expect(button.y + button.height).toBeLessThanOrEqual(frame.y + frame.height)
  })
}

test('a visitor sends the lead form', async ({ page }) => {
  await page.goto(pages.form)
  await widget(page).getByPlaceholder('Your name').fill('Ann Tester')
  await widget(page).getByPlaceholder('Your question').fill('Do you have parking?')
  await widget(page).getByRole('button', { name: 'Send' }).click()
  await expect(widget(page).getByText('Success!')).toBeVisible()
})

for (const type of ['hotel', 'studio', 'restaurant']) {
  test(`the ${type} window opens by itself, closes, and opens with the button`, async ({ page }) => {
    await page.goto(pages[type])
    const close = widget(page).getByRole('button', { name: 'Close' })
    await expect(close).toBeVisible()
    await expect(widget(page).getByText(process.env.CONCIAR_VENUE).first()).toBeVisible()

    await close.click()
    await expect(close).toBeHidden()
    await page.getByRole('button', { name: 'Book now' }).click()
    await expect(close).toBeVisible()
  })
}

test('a visitor books an appointment', async ({ page }) => {
  await page.goto(pages.studio)
  const studio = widget(page)
  await studio.getByText('60 min').first().click()
  await studio.getByRole('button', { name: 'Continue' }).click()
  await studio.getByText('Anyone available').click()
  // Next month: today may be over already.
  await studio.getByRole('button', { name: 'Next month' }).click()
  await studio.getByRole('button', { name: /^15$/ }).click()
  await studio.getByRole('button', { name: /^\d\d:\d\d$/ }).first().click()

  await studio.getByLabel('First name').fill('Ann')
  await studio.getByLabel('Last name').fill('Tester')
  await studio.getByLabel('Email').fill('ann@example.test')
  await studio.getByPlaceholder('6 12345678').fill('612345678')
  await studio.getByRole('button', { name: 'Book appointment' }).click()
  await expect(studio.getByText('Your appointment is booked')).toBeVisible()
})

test('the plugin left no PHP errors', () => {
  const log = wp('eval', 'echo is_file( WP_CONTENT_DIR . "/debug.log" ) ? file_get_contents( WP_CONTENT_DIR . "/debug.log" ) : "";')
  expect(log.split('\n').filter((line) => line.includes('plugins/conciar/'))).toEqual([])
})
