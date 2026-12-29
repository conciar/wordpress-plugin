<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/** The Conciar page in the admin menu. */
class Admin {

	const PAGE = 'conciar';

	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_init', array( self::class, 'privacy' ) );
		add_action( 'admin_post_conciar_settings', array( self::class, 'save' ) );
		add_action( 'admin_post_conciar_refresh', array( self::class, 'refresh' ) );
		add_action( 'admin_post_conciar_sync', array( self::class, 'sync' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( CONCIAR_FILE ),
			static fn ( $links ) => array_merge( array( '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'conciar' ) . '</a>' ), $links )
		);
	}

	public static function menu() {
		add_menu_page( 'Conciar', 'Conciar', 'manage_options', self::PAGE, array( self::class, 'page' ), 'dashicons-calendar-alt', 56 );
	}

	private static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/** Back to the Conciar page with a message, and stop. */
	public static function back( $message, $type = 'error' ) {
		set_transient( 'conciar_flash_' . get_current_user_id(), compact( 'message', 'type' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) || ! Account::connected() ) {
			return;
		}
		$text = array(
			'reconnect'    => __( 'Your site is no longer connected to Conciar. Connect it again to keep products, stock and orders up to date.', 'conciar' ),
			'subscription' => __( 'Your Conciar subscription is not active, so products, stock and orders are not kept up to date.', 'conciar' ),
		)[ get_option( Api::PROBLEM ) ] ?? null;
		if ( $text ) {
			printf( '<div class="notice notice-error"><p><strong>Conciar.</strong> %s <a href="%s">%s</a></p></div>', esc_html( $text ), esc_url( self::url() ), esc_html__( 'Open Conciar', 'conciar' ) );
		}
	}

	public static function privacy() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Conciar',
				'<p>' . esc_html__( 'Bookings and forms on this site are handled by Conciar (conciar.com): what you fill in there goes to Conciar, and the window is loaded from widget.conciar.com. When you order in our shop, your name, your order and any note you add are also stored in Conciar, which we use for our administration and stock. When you choose to pay through Conciar, your name and your order go there before you pay, and you pay on pay.conciar.com with the payment provider we use.', 'conciar' ) . '</p>'
			);
		}
	}

	private static function only_admins() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'conciar' ), 403 );
		}
	}

	// ---------------------------------------------------------------- actions

	public static function save() {
		self::only_admins();
		check_admin_referer( 'conciar_settings' );

		$old   = get_option( 'conciar_settings', array() );
		$owner = isset( $_POST['owner'] ) ? sanitize_key( wp_unslash( $_POST['owner'] ) ) : '';
		$new   = array(
			'owner'  => in_array( $owner, array( 'conciar', 'woocommerce' ), true ) ? $owner : '',
			'orders' => isset( $_POST['orders'] ) ? 'yes' : 'no',
		);
		if ( $new['owner'] ) {
			// Stock is only right when Conciar hears about every sale.
			$new['orders'] = 'yes';
		}

		if ( isset( $_POST['sales_channel'] ) ) {
			$channel = absint( $_POST['sales_channel'] );
			$account = Api::post( 'connection', array( 'sales_channel_id' => $channel ? $channel : null ) );
			if ( is_wp_error( $account ) ) {
				self::back( $account->get_error_message() );
			}
			update_option( Account::OPTION, $account );
		}

		update_option( 'conciar_settings', $new );
		if ( ( $old['owner'] ?? '' ) !== $new['owner'] ) {
			Plugin::unschedule();
			delete_option( 'conciar_stock_cursor' );
		}
		if ( $new['owner'] && class_exists( 'WooCommerce' ) ) {
			Woo\Catalogue::start();
		}
		self::back( __( 'Saved.', 'conciar' ), 'success' );
	}

	public static function refresh() {
		self::only_admins();
		check_admin_referer( 'conciar_refresh' );
		$account = Account::refresh();
		if ( is_wp_error( $account ) ) {
			self::back( $account->get_error_message() );
		}
		self::back( __( 'Up to date with your Conciar account.', 'conciar' ), 'success' );
	}

	public static function sync() {
		self::only_admins();
		check_admin_referer( 'conciar_sync' );
		if ( class_exists( 'WooCommerce' ) && Account::feature( 'catalogue' ) ) {
			Woo\Catalogue::start();
			as_enqueue_async_action( Woo\Stock::PULL, array(), 'conciar' );
		}
		self::back( __( 'Started. Products and stock are updated in the background.', 'conciar' ), 'success' );
	}

	// ---------------------------------------------------------------- the page

	private static function form( $action, $label, $class = 'button', $fields = '' ) {
		printf(
			'<form method="post" action="%s" style="display:inline-block;margin-right:8px"><input type="hidden" name="action" value="%s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $action )
		);
		wp_nonce_field( $action );
		echo wp_kses(
			$fields,
			array(
				'input'  => array( 'type' => true, 'name' => true, 'value' => true ),
				'select' => array( 'name' => true, 'aria-label' => true ),
				'option' => array( 'value' => true ),
			)
		);
		printf( '<button class="%s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	public static function page() {
		echo '<div class="wrap"><h1>Conciar</h1>';

		$key   = 'conciar_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( $flash ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
		}

		if ( ! Account::connected() ) {
			echo '<div class="card"><h2>' . esc_html__( 'Connect your Conciar account', 'conciar' ) . '</h2><p>' . esc_html__( 'You sign in on Conciar with the email and password you use for my.conciar.com, and choose your business. This site never sees your password.', 'conciar' ) . '</p>';
			self::form( 'conciar_connect', __( 'Connect to Conciar', 'conciar' ), 'button button-primary button-hero' );
			echo '</div></div>';
			return;
		}

		self::account();
		self::pages();
		self::shop();
		echo '</div>';
	}

	private static function account() {
		$names = array(
			'store'        => __( 'Store', 'conciar' ),
			'professional' => __( 'Professional', 'conciar' ),
			'studio'       => __( 'Studio', 'conciar' ),
			'hotel'        => __( 'Hotel', 'conciar' ),
			'restaurant'   => __( 'Restaurant', 'conciar' ),
			'rental'       => __( 'Rental', 'conciar' ),
		);
		$mine  = array_intersect_key( $names, array_flip( (array) Account::get( 'packages' ) ) );

		echo '<div class="card"><h2>' . esc_html( Account::get( 'organization' )['name'] ) . '</h2><p>';
		/* translators: %s: email address */
		printf( esc_html__( 'Connected by %s.', 'conciar' ), esc_html( Account::get( 'connected_by' ) ) );
		echo '<br>' . esc_html__( 'Packages:', 'conciar' ) . ' ' . esc_html( $mine ? implode( ', ', $mine ) : __( 'none', 'conciar' ) ) . '</p>';
		if ( 'reconnect' === get_option( Api::PROBLEM ) ) {
			self::form( 'conciar_connect', __( 'Connect again', 'conciar' ), 'button button-primary' );
		} else {
			self::form( 'conciar_refresh', __( 'Check for changes', 'conciar' ) );
		}
		self::form( 'conciar_disconnect', __( 'Disconnect', 'conciar' ), 'button button-link-delete' );
		echo '</div>';
	}

	private static function pages() {
		$types = Booking::types();
		if ( Account::has_package( 'professional' ) && ! isset( $types['form'] ) ) {
			echo '<div class="card"><h2>' . esc_html__( 'Lead form', 'conciar' ) . '</h2><p>' . esc_html__( 'Make a lead form in my.conciar.com first, then choose "Check for changes" above.', 'conciar' ) . '</p></div>';
		}
		if ( ! $types ) {
			return;
		}

		echo '<div class="card"><h2>' . esc_html__( 'Pages for your visitors', 'conciar' ) . '</h2><p>' . esc_html__( 'Makes a draft page that you can check and publish. You can also add the "Conciar" block to any page yourself.', 'conciar' ) . '</p><table class="widefat striped">';
		foreach ( $types as $type => $name ) {
			$fields = '<input type="hidden" name="type" value="' . esc_attr( $type ) . '">';
			if ( 'form' === $type ) {
				$fields .= '<select name="form" aria-label="' . esc_attr__( 'Form', 'conciar' ) . '">';
				foreach ( Account::get( 'lead_forms' ) as $form ) {
					$fields .= '<option value="' . esc_attr( $form['id'] ) . '">' . esc_html( $form['name'] ) . '</option>';
				}
				$fields .= '</select> ';
			}
			echo '<tr><td><strong>' . esc_html( $name ) . '</strong><br><code>[conciar type="' . esc_html( $type ) . '"]</code></td><td style="text-align:right">';
			self::form( 'conciar_page', __( 'Create page', 'conciar' ), 'button', $fields );
			echo '</td></tr>';
		}
		echo '</table></div>';
	}

	private static function shop() {
		if ( ! Account::feature( 'orders' ) ) {
			return;
		}
		echo '<div class="card"><h2>WooCommerce</h2>';
		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p>' . esc_html__( 'Install and activate WooCommerce to have its orders, and with the Store package its products and stock, in Conciar.', 'conciar' ) . '</p></div>';
			return;
		}

		$owner = Plugin::setting( 'owner' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="conciar_settings">';
		wp_nonce_field( 'conciar_settings' );

		if ( Account::feature( 'catalogue' ) ) {
			$obstacle = Woo\Catalogue::obstacle();
			if ( $obstacle ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( $obstacle ) . '</p></div>';
			}
			echo '<fieldset><legend><strong>' . esc_html__( 'Where do you manage your products?', 'conciar' ) . '</strong></legend>';
			$choices = array(
				'woocommerce' => array( __( 'In WooCommerce', 'conciar' ), __( 'Your products are copied to Conciar, so you can sell them at the till. The stock you have now in WooCommerce is taken over.', 'conciar' ) ),
				'conciar'     => array( __( 'In Conciar', 'conciar' ), __( 'Your products appear in WooCommerce. Names, prices and variations you change there are overwritten, and products you stop selling in Conciar become drafts.', 'conciar' ) ),
				''            => array( __( 'Not in sync', 'conciar' ), __( 'Products and stock are left alone.', 'conciar' ) ),
			);
			foreach ( $choices as $value => $text ) {
				printf(
					'<p><label><input type="radio" name="owner" value="%s"%s> %s</label><br><span class="description" style="margin-left:24px;display:block">%s</span></p>',
					esc_attr( $value ),
					checked( $owner, $value, false ),
					esc_html( $text[0] ),
					esc_html( $text[1] )
				);
			}
			echo '</fieldset><p class="description">' . esc_html__( 'Products are matched by SKU. In both cases Conciar keeps count of the stock, for the till and the shop together.', 'conciar' ) . '</p>';

			$channels = (array) Account::get( 'sales_channels' );
			if ( $channels ) {
				echo '<p><label for="conciar-channel"><strong>' . esc_html__( 'Sales channel', 'conciar' ) . '</strong></label><br><select id="conciar-channel" name="sales_channel"><option value="0">' . esc_html__( 'None: all products', 'conciar' ) . '</option>';
				foreach ( $channels as $channel ) {
					printf( '<option value="%d"%s>%s</option>', (int) $channel['id'], selected( Account::get( 'sales_channel_id' ), $channel['id'], false ), esc_html( $channel['name'] ) );
				}
				echo '</select><br><span class="description">' . esc_html__( 'With a channel, only its products and prices are used, new products are put on it, and orders are counted under it.', 'conciar' ) . '</span></p>';
			}
		}

		printf( '<p><label><input type="checkbox" name="orders" value="1"%s> %s</label></p>', checked( Plugin::setting( 'orders' ), 'yes', false ), esc_html__( 'Record paid orders in Conciar', 'conciar' ) );
		if ( Account::feature( 'catalogue' ) ) {
			echo '<p class="description">' . esc_html__( 'Always on while products are in sync: otherwise the stock would be wrong.', 'conciar' ) . '</p>';
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'conciar' ) . '</button></p></form>';

		echo '<h3>' . esc_html__( 'Online payments', 'conciar' ) . '</h3><p>';
		if ( Account::feature( 'payments' ) ) {
			printf(
				'%s <a href="%s">%s</a>',
				esc_html__( 'Customers can pay with the methods you have in Conciar, at your own Mollie or Buckaroo account.', 'conciar' ),
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=conciar' ) ),
				esc_html__( 'Payment settings', 'conciar' )
			);
		} else {
			esc_html_e( 'To let customers pay with iDEAL, card or another method, set up Mollie or Buckaroo in my.conciar.com under Settings, Payments. Then choose "Check for changes" above.', 'conciar' );
		}
		echo '</p>';

		if ( $owner && Account::feature( 'catalogue' ) ) {
			$run = get_option( Woo\Catalogue::RUN );
			if ( is_array( $run ) ) {
				echo '<p>';
				if ( $run['finished'] ) {
					/* translators: 1: number of products, 2: time ago */
					printf( esc_html__( 'Last time: %1$d products, %2$s ago.', 'conciar' ), (int) $run['products'], esc_html( human_time_diff( $run['finished'] ) ) );
				} else {
					/* translators: %d: number of products */
					printf( esc_html__( 'Busy: %d products done so far.', 'conciar' ), (int) $run['products'] );
				}
				echo '</p>';
			}
			self::form( 'conciar_sync', __( 'Sync now', 'conciar' ) );
		}
		echo '</div>';
	}
}
