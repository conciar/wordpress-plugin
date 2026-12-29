import { test, expect } from '@playwright/test'
import { connect, fillAddress, openConciar, runBackgroundWork, wp } from './wordpress.js'

// Paying through Conciar, at a provider in test mode. See CONCIAR_PAYMENTS in .env.example.
test.skip(!process.env.CONCIAR_PAYMENTS, 'CONCIAR_PAYMENTS is not set')
test.describe.configure({ mode: 'serial' })

let product

const order = (id, what) => wp('eval', `$o = wc_get_order( ${id} ); echo ${what};`)
const notes = (id) => wp('wc', 'order_note', 'list', id, '--user=admin', '--field=note')

/** Orders one and goes to Conciar's payment page. */
const checkout = async (page) => {
  await page.goto(`/?add-to-cart=${product}`)
  await page.goto('/checkout/')
  await page.getByRole('radio', { name: 'Pay online' }).check()
  await fillAddress(page)
  await expect(page.getByText('You choose how to pay on the next page.')).toBeVisible()
  await page.getByRole('button', { name: 'Place order' }).click()
  await expect(page.getByTestId('total')).toContainText('19.95', { timeout: 30_000 })
  await expect(page.getByText('Vase')).toBeVisible()
}

/** Chooses iDEAL and what the bank says. */
const pay = async (page, outcome) => {
  await page.getByRole('button', { name: /iDEAL/ }).click()
  await page.getByLabel(outcome, { exact: true }).check()
  await page.getByRole('button', { name: 'Continue' }).click()
}

const latest = () => wp('eval', 'echo wc_get_orders( array( "limit" => 1, "orderby" => "id", "order" => "DESC" ) )[0]->get_id();')

test('the merchant switches it on', async ({ page }) => {
  await connect(page, process.env.CONCIAR_SHOP)
  await page.getByRole('radio', { name: 'In Conciar' }).check()
  await page.getByRole('button', { name: 'Save' }).click()
  await expect(page.locator('.notice-success')).toBeVisible()
  runBackgroundWork()
  product = wp('eval', `echo wc_get_product_id_by_sku( "${process.env.CONCIAR_SKU}" );`)

  wp('eval', 'delete_option( "woocommerce_conciar_settings" );')
  await openConciar(page)
  await page.getByRole('link', { name: 'Payment settings' }).click()
  await page.getByLabel('Let customers pay through Conciar').check()
  await page.getByRole('button', { name: 'Save changes' }).click()
  await expect(page.getByText('Your settings have been saved.')).toBeVisible()
})

test('a customer pays and the order is paid', async ({ page }) => {
  await checkout(page)
  await pay(page, 'Paid')
  await page.getByTestId('back').click()
  await expect(page).toHaveURL(/order-received/)

  const id = latest()
  expect(order(id, '$o->get_status() . " " . ( $o->get_transaction_id() ? "yes" : "no" )')).toBe('processing yes')
  expect(notes(id)).toMatch(/Paid .*19[.,]95 through Conciar with iDEAL/)
  await page.reload()
  expect(notes(id).match(/through Conciar with/g)).toHaveLength(1)

  // The order goes to Conciar like any other.
  await expect.poll(() => (runBackgroundWork(), notes(id)), { timeout: 45_000 }).toMatch(/Recorded in Conciar as/)
})

test('the merchant refunds a part and then the rest', async () => {
  const id = latest()
  const refund = (amount) =>
    wp('eval', `$r = wc_create_refund( array( "order_id" => ${id}, "amount" => ${amount}, "reason" => "Broken", "refund_payment" => true ) ); echo is_wp_error( $r ) ? $r->get_error_message() : "ok";`)
  expect(refund(5)).toBe('ok')
  expect(refund(14.95)).toBe('ok')
  expect(order(id, '$o->get_status() . " " . $o->get_meta( "_conciar_refunded" )')).toBe('refunded 19.95')
})

test('a failed payment can be tried again', async ({ page }) => {
  await checkout(page)
  await pay(page, 'Failed')
  await page.getByTestId('back').click()
  await expect(page.getByText('Your order is not paid yet. You can try again here.')).toBeVisible()
  const id = latest()
  expect(order(id, '$o->get_status()')).toBe('pending')

  await page.getByRole('button', { name: /pay for order/i }).click()
  await pay(page, 'Paid')
  await page.getByTestId('back').click()
  await expect(page).toHaveURL(/order-received/)
  expect(latest()).toBe(id)
  expect(order(id, '$o->get_status()')).toBe('processing')
})

test('a customer who closes the window is found by the shop itself', async ({ page }) => {
  await checkout(page)
  await pay(page, 'Paid')
  const id = latest()
  expect(order(id, '$o->get_status()')).toBe('pending')

  // The look planned for two minutes later, now.
  const due = wp('eval', `
    foreach ( as_get_scheduled_actions( array( "hook" => "conciar_check_payment", "args" => array( ${id}, 0 ), "status" => "pending" ), "ids" ) as $action ) {
      ActionScheduler::runner()->process_action( $action );
    }
    echo wc_get_order( ${id} )->get_status();`)
  expect(due).toBe('processing')
})

test('the classic checkout has it too', async ({ page }) => {
  const id = wp('post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Classic', '--post_content=[woocommerce_checkout]', '--porcelain')
  const old = wp('option', 'get', 'woocommerce_checkout_page_id')
  wp('option', 'update', 'woocommerce_checkout_page_id', id)
  try {
    await page.goto(`/?add-to-cart=${product}`)
    await page.goto(`/?page_id=${id}`)
    await expect(page.getByText('Pay online')).toBeVisible()
  } finally {
    wp('option', 'update', 'woocommerce_checkout_page_id', old)
  }
})
