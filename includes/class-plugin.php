<?php
/**
 * FFL for WooCommerce Plugin
 *
 * @package AutomaticFFL
 */

namespace RefactoredGroup\AutomaticFFL;

use RefactoredGroup\AutomaticFFL\Views\Cart;
use RefactoredGroup\AutomaticFFL\Views\Checkout;
use RefactoredGroup\AutomaticFFL\Views\Thank_You;
use RefactoredGroup\AutomaticFFL\Helper\Config;
use RefactoredGroup\AutomaticFFL\Helper\Cart_Analyzer;
use RefactoredGroup\AutomaticFFL\Helper\Ammo_Destination_Edit;
use RefactoredGroup\AutomaticFFL\Helper\Saved_Cart;
use RefactoredGroup\AutomaticFFL\Admin\Settings;
use RefactoredGroup\AutomaticFFL\Admin\Product_FFL_Meta;
use RefactoredGroup\AutomaticFFL\Admin\Review_Notice;
use RefactoredGroup\AutomaticFFL\Admin\Order_Certificate_Upload;
use RefactoredGroup\AutomaticFFL\Api\Order_Attribution;
use RefactoredGroup\AutomaticFFL\Blocks\Blocks_Integration;
use RefactoredGroup\AutomaticFFL\Blocks\Store_Api_Extension;
use RefactoredGroup\AutomaticFFL\Helper\US_States;
use RefactoredGroup\AutomaticFFL\Helper\Shipping_Recipient;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin.
 *
 * @since 1.0.0
 */
class Plugin {

	/** Plugin ID */
	const PLUGIN_ID = 'automaticffl-for-wc';

	/**
	 * Shipping address field keys used for stash/restore operations.
	 *
	 * @var array
	 */
	const SHIPPING_FIELDS = array(
		'first_name',
		'last_name',
		'company',
		'address_1',
		'address_2',
		'city',
		'state',
		'postcode',
		'country',
		'phone',
	);

	const FFL_SELECTION_FIELDS = array(
		'ffl_dealer_id',
		'ffl_license_field',
		'ffl_expiration_date',
		'ffl_uuid',
		'ffl_company_name',
		'ffl_recipient_first_name',
		'ffl_recipient_last_name',
	);

	/**
	 * Session key for the selected FFL dealer shipping destination.
	 *
	 * @var string
	 */
	const SESSION_FFL_DESTINATION = '_affl_ffl_destination';

	/**
	 * Instance of Plugin
	 *
	 * @var Plugin
	 */
	protected static $instance;

	/**
	 * Admin settings instance
	 *
	 * @var \RefactoredGroup\AutomaticFFL\Admin\Settings
	 */
	public $admin_settings;

	/**
	 * Product FFL Meta handler instance
	 *
	 * @var \RefactoredGroup\AutomaticFFL\Admin\Product_FFL_Meta
	 */
	private $product_ffl_meta;

	/**
	 * Order certificate upload handler.
	 *
	 * Loaded on every request because its authenticated REST callback is invoked
	 * by the Automatic FFL backend, outside wp-admin.
	 *
	 * @var \RefactoredGroup\AutomaticFFL\Admin\Order_Certificate_Upload
	 */
	private $order_certificate_upload;

	/**
	 * Placed-order attribution reporter.
	 *
	 * @var \RefactoredGroup\AutomaticFFL\Api\Order_Attribution
	 */
	private $order_attribution;

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->add_hooks();
		$this->add_filters();
		$this->order_certificate_upload = new Order_Certificate_Upload();
		$this->order_attribution        = new Order_Attribution();
		// Note: Blocks integration is now registered early in AFFL_Loader to catch woocommerce_blocks_loaded

