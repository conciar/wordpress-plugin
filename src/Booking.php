<?php

namespace Conciar;

defined( 'ABSPATH' ) || exit;

/**
 * Conciar's booking windows and lead forms on the site's pages: the block "Conciar" and the shortcode
 * [conciar type="hotel|studio|restaurant|form" form="12" button="Book now" open="yes"].
 */
class Booking {

	const TYPES = array(
		'hotel'      => 'hotel-booking',
		'studio'     => 'studio-booking',
		'restaurant' => 'restaurant-reservation',
		'form'       => 'professional-lead-form',
	);

	public static function init() {
		add_action( 'init', array( self::class, 'register' ) );
		add_action( 'admin_post_conciar_page', array( self::class, 'create_page' ) );
	}

	/** Whether the merchant's packages have this type. */
	public static function available( $type ) {
		return 'form' === $type ? (bool) Account::get( 'lead_forms' ) : isset( self::TYPES[ $type ] ) && Account::has_package( $type );
	}

	/** The types this merchant can use, with their names. */
	public static function types() {
		$names = array(
			'hotel'      => __( 'Hotel booking', 'conciar' ),
			'studio'     => __( 'Appointments', 'conciar' ),
			'restaurant' => __( 'Table reservations', 'conciar' ),
			'form'       => __( 'Lead form', 'conciar' ),
		);

		return array_filter( $names, array( self::class, 'available' ), ARRAY_FILTER_USE_KEY );
	}

	public static function register() {
		wp_register_script( 'conciar-widget', CONCIAR_WIDGET_URL, array(), null, array( 'strategy' => 'defer', 'in_footer' => true ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters
		wp_add_inline_script(
			'conciar-widget',
			"document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('[data-conciar-open]');if(b&&window.ConciarApp){e.preventDefault();window.ConciarApp.openWidget(b.getAttribute('data-conciar-open'));}});",
			'before'
		);
		wp_register_style( 'conciar-widget', false, array(), CONCIAR_VERSION );
		// The form takes the height of its box and scrolls inside it; without one it would be 150px.
		wp_add_inline_style( 'conciar-widget', '.conciar-widget iframe{border:0;max-width:100%}.conciar-widget[data-widget-type="professional-lead-form"]{height:700px;max-height:90vh}' );
		add_shortcode( 'conciar', array( self::class, 'render' ) );

		wp_register_script( 'conciar-block', plugins_url( 'assets/block.js', CONCIAR_FILE ), array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ), CONCIAR_VERSION, true );
		register_block_type(
			'conciar/widget',
			array(
				'api_version'     => 3,
				'editor_script'   => 'conciar-block',
				'render_callback' => array( self::class, 'render' ),
				'attributes'      => array(
					'type'   => array( 'type' => 'string', 'default' => '' ),
					'form'   => array( 'type' => 'string', 'default' => '' ),
					'button' => array( 'type' => 'string', 'default' => '' ),
					'open'   => array( 'type' => 'boolean', 'default' => false ),
				),
			)
		);
		if ( is_admin() ) {
			$types = array();
			foreach ( self::types() as $value => $label ) {
				$types[] = compact( 'value', 'label' );
			}
			$forms = array();
			foreach ( (array) Account::get( 'lead_forms' ) as $form ) {
				$forms[] = array( 'value' => (string) $form['id'], 'label' => $form['name'] );
			}
			wp_add_inline_script( 'conciar-block', 'window.conciarBlock=' . wp_json_encode( compact( 'types', 'forms' ) ) . ';', 'before' );
		}
	}

	/** The shortcode and the block. */
	public static function render( $atts ) {
		$atts  = shortcode_atts( array( 'type' => '', 'form' => '', 'button' => '', 'open' => '' ), (array) $atts, 'conciar' );
		$types = array_keys( self::types() );
		$type  = $atts['type'] ? $atts['type'] : ( $types[0] ?? '' );
		$guid  = Account::get( 'organization' )['guid'] ?? '';

		if ( ! $guid || ! in_array( $type, $types, true ) ) {
			// Visitors see nothing; whoever can fix it sees why.
			return current_user_can( 'edit_posts' )
				? '<p><em>' . esc_html__( 'Conciar: nothing to show here. Check that your site is connected and that your package includes this.', 'conciar' ) . '</em></p>'
				: '';
		}

		wp_enqueue_script( 'conciar-widget' );
		wp_enqueue_style( 'conciar-widget' );

		$id   = wp_unique_id( 'conciar-' );
		$data = array(
			'widget-type' => self::TYPES[ $type ],
			'guid'        => $guid,
			'lang'        => self::language(),
		);
		if ( 'form' === $type ) {
			$data['lead-form-id'] = $atts['form'] ? $atts['form'] : Account::get( 'lead_forms' )[0]['id'];
		} elseif ( filter_var( $atts['open'], FILTER_VALIDATE_BOOLEAN ) ) {
			$data['open']        = 'true';
			$data['open-mobile'] = 'true';
		}

		$attributes = '';
		foreach ( $data as $name => $value ) {
			$attributes .= sprintf( ' data-%s="%s"', $name, esc_attr( $value ) );
		}

		$button = '';
		if ( 'form' !== $type ) {
			$button = sprintf(
				'<div class="wp-block-button"><button type="button" class="wp-block-button__link wp-element-button" data-conciar-open="%s">%s</button></div>',
				esc_attr( $id ),
				esc_html( $atts['button'] ? $atts['button'] : __( 'Book now', 'conciar' ) )
			);
		}

		return $button . sprintf( '<div id="%s" class="conciar-widget"%s></div>', esc_attr( $id ), $attributes );
	}

	/** The page's language, as the widget names it ("nl", "zh-TW"). */
	private static function language() {
		$locale = determine_locale();

		return 0 === strpos( $locale, 'zh_' ) ? str_replace( '_', '-', substr( $locale, 0, 5 ) ) : strtok( $locale, '_' );
	}

	/** "Create page" on the Conciar screen: a draft the merchant can look at before publishing. */
	public static function create_page() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'conciar' ), 403 );
		}
		check_admin_referer( 'conciar_page' );

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		if ( ! self::available( $type ) ) {
			Admin::back( __( 'Your Conciar package does not include this.', 'conciar' ) );
		}

		$titles = array(
			'hotel'      => __( 'Book your stay', 'conciar' ),
			'studio'     => __( 'Book an appointment', 'conciar' ),
			'restaurant' => __( 'Reserve a table', 'conciar' ),
			'form'       => __( 'Contact us', 'conciar' ),
		);
		$block = array( 'type' => $type ) + ( 'form' === $type ? array( 'form' => (string) absint( $_POST['form'] ?? 0 ) ) : array( 'open' => true ) );

		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => $titles[ $type ],
				'post_content' => wp_slash( '<!-- wp:conciar/widget ' . wp_json_encode( $block ) . ' /-->' ),
			),
			true
		);
		if ( is_wp_error( $page ) ) {
			Admin::back( $page->get_error_message() );
		}

		wp_safe_redirect( get_edit_post_link( $page, 'raw' ) );
		exit;
	}
}
