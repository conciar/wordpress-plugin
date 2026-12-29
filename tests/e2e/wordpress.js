import { expect } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

/** Runs a wp-cli command on the test site. */
export const wp = (...args) =>
  execFileSync('docker', ['compose', 'exec', '-T', 'cli', 'wp', ...args], { cwd: import.meta.dirname, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim()

/** What the plugin leaves for the background (WordPress' own timer is off here). */
export const runBackgroundWork = () => {
  for (let i = 0; i < 3; i++) wp('action-scheduler', 'run', '--force')
}

export const stockOf = (sku) => Number(wp('eval', `echo wc_get_product( wc_get_product_id_by_sku( "${sku}" ) )->get_stock_quantity();`))

export const openConciar = async (page) => {
  await page.goto('/wp-admin/admin.php?page=conciar')
  if (page.url().includes('wp-login.php')) {
    await page.getByLabel('Username or Email Address').fill('admin')
    await page.getByLabel('Password', { exact: true }).fill('admin')
    await page.getByRole('button', { name: 'Log In' }).click()
  }
  await expect(page.getByRole('heading', { name: 'Conciar', level: 1 })).toBeVisible()
}

/** The merchant stays signed in on Conciar between tests, as in a normal browser. */
const session = join(import.meta.dirname, 'local/session.json')

/** Connects the site to one of the test account's businesses, as a merchant would. */
export const connect = async (page, business) => {
  if (existsSync(session)) await page.context().addCookies(JSON.parse(readFileSync(session, 'utf8')))
  await openConciar(page)
  const disconnect = page.getByRole('button', { name: 'Disconnect' })
  if (await disconnect.isVisible()) {
    await disconnect.click()
    await expect(page.getByRole('heading', { name: 'Connect your Conciar account' })).toBeVisible()
  }
  await page.getByRole('button', { name: 'Connect to Conciar' }).click()

  await expect(page.getByLabel('Email').or(page.getByRole('button', { name: 'Allow' }))).toBeVisible()
  if (await page.getByLabel('Email').isVisible()) {
    await page.getByLabel('Email').fill(process.env.CONCIAR_EMAIL)
    await page.getByLabel('Password').fill(process.env.CONCIAR_PASSWORD)
    await page.getByRole('button', { name: 'Sign in' }).click()
  }
  await page.getByLabel(business).check()
  await page.getByRole('button', { name: 'Allow' }).click()

  await expect(page).toHaveURL(new RegExp(`localhost:${process.env.SITE_PORT}/wp-admin`))
  await expect(page.getByRole('heading', { name: business })).toBeVisible()
  writeFileSync(session, JSON.stringify(await page.context().cookies(process.env.CONCIAR_API_URL)))
}

/** The customer at the block checkout. */
export const fillAddress = async (page) => {
  await page.getByLabel('Email address').fill('ann@example.test')
  await page.getByLabel('First name').fill('Ann')
  await page.getByLabel('Last name').fill('Tester')
  await page.getByLabel('Address', { exact: true }).fill('Dam 1')
  await page.getByLabel('Postal code').fill('1012 JS')
  await page.getByLabel('City').fill('Amsterdam')
  await page.getByLabel('City').blur()
  // WooCommerce refuses an order while it is still saving the address.
  await page.waitForTimeout(1500)
  await page.waitForLoadState('networkidle')
}