		if ( is_admin() ) {
			$this->admin_settings   = new \RefactoredGroup\AutomaticFFL\Admin\Settings();
			$this->product_ffl_meta = new Product_FFL_Meta();

			require_once plugin_dir_path( __FILE__ ) . 'admin/class-review-notice.php';
			Review_Notice::init();
		}
	}

	/**
	 * Get plugin ID
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_id() {
		return self::PLUGIN_ID;
	}

	/**
	 * Add hooks
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function add_hooks() {
		// Add frontend hooks.
		add_action( 'woocommerce_before_cart_table', array( Cart::class, 'show_restoration_notice' ), 5 );
		add_action( 'woocommerce_before_cart_table', array( Cart::class, 'verify_mixed_cart' ) );
		add_action( 'woocommerce_checkout_init', array( Checkout::class, 'verify_mixed_cart' ) );

		// Reactive ammo + regular notice for classic checkout (watches state fields).
		add_action( 'woocommerce_checkout_before_customer_details', array( Checkout::class, 'get_ammo_regular_notice' ) );

		// Render "Shipping Address" heading at the top of the classic
		// shipping form (replaces the hidden "Ship to a different address?"
		// heading) when an FFL is required.
		add_action( 'woocommerce_before_checkout_shipping_form', array( Checkout::class, 'render_shipping_address_heading' ) );

		// Render the ammo-only FFL UI (heading + state message + FFL container)
		// BEFORE the shipping fields so the heading sits above the fields it
		// labels. Firearms flow stays on the after hook below.
		add_action( 'woocommerce_before_checkout_shipping_form', array( Checkout::class, 'get_ffl_ammo_only' ), 20 );

		// Load map experience (firearms flow only — ammo-only handled above).
		add_action( 'woocommerce_after_checkout_shipping_form', array( Checkout::class, 'get_ffl' ) );
		add_action( 'woocommerce_after_order_notes', array( Checkout::class, 'get_ffl' ), 5 );
		add_action( 'woocommerce_checkout_create_order', array( Checkout::class, 'save_automaticffl_checkout_fields' ), 90, 2 );
		add_action( 'woocommerce_checkout_update_order_meta', array( Checkout::class, 'after_checkout_create_order' ), 20, 2 );
		add_action('wp_enqueue_scripts', array($this, 'automaticffl_enqueue'));

		// AJAX handler for cart state selection (ammo + regular mixed carts).
		add_action( 'wp_ajax_automaticffl_set_ammo_state', array( Cart::class, 'ajax_set_ammo_state' ) );
		add_action( 'wp_ajax_nopriv_automaticffl_set_ammo_state', array( Cart::class, 'ajax_set_ammo_state' ) );

		// Save for later AJAX handlers.
		add_action( 'wp_ajax_automaticffl_save_for_later', array( Cart::class, 'ajax_save_for_later' ) );
		add_action( 'wp_ajax_nopriv_automaticffl_save_for_later', array( Cart::class, 'ajax_save_for_later' ) );

		// Thank you page redirect for saved items (top of page).
		add_action( 'woocommerce_before_thankyou', array( Thank_You::class, 'maybe_show_redirect_notice' ) );

		// Cart restoration after checkout.
		// Use template_redirect instead of woocommerce_before_cart because the latter
		// doesn't fire when the cart is empty (which it will be after checkout).
		add_action( 'template_redirect', array( $this, 'maybe_restore_saved_items' ) );

		// Set restore flag on checkout complete (classic checkout).
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'set_restore_flag_on_checkout' ) );

		// Set restore flag on checkout complete (Blocks checkout).
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'set_restore_flag_on_checkout' ) );

		// Validate checkout for ammo + regular mixed carts in restricted states.
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_ammo_regular_checkout' ) );

		// Keep current dealer shipping in normalized checkout data before a
		// gateway snapshots it, then validate that complete normalized payload.
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'normalize_classic_ffl_checkout_data' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_ffl_checkout_data' ), 999, 2 );

		// Restore persistent shipping before a fresh eligible ammo checkout so neither
		// Classic nor Blocks can start from a stale dealer destination in the session.
		// Then stash it before Blocks checkout can overwrite user meta.
		add_action( 'template_redirect', array( $this, 'restore_saved_shipping_for_ammo_checkout' ), 5 );
		add_action( 'template_redirect', array( $this, 'stash_shipping_before_checkout' ) );

		// Restore customer shipping address after FFL order.
		// Classic: session-only pollution — reload correct address from user meta.
		// Blocks: session AND user meta pollution — restore from stash to both.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'restore_shipping_after_ffl_classic' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'restore_shipping_after_ffl_blocks' ), 20 );

		// Final order address normalization for classic FFL checkouts.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'normalize_ffl_order_addresses_after_classic_checkout' ), 30, 3 );

		// Hide "ship to different address" when FFL dealer handles shipping.
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_hide_ship_to_different_address' ), 20 );

		// Capture dealer destination before WooCommerce recalculates checkout shipping.
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_ffl_destination_for_shipping_rates' ), 20 );

		// Clear session state when cart is emptied.
		add_action( 'woocommerce_cart_emptied', function() {
			if ( WC()->session ) {
				WC()->session->set( 'automaticffl_ammo_state', '' );
				$this->clear_ffl_destination_session();
			}
		});

		// Override shipping fields for FFL orders. WooCommerce copies billing to
		// shipping in $data when it doesn't see ship_to_different_address, so
		// read directly from $_POST to get the actual dealer values set by JS.
		//
		// Gated on a non-empty ffl_license_field — that's the signal a dealer
		// was actually picked. Without this guard, ammo-only carts shipping to
		// an unrestricted state (no FFL needed) would still hit this handler,
		// $_POST['ffl_*'] would be empty, and set_shipping_*('') would blank
		// the customer's real address that WooCommerce just populated from
		// $data. has_ffl_products() returns true for any cart with ammo, so
		// gating on cart shape alone is not sufficient.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'override_classic_ffl_shipping_address' ), 99, 2 );
	}

	/**
	 * Add filters
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function add_filters() {
		// add a 'Configure' link to the plugin action links.
		add_filter( 'plugin_action_links_' . plugin_basename( $this->get_plugin_file() ), array( $this, 'plugin_action_links' ) );

		// Clear shipping address fields in the form.
		add_filter( 'woocommerce_checkout_get_value', array( $this, 'clear_shipping_address_fields' ), 10, 2 );

		// Do not save shipping address.
		add_filter( 'woocommerce_checkout_update_customer_data', array( $this, 'maybe_update_customer_data' ), 10, 2 );
		add_filter( 'woocommerce_checkout_fields', array(Checkout::class, 'automaticffl_custom_fields') );

		// Use the selected FFL dealer destination for shipping rates.
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'use_ffl_dealer_destination_for_shipping_packages' ), 20 );

		// Add spacing between paragraphs in order notes.
		add_action( 'admin_head', function() {
			echo '<style>
				.note_content p { margin-bottom: 10px !important; }
			</style>';
		});
	}

	/**
	 * Preserve a current Classic dealer selection in WooCommerce's normalized data.
	 *
	 * WooCommerce copies billing into shipping when the different-address toggle is
	 * absent or the store is billing-only. Read the submitted dealer fields once at
	 * this authenticated collection boundary so gateways snapshot the dealer rather
	 * than the customer's billing address.
	 *
	 * @since 1.0.35
	 *
	 * @param array $data Normalized WooCommerce checkout data.
	 * @return array
	 */
	public function normalize_classic_ffl_checkout_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$has_current_selection = false;

		foreach ( self::FFL_SELECTION_FIELDS as $field ) {
			// An explicit blank clears any previous selection, including company.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
			$source = array_key_exists( $field, $_POST ) ? $_POST : $data;
			if ( ! isset( $source[ $field ] ) || ! is_scalar( $source[ $field ] ) ) {
				unset( $data[ $field ] );
				continue;
			}
			$value = self::get_supplied_checkout_field_value( $source, $field );
			$data[ $field ] = $value;
			if ( '' !== $value ) {
				$has_current_selection = true;
			}
		}

		if ( ! $has_current_selection ) {
			return $data;
		}

		foreach ( self::SHIPPING_FIELDS as $field ) {
			$key          = 'shipping_' . $field;
			$data[ $key ] = self::get_posted_checkout_field_value( $key );
		}

		if ( '' === $data['shipping_first_name'] ) {
			$data['shipping_first_name'] = self::get_checkout_field_value( $data, 'billing_first_name' );
		}
		if ( '' === $data['shipping_last_name'] ) {
			$data['shipping_last_name'] = self::get_checkout_field_value( $data, 'billing_last_name' );
		}
		$recipient = Shipping_Recipient::from_selection( $data );
		if ( $recipient ) {
			$data['shipping_first_name'] = $recipient['first_name'];
			$data['shipping_last_name']  = $recipient['last_name'];
			$data['shipping_company']    = $recipient['company'];
		} elseif ( ! empty( $data['ffl_company_name'] ) ) {
			$data['shipping_company'] = $data['ffl_company_name'];
		}

		$destination = US_States::to_woocommerce_destination(
			$data['shipping_country'],
			$data['shipping_state']
		);
		$data['shipping_country'] = $destination['country'];
		$data['shipping_state']   = $destination['state'];

		return $data;
	}

	/**
	 * Validate one complete current dealer in normalized Classic checkout data.
	 *
	 * @since 1.0.35
	 *
	 * @param array     $data   Normalized checkout data.
	 * @param \WP_Error $errors WooCommerce validation errors.
	 * @return void
	 */
	public function validate_classic_ffl_checkout_data( $data, $errors ) {
		if ( ! is_array( $data ) || ! is_object( $errors ) || ! is_callable( array( $errors, 'add' ) ) ) {
			return;
		}

		$analyzer = new Cart_Analyzer();
		if ( $analyzer->has_api_error() ) {
			return;
		}

		if ( $analyzer->is_firearms_regular_mixed() ) {
			$errors->add(
				'ffl_regular_mixed',
				__( 'Firearms must be shipped to an FFL dealer and cannot be combined with regular products.', 'automaticffl-for-wc' )
			);
			return;
		}

		$current_selection_started = false;
		foreach ( self::FFL_SELECTION_FIELDS as $field ) {
			if ( '' !== self::get_supplied_checkout_field_value( $data, $field ) ) {
				$current_selection_started = true;
				break;
			}
		}

		$requires_dealer = $analyzer->has_firearms() || $current_selection_started;
		if ( ! $requires_dealer && $analyzer->is_ammo_only() ) {
			$destination = US_States::resolve_destination(
				self::get_supplied_checkout_field_value( $data, 'shipping_country' ),
				self::get_supplied_checkout_field_value( $data, 'shipping_state' )
			);
			$requires_dealer = $analyzer->requires_ffl_for_state( $destination );
		}

		if ( ! $requires_dealer ) {
			return;
		}

		$dealer_id = self::get_supplied_checkout_field_value( $data, 'ffl_dealer_id' );
		$required  = array(
			'ffl_license_field',
			'shipping_address_1',
			'shipping_city',
			'shipping_postcode',
			'shipping_country',
		);
		$recipient = Shipping_Recipient::from_selection( $data );
		$complete  = 0 < absint( $dealer_id ) && null !== $recipient;

		foreach ( $required as $field ) {
			if ( '' === self::get_supplied_checkout_field_value( $data, $field ) ) {
				$complete = false;
			}
		}

		$first_name = self::get_supplied_checkout_field_value( $data, 'shipping_first_name' );
		$last_name  = self::get_supplied_checkout_field_value( $data, 'shipping_last_name' );
		if ( '' === $first_name ) {
			$first_name = self::get_supplied_checkout_field_value( $data, 'billing_first_name' );
		}
		if ( '' === $last_name ) {
			$last_name = self::get_supplied_checkout_field_value( $data, 'billing_last_name' );
		}
		if ( ! $recipient && ( '' === $first_name || '' === $last_name ) ) {
			$complete = false;
		}

		$country = self::get_supplied_checkout_field_value( $data, 'shipping_country' );
		if ( WC()->countries && is_callable( array( WC()->countries, 'get_address_fields' ) ) ) {
			$address_fields = WC()->countries->get_address_fields( $country, 'shipping_' );
			if ( ! empty( $address_fields['shipping_state']['required'] ) && '' === self::get_supplied_checkout_field_value( $data, 'shipping_state' ) ) {
				$complete = false;
			}
		}

		if ( $complete && $recipient && '' === $recipient['company'] ) {
			// The dealer is already the addressee. Keep billing validation intact.
			$errors->remove( 'shipping_company_required' );
		}

		if ( ! $complete ) {
			// WooCommerce validates the hidden dealer shipping fields before this
			// conditional validator runs. When a dealer is required, replace those
			// implementation-detail errors (and any other errors from this attempt)
			// with one actionable next step. A later submission with a complete
			// dealer will expose any remaining ordinary checkout errors normally.
			foreach ( $errors->get_error_codes() as $error_code ) {
				$errors->remove( $error_code );
			}
			$errors->add(
				'ffl_dealer_required',
				__( 'Please select a complete FFL dealer for this order.', 'automaticffl-for-wc' ),
				array( 'id' => 'ffl_dealer_required' )
			);
		}
	}

	/**
	 * Capture the selected FFL dealer destination before checkout shipping recalculates.
	 *
	 * WooCommerce's billing-only destination setting copies billing into shipping
	 * during checkout AJAX. FFL orders are the exception: rates should use the
	 * selected dealer destination once a dealer is picked.
	 *
	 * @since 1.0.22
	 *
	 * @param string $post_data Serialized checkout form data.
	 * @return void
	 */
	public function capture_ffl_destination_for_shipping_rates( $post_data ) {
		if ( ! WC()->session ) {
			return;
		}

		$posted_data = array();
		if ( is_string( $post_data ) && '' !== $post_data ) {
			parse_str( $post_data, $posted_data );
		}

		if ( empty( $posted_data['ffl_license_field'] ) ) {
			$this->clear_ffl_destination_session();
			return;
		}

		$destination = self::get_ffl_destination_from_checkout_data( $posted_data );
		if ( ! self::is_valid_ffl_destination( $destination ) ) {
			$this->clear_ffl_destination_session();
			return;
		}

		WC()->session->set( self::SESSION_FFL_DESTINATION, $destination );
	}

	/**
	 * Use the selected FFL dealer address for shipping package calculations.
	 *
	 * @since 1.0.22
	 *
	 * @param array $packages Shipping packages.
	 * @return array
	 */
	public function use_ffl_dealer_destination_for_shipping_packages( $packages ) {
		if ( ! WC()->session || ! is_array( $packages ) ) {
			return $packages;
		}

		$analyzer = new Cart_Analyzer();
		if ( ! $analyzer->has_ffl_products() || $analyzer->is_mixed_ffl_regular() ) {
			$this->clear_ffl_destination_session();
			return $packages;
		}

		$destination = WC()->session->get( self::SESSION_FFL_DESTINATION );
		if ( ! self::is_valid_ffl_destination( $destination ) ) {
			return $packages;
		}

		foreach ( $packages as $index => $package ) {
			if ( ! is_array( $package ) ) {
				continue;
			}

			$packages[ $index ]['destination'] = array_merge(
				isset( $package['destination'] ) && is_array( $package['destination'] )
					? $package['destination']
					: array(),
				$destination
			);
		}

		return $packages;
	}

	/**
	 * Override classic checkout shipping fields before the order is initially saved.
	 *
	 * @since 1.0.22
	 *
	 * @param \WC_Order $order Order object.
	 * @param array     $data  Posted checkout data.
	 * @return void
	 */
	public function override_classic_ffl_shipping_address( $order, $data ) {
		$data = is_array( $data ) ? $data : array();
		if ( empty( $data['ffl_license_field'] ) ) {
			return;
		}

		self::set_order_shipping_from_ffl_checkout_data( $order, $data );
	}

	/**
	 * Normalize billing and shipping on completed classic checkout order creation.
	 *
	 * This runs after WooCommerce and checkout builders have created the order.
	 * It keeps customer billing as billing and selected dealer address as shipping
	 * for FFL orders, even when WooCommerce's global shipping destination is
	 * billing-only.
	 *
	 * @since 1.0.22
	 *
	 * @param int       $order_id    Order ID.
	 * @param array     $posted_data Posted checkout data.
	 * @param \WC_Order $order       Order object.
	 * @return void
	 */
	public function normalize_ffl_order_addresses_after_classic_checkout( $order_id, $posted_data = array(), $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( empty( $order->get_meta( '_ffl_license_field' ) ) ) {
			return;
		}

		$posted_data = is_array( $posted_data ) ? $posted_data : array();
		if ( '' === self::get_supplied_checkout_field_value( $posted_data, 'ffl_license_field' ) ) {
			return;
		}

		self::set_order_billing_from_checkout_data( $order, $posted_data );

		self::set_order_shipping_from_ffl_checkout_data( $order, $posted_data );

		$order->save();
		$this->clear_ffl_destination_session();
	}

	/**
	 * Validate checkout for ammo + regular mixed carts in restricted states.
	 *
	 * Prevents checkout when the cart contains both ammunition and regular products
	 * and the shipping state requires FFL for ammunition.
	 *
	 * @since 1.0.14
	 *
	 * @return void
	 */
	public function validate_ammo_regular_checkout() {
		$analyzer = new Cart_Analyzer();

		// Only validate ammo + regular mixed carts.
		if ( ! $analyzer->is_ammo_regular_mixed() ) {
			return;
		}

		$restricted_states = $analyzer->get_ammo_restricted_states();

		// Determine the actual shipping state from the checkout form.
		// When "ship to different address" is unchecked, WooCommerce uses billing address.
		// Always check POST data first — the session state from the cart page may be stale
		// if the user changed their address on the checkout form.
		$ship_to_different = ! empty( $_POST['ship_to_different_address'] );

		if ( $ship_to_different && ( ! empty( $_POST['shipping_country'] ) || ! empty( $_POST['shipping_state'] ) ) ) {
			$shipping_country = ! empty( $_POST['shipping_country'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_country'] ) ) : 'US';
			$shipping_state   = ! empty( $_POST['shipping_state'] ) ? sanitize_text_field( wp_unslash( $_POST['shipping_state'] ) ) : '';
		} elseif ( ! empty( $_POST['billing_country'] ) || ! empty( $_POST['billing_state'] ) ) {
			$shipping_country = ! empty( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : 'US';
			$shipping_state   = ! empty( $_POST['billing_state'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_state'] ) ) : '';
		} else {
			// Fallback to session state (e.g., if POST data is missing).
			$shipping_country = '';
			$shipping_state   = WC()->session ? WC()->session->get( 'automaticffl_ammo_state', '' ) : '';
		}

		$shipping_destination = $shipping_country
			? US_States::resolve_destination( $shipping_country, $shipping_state )
			: $shipping_state;

		// If state is restricted, block checkout.
		if ( ! empty( $shipping_destination ) && in_array( $shipping_destination, $restricted_states, true ) ) {
			$state_name = US_States::get_name( $shipping_destination );

			wc_add_notice(
				sprintf(
					/* translators: %s: state name */
					__( 'Ammunition and regular products in your cart require separate orders for shipping to %s. Please modify your cart.', 'automaticffl-for-wc' ),
					$state_name
				),
				'error'
			);
		}
	}

	/**
	 * Validate firearm cart separation, FFL license, and names at classic checkout.
	 *
	 * @since 1.0.18
	 *
	 * @return void
	 */
	public function validate_ffl_checkout() {
		$analyzer = new Cart_Analyzer();

		// AJAX checkout must reject mixed firearm orders with a WooCommerce
		// error instead of relying on the checkout-page redirect.
		if ( $analyzer->is_firearms_regular_mixed() ) {
			wc_add_notice(
				__( 'Firearms must be shipped to an FFL dealer and cannot be combined with regular products.', 'automaticffl-for-wc' ),
				'error'
			);
			return;
		}

		if ( ! $analyzer->has_ffl_products() || $analyzer->is_mixed_ffl_regular() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by WC_Checkout::process_checkout() before this action fires.

		// Validate FFL dealer selection for firearms.
		if ( $analyzer->has_firearms() && empty( $_POST['ffl_license_field'] ) ) {
			wc_add_notice( __( 'Please select an FFL dealer for your firearm order.', 'automaticffl-for-wc' ), 'error' );
		}

		// Validate shipping name fields, falling back to billing names.
		// On firearms checkout the WC "Ship to a different address?" toggle
		// is hidden by maybe_hide_ship_to_different_address() and the
		// shipping_*_name fields aren't always visibly labeled — a guest who
		// types their name in billing and then picks a dealer would
		// otherwise hit a blocking error with no visible field to correct.
		// ffl-map-js.php also copies billing → shipping on dealer pick;
		// this is the server-side belt-and-suspenders.
		$shipping_first = ! empty( $_POST['shipping_first_name'] )
			? $_POST['shipping_first_name']
			: ( $_POST['billing_first_name'] ?? '' );
		$shipping_last = ! empty( $_POST['shipping_last_name'] )
			? $_POST['shipping_last_name']
			: ( $_POST['billing_last_name'] ?? '' );

		if ( empty( $shipping_first ) ) {
			wc_add_notice( __( 'Shipping first name is required.', 'automaticffl-for-wc' ), 'error' );
		}
		if ( empty( $shipping_last ) ) {
			wc_add_notice( __( 'Shipping last name is required.', 'automaticffl-for-wc' ), 'error' );
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Maybe restore saved items to cart.
	 *
	 * Called on template_redirect hook. Checks for the token in the URL
	 * parameter and restores the saved items.
	 *
	 * @since 1.0.14
	 *
	 * @return void
	 */
	public function maybe_restore_saved_items() {
		// Only check URL parameter - this is the reliable trigger from thank you page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['affl_token'] )
			? sanitize_text_field( wp_unslash( $_GET['affl_token'] ) )
			: '';

		if ( empty( $token ) ) {
			return;
		}

		// Ensure WooCommerce is available.
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		// Ensure cart is loaded.
		if ( is_null( WC()->cart ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		if ( ! WC()->cart ) {
			return;
		}

		// Get items directly by token.
		$saved_data = Saved_Cart::get_saved_items_by_token( $token );
		if ( ! $saved_data || empty( $saved_data['items'] ) ) {
			return;
		}

		// Restore items using the saved data.
		$result = Saved_Cart::restore_items( $saved_data );

		// Clean up transient after restoration.
		Saved_Cart::clear_saved_items_by_token( $token );

		// Store notice for display via woocommerce_before_cart_table hook.
		$notice_data = array(
			'success' => $result['success'],
			'message' => $result['message'],
			'failed'  => $result['failed'] ?? array(),
		);
		set_transient( 'affl_restoration_notice_' . WC()->session->get_customer_id(), $notice_data, 60 );

		// Redirect to cart without the token to prevent duplicate restoration
		// and ensure the cart page renders with the restored items.
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/**
	 * Save token to order meta when checkout is completed.
	 *
	 * Called on woocommerce_checkout_order_processed (classic) and
	 * woocommerce_store_api_checkout_order_processed (Blocks).
	 *
	 * The token stored in order meta allows reliable retrieval on the thank you page.
	 *
	 * @since 1.0.14
	 *
	 * @param int|\WC_Order $order_or_id Order ID or order object.
	 * @return void
	 */
	public function set_restore_flag_on_checkout( $order_or_id ) {
		$order_id = $order_or_id instanceof \WC_Order
			? $order_or_id->get_id()
			: intval( $order_or_id );

		// Copy token from session to order meta for reliable retrieval.
		Saved_Cart::save_token_to_order( $order_id );
	}

	/**
	 * Restore persistent account shipping to the checkout customer session.
	 *
	 * WooCommerce loads a signed-in customer's persistent data and then overlays
	 * its checkout-session snapshot. Dealer selection can leave that snapshot
	 * containing the dealer address. Correct the session-backed customer during
	 * the full checkout page request so the initial Store API response or Classic
	 * checkout fields start from the persistent My Account shipping address.
	 * Saving WC()->customer writes only to the WooCommerce session data store.
	 *
	 * @since 1.0.34
	 *
	 * @return void
	 */
	public function restore_saved_shipping_for_ammo_checkout() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		if ( ! WC()->session || ! WC()->customer ) {
			return;
		}

		$analyzer = new Cart_Analyzer();
		if ( ! Ammo_Destination_Edit::is_eligible( $analyzer ) ) {
			return;
		}

		$address = self::get_shipping_from_user_meta( get_current_user_id() );
		self::set_customer_shipping( WC()->customer, $address );
		WC()->customer->save();
		$this->clear_ffl_destination_session();
	}

	/**
	 * Stash customer's shipping address on checkout page load.
	 *
	 * Needed for blocks checkout where sync_customer_data_with_order() writes
	 * the FFL dealer address to user meta. The stash captures the real address
	 * from user meta before any checkout interactions can overwrite it.
	 *
	 * Classic checkout doesn't need this (user meta is protected by
	 * maybe_update_customer_data), but stashing is harmless and the stash is
	 * always cleaned up after order completion.
	 *
	 * @since 1.0.14
	 *
	 * @return void
	 */
	public function stash_shipping_before_checkout() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		// Skip the order-received (thank you) page.
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		if ( ! WC()->session ) {
			return;
		}

		$user_id = get_current_user_id();

		// Read directly from user meta — not WC()->customer which uses the
		// session data store and may already have stale dealer address data.
		$stash = self::get_shipping_from_user_meta( $user_id );

		WC()->session->set( '_affl_original_shipping', $stash );
	}

	/**
	 * Restore customer shipping address after FFL order — classic checkout.
	 *
	 * Classic checkout only pollutes the session (via update_order_review AJAX).
	 * User meta is intact because maybe_update_customer_data() blocks
	 * process_customer() from saving. So we just reload from user meta into
	 * the session-backed WC_Customer.
	 *
	 * @since 1.0.14
	 *
	 * @param int $order_id The order ID.
	 * @return void
	 */
	public function restore_shipping_after_ffl_classic( $order_id ) {
		// Always clean up the stash.
		if ( WC()->session ) {
			WC()->session->set( '_affl_original_shipping', null );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Only restore for FFL orders.
		if ( empty( $order->get_meta( '_ffl_license_field' ) ) ) {
			return;
		}

		$customer = WC()->customer;
		if ( ! $customer ) {
			return;
		}

		$user_id = get_current_user_id();

		// User meta is intact — reload the real address into the session.
		// For guests, this returns empty strings which clears the dealer address.
		$address = self::get_shipping_from_user_meta( $user_id );
		self::set_customer_shipping( $customer, $address );

		// WC()->customer uses the session data store, so save() writes to session only.
		$customer->save();
	}

	/**
	 * Restore customer shipping address after FFL order — blocks checkout.
	 *
	 * Blocks checkout pollutes BOTH session and user meta. The session is
	 * polluted by the cart/update-customer Store API endpoint. User meta is
	 * polluted by sync_customer_data_with_order() which creates a non-session
	 * WC_Customer from the order and saves to wp_usermeta.
	 *
	 * Restores from the stash (captured on page load before interactions)
	 * to both session and user meta.
	 *
	 * @since 1.0.14
	 *
	 * @param \WC_Order $order The order object.
	 * @return void
	 */
	public function restore_shipping_after_ffl_blocks( $order ) {
		// Retrieve and clear the stash.
		$stash = null;
		if ( WC()->session ) {
			$stash = WC()->session->get( '_affl_original_shipping' );
			WC()->session->set( '_affl_original_shipping', null );
		}

		if ( ! $order ) {
			return;
		}

		// Only restore for FFL orders.
		if ( empty( $order->get_meta( '_ffl_license_field' ) ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$address = is_array( $stash ) ? $stash : self::get_empty_shipping();

		// 1. Restore session — set props on WC()->customer (session data store).
		$customer = WC()->customer;
		if ( $customer ) {
			self::set_customer_shipping( $customer, $address );
			$customer->save();
		}

		// 2. Restore user meta — WC()->customer->save() only writes to session
		//    (session data store), so we must update user meta directly to undo
		//    the write from sync_customer_data_with_order().
		if ( $user_id ) {
			self::update_user_meta_shipping( $user_id, $address );
		}
	}

	/**
	 * Get shipping address from user meta, or empty strings for guests.
	 *
	 * @since 1.0.14
	 *
	 * @param int $user_id The user ID (0 for guests).
	 * @return array Associative array of shipping field values.
	 */
	private static function get_shipping_from_user_meta( $user_id ) {
		$address = array();
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$address[ $field ] = $user_id
				? get_user_meta( $user_id, 'shipping_' . $field, true )
				: '';
		}
		return $address;
	}

	/**
	 * Get an empty shipping address array.
	 *
	 * @since 1.0.14
	 *
	 * @return array Associative array with empty string values.
	 */
	private static function get_empty_shipping() {
		return array_fill_keys( self::SHIPPING_FIELDS, '' );
	}

	/**
	 * Set shipping address properties on a WC_Customer instance.
	 *
	 * @since 1.0.14
	 *
	 * @param \WC_Customer $customer The customer object.
	 * @param array        $address  Associative array of shipping field values.
	 * @return void
	 */
	private static function set_customer_shipping( $customer, array $address ) {
		foreach ( self::SHIPPING_FIELDS as $field ) {
			$setter = 'set_shipping_' . $field;
			$customer->$setter( $address[ $field ] ?? '' );
		}
	}

	/**
	 * Update shipping address in user meta.
	 *
	 * @since 1.0.14
	 *
	 * @param int   $user_id The user ID.
	 * @param array $address Associative array of shipping field values.
	 * @return void
	 */
	private static function update_user_meta_shipping( $user_id, array $address ) {
		foreach ( self::SHIPPING_FIELDS as $field ) {
			update_user_meta( $user_id, 'shipping_' . $field, $address[ $field ] ?? '' );
		}
	}

	/**
	 * Clear the selected FFL dealer destination from the WooCommerce session.
	 *
	 * @since 1.0.22
	 *
	 * @return void
	 */
	private function clear_ffl_destination_session() {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_FFL_DESTINATION, null );
		}
	}

	/**
	 * Set order billing fields from WooCommerce checkout data.
	 *
	 * @since 1.0.22
	 *
	 * @param \WC_Order $order Order object.
	 * @param array     $data  Posted checkout data.
	 * @return void
	 */
	private static function set_order_billing_from_checkout_data( $order, array $data ) {
		$fields = array(
			'first_name',
			'last_name',
			'company',
			'country',
			'address_1',
			'address_2',
			'city',
			'state',
			'postcode',
			'phone',
			'email',
		);

		foreach ( $fields as $field ) {
			$key = 'billing_' . $field;
			if ( ! self::checkout_data_has_field( $data, $key ) ) {
				continue;
			}

			$value  = self::get_supplied_checkout_field_value( $data, $key );
			$setter = 'set_billing_' . $field;
			if ( is_callable( array( $order, $setter ) ) ) {
				$order->$setter( 'email' === $field ? sanitize_email( $value ) : $value );
			}
		}
	}

	/**
	 * Set order shipping fields from the selected FFL dealer hidden checkout fields.
	 *
	 * @since 1.0.22
	 *
	 * @param \WC_Order $order Order object.
	 * @param array     $data  Posted checkout data.
	 * @return void
	 */
	private static function set_order_shipping_from_ffl_checkout_data( $order, array $data ) {
		$shipping_first_name = self::get_supplied_checkout_field_value( $data, 'shipping_first_name' );
		if ( '' === $shipping_first_name ) {
			$shipping_first_name = self::get_supplied_checkout_field_value( $data, 'billing_first_name' );
		}

		$shipping_last_name = self::get_supplied_checkout_field_value( $data, 'shipping_last_name' );
		if ( '' === $shipping_last_name ) {
			$shipping_last_name = self::get_supplied_checkout_field_value( $data, 'billing_last_name' );
		}

		$shipping_company = self::get_supplied_checkout_field_value( $data, 'ffl_company_name' );
		if ( '' === $shipping_company ) {
			$shipping_company = self::get_supplied_checkout_field_value( $data, 'shipping_company' );
		}

		$destination = US_States::to_woocommerce_destination(
			self::get_supplied_checkout_field_value( $data, 'shipping_country' ),
			self::get_supplied_checkout_field_value( $data, 'shipping_state' )
		);

		$shipping_values = array(
			'first_name' => $shipping_first_name,
			'last_name'  => $shipping_last_name,
			'company'    => $shipping_company,
			'country'    => $destination['country'],
			'address_1'  => self::get_supplied_checkout_field_value( $data, 'shipping_address_1' ),
			'address_2'  => self::get_supplied_checkout_field_value( $data, 'shipping_address_2' ),
			'city'       => self::get_supplied_checkout_field_value( $data, 'shipping_city' ),
			'state'      => $destination['state'],
			'postcode'   => self::get_supplied_checkout_field_value( $data, 'shipping_postcode' ),
			'phone'      => self::get_supplied_checkout_field_value( $data, 'shipping_phone' ),
		);

		// Delayed gateways can recreate shipping from billing after normalization.
		$recipient = Shipping_Recipient::from_selection( $data );
		if ( $recipient ) {
			$shipping_values = array_replace( $shipping_values, $recipient );
		}

		foreach ( $shipping_values as $field => $value ) {
			$setter = 'set_shipping_' . $field;
			if ( is_callable( array( $order, $setter ) ) ) {
				$order->$setter( $value );
			}
		}
	}

	/**
	 * Build a WooCommerce shipping package destination from checkout data.
	 *
	 * @since 1.0.22
	 *
	 * @param array $data Parsed checkout form data.
	 * @return array
	 */
	private static function get_ffl_destination_from_checkout_data( array $data ) {
		$address_1 = self::get_checkout_field_value( $data, 'shipping_address_1' );
		$destination = US_States::to_woocommerce_destination(
			self::get_checkout_field_value( $data, 'shipping_country' ),
			self::get_checkout_field_value( $data, 'shipping_state' )
		);

		return array(
			'country'   => $destination['country'],
			'state'     => $destination['state'],
			'postcode'  => self::get_checkout_field_value( $data, 'shipping_postcode' ),
			'city'      => self::get_checkout_field_value( $data, 'shipping_city' ),
			'address'   => $address_1,
			'address_1' => $address_1,
			'address_2' => self::get_checkout_field_value( $data, 'shipping_address_2' ),
		);
	}

	/**
	 * Determine whether a selected FFL dealer destination is usable.
	 *
	 * @since 1.0.22
	 *
	 * @param mixed $destination Potential destination array.
	 * @return bool
	 */
	private static function is_valid_ffl_destination( $destination ) {
		if ( ! is_array( $destination ) || empty( $destination['country'] ) ) {
			return false;
		}

		return ! empty( $destination['address_1'] )
			|| ! empty( $destination['postcode'] )
			|| ! empty( $destination['city'] )
			|| ! empty( $destination['state'] );
	}

	/**
	 * Check whether checkout data contains a field.
	 *
	 * @since 1.0.22
	 *
	 * @param array  $data Checkout data.
	 * @param string $key  Field key.
	 * @return bool
	 */
	private static function checkout_data_has_field( array $data, $key ) {
		return array_key_exists( $key, $data );
	}

	/**
	 * Read and sanitize a checkout field from WooCommerce data or $_POST fallback.
	 *
	 * @since 1.0.22
	 *
	 * @param array  $data Checkout data.
	 * @param string $key  Field key.
	 * @return string
	 */
	private static function get_checkout_field_value( array $data, $key ) {
		if ( array_key_exists( $key, $data ) ) {
			return self::sanitize_checkout_value( $data[ $key ] );
		}

		return self::get_posted_checkout_field_value( $key );
	}

	/**
	 * Read and sanitize only data explicitly supplied by WooCommerce.
	 *
	 * Stored gateway snapshots and asynchronous order creation do not have the
	 * original browser request. Validation and order projection must therefore
	 * never fill missing snapshot fields from an unrelated current POST.
	 *
	 * @since 1.0.35
	 *
	 * @param array  $data Checkout data.
	 * @param string $key  Field key.
	 * @return string
	 */
	private static function get_supplied_checkout_field_value( array $data, $key ) {
		return array_key_exists( $key, $data ) ? self::sanitize_checkout_value( $data[ $key ] ) : '';
	}

	/**
	 * Read and sanitize a checkout field from $_POST.
	 *
	 * @since 1.0.22
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private static function get_posted_checkout_field_value( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before these hooks run.
		if ( ! isset( $_POST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before these hooks run.
		return self::sanitize_checkout_value( $_POST[ $key ] );
	}

	/**
	 * Sanitize scalar checkout values.
	 *
	 * @since 1.0.22
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function sanitize_checkout_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( (string) $value ) );
	}

	/**
	 * If an FFL dealer was selected, do not update customer account data.
	 *
	 * Defense-in-depth for classic checkout. Prevents process_customer() from
	 * writing the FFL dealer address to user meta. The primary fix is
	 * restore_shipping_after_ffl_classic() which restores the session.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $boolean Yes/No to whether the customer will be updated.
	 *
	 * @return boolean
	 */
	public function maybe_update_customer_data( $boolean ) {
		if ( ! empty( $_POST['ffl_license_field'] ) ) {
			$boolean = false;
		}
		return $boolean;
	}

	/**
	 * Clear all shipping address fields for firearms carts.
	 *
	 * Only clears shipping fields when the cart contains firearms,
	 * since the FFL dealer address replaces shipping. Ammo-only carts
	 * keep shipping fields so the user can enter their address and the
	 * state field drives FFL requirement detection.
	 *
	 * @param mixed $value Input Value.
	 * @param mixed $input Input name.
	 *
	 * @return mixed|string
	 */
	public function clear_shipping_address_fields( $value, $input ) {
		if ( strpos( $input, 'shipping_' ) === false ) {
			return $value;
		}

		// Don't clear name fields — customer fills these in (important for guests).
		if ( in_array( $input, array( 'shipping_first_name', 'shipping_last_name' ), true ) ) {
			return $value;
		}

		// Cache the check across multiple filter calls.
		static $should_clear = null;
		if ( null === $should_clear ) {
			$analyzer     = new Cart_Analyzer();
			$should_clear = $analyzer->has_firearms() && ! $analyzer->is_mixed_ffl_regular();
		}

		return $should_clear ? '' : $value;
	}

	/**
	 * Enqueue Styles and Scripts for Automatic FFL Plugin
	 *
	 * @return void
	 */
	public function automaticffl_enqueue() {
		$css_url     = self::get_plugin_url() . '/assets/css/main.css';
		$css_path    = dirname( _AFFL_LOADER_ ) . '/assets/css/main.css';
		$css_version = filemtime( $css_path );

		// Classic cart/checkout pages: enqueue normally.
		if ( is_cart() || is_checkout() ) {
			wp_enqueue_style( 'automaticffl-main', $css_url, array(), $css_version );
		}

		// Classic inline checkout handlers and the Blocks bundle share this
		// WooCommerce country/state normalization contract.
		if ( is_checkout() ) {
			$destination_path = dirname( _AFFL_LOADER_ ) . '/assets/js/ammo-destination.js';
			wp_enqueue_script(
				'automaticffl-ammo-destination',
				self::get_plugin_url() . '/assets/js/ammo-destination.js',
				array(),
				filemtime( $destination_path ),
				false
			);
		}

		// Blocks cart/checkout: register the stylesheet against the block
		// itself so WordPress loads it whenever the block renders —
		// regardless of where the block lives (post content, FSE template,
		// reusable pattern, secondary page not set as WC's checkout, etc.).
		// Covers render paths is_checkout()/has_block() miss.
		if ( function_exists( 'wp_enqueue_block_style' ) ) {
			$block_style_args = array(
				'handle' => 'automaticffl-main',
				'src'    => $css_url,
				'ver'    => $css_version,
				'path'   => $css_path,
			);
			wp_enqueue_block_style( 'woocommerce/checkout', $block_style_args );
			wp_enqueue_block_style( 'woocommerce/cart', $block_style_args );
		}

		// Load ammo state selector script on cart page (needed for AJAX cart updates).
		if ( is_cart() ) {
			wp_enqueue_script(
				'automaticffl-ammo-state',
				self::get_plugin_url() . '/assets/js/ammo-state-selector.js',
				array( 'jquery' ),
				filemtime( dirname( _AFFL_LOADER_ ) . '/assets/js/ammo-state-selector.js' ),
				true
			);
		}
	}

	/**
	 * Hide the "Ship to a different address?" heading on checkout for FFL
	 * carts, plus the surrounding shipping fields for firearms carts.
	 *
	 * Firearms: dealer selection handles shipping, so the full address form
	 * is hidden. Only stores using the shopper as recipient need name fields.
	 *
	 * Ammo-only: always hide the WC h3 — our ammo-state-selector template
	 * renders its own "Shipping Address" heading. Field-level show/hide is
	 * driven dynamically by ammo-state-selector-js.php based on the chosen
	 * state.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function maybe_hide_ship_to_different_address() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! WC()->cart ) {
			return;
		}

		$analyzer = new Cart_Analyzer();

		if ( $analyzer->has_api_error() || $analyzer->is_mixed_ffl_regular() ) {
			return;
		}

		if ( $analyzer->has_firearms() ) {
			$css = '
				#ship-to-different-address,
				#shipping_company_field,
				#shipping_country_field,
				#shipping_address_1_field,
				#shipping_address_2_field,
				#shipping_city_field,
				#shipping_state_field,
				#shipping_postcode_field,
				#shipping_phone_field {
					display: none !important;
				}
			';
			if ( Shipping_Recipient::enabled_for_checkout() ) {
				$css .= '#shipping_first_name_field, #shipping_last_name_field { display: none !important; }';
			}
			wp_add_inline_style( 'automaticffl-main', $css );
			return;
		}

		if ( $analyzer->is_ammo_only() ) {
			$css = '
				#ship-to-different-address {
					display: none !important;
				}
			';
			wp_add_inline_style( 'automaticffl-main', $css );
		}
	}

	/**
	 * Get Plugin URL
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_plugin_url() {
		return untrailingslashit( plugins_url( '/', _AFFL_LOADER_ ) );
	}

	/**
	 * Get Plugin File
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function get_plugin_file() {
		return _AFFL_LOADER_;
	}

	/**
	 * Create action links for the plugins page
	 *
	 * @since 1.0.0
	 *
	 * List of actions
	 *
	 * @param array $actions List of actions.
	 *
	 * @return array
	 */
	public function plugin_action_links( $actions ) {
		$custom_actions = array();

		// Settings URL.
		if ( $this->get_settings_link( $this->get_id() ) ) {
			$custom_actions['configure'] = $this->get_settings_link( $this->get_id() );
		}

		// Add links to the front of the actions list.
		return array_merge( $custom_actions, $actions );
	}

	/**
	 * Create configure link for plugins page
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $plugin_id The plugin ID.
	 *
	 * @return string
	 */
	public function get_settings_link( $plugin_id = null ) {
		$settings_url = $this->get_settings_url( $plugin_id );
		if ( $settings_url ) {
			return sprintf( '<a href="%s">%s</a>', $settings_url, esc_html__( 'Configure', 'automaticffl-for-wc' ) );
		}

		return '';
	}

	/**
	 * URL to be used as the configuration page
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $plugin_id The Plugin ID.
	 *
	 * @return string|void
	 */
	public function get_settings_url( $plugin_id = null ) {
		return admin_url( 'admin.php?page=wc-ffl' );
	}

	/**
	 * Ensures only one instance is/can be loaded.
	 *
	 * @since 1.0.0
	 *
	 * @return Plugin
	 */
	public static function instance() {

		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

}
