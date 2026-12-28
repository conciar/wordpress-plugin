# Conciar for WordPress

Booking pages, lead forms and WooCommerce sync for Conciar merchants. For users: `readme.txt`.

Needs the `wordpress/v1` API of api-conciar (`app/WordPress`, `routes/wordpress_api_v1.php`).

| File | What it does |
| --- | --- |
| `src/Account.php` | Connecting (OAuth 2, authorization code with PKCE) and what Conciar says about the account |
| `src/Api.php`, `src/Vault.php`, `src/Lock.php` | Calls, token renewal, encrypted tokens, one-at-a-time |
| `src/Booking.php`, `assets/block.js` | Block, shortcode, "Create page" |
| `src/Admin.php` | The Conciar page in the admin |
| `src/Woo/Catalogue.php` | Products, in the direction the merchant chose |
| `src/Woo/Orders.php`, `src/Woo/Outbox.php` | Orders to Conciar; the outbox keeps what Conciar doesn't have yet |
| `src/Woo/Stock.php` | Stock |

## Stock

Conciar counts. WooCommerce's stock is set to

    available in Conciar − taken by orders Conciar doesn't have yet + manual changes it doesn't have yet

Orders are sent as a whole each time they change, so sending one twice does no harm. At checkout the
plugin asks Conciar for the stock of the items in the cart; if Conciar can't be reached, the shop
carries on with what it knows.

## Development

In `wp-config.php`:

    define( 'CONCIAR_API_URL', 'http://localhost:8095' );
    define( 'CONCIAR_WIDGET_URL', 'http://localhost:8097/conciar-widget.iife.js' );

The API accepts `http://` sites only on localhost, `*.localhost` and `*.test`. Background work runs in
Action Scheduler (WooCommerce → Status → Scheduled actions, group `conciar`); problems are in the
WooCommerce logs, source `conciar`.
