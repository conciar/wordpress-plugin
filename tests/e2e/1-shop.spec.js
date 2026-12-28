import { test, expect } from '@playwright/test'
import { connect, openConciar, runBackgroundWork, stockOf, wp } from './wordpress.js'

test.describe.configure({ mode: 'serial' })

const sku = process.env.CONCIAR_SKU
let before
let order

test('products come from Conciar', async ({ page }) => {
  await connect(page, process.env.CONCIAR_SHOP)
  await page.getByRole('radio', { name: 'In Conciar' }).check()
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.locator('.notice-success')).toBeVisible()
  runBackgroundWork()
  await openConciar(page)
  await expect(page.getByText(/Last time: [1-9]\d* products/)).toBeVisible()

  before = stockOf(sku)
  expect(before).toBeGreaterThan(2)
})

test('a customer orders two', async ({ page }) => {
  await page.goto(`/?p=${wp('eval', `echo wc_get_product_id_by_sku( "${sku}" );`)}`)
  await page.getByLabel(/quantity/i).first().fill('2')
  await page.getByRole('button', { name: 'Add to cart', exact: true }).first().click()
  await expect(page.getByText(/added to your cart/).first()).toBeVisible()

  await page.goto('/checkout/')
  await page.getByLabel('Email address').fill('ann@example.test')
  await page.getByLabel('First name').fill('Ann')
  await page.getByLabel('Last name').fill('Tester')
  await page.getByLabel('Address', { exact: true }).fill('Dam 1')
  await page.getByLabel('Postal code').fill('1012 JS')
  await page.getByLabel('City').fill('Amsterdam')
  await page.getByRole('button', { name: 'Place order' }).click()
  await expect(page).toHaveURL(/order-received\/\d+/, { timeout: 30_000 })
  order = page.url().match(/order-received\/(\d+)/)[1]
})

test('the order and its stock reach Conciar', async ({ page }) => {
  // The plugin waits a few seconds, to send changes that belong together at once.
  await expect
    .poll(() => {
      runBackgroundWork()
      return wp('wc', 'order_note', 'list', order, '--user=admin', '--field=note')
    }, { timeout: 45_000 })
    .toMatch(/Recorded in Conciar as/)

  // Conciar's own count, read back from there.
  await openConciar(page)
  await page.getByRole('button', { name: 'Sync now' }).click()
  await expect(page.locator('.notice-success')).toBeVisible()
  runBackgroundWork()
  expect(stockOf(sku)).toBe(before - 2)
})

test('the site disconnects', async ({ page }) => {
  await openConciar(page)
  await page.getByRole('button', { name: 'Disconnect' }).click()
  await expect(page.getByRole('heading', { name: 'Connect your Conciar account' })).toBeVisible()
})
