![Conciar for WordPress and WooCommerce](.github/banner.jpg)

# Conciar for WordPress

Booking pages, lead forms and WooCommerce sync for [Conciar](https://conciar.com) merchants.

**[Download the newest version](https://github.com/conciar/wordpress-plugin/releases/latest/download/conciar.zip)**, then upload it in WordPress under Plugins → Add New Plugin → Upload Plugin. The [manual](https://docs.conciar.com/en/manage/wordpress) explains the rest.

Everything else about Conciar is on **[docs.conciar.com](https://docs.conciar.com)**: setting up your business, online booking, products, and the API.

## Code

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

## Branches

- `develop`: new work. Branch from it and open the pull request against it.
- `main`: what is released. It takes `develop`, or a `hotfix/...` branch made from `main` for something
  that can't wait. Merge a hotfix into `develop` as well.

Merge `develop` into `main` with a merge commit, not a squash: the next version number is worked out
from the separate commit messages.

## Tests and releases

    scripts/build.sh v0.0.0
    tests/smoke.sh latest latest

The second installs the zip in a fresh WordPress and needs PHP, wp-cli and an empty MySQL database
(`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`).

Every push to `main` that passes becomes the next version, with a tag and a release: `feat:` raises the
minor version, `feat!:` the major, anything else the patch. Add `[skip release]` to the commit message
to leave it for the next one. The version numbers in the files are filled in by `scripts/build.sh`.

`tests/e2e/run.sh` tries the plugin in a real browser (Playwright): connecting, the booking pages, the lead form, a WooCommerce order, and paying for one when the API has a payment provider in test mode. It needs Docker, Node, the widget's source and a Conciar API on your own computer, so it does not run in CI. Copy `tests/e2e/.env.example` to `tests/e2e/.env` first.

## WordPress.org

`.wordpress-org/` has the icon, banner and screenshots of the listing; `readme.txt` has its text. Add a
line to the changelog in `readme.txt` with each change a merchant notices.

Once the plugin is approved there, every release is published too (`scripts/wordpress-org.sh`). That
needs two repository secrets: `WORDPRESS_ORG_USERNAME` and `WORDPRESS_ORG_SVN_PASSWORD`. The second is
the separate SVN password from the WordPress.org profile, not the one to sign in with.

## License

GPL-2.0-or-later, see `LICENSE`.
