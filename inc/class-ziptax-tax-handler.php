<?php
/**
 * ZipTax Tax Handler.
 *
 * Injects Zip Tax API rates into WooCommerce's native tax system via the
 * `woocommerce_find_rates` filter. This lets WooCommerce handle all cart,
 * checkout, shipping, and fee tax calculations internally — including
 * the block-based checkout and REST API.
 *
 * @package ZipTax_Sales_Tax
 */

defined( 'ABSPATH' ) || exit;

class ZipTax_Tax_Handler {

	/**
	 * Singleton instance.
	 *
	 * @var ZipTax_Tax_Handler|null
	 */
	private static $instance = null;

	/**
	 * The current (general) tax rate data from the API.
	 *
	 * @var array|null
	 */
	private $current_rate_data = null;

	/**
	 * In-memory cache of API rate lookups for the life of the PHP process.
	 *
	 * Keyed by cache key string, values are normalized API responses, or
	 * the time (microtime( true )) a general or TIC lookup failed, which
	 * counts for FAILED_LOOKUP_TTL seconds (see is_recent_failure()).
	 *
	 * The handler is a singleton, so this lives for the whole PHP process:
	 * one page request, or a whole REST batch, Action Scheduler run or
	 * WP-CLI loop.
	 *
	 * @var array
	 */
	private $rate_memory_cache = array();

	/**
	 * Per-request cache of rate IDs known to be ZipTax-managed.
	 *
	 * Avoids re-querying the DB during the many woocommerce_find_rates
	 * calls that occur in a single page load.
	 *
	 * @var array<int,bool>
	 */
	private $ziptax_owned_rate_ids = array();

	/**
	 * The WooCommerce tax rate ID for the API rate, upserted into the
	 * Standard rates table on every cart calculation.
	 *
	 * @var int|null
	 */
	private $current_rate_id = null;

	/**
	 * Non-standard merchant rate row that overrides the API rate for the
	 * current customer's location, or null when no override applies.
	 *
	 * Computed once per cart calculation in prefetch_rate() (via
	 * build_rate_context()). Keys:
	 *   - id        (int)    tax_rate_id
	 *   - rate_pct  (float)  percentage already in WC's "rate" format
	 *   - label     (string) tax_rate_name from the DB
	 *   - shipping  (string) "yes" / "no"
	 *   - compound  (string) "yes" / "no"
	 *   - class     (string) tax_rate_class slug, for logging only
	 *
	 * @var array|null
	 */
	private $merchant_override = null;

	/**
	 * Whether shipping should be taxed for the current request.
	 *
	 * @var bool
	 */
	private $tax_shipping = false;

	/**
	 * Rate context for the order whose taxes WooCommerce is recalculating
	 * outside the cart (admin "Recalculate", REST, Store API or
	 * programmatic order creation), or null when none applies.
	 *
	 * Stored separately from the cart state above. Order lookups at this
	 * context's location use it; any other lookup (including order lookups
	 * when the context was skipped or does not match) falls back to the
	 * cart state, as before 3.3.13. Set in prepare_order_rate() (also
	 * called from prepare_coupon_order_rate()) and
	 * cleared at the start of every order tax calculation, when a
	 * different order (or, for a coupon-built context, any order) starts
	 * calculating totals, after order totals are
	 * calculated, and at the start of every cart calculation. Keys:
	 *   - rate_data         (array)      normalized general API response
	 *   - rate_id           (int|null)   plugin rate row ID, null at 0%
	 *   - tax_shipping      (bool)       whether shipping is taxed
	 *   - merchant_override (array|null) see $merchant_override
	 *   - location          (array)      normalized country/state/postcode/city
	 *                                    WooCommerce passes to find_rates() for
	 *                                    the order; used only for matching
	 *   - address           (array)      rate address (shipping, else billing)
	 *                                    used for the API and TIC lookups
	 *   - order_id          (int)        order ID, for logging
	 *   - coupon_discounts  (bool)       only while WooCommerce re-applies the
	 *                                    order's coupons, see
	 *                                    prepare_coupon_order_rate()
	 *   - coupon_item       (WC_Order_Item_Product|null) line item whose tax
	 *                                    class WooCommerce read last in that
	 *                                    window, see track_coupon_item()
	 *
	 * @var array|null
	 */
	private $order_context = null;

	/**
	 * Order meta flag set when the "address incomplete or not saved" order
	 * note was added, and removed once a ZipTax rate applies to the order.
	 *
	 * @var string
	 */
	const ADDRESS_NOTE_META = '_ziptax_address_note_added';

	/**
	 * WooCommerce admin order-items AJAX actions that recalculate an
	 * order (WC_AJAX events, prefixed with "woocommerce_"). The address
	 * note is only added during these requests.
	 *
	 * @var string[]
	 */
	const ADMIN_ORDER_AJAX_ACTIONS = array(
		'woocommerce_calc_line_taxes',
		'woocommerce_add_order_item',
		'woocommerce_remove_order_item',
		'woocommerce_add_coupon_discount',
		'woocommerce_remove_order_coupon',
		'woocommerce_add_order_fee',
		'woocommerce_add_order_shipping',
		'woocommerce_save_order_items',
	);

	/**
	 * Guard against re-entrant calls.
	 *
	 * @var bool
	 */
	private static $is_calculating = false;

	/**
	 * Get or create the singleton instance.
	 *
	 * @return ZipTax_Tax_Handler
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Cron hook name for periodic cleanup of orphaned tax rate rows.
	 *
	 * @var string
	 */
	const CLEANUP_CRON_HOOK = 'ziptax_cleanup_orphaned_rates';

	/**
	 * Seconds a failed lookup is remembered in memory before it is retried.
	 *
	 * Long enough that one page request, or one cart calculation per line,
	 * does not retry a failing lookup; short enough that a long-running
	 * process (REST batch, Action Scheduler, WP-CLI) recovers from a
	 * transient failure.
	 *
	 * @var int
	 */
	const FAILED_LOOKUP_TTL = 60;

	/**
	 * Constructor — register WooCommerce hooks.
	 */
	private function __construct() {
		// Pre-fetch the rate before WooCommerce calculates totals.
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'prefetch_rate' ), 10 );

		// Inject our rate into WooCommerce's native tax lookup.
		add_filter( 'woocommerce_find_rates', array( $this, 'inject_tax_rate' ), 10, 2 );

		// Apply TIC-specific rates per cart item, inside WooCommerce's own
		// cart calculation.
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', array( $this, 'apply_tic_rates' ), 10, 3 );

		// Order tax recalculation outside the cart (admin "Recalculate",
		// REST / Store API / programmatic order creation): resolve the rate
		// for the order's shipping address, apply TIC rates per line item,
		// and drop the order-scoped context when it no longer applies.
		add_action( 'woocommerce_order_before_calculate_taxes', array( $this, 'prepare_order_rate' ), 10, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'apply_order_item_tic_rate' ), 10, 2 );
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'clear_order_context' ), 10, 0 );
		add_action( 'woocommerce_order_before_calculate_totals', array( $this, 'maybe_clear_order_context' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'clear_order_context' ), 1, 0 );

		// Coupons applied or recalculated on an order (apply_coupon(),
		// recalculate_coupons(), remove_coupon()): WooCommerce backs tax out
		// of the discounts before calculate_taxes() runs, so resolve the
		// order rate first and track which line item each lookup is for.
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( $this, 'prepare_coupon_order_rate' ), 10, 4 );
		add_filter( 'woocommerce_order_item_get_tax_class', array( $this, 'track_coupon_item' ), 10, 2 );

		// Force a fresh cart recalculation on cart and checkout page loads
		// and when the customer saves a new address. WooCommerce can serve
		// session-cached totals without re-firing woocommerce_before_calculate_totals,
		// which would leave the tax line stale until the cart contents change.
		// Hooked at both `wp` and `template_redirect` so we fire whichever
		// runs first on the active theme/template path.
		add_action( 'wp', array( $this, 'force_cart_recalculation' ), 100 );
		add_action( 'template_redirect', array( $this, 'force_cart_recalculation' ), 100 );
		add_action( 'woocommerce_customer_save_address', array( $this, 'invalidate_and_recalculate' ), 10 );

		// Display plugin-owned rate rows as "Sales Tax" in cart/checkout
		// totals even though the DB stores them under the internal
		// RATE_NAME marker we use to identify our own rows.
		add_filter( 'woocommerce_rate_label', array( $this, 'filter_rate_label' ), 10, 2 );

		// Transfer per-item tax data to order line items at checkout.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'set_order_line_item_tax' ), 10, 4 );

		// Schedule daily cleanup of orphaned tax rate rows.
		add_action( self::CLEANUP_CRON_HOOK, array( $this, 'cleanup_orphaned_rates' ) );
		if ( ! wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CLEANUP_CRON_HOOK );
		}
	}

	// ------------------------------------------------------------------
	// Settings helpers.
	// ------------------------------------------------------------------

	/**
	 * @return array
	 */
	private function get_settings() {
		return get_option( 'woocommerce_ziptax_settings', array() );
	}

	/**
	 * @return string
	 */
	private function get_api_key() {
		$settings = $this->get_settings();
		return $settings['api_key'] ?? '';
	}

	/**
	 * @return string "api", "yes", or "no".
	 */
	private function get_shipping_tax_preference() {
		$settings = $this->get_settings();
		return $settings['tax_shipping'] ?? 'api';
	}

	// ------------------------------------------------------------------
	// Address helpers.
	// ------------------------------------------------------------------

	/**
	 * Build the shipping address array from the WooCommerce customer.
	 *
	 * Tax is always calculated against the shipping address.
	 *
	 * @param WC_Customer $customer
	 * @return array
	 */
	private function get_customer_address( $customer ) {
		return array(
			'address_1' => $customer->get_shipping_address_1(),
			'address_2' => $customer->get_shipping_address_2(),
			'city'      => $customer->get_shipping_city(),
			'state'     => $customer->get_shipping_state(),
			'postcode'  => $customer->get_shipping_postcode(),
			'country'   => $customer->get_shipping_country(),
		);
	}

	/**
	 * @param string $country Two-letter country code.
	 * @return bool
	 */
	private function is_supported_country( $country ) {
		return in_array( strtoupper( $country ), array( 'US', 'CA' ), true );
	}

	/**
	 * Check whether a shipping address has all required fields populated.
	 *
	 * Tax calculation is skipped until every field listed here is non-empty.
	 * address_2 is intentionally excluded — it is optional.
	 *
	 * @param array $address
	 * @return bool
	 */
	private function is_address_complete( array $address ) {
		return ! empty( $address['address_1'] )
			&& ! empty( $address['city'] )
			&& ! empty( $address['state'] )
			&& ! empty( $address['postcode'] );
	}

	/**
	 * Clear the current rate from the instance state.
	 *
	 * Called when the address is incomplete or unsupported so that no
	 * stale tax is shown for the current request.
	 */
	private function clear_current_rate() {
		$this->current_rate_data = null;
		$this->current_rate_id   = null;
		$this->tax_shipping      = false;
		$this->merchant_override = null;
	}

	/**
	 * Drop the order-scoped rate context.
	 *
	 * Hooked to woocommerce_order_after_calculate_totals and
	 * woocommerce_before_calculate_totals (cart), and also called at the
	 * start of every order tax calculation and from prefetch_rate().
	 */
	public function clear_order_context() {
		$this->order_context = null;
	}

	/**
	 * Normalize a location for comparison.
	 *
	 * Country, state and city are trimmed and uppercased with
	 * wc_strtoupper() (multibyte-safe, the same function WooCommerce's
	 * admin "Recalculate" applies to the posted values); the postcode
	 * goes through wc_normalize_postcode() the same way WC_Tax::find_rates()
	 * normalizes it, so "92618-1234", "92618 1234" and "926181234" compare
	 * equal.
	 *
	 * @param array $location Array with country, state, postcode, city.
	 * @return array Normalized country/state/postcode/city.
	 */
	private function normalize_location( array $location ) {
		return array(
			'country'  => wc_strtoupper( trim( (string) ( $location['country'] ?? '' ) ) ),
			'state'    => wc_strtoupper( trim( (string) ( $location['state'] ?? '' ) ) ),
			'postcode' => strtoupper( wc_normalize_postcode( wc_clean( (string) ( $location['postcode'] ?? '' ) ) ) ),
			'city'     => wc_strtoupper( trim( wc_clean( (string) ( $location['city'] ?? '' ) ) ) ),
		);
	}

	/**
	 * Whether a location (e.g. woocommerce_find_rates $args) is the same
	 * place as an already-normalized location, case-insensitively.
	 *
	 * @param array $location   Raw location with country/state/postcode/city.
	 * @param array $normalized Output of normalize_location().
	 * @return bool
	 */
	private function location_matches( array $location, array $normalized ) {
		return $this->normalize_location( $location ) === $normalized;
	}

	// ------------------------------------------------------------------
	// Caching.
	// ------------------------------------------------------------------

	/**
	 * Generate a cache key from address components.
	 *
	 * @param array $address
	 * @param int   $tic
	 * @return string
	 */
	private function build_cache_key( array $address, $tic = 0 ) {
		$parts = array(
			'ziptax',
			strtolower( $address['address_1'] ?? '' ),
			strtolower( $address['address_2'] ?? '' ),
			strtolower( $address['city'] ?? '' ),
			strtolower( $address['state'] ?? '' ),
			strtolower( $address['postcode'] ?? '' ),
			strtolower( $address['country'] ?? '' ),
			(string) $tic,
		);
		return 'ziptax_' . md5( implode( '|', $parts ) );
	}

	/**
	 * Whether a lookup for this cache key failed less than
	 * FAILED_LOOKUP_TTL seconds ago.
	 *
	 * An expired failure marker is dropped, so the caller retries. A marker
	 * in the future (the wall clock stepped backwards after the failure)
	 * also counts as expired, so it can never outlive the TTL.
	 *
	 * @param string $cache_key Key from build_cache_key().
	 * @return bool
	 */
	private function is_recent_failure( $cache_key ) {
		if ( ! isset( $this->rate_memory_cache[ $cache_key ] ) || is_array( $this->rate_memory_cache[ $cache_key ] ) ) {
			return false;
		}

		$age = microtime( true ) - (float) $this->rate_memory_cache[ $cache_key ];
		if ( $age >= 0 && $age < self::FAILED_LOOKUP_TTL ) {
			return true;
		}

		unset( $this->rate_memory_cache[ $cache_key ] );
		return false;
	}

	/**
	 * Remember in memory that a lookup for this cache key just failed.
	 *
	 * Memory only: never written to the session or a transient.
	 *
	 * @param string $cache_key Key from build_cache_key().
	 */
	private function remember_failure( $cache_key ) {
		$this->rate_memory_cache[ $cache_key ] = microtime( true );
	}

	/**
	 * Fetch the tax rate with three-tier caching (memory, session, transient).
	 *
	 * A failed lookup (general or TIC) is remembered in memory for
	 * FAILED_LOOKUP_TTL seconds (remember_failure()), so a failing address
	 * and TIC is attempted at most once in that window: the cart asks once
	 * per line on every calculation, and order recalculation once per item
	 * and per coupon recalculation. After the window the lookup is retried,
	 * so a long-running process recovers from a transient failure. Failures
	 * are never stored in the session or a transient, so the next request
	 * tries again; other addresses and TICs are unaffected.
	 *
	 * @param array $address
	 * @param int   $tic
	 * @return array|null Normalized API response or null on failure.
	 */
	private function get_tax_rate( array $address, $tic = 0 ) {
		$cache_key = $this->build_cache_key( $address, $tic );

		// Lookup that failed less than FAILED_LOOKUP_TTL seconds ago.
		if ( $this->is_recent_failure( $cache_key ) ) {
			return null;
		}

		// In-memory cache (life of the PHP process) — works for both general and TIC lookups.
		if ( isset( $this->rate_memory_cache[ $cache_key ] ) && is_array( $this->rate_memory_cache[ $cache_key ] ) ) {
			ZipTax_WooCommerce::log( 'Using in-memory cached rate.' );
			return $this->rate_memory_cache[ $cache_key ];
		}

		// WooCommerce session cache.
		if ( WC()->session ) {
			$session_data = WC()->session->get( $cache_key );
			if ( is_array( $session_data ) ) {
				ZipTax_WooCommerce::log( 'Using session cached rate.' );
				$session_data['_cache_key'] = $cache_key;
				$this->rate_memory_cache[ $cache_key ] = $session_data;
				return $session_data;
			}
		}

		// WordPress transient cache.
		$transient_data = get_transient( $cache_key );
		if ( false !== $transient_data && is_array( $transient_data ) ) {
			ZipTax_WooCommerce::log( 'Using transient cached rate.' );
			$transient_data['_cache_key'] = $cache_key;

			$this->rate_memory_cache[ $cache_key ] = $transient_data;
			if ( WC()->session ) {
				WC()->session->set( $cache_key, $transient_data );
			}
			return $transient_data;
		}

		// Call the API.
		$api_key = $this->get_api_key();
		if ( empty( $api_key ) ) {
			ZipTax_WooCommerce::log( 'No API key configured.', 'warning' );
			return null;
		}

		$api = new ZipTax_API( $api_key );

		ZipTax_WooCommerce::log( sprintf(
			'API lookup: %s %s, %s %s (TIC: %d)',
			$address['address_1'] ?? '',
			$address['city'] ?? '',
			$address['state'] ?? '',
			$address['postcode'] ?? '',
			$tic
		) );

		$result = $api->lookup_by_address( $address, $tic );

		if ( is_wp_error( $result ) ) {
			ZipTax_WooCommerce::log( 'API error: ' . $result->get_error_message(), 'error' );
			// Memory only: do not retry this lookup for FAILED_LOOKUP_TTL seconds.
			$this->remember_failure( $cache_key );
			return null;
		}

		// Cache the result at all three tiers.
		$result['_cache_key'] = $cache_key;

		$this->rate_memory_cache[ $cache_key ] = $result;
		if ( WC()->session ) {
			WC()->session->set( $cache_key, $result );
		}
		set_transient( $cache_key, $result, HOUR_IN_SECONDS );

		return $result;
	}

	// ------------------------------------------------------------------
	// WooCommerce tax rate table management.
	// ------------------------------------------------------------------

	/**
	 * Unique tax rate name used to identify ZipTax-managed rate rows.
	 *
	 * All ZipTax-generated rows use this name so they can be identified
	 * for cleanup purposes and distinguished from manually created rates.
	 *
	 * @var string
	 */
	const RATE_NAME = 'ZipTax Sales Tax';

	/**
	 * Format a postcode for storage on a ZipTax-managed rate row.
	 *
	 * US and Puerto Rico ZIPs are stored as `#####-####` when a ZIP+4 is
	 * available and as `#####` when it is not, e.g. a geocoded
	 * `92618-1234` from the API is stored as `92618-1234`, not
	 * `926181234`. After normalizing (spaces and hyphens removed):
	 *   - 9 digits  -> `#####-####`
	 *   - 5 digits  -> `#####`
	 *   - otherwise -> the first 5 digits when the value starts with 5
	 *                  digits, else the normalized value unchanged.
	 *
	 * Other countries (Canada) keep the normalized, uppercase value.
	 *
	 * Used for both the existing-row lookup and the insert so the two
	 * always agree. Legacy rows stored as 9 digits are not reused; the
	 * daily orphan cleanup removes them once no order references them.
	 *
	 * @param string $postcode Postal / ZIP code.
	 * @param string $country  Two-letter country code.
	 * @return string
	 */
	private function format_postcode_for_storage( $postcode, $country ) {
		$normalized = strtoupper( wc_normalize_postcode( wc_clean( (string) $postcode ) ) );

		if ( ! in_array( strtoupper( (string) $country ), array( 'US', 'PR' ), true ) ) {
			return $normalized;
		}

		if ( ctype_digit( $normalized ) ) {
			if ( 9 === strlen( $normalized ) ) {
				return substr( $normalized, 0, 5 ) . '-' . substr( $normalized, 5 );
			}
			if ( 5 === strlen( $normalized ) ) {
				return $normalized;
			}
		}

		if ( preg_match( '/^[0-9]{5}/', $normalized, $matches ) ) {
			return $matches[0];
		}

		return $normalized;
	}

	/**
	 * Find or create a per-jurisdiction WooCommerce tax rate row.
	 *
	 * Each unique country+state+postcode+city combination gets its own
	 * row. Including postcode is essential under concurrent checkout
	 * load — without it, two carts in different ZIPs of the same city
	 * race on the same row and overwrite each other's rates.
	 *
	 * Postcode and city are stored in wc_tax_rate_locations. The lookup
	 * matches by all four fields exactly so the plugin only ever updates
	 * a row it created for the same jurisdiction. The postcode is
	 * formatted by format_postcode_for_storage() (US/PR ZIP+4 as
	 * `#####-####`) for both the lookup and the insert.
	 *
	 * The rate percentage is refreshed on each request to stay current.
	 * Orphaned rows (not referenced by any order) are cleaned up daily
	 * by the cleanup_orphaned_rates cron; rows still referenced by orders
	 * are kept for historical reporting.
	 *
	 * @param float  $rate     Decimal rate (e.g. 0.0775).
	 * @param string $state    State code.
	 * @param string $city     City name.
	 * @param string $postcode Postal / ZIP code.
	 * @param string $country  Country code.
	 * @param bool   $shipping Whether this rate applies to shipping.
	 * @return int Tax rate ID.
	 */
	private function get_or_create_tax_rate_id( $rate, $state, $city, $postcode, $country, $shipping = false ) {
		global $wpdb;

		$rate_pct   = round( $rate * 100, 4 );
		$city_upper = strtoupper( wc_clean( $city ) );
		$zip_upper  = $this->format_postcode_for_storage( $postcode, $country );
		$ship_flag  = $shipping ? 1 : 0;

		// Look for an existing ZipTax-owned row matching this exact jurisdiction.
		// City and postcode live in wc_tax_rate_locations, so we left-join both
		// and use IFNULL so rows missing one of the constraints still match
		// when the lookup value is empty.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var( $wpdb->prepare(
			"SELECT tr.tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates tr
			 LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations city_loc
			     ON tr.tax_rate_id = city_loc.tax_rate_id AND city_loc.location_type = 'city'
			 LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations zip_loc
			     ON tr.tax_rate_id = zip_loc.tax_rate_id AND zip_loc.location_type = 'postcode'
			 WHERE tr.tax_rate_name = %s
			   AND tr.tax_rate_country = %s
			   AND tr.tax_rate_state = %s
			   AND IFNULL( city_loc.location_code, '' ) = %s
			   AND IFNULL( zip_loc.location_code, '' ) = %s
			   AND tr.tax_rate_class = ''
			 LIMIT 1",
			self::RATE_NAME,
			$country,
			$state,
			$city_upper,
			$zip_upper
		) );

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'woocommerce_tax_rates',
				array(
					'tax_rate'          => $rate_pct,
					'tax_rate_shipping' => $ship_flag,
				),
				array( 'tax_rate_id' => $existing ),
				array( '%f', '%d' ),
				array( '%d' )
			);

			// We deliberately do NOT invalidate WC's "taxes" cache here.
			// Invalidating mid-calculate_totals broke rate-id continuity in
			// 3.3.5 — inject_tax_rate() already overrides the rate value
			// with the freshly-fetched API result, so the cached rate value
			// for our row is irrelevant to what the customer is charged.

			ZipTax_WooCommerce::log( sprintf( 'Updated tax rate ID %d to %.4f%%', $existing, $rate_pct ) );
			return (int) $existing;
		}

		// Insert the rate row using WooCommerce's own helper.
		$rate_id = WC_Tax::_insert_tax_rate( array(
			'tax_rate_country'  => $country,
			'tax_rate_state'    => $state,
			'tax_rate_name'     => self::RATE_NAME,
			'tax_rate'          => $rate_pct,
			'tax_rate_priority' => 1,
			'tax_rate_compound' => 0,
			'tax_rate_shipping' => $ship_flag,
			'tax_rate_order'    => 0,
			'tax_rate_class'    => '',
		) );

		// Store city and postcode in wc_tax_rate_locations.
		if ( '' !== $city_upper ) {
			WC_Tax::_update_tax_rate_cities( $rate_id, $city_upper );
		}
		if ( '' !== $zip_upper ) {
			WC_Tax::_update_tax_rate_postcodes( $rate_id, $zip_upper );
		}

		ZipTax_WooCommerce::log( sprintf(
			'Created tax rate ID %d at %.4f%% (%s/%s/%s/%s)',
			$rate_id,
			$rate_pct,
			$country,
			$state,
			$zip_upper,
			$city_upper
		) );

		WC_Cache_Helper::invalidate_cache_group( 'taxes' );

		return (int) $rate_id;
	}

	/**
	 * Remove ZipTax-managed tax rate rows not referenced by any order.
	 *
	 * Called daily via WP-Cron and on plugin deactivation. Keeps the
	 * wc_tax_rates table clean while preserving rows that orders still
	 * reference for reporting accuracy.
	 *
	 * Supports both legacy post-based order storage and HPOS
	 * (High-Performance Order Storage / Custom Order Tables).
	 */
	public function cleanup_orphaned_rates() {
		self::delete_orphaned_rate_rows();
	}

	/**
	 * Static helper to delete orphaned ZipTax rate rows.
	 *
	 * Can be called from both the cron callback and the deactivation hook.
	 */
	public static function delete_orphaned_rate_rows() {
		global $wpdb;

		// A row is referenced when any order's tax line item points at it.
		// Order items and their meta live in woocommerce_order_items and
		// woocommerce_order_itemmeta under both legacy post storage and
		// HPOS, and are written in the same request as the order, so
		// pending, draft, and admin-created orders count immediately.
		$referenced_clause =
			"tr.tax_rate_id NOT IN (
				SELECT CAST( oim.meta_value AS UNSIGNED )
				FROM {$wpdb->prefix}woocommerce_order_items oi
				INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim
				    ON oi.order_item_id = oim.order_item_id
				WHERE oi.order_item_type = 'tax'
				  AND oim.meta_key = 'rate_id'
				  AND oim.meta_value IS NOT NULL
			)";

		// HPOS: also keep rows the wc_order_tax_lookup Analytics table still
		// references. That table is filled asynchronously, so it can only
		// add rows to keep, never decide on its own that a row is unused.
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
		) {
			$referenced_clause .=
				" AND tr.tax_rate_id NOT IN ( SELECT tax_rate_id FROM {$wpdb->prefix}wc_order_tax_lookup )";
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Remove orphaned location rows first (city/postcode entries in the locations table).
		$wpdb->query( $wpdb->prepare(
			"DELETE loc FROM {$wpdb->prefix}woocommerce_tax_rate_locations loc
			 INNER JOIN {$wpdb->prefix}woocommerce_tax_rates tr
			     ON loc.tax_rate_id = tr.tax_rate_id
			 WHERE tr.tax_rate_name = %s
			   AND {$referenced_clause}",
			self::RATE_NAME
		) );

		$deleted = $wpdb->query( $wpdb->prepare(
			"DELETE tr FROM {$wpdb->prefix}woocommerce_tax_rates tr
			 WHERE tr.tax_rate_name = %s
			   AND {$referenced_clause}",
			self::RATE_NAME
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $deleted > 0 ) {
			ZipTax_WooCommerce::log( sprintf( 'Cleaned up %d orphaned tax rate rows.', $deleted ), 'info' );
			if ( class_exists( 'WC_Cache_Helper' ) ) {
				WC_Cache_Helper::invalidate_cache_group( 'taxes' );
			}
		}
	}

	// ------------------------------------------------------------------
	// Hooks: cart-load and address-change recalculation triggers
	// ------------------------------------------------------------------

	/**
	 * Tracks whether force_cart_recalculation() already ran for this
	 * request, since it is hooked to both `wp` and `template_redirect`
	 * as a belt-and-braces measure.
	 *
	 * @var bool
	 */
	private $force_recalc_done = false;

	/**
	 * Force WooCommerce to recalculate cart totals on cart and checkout
	 * page loads.
	 *
	 * WooCommerce stores cart totals in the session and on a plain cart-
	 * or checkout-page revisit it can render those stored totals without
	 * firing woocommerce_before_calculate_totals. That leaves the tax
	 * line stale (e.g. after the customer changed their My Account
	 * address, or while cache entries refresh). Forcing calculate_totals()
	 * here re-runs the full pipeline — including prefetch_rate() and
	 * inject_tax_rate() — every time the customer lands on the cart or
	 * checkout page.
	 *
	 * Detects three layouts:
	 *   1. Pages set as the WC cart or checkout page (shortcodes).
	 *   2. Any singular page that contains the woocommerce/cart or
	 *      woocommerce/checkout block — covers block-based stores that
	 *      use a custom page outside the WC page settings.
	 *   3. Block templates that include cart/checkout blocks (best-effort
	 *      via has_block on the global $post when available).
	 *
	 * AJAX, REST, and admin contexts are skipped — those paths either
	 * already trigger calculate_totals() themselves (AJAX cart fragments,
	 * Store API) or do not render the cart.
	 */
	public function force_cart_recalculation() {
		if ( $this->force_recalc_done || self::$is_calculating ) {
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() || is_admin() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		$is_cart_or_checkout = false;

		if ( function_exists( 'is_cart' ) && is_cart() ) {
			$is_cart_or_checkout = true;
		} elseif ( function_exists( 'is_checkout' ) && is_checkout() ) {
			$is_cart_or_checkout = true;
		} elseif ( function_exists( 'has_block' ) ) {
			// Block-based stores — page may not be the configured WC cart/checkout
			// page, but contains the cart or checkout block.
			global $post;
			if ( $post && ( has_block( 'woocommerce/cart', $post ) || has_block( 'woocommerce/checkout', $post ) ) ) {
				$is_cart_or_checkout = true;
			}
		}

		if ( ! $is_cart_or_checkout ) {
			return;
		}

		$this->force_recalc_done = true;
		WC()->cart->calculate_totals();
	}

	/**
	 * Recalculate the cart after the customer saves a new address.
	 *
	 * Fires from the My Account "Addresses" form. The new address is
	 * already stored on WC()->customer; calling calculate_totals() runs
	 * prefetch_rate() against it so the next cart/checkout view shows
	 * the correct rate immediately, without waiting for the customer
	 * to change cart contents.
	 */
	public function invalidate_and_recalculate() {
		if ( self::$is_calculating ) {
			return;
		}
		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Rewrite the displayed tax label so the customer sees "Sales Tax"
	 * for rates the plugin supplied.
	 *
	 *   - Plugin-owned rows (tax_rate_name = self::RATE_NAME) are
	 *     rewritten in every context (admin and front-end).
	 *   - A merchant Reduced rate / Zero rate / custom-class row is
	 *     rewritten ONLY when it is the row applied as this request's
	 *     location-based override on the standard tax line. When the
	 *     same row matches the normal WooCommerce way — because the
	 *     product is genuinely assigned to that tax class — the
	 *     merchant's configured label (e.g. "GST") is kept.
	 *
	 * The override is only computed during front-end cart calculation
	 * and, for the duration of an order tax recalculation, in the order
	 * context (so the order's tax line label matches what checkout would
	 * have stored). Other admin renders (Tax settings, tax reports)
	 * always keep the merchant's rate name.
	 *
	 * @param string $label Current label (the DB tax_rate_name).
	 * @param mixed  $rate  Rate ID (int) or rate object passed to get_rate_label().
	 * @return string
	 */
	public function filter_rate_label( $label, $rate ) {
		if ( self::RATE_NAME === $label ) {
			return __( 'Sales Tax', 'ziptax-sales-tax' );
		}

		$override_ids = array();
		if ( null !== $this->merchant_override ) {
			$override_ids[] = $this->merchant_override['id'];
		}
		if ( null !== $this->order_context && ! empty( $this->order_context['merchant_override'] ) ) {
			$override_ids[] = $this->order_context['merchant_override']['id'];
		}

		if ( empty( $override_ids ) ) {
			return $label;
		}

		$rate_id = is_object( $rate )
			? (int) ( isset( $rate->tax_rate_id ) ? $rate->tax_rate_id : 0 )
			: (int) $rate;

		if ( in_array( $rate_id, $override_ids, true ) ) {
			return __( 'Sales Tax', 'ziptax-sales-tax' );
		}

		return $label;
	}

	// ------------------------------------------------------------------
	// Hook: woocommerce_before_calculate_totals
	// ------------------------------------------------------------------

	/**
	 * Pre-fetch the API tax rate before WooCommerce calculates totals,
	 * and refresh the plugin's Standard Rate row to match.
	 *
	 * Tax is only calculated when the shipping address is fully populated
	 * (address_1, city, state, postcode). The three-tier cache inside
	 * get_tax_rate() (memory → session → transient) prevents redundant API
	 * calls when the address is unchanged; the rate is automatically
	 * refreshed whenever the address changes.
	 *
	 * On every lookup that yields a positive API rate the plugin's
	 * Standard Rate row for the resolved jurisdiction is upserted so its
	 * stored rate stays in sync with the API. The row is uniquely keyed
	 * on Country + State + Postcode + City, so concurrent carts in
	 * different jurisdictions never overwrite each other. The row is
	 * still ignored at runtime by inject_tax_rate() whenever the
	 * merchant has configured their own rate for the location, so the
	 * upsert never overrides merchant settings — it just keeps the
	 * fallback row current.
	 *
	 * The rate resolution itself lives in build_rate_context(), shared
	 * with order recalculation (prepare_order_rate()).
	 *
	 * @param WC_Cart $cart
	 */
	public function prefetch_rate( $cart ) {
		// A cart calculation never uses an order's rate context.
		$this->clear_order_context();

		if ( self::$is_calculating ) {
			return;
		}

		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}

		if ( ! $cart || $cart->is_empty() ) {
			return;
		}

		$customer = WC()->customer;
		if ( ! $customer ) {
			return;
		}

		$address = $this->get_customer_address( $customer );
		$country = $address['country'] ?? '';

		// Unsupported country — clear any rate from the current request.
		if ( ! $this->is_supported_country( $country ) ) {
			$this->clear_current_rate();
			return;
		}

		// Wait until all required shipping fields are present.
		if ( ! $this->is_address_complete( $address ) ) {
			$this->clear_current_rate();
			return;
		}

		ZipTax_WooCommerce::log( '--- Pre-fetching tax rate ---' );

		$context = $this->build_rate_context( $address );
		if ( null === $context ) {
			$this->clear_current_rate();
			return;
		}

		$this->current_rate_data = $context['rate_data'];
		$this->current_rate_id   = $context['rate_id'];
		$this->tax_shipping      = $context['tax_shipping'];
		$this->merchant_override = $context['merchant_override'];
	}

	/**
	 * Resolve the ZipTax rate context for a supported, complete address.
	 *
	 * Shared by the cart (prefetch_rate()) and order recalculation
	 * (prepare_order_rate()) so both follow the same rules:
	 *   - general rate from get_tax_rate() (memory, session, transient
	 *     caching),
	 *   - shipping taxability from the plugin setting ("yes", "no", or
	 *     the API's freight_taxable flag),
	 *   - a location-matched non-standard merchant override row from
	 *     find_merchant_override(),
	 *   - the plugin's Standard Rate row for the geocoded jurisdiction,
	 *     upserted via get_or_create_tax_rate_id() when the rate is
	 *     positive (rate_id stays null at 0%).
	 *
	 * The caller checks country support and address completeness first.
	 *
	 * @param array $address Address with address_1, address_2, city, state, postcode, country.
	 * @return array|null Context with rate_data, rate_id, tax_shipping and
	 *                    merchant_override keys, or null when the API
	 *                    lookup failed.
	 */
	private function build_rate_context( array $address ) {
		$rate_data = $this->get_tax_rate( $address, 0 );
		if ( ! $rate_data ) {
			return null;
		}

		$sales_rate = (float) $rate_data['sales_tax_rate'];

		// Determine shipping taxability.
		$shipping_pref = $this->get_shipping_tax_preference();
		$tax_shipping  = false;

		if ( 'yes' === $shipping_pref ) {
			$tax_shipping = true;
		} elseif ( 'api' === $shipping_pref ) {
			$tax_shipping = ! empty( $rate_data['freight_taxable'] );
		}

		// Look up a non-standard merchant override for the customer's
		// location (Reduced rate / Zero rate / custom class). When one
		// matches, it replaces the API rate on the standard tax line at
		// inject time — regardless of which tax class the product is in.
		$merchant_override = $this->find_merchant_override( $address );
		if ( $merchant_override ) {
			ZipTax_WooCommerce::log( sprintf(
				'Merchant override row %d (%s class, %.4f%%) will replace the API rate (%.4f%%) for this lookup',
				$merchant_override['id'],
				$merchant_override['class'],
				$merchant_override['rate_pct'],
				$sales_rate * 100
			) );
		}

		$context = array(
			'rate_data'         => $rate_data,
			'rate_id'           => null,
			'tax_shipping'      => $tax_shipping,
			'merchant_override' => $merchant_override,
		);

		// At 0% there's nothing to inject and nothing useful to store.
		if ( $sales_rate <= 0 ) {
			ZipTax_WooCommerce::log( sprintf(
				'Rate ready: %.4f%% (no row, ship_tax=%s)',
				$sales_rate * 100,
				$tax_shipping ? 'yes' : 'no'
			) );
			return $context;
		}

		// Refresh the plugin's Standard Rate row with this lookup's result.
		// Prefer the geocoded jurisdiction returned by the API
		// (addressDetailExtended); fall back to the customer-entered
		// address when a component is empty.
		$api_state    = $rate_data['state']    ?? '';
		$api_city     = $rate_data['city']     ?? '';
		$api_postcode = $rate_data['postcode'] ?? '';

		$rate_id = $this->get_or_create_tax_rate_id(
			$sales_rate,
			'' !== $api_state    ? $api_state    : $address['state'],
			'' !== $api_city     ? $api_city     : $address['city'],
			'' !== $api_postcode ? $api_postcode : $address['postcode'],
			$address['country'],
			$tax_shipping
		);

		$this->ziptax_owned_rate_ids[ $rate_id ] = true;
		$context['rate_id']                      = $rate_id;

		ZipTax_WooCommerce::log( sprintf(
			'Rate ready: %.4f%% (ID %d, ship_tax=%s)',
			$sales_rate * 100,
			$rate_id,
			$tax_shipping ? 'yes' : 'no'
		) );

		return $context;
	}

	/**
	 * Find a non-standard merchant tax-rate row that overrides the API
	 * rate for the customer's location.
	 *
	 * Looks for any row whose tax_rate_class is non-empty (i.e. Reduced
	 * rate, Zero rate, or any custom class) and whose Country/State/
	 * Postcode/City matches the customer's address using the same
	 * matching rules WC_Tax::find_rates() applies — country and state
	 * with `''` wildcards, postcode via wc_get_wildcard_postcodes() plus
	 * numeric range rows (e.g. 90210...90220), and city via
	 * wc_tax_rate_locations.
	 *
	 * Plugin-owned rows (tax_rate_name = self::RATE_NAME) are excluded.
	 * When multiple rows match, WooCommerce's natural priority/order
	 * applies and we take the first.
	 *
	 * @param array $address Location with country/state/postcode/city.
	 * @return array|null Row data, or null when nothing matches.
	 */
	private function find_merchant_override( array $address ) {
		$country  = strtoupper( $address['country'] ?? '' );
		$state    = strtoupper( $address['state'] ?? '' );
		$city     = strtoupper( wc_clean( $address['city'] ?? '' ) );
		$postcode = strtoupper( wc_normalize_postcode( wc_clean( $address['postcode'] ?? '' ) ) );

		$valid_postcodes = function_exists( 'wc_get_wildcard_postcodes' )
			? wc_get_wildcard_postcodes( $postcode, $country )
			: array( $postcode );

		if ( empty( $valid_postcodes ) ) {
			$valid_postcodes = array( $postcode );
		}

		global $wpdb;

		$postcode_placeholders = implode( ',', array_fill( 0, count( $valid_postcodes ), '%s' ) );

		$query_args   = array( self::RATE_NAME, $country, $state, $city );
		$query_args   = array_merge( $query_args, $valid_postcodes );

		// Postcode match: exact and wildcard patterns come from
		// wc_get_wildcard_postcodes(); WooCommerce's range syntax
		// (e.g. 90210...90220) is not expanded by that helper, so rows
		// stored as ranges are matched numerically here, the same way
		// WC_Tax::find_rates() does. Ranges only apply to numeric
		// postcodes (US ZIPs) — Canadian postal codes never match one.
		$zip_match_sql = "zip_loc.location_code IS NULL OR zip_loc.location_code IN ($postcode_placeholders)";
		if ( ctype_digit( $postcode ) ) {
			$zip_match_sql .= " OR ( zip_loc.location_code LIKE '%%...%%'
			       AND CAST( SUBSTRING_INDEX( zip_loc.location_code, '...', 1 ) AS UNSIGNED ) <= %d
			       AND CAST( SUBSTRING_INDEX( zip_loc.location_code, '...', -1 ) AS UNSIGNED ) >= %d )";
			$query_args[] = $postcode;
			$query_args[] = $postcode;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT tr.tax_rate_id,
			        tr.tax_rate,
			        tr.tax_rate_name,
			        tr.tax_rate_class,
			        tr.tax_rate_shipping,
			        tr.tax_rate_compound
			 FROM {$wpdb->prefix}woocommerce_tax_rates tr
			 LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations city_loc
			     ON tr.tax_rate_id = city_loc.tax_rate_id AND city_loc.location_type = 'city'
			 LEFT JOIN {$wpdb->prefix}woocommerce_tax_rate_locations zip_loc
			     ON tr.tax_rate_id = zip_loc.tax_rate_id AND zip_loc.location_type = 'postcode'
			 WHERE tr.tax_rate_name != %s
			   AND tr.tax_rate_class != ''
			   AND tr.tax_rate_country IN ('', %s)
			   AND tr.tax_rate_state   IN ('', %s)
			   AND ( city_loc.location_code IS NULL OR city_loc.location_code = %s )
			   AND ( $zip_match_sql )
			 ORDER BY tr.tax_rate_priority ASC, tr.tax_rate_order ASC
			 LIMIT 1",
			$query_args
		) );

		if ( ! $row ) {
			return null;
		}

		return array(
			'id'       => (int) $row->tax_rate_id,
			'rate_pct' => round( (float) $row->tax_rate, 4 ),
			'label'    => (string) $row->tax_rate_name,
			'shipping' => ( '1' === (string) $row->tax_rate_shipping ) ? 'yes' : 'no',
			'compound' => ( '1' === (string) $row->tax_rate_compound ) ? 'yes' : 'no',
			'class'    => (string) $row->tax_rate_class,
		);
	}

	/**
	 * Return only the rate IDs that were NOT created by this plugin.
	 *
	 * Used in the non-standard tax class branch of inject_tax_rate() to
	 * strip plugin-owned rate rows out of WooCommerce's matched rates
	 * before deciding whether the merchant has a Reduced rate / Zero
	 * rate / custom-class row matching the customer's location.
	 *
	 * @param array $matched_tax_rates Rate map keyed by tax_rate_id.
	 * @return array Subset of $matched_tax_rates that the merchant defined.
	 */
	private function filter_to_user_defined_rates( array $matched_tax_rates ) {
		if ( empty( $matched_tax_rates ) ) {
			return array();
		}

		$ids_to_check = array();
		foreach ( array_keys( $matched_tax_rates ) as $rate_id ) {
			$rate_id = (int) $rate_id;
			if ( ! isset( $this->ziptax_owned_rate_ids[ $rate_id ] ) ) {
				$ids_to_check[] = $rate_id;
			}
		}

		if ( ! empty( $ids_to_check ) ) {
			global $wpdb;
			$placeholders = implode( ',', array_fill( 0, count( $ids_to_check ), '%d' ) );
			$query_args   = $ids_to_check;
			$query_args[] = self::RATE_NAME;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ziptax_ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates
				 WHERE tax_rate_id IN ($placeholders)
				   AND tax_rate_name = %s",
				$query_args
			) );

			foreach ( $ziptax_ids as $id ) {
				$this->ziptax_owned_rate_ids[ (int) $id ] = true;
			}
		}

		$user_rates = array();
		foreach ( $matched_tax_rates as $rate_id => $rate ) {
			if ( ! isset( $this->ziptax_owned_rate_ids[ (int) $rate_id ] ) ) {
				$user_rates[ $rate_id ] = $rate;
			}
		}

		return $user_rates;
	}

	// ------------------------------------------------------------------
	// Hook: woocommerce_find_rates
	// ------------------------------------------------------------------

	/**
	 * Inject the ZipTax rate into WooCommerce's native tax rate lookup.
	 *
	 * Rate context: during an order tax recalculation outside the cart
	 * (prepare_order_rate()), the order context is used when this
	 * lookup's country/state/postcode/city match the order's tax
	 * location (case-insensitive, normalized postcode). Every other
	 * lookup uses the cart context from prefetch_rate(), exactly as
	 * before. The precedence below applies to whichever context is used.
	 *
	 * Precedence applied per find_rates() call:
	 *
	 *   1. Unsupported country: merchant-defined rates only.
	 *   2. No API data and no merchant override in the context:
	 *      merchant-defined rates only.
	 *   3. Standard class (tax_class is '' or 'standard'):
	 *        a. If a non-standard merchant row matches the customer's
	 *           location (computed in build_rate_context() via
	 *           find_merchant_override()), that row's rate replaces the
	 *           API rate on this lookup. This covers the case where the
	 *           merchant added a Reduced rate row for US/CA/92694 or a
	 *           Zero rate row for US/TX and expects it to override the
	 *           sales tax on every product, not just on products
	 *           assigned to that tax class.
	 *        b. Otherwise the API rate wins. Merchant-added Standard
	 *           rate rows are not used at runtime — the plugin's row,
	 *           upserted from the API, is the authoritative Standard
	 *           rate.
	 *   4. Non-standard class (Reduced rate, Zero rate, custom):
	 *        a. If WC_Tax::find_rates() matched a merchant row in this
	 *           class for the customer's location, return it.
	 *        b. Otherwise inject the API rate as a fallback so products
	 *           in non-standard classes are still taxed correctly when
	 *           the merchant has not configured a class-specific row.
	 *
	 * Match granularity for the location-based override and for
	 * WC_Tax::find_rates() is identical: Country (with `''` wildcard),
	 * State (with `''` wildcard), Postcode (with wc_get_wildcard_postcodes
	 * expansion + WC range support like `90210...90220`), and City
	 * (against wc_tax_rate_locations).
	 *
	 * While WooCommerce re-applies an order's coupons (see
	 * prepare_coupon_order_rate()), a standard-class lookup for a line item
	 * with a TIC code gets that item's TIC rate under the same rate ID.
	 *
	 * ZipTax-managed rows persisted in wc_tax_rates (kept for order
	 * reporting) are always stripped from WooCommerce's matched rates.
	 * They only ever apply through the explicit injection below, so a
	 * stale row from a previous lookup can never tax a request the
	 * plugin did not calculate a rate for.
	 *
	 * @param array $matched_tax_rates Existing matched rates from WC_Tax.
	 * @param array $args              Location arguments (country, state, postcode, city, tax_class).
	 * @return array
	 */
	public function inject_tax_rate( $matched_tax_rates, $args ) {
		// Strip ZipTax-managed rows so they never apply on their own —
		// they only ever reach the customer through the explicit
		// injection below.
		$user_rates = $this->filter_to_user_defined_rates( $matched_tax_rates );

		// Order recalculation context for this exact location, otherwise
		// the cart context.
		$context = $this->get_order_context_for( $args );
		if ( null === $context ) {
			$context = array(
				'rate_data'         => $this->current_rate_data,
				'rate_id'           => $this->current_rate_id,
				'tax_shipping'      => $this->tax_shipping,
				'merchant_override' => $this->merchant_override,
			);
		}

		$rate_data         = $context['rate_data'];
		$rate_id           = $context['rate_id'];
		$merchant_override = $context['merchant_override'];

		// No API data and no precomputed override — nothing to inject;
		// only merchant rates may apply.
		if ( null === $rate_data && null === $merchant_override ) {
			return $user_rates;
		}

		$country = $args['country'] ?? '';
		if ( ! $this->is_supported_country( $country ) ) {
			return $user_rates;
		}

		$tax_class         = $args['tax_class'] ?? '';
		$is_standard_class = ( '' === $tax_class || 'standard' === $tax_class );

		// Standard class: a location-matched non-standard merchant row
		// (Reduced rate / Zero rate / custom) replaces the API rate.
		if ( $is_standard_class && $merchant_override ) {
			ZipTax_WooCommerce::log( sprintf(
				'Standard tax line: applying merchant override row %d (%s class) at %.4f%% for %s/%s/%s/%s',
				$merchant_override['id'],
				$merchant_override['class'],
				$merchant_override['rate_pct'],
				$args['country']  ?? '',
				$args['state']    ?? '',
				$args['postcode'] ?? '',
				$args['city']     ?? ''
			) );
			return array(
				$merchant_override['id'] => array(
					'rate'     => $merchant_override['rate_pct'],
					'label'    => $merchant_override['label'],
					'shipping' => $merchant_override['shipping'],
					'compound' => $merchant_override['compound'],
				),
			);
		}

		// Non-standard class: defer to whatever WC matched in this class.
		// If a merchant row exists for this class+location, return it.
		// Otherwise fall through to the API rate.
		if ( ! $is_standard_class ) {
			if ( ! empty( $user_rates ) ) {
				ZipTax_WooCommerce::log( sprintf(
					'Merchant %s rate matched for %s/%s/%s/%s — using rate IDs: %s',
					$tax_class,
					$args['country']  ?? '',
					$args['state']    ?? '',
					$args['postcode'] ?? '',
					$args['city']     ?? '',
					implode( ',', array_keys( $user_rates ) )
				) );
				return $user_rates;
			}
			ZipTax_WooCommerce::log( sprintf(
				'No merchant %s rate matched for %s/%s/%s/%s — falling back to API rate',
				$tax_class,
				$args['country']  ?? '',
				$args['state']    ?? '',
				$args['postcode'] ?? '',
				$args['city']     ?? ''
			) );
			// Fall through to the API rate injection below.
		}

		// API rate fallback. Requires a plugin row with a positive rate.
		if ( null === $rate_id || null === $rate_data ) {
			return $user_rates;
		}

		$sales_rate = (float) $rate_data['sales_tax_rate'];
		if ( $sales_rate <= 0 ) {
			return $user_rates;
		}

		$rate_pct = round( $sales_rate * 100, 4 );

		// While WooCommerce re-applies an order's coupons, back tax out of a
		// TIC product's discount at its TIC rate, like the cart does
		// (apply_tic_rates()) and calculate_taxes() will
		// (apply_order_item_tic_rate()).
		$coupon_item = $context['coupon_item'] ?? null;
		if ( $is_standard_class && ! empty( $context['coupon_discounts'] ) && $coupon_item instanceof WC_Order_Item_Product
			&& (int) $coupon_item->get_order_id() === $context['order_id'] ) {
			$tic = $this->get_order_item_tic_rate( $coupon_item, $context );
			if ( null !== $tic ) {
				ZipTax_WooCommerce::log( sprintf( 'Order #%d TIC %d: coupon discount on item %d uses rate %.4f', $context['order_id'], $tic['tic'], $coupon_item->get_id(), $tic['rate'] ) );
				$rate_pct = round( $tic['rate'] * 100, 4 );
			}
		}

		return array(
			$rate_id => array(
				'rate'     => $rate_pct,
				'label'    => __( 'Sales Tax', 'ziptax-sales-tax' ),
				'shipping' => $context['tax_shipping'] ? 'yes' : 'no',
				'compound' => 'no',
			),
		);
	}

	// ------------------------------------------------------------------
	// Hook: woocommerce_cart_totals_get_item_tax_rates
	// ------------------------------------------------------------------

	/**
	 * Swap in the TIC-specific rate for a cart item before WooCommerce
	 * calculates its taxes.
	 *
	 * Filters the rates WC_Cart_Totals uses for one item, so WooCommerce
	 * computes the item's subtotal, total and coupon taxes at the TIC rate
	 * with its own rules: rounding per line or once at subtotal
	 * (woocommerce_tax_round_at_subtotal), prices entered with or without
	 * tax, and the cart contents tax, total tax and total built from them.
	 * The cart then shows the same tax and total as the order path
	 * (apply_order_item_tic_rate()), which block checkout charges.
	 *
	 * Only adjusts items for which Zip Tax actually supplied the rate:
	 * taxable items in the standard tax class whose rates are keyed by our
	 * injected rate ID. Items routed to a merchant-defined rate (a
	 * location-matched override row, or a non-standard tax class) are left
	 * alone. The TIC rate replaces the rate value under the same rate ID,
	 * so line_tax_data stays keyed by our row. On API failure, or when the
	 * TIC rate equals the general rate, the rates are returned unchanged.
	 *
	 * @param array   $item_tax_rates Rates WooCommerce found for the item, keyed by rate ID.
	 * @param object  $item           WC_Cart_Totals item (product, tax_class, ...).
	 * @param WC_Cart $cart           Cart being calculated.
	 * @return array
	 */
	public function apply_tic_rates( $item_tax_rates, $item, $cart = null ) {
		if ( self::$is_calculating || ! is_array( $item_tax_rates ) || ! is_object( $item ) ) {
			return $item_tax_rates;
		}

		if ( null === $this->current_rate_id || null === $this->current_rate_data ) {
			return $item_tax_rates;
		}

		// Only rates keyed by our injected rate ID. If a merchant-defined
		// rate won for this location, the rates are keyed by that rate ID
		// and the item is left alone.
		$rate_id = $this->current_rate_id;
		if ( ! isset( $item_tax_rates[ $rate_id ] ) ) {
			return $item_tax_rates;
		}

		$product = $item->product ?? null;
		if ( ! $product instanceof WC_Product || ! $product->is_taxable() ) {
			return $item_tax_rates;
		}

		// Non-standard tax classes use merchant-defined rates as-is.
		$item_tax_class = $product->get_tax_class();
		if ( '' !== $item_tax_class && 'standard' !== $item_tax_class ) {
			return $item_tax_rates;
		}

		$tic = (int) $product->get_meta( '_ziptax_tic_code' );
		if ( $tic <= 0 ) {
			return $item_tax_rates;
		}

		$customer = WC()->customer;
		if ( ! $customer ) {
			return $item_tax_rates;
		}

		$sales_rate = (float) $this->current_rate_data['sales_tax_rate'];

		self::$is_calculating = true;

		try {
			// Cached per address and TIC by get_tax_rate().
			$tic_data = $this->get_tax_rate( $this->get_customer_address( $customer ), $tic );
			if ( ! $tic_data || ! isset( $tic_data['product_tax_rate'] ) ) {
				return $item_tax_rates; // Use the general rate.
			}

			$tic_rate = (float) $tic_data['product_tax_rate'];
			if ( abs( $tic_rate - $sales_rate ) < 0.000001 ) {
				return $item_tax_rates; // Same as general rate, no adjustment needed.
			}

			ZipTax_WooCommerce::log( sprintf( 'TIC %d: adjusting rate from %.4f to %.4f', $tic, $sales_rate, $tic_rate ) );

			$item_tax_rates[ $rate_id ]['rate'] = round( $tic_rate * 100, 4 );
		} catch ( Throwable $e ) {
			ZipTax_WooCommerce::log( sprintf( 'TIC %d: cart adjustment failed: %s', $tic, $e->getMessage() ), 'error' );
		} finally {
			self::$is_calculating = false;
		}

		return $item_tax_rates;
	}

	// ------------------------------------------------------------------
	// Hooks: order tax recalculation outside the cart
	// ------------------------------------------------------------------

	/**
	 * Resolve the ZipTax rate for an order before WooCommerce recalculates
	 * its taxes.
	 *
	 * Fires on woocommerce_order_before_calculate_taxes, i.e. for every
	 * WC_Abstract_Order::calculate_taxes() call: admin "Recalculate", and
	 * calculate_totals() from REST, other plugins and the Store API (block
	 * checkout). Without this, those lookups only had the cart's rate (or
	 * none at all): admin, REST and other-plugin recalculations got no
	 * ZipTax rate, and block checkout orders got the cart's rate without
	 * the per-item TIC adjustment.
	 *
	 * Runs the same flow as the cart (build_rate_context()) and stores the
	 * result as an order-scoped context with two separate addresses:
	 *   - address:  the rate address (with street): the order's shipping
	 *               address, or billing when the order has no shipping
	 *               country and it is not the Store API draft order built
	 *               from the cart (get_order_rate_address_type()). Used
	 *               for the API lookup and TIC lookups, so block checkout
	 *               charges the rate the cart displayed.
	 *   - location: what WooCommerce passes to find_rates() for this order
	 *               (get_order_tax_location()). Used only to match lookups
	 *               to this context in inject_tax_rate() and
	 *               apply_order_item_tic_rate().
	 *
	 * Skips (leaving WooCommerce's own result) when tax is disabled, the
	 * order is a refund or has no line items, WooCommerce's tax location
	 * is the store base (base setting or local pickup), the country is
	 * unsupported, the address is incomplete or the posted address is not
	 * saved (see report_unusable_order_address(): debug log, or a warning
	 * plus a private order note during admin order-items AJAX), or the
	 * API lookup fails. Never
	 * throws.
	 *
	 * @param array             $args  Location overrides passed to calculate_taxes().
	 * @param WC_Abstract_Order $order Order being recalculated.
	 */
	public function prepare_order_rate( $args, $order ) {
		$this->clear_order_context();

		if ( self::$is_calculating ) {
			return;
		}

		if ( ! wc_tax_enabled() ) {
			return;
		}

		// Refunds (WC_Order_Refund) are not WC_Order and keep their own taxes.
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( empty( $order->get_items() ) ) {
			return;
		}

		try {
			$args     = is_array( $args ) ? $args : array();
			$location = $this->get_order_tax_location( $args, $order );
			if ( null === $location ) {
				return;
			}

			$rate_type = $this->get_order_rate_address_type( $order );
			$address   = $this->get_order_rate_address( $order, $rate_type );

			if ( $this->posted_location_differs_from_saved( $args, $order, $rate_type ) ) {
				$this->report_unusable_order_address( $order, sprintf( 'Order #%d: the posted tax address differs from the saved order address; skipping ZipTax rate until the address is saved.', $order->get_id() ) );
				return;
			}

			// A saved address in an unsupported country is not an error. An
			// empty country means no address has been saved yet.
			$countries_supported = $this->is_supported_country( $address['country'] )
				&& $this->is_supported_country( (string) ( $location['country'] ?? '' ) );
			if ( '' !== $address['country'] && ! $countries_supported ) {
				ZipTax_WooCommerce::log( sprintf( 'Order #%d: unsupported country "%s", skipping ZipTax rate.', $order->get_id(), $address['country'] ) );
				return;
			}

			if ( '' === $address['country'] || ! $this->is_address_complete( $address ) ) {
				$this->report_unusable_order_address( $order, sprintf( 'Order #%d: order address incomplete, skipping ZipTax rate.', $order->get_id() ) );
				return;
			}

			ZipTax_WooCommerce::log( sprintf( '--- Resolving tax rate for order #%d ---', $order->get_id() ) );

			self::$is_calculating = true;
			try {
				$context = $this->build_rate_context( $address );
			} finally {
				self::$is_calculating = false;
			}

			if ( null === $context ) {
				ZipTax_WooCommerce::log( sprintf( 'Order #%d: no ZipTax rate available; WooCommerce rates left as-is.', $order->get_id() ), 'warning' );
				return;
			}

			$context['location'] = $this->normalize_location( $location );
			$context['address']  = $address;
			$context['order_id'] = (int) $order->get_id();

			$this->order_context = $context;

			// A rate applied, so a later address problem is reported again.
			if ( $order->get_id() && $order->get_meta( self::ADDRESS_NOTE_META ) ) {
				$order->delete_meta_data( self::ADDRESS_NOTE_META );
				$order->save_meta_data();
			}
		} catch ( Throwable $e ) {
			$this->order_context = null;
			ZipTax_WooCommerce::log( sprintf( 'Order #%d: rate lookup failed: %s', $order->get_id(), $e->getMessage() ), 'error' );
		}
	}

	/**
	 * Clear the order context when a different order starts calculating
	 * totals, or when the context was built for coupon discounts.
	 *
	 * Hooked to woocommerce_order_before_calculate_totals, so a context
	 * left behind by a calculate_taxes() call without calculate_totals()
	 * never carries over to another order, and a coupon-built context (see
	 * prepare_coupon_order_rate()) never outlives the coupon discount
	 * calculation, even when something threw before calculate_totals().
	 *
	 * @param bool              $and_taxes Whether taxes will be recalculated.
	 * @param WC_Abstract_Order $order     Order about to calculate totals.
	 */
	public function maybe_clear_order_context( $and_taxes, $order ) {
		if ( null === $this->order_context ) {
			return;
		}
		$order_id = ( is_object( $order ) && method_exists( $order, 'get_id' ) ) ? (int) $order->get_id() : 0;
		if ( $order_id !== $this->order_context['order_id'] || ! empty( $this->order_context['coupon_discounts'] ) ) {
			$this->clear_order_context();
		}
	}

	/**
	 * Resolve the order's ZipTax rate before WooCommerce backs tax out of
	 * its coupon discounts.
	 *
	 * Hooked to woocommerce_order_recalculate_coupons_coupon_object, which
	 * fires for each coupon inside WC_Abstract_Order::recalculate_coupons()
	 * (called by apply_coupon() and remove_coupon(): admin "Add coupon",
	 * REST coupon_lines, programmatic calls), before set_coupon_discount_amounts()
	 * and set_item_discount_amounts() look up the order's rates with
	 * WC_Tax::find_rates(). Those run before calculate_taxes(), so without
	 * this the lookups had no order context: the coupon's discount tax and,
	 * with prices entered inclusive of tax, the discounted line totals used
	 * the cart's rate or merchant-defined rates (often 0%). With no coupons
	 * there are no discounts and nothing to look up.
	 *
	 * Runs prepare_order_rate() with no location overrides (WooCommerce uses
	 * the saved address here) and marks the context as a coupon
	 * recalculation for inject_tax_rate(). The context is built once per
	 * recalculate_coupons() call: later coupons of the same call reuse it
	 * while the order's tax location and rate address still match it
	 * (coupon_context_matches()), otherwise it is rebuilt.
	 * recalculate_coupons() then calls calculate_totals( true ), whose
	 * woocommerce_order_before_calculate_totals drops the coupon-built
	 * context (maybe_clear_order_context()), so calculate_taxes() builds
	 * its own. When something throws in between, the marked context stays
	 * until the next calculate_totals() or cart calculation drops it, or a
	 * later coupon recalculation rebuilds it for a changed address.
	 *
	 * @param WC_Coupon|mixed   $coupon_object Coupon about to be re-applied (returned unchanged).
	 * @param string            $coupon_code   Coupon code.
	 * @param mixed             $coupon_item   WC_Order_Item_Coupon.
	 * @param WC_Abstract_Order $order         Order whose coupons are re-applied.
	 * @return WC_Coupon|mixed
	 */
	public function prepare_coupon_order_rate( $coupon_object, $coupon_code = '', $coupon_item = null, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			return $coupon_object;
		}

		// Already built for an earlier coupon of this recalculate_coupons()
		// call, for the same order and address.
		if ( null !== $this->order_context && ! empty( $this->order_context['coupon_discounts'] )
			&& (int) $order->get_id() === $this->order_context['order_id']
			&& $this->coupon_context_matches( $order ) ) {
			return $coupon_object;
		}

		$this->prepare_order_rate( array(), $order );

		if ( null !== $this->order_context ) {
			$this->order_context['coupon_discounts'] = true;
			$this->order_context['coupon_item']      = null;
		}

		return $coupon_object;
	}

	/**
	 * Whether the current order context still belongs to the order's
	 * current address: the tax location WooCommerce passes to find_rates()
	 * (get_order_tax_location(), no overrides) and the rate address
	 * (get_order_rate_address()) both match the ones it was built for.
	 *
	 * @param WC_Order $order Order whose coupons are re-applied.
	 * @return bool
	 */
	private function coupon_context_matches( $order ) {
		$location = $this->get_order_tax_location( array(), $order );
		if ( null === $location || ! $this->location_matches( $location, $this->order_context['location'] ) ) {
			return false;
		}

		$address = $this->get_order_rate_address( $order, $this->get_order_rate_address_type( $order ) );

		return $address === $this->order_context['address'];
	}

	/**
	 * Remember which order line item WooCommerce is discounting.
	 *
	 * Hooked to woocommerce_order_item_get_tax_class. Only records while
	 * the order context is marked as a coupon recalculation (see
	 * prepare_coupon_order_rate()). In set_coupon_discount_amounts() and
	 * set_item_discount_amounts() WooCommerce reads each item's tax class
	 * right before looking up its rates, so inject_tax_rate() can apply that
	 * item's TIC rate.
	 *
	 * @param string $tax_class Tax class (returned unchanged).
	 * @param mixed  $item      Order item.
	 * @return string
	 */
	public function track_coupon_item( $tax_class, $item = null ) {
		if ( null !== $this->order_context && ! empty( $this->order_context['coupon_discounts'] ) ) {
			$this->order_context['coupon_item'] = $item instanceof WC_Order_Item_Product ? $item : null;
		}
		return $tax_class;
	}

	/**
	 * Which stored address WooCommerce taxes the order on: "billing" or
	 * "shipping" per woocommerce_tax_based_on, with shipping falling back
	 * to billing when the order has no shipping country. Returns "base"
	 * for the base setting.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_wc_tax_address_type( $order ) {
		$tax_based_on = get_option( 'woocommerce_tax_based_on' );

		if ( 'shipping' === $tax_based_on && ! $order->get_shipping_country() ) {
			$tax_based_on = 'billing';
		}

		if ( 'base' === $tax_based_on ) {
			return 'base';
		}

		return 'billing' === $tax_based_on ? 'billing' : 'shipping';
	}

	/**
	 * Read an order's stored billing or shipping location fields.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  "billing" or "shipping".
	 * @return array Country, state, postcode, city.
	 */
	private function get_order_stored_location( $order, $type ) {
		return array(
			'country'  => (string) $order->{"get_{$type}_country"}(),
			'state'    => (string) $order->{"get_{$type}_state"}(),
			'postcode' => (string) $order->{"get_{$type}_postcode"}(),
			'city'     => (string) $order->{"get_{$type}_city"}(),
		);
	}

	/**
	 * The location WooCommerce will pass to find_rates() for this order,
	 * computed the way WC_Abstract_Order::get_tax_location() does:
	 *
	 *   - `woocommerce_tax_based_on` = billing or shipping; shipping falls
	 *     back to billing when the order has no shipping country.
	 *   - Country/state/postcode/city overrides in $args win (admin
	 *     "Recalculate" posts the values from the order screen).
	 *   - The result passes through `woocommerce_order_get_tax_location`
	 *     like WooCommerce's own location does (the Store API uses it to
	 *     return the customer's taxable address).
	 *
	 * Returns null (and logs) when the location resolves to the store
	 * base: the base setting, a local pickup shipping method (filters
	 * `woocommerce_apply_base_tax_for_local_pickup` and
	 * `woocommerce_local_pickup_methods`), or an empty country. Those
	 * orders keep WooCommerce's own result and the store address is never
	 * geocoded.
	 *
	 * Only used to match lookups to the order context; the rate itself
	 * comes from get_order_rate_address().
	 *
	 * @param array    $args  Location overrides passed to calculate_taxes().
	 * @param WC_Order $order Order.
	 * @return array|null Country, state, postcode, city, or null for the store base.
	 */
	private function get_order_tax_location( array $args, $order ) {
		$type = $this->get_wc_tax_address_type( $order );

		if ( 'base' === $type ) {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d: taxes are based on the store base address, skipping ZipTax rate.', $order->get_id() ) );
			return null;
		}

		if ( true === apply_filters( 'woocommerce_apply_base_tax_for_local_pickup', true ) ) {
			$local_pickup_methods = (array) apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );
			foreach ( $order->get_shipping_methods() as $shipping_item ) {
				if ( in_array( $shipping_item->get_method_id(), $local_pickup_methods, true ) ) {
					ZipTax_WooCommerce::log( sprintf( 'Order #%d: local pickup uses the store base address, skipping ZipTax rate.', $order->get_id() ) );
					return null;
				}
			}
		}

		$stored   = $this->get_order_stored_location( $order, $type );
		$location = wp_parse_args( array_intersect_key( $args, $stored ), $stored );

		if ( empty( $location['country'] ) ) {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d: no tax country, WooCommerce uses the store base address; skipping ZipTax rate.', $order->get_id() ) );
			return null;
		}

		/** This filter is documented in WooCommerce: WC_Abstract_Order::get_tax_location(). */
		$location = apply_filters( 'woocommerce_order_get_tax_location', $location, $order );

		return is_array( $location ) ? $location : null;
	}

	/**
	 * Which stored address the order's ZipTax rate is looked up for:
	 * "shipping" when the order has a shipping country, otherwise
	 * "billing".
	 *
	 * Exception: the Store API (block checkout) draft order built from
	 * the current cart (is_store_api_cart_order()) follows the cart's
	 * rule exactly. The cart uses the shipping address only and has no
	 * billing fallback (get_customer_address()), so that order uses
	 * "shipping" even when it is empty; with no shipping country it then
	 * gets no ZipTax rate, matching the cart. Every other order (admin,
	 * REST, other plugins, order-pay for existing orders) keeps the
	 * billing fallback.
	 *
	 * @param WC_Order $order Order.
	 * @return string "shipping" or "billing".
	 */
	private function get_order_rate_address_type( $order ) {
		if ( $order->get_shipping_country() || $this->is_store_api_cart_order( $order ) ) {
			return 'shipping';
		}
		return 'billing';
	}

	/**
	 * Whether the order is the Store API draft order built from the
	 * current cart: the session's `store_api_draft_order` ID, or an order
	 * created via "store-api" that is still in the `checkout-draft`
	 * status (both set by WooCommerce's Store API since before 8.0).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function is_store_api_cart_order( $order ) {
		$order_id = (int) $order->get_id();

		if ( $order_id && function_exists( 'WC' ) && WC()->session && (int) WC()->session->get( 'store_api_draft_order', 0 ) === $order_id ) {
			return true;
		}

		return 'store-api' === $order->get_created_via() && $order->has_status( 'checkout-draft' );
	}

	/**
	 * The address the order's ZipTax rate is looked up for, including the
	 * street lines for geocoding. See get_order_rate_address_type().
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  "shipping" or "billing".
	 * @return array Address with address_1, address_2, city, state, postcode, country.
	 */
	private function get_order_rate_address( $order, $type ) {
		return array(
			'address_1' => (string) $order->{"get_{$type}_address_1"}(),
			'address_2' => (string) $order->{"get_{$type}_address_2"}(),
			'city'      => (string) $order->{"get_{$type}_city"}(),
			'state'     => (string) $order->{"get_{$type}_state"}(),
			'postcode'  => (string) $order->{"get_{$type}_postcode"}(),
			'country'   => strtoupper( (string) $order->{"get_{$type}_country"}() ),
		);
	}

	/**
	 * Whether calculate_taxes() was given a location (admin "Recalculate"
	 * posts the order screen's country/state/postcode/city) that differs
	 * from the saved address the rate is looked up for, e.g. a new order
	 * whose address has not been saved yet. The saved street lines would
	 * not belong to that location, so no rate is resolved.
	 *
	 * The posted values are the fields of the address WooCommerce taxes
	 * on (billing on a billing-based store). They are only compared when
	 * that is also the rate address; otherwise the rate uses the saved
	 * rate address as-is and the posted values are not compared.
	 *
	 * @param array    $args      Location overrides passed to calculate_taxes().
	 * @param WC_Order $order     Order.
	 * @param string   $rate_type Rate address type, see get_order_rate_address_type().
	 * @return bool
	 */
	private function posted_location_differs_from_saved( array $args, $order, $rate_type ) {
		$posted = array_intersect_key( $args, array_flip( array( 'country', 'state', 'postcode', 'city' ) ) );
		if ( empty( $posted ) ) {
			return false;
		}

		$type = $this->get_wc_tax_address_type( $order );
		if ( 'base' === $type ) {
			return false;
		}

		if ( $type !== $rate_type ) {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d: rate uses the saved %s address; posted %s values not compared.', $order->get_id(), $rate_type, $type ) );
			return false;
		}

		$stored = $this->get_order_stored_location( $order, $type );

		return ! $this->location_matches( wp_parse_args( $posted, $stored ), $this->normalize_location( $stored ) );
	}

	/**
	 * Report that the order's address cannot be used for a ZipTax rate.
	 *
	 * During WooCommerce's admin order-items AJAX (see
	 * is_admin_order_recalculation()) it logs at warning level and adds a
	 * private order note telling the merchant to save the address and
	 * recalculate. The note is added once, tracked with the
	 * ADDRESS_NOTE_META order meta flag, which prepare_order_rate()
	 * removes when a ZipTax rate later applies. Everywhere else (Store
	 * API / block checkout hydration, REST, cron) it only logs at debug
	 * level.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $log_message Message for the log.
	 */
	private function report_unusable_order_address( $order, $log_message ) {
		if ( ! $this->is_admin_order_recalculation() || ! $order->get_id() ) {
			ZipTax_WooCommerce::log( $log_message );
			return;
		}

		ZipTax_WooCommerce::log( $log_message, 'warning' );

		if ( $order->get_meta( self::ADDRESS_NOTE_META ) ) {
			return;
		}

		$order->add_order_note( __( 'ZipTax could not calculate sales tax because the order address is incomplete or not saved. Save the order address, then click Recalculate.', 'ziptax-sales-tax' ) );
		$order->update_meta_data( self::ADDRESS_NOTE_META, 'yes' );
		$order->save_meta_data();
	}

	/**
	 * Whether this request is a merchant recalculating an order from the
	 * order edit screen: an admin request (not REST) by a user who can
	 * edit orders, running one of WooCommerce's order-items AJAX actions
	 * (ADMIN_ORDER_AJAX_ACTIONS). Front-end wc-ajax and Action Scheduler
	 * runs never qualify.
	 *
	 * @return bool
	 */
	private function is_admin_order_recalculation() {
		if ( ! is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return false;
		}

		// WooCommerce verified the nonce before running the action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		return in_array( $action, self::ADMIN_ORDER_AJAX_ACTIONS, true );
	}

	/**
	 * Return the order context when a tax lookup is for its location.
	 *
	 * Returns null otherwise; callers then fall back to the cart state
	 * (inject_tax_rate()) or do nothing (apply_order_item_tic_rate()).
	 *
	 * @param mixed $args woocommerce_find_rates / item location arguments.
	 * @return array|null
	 */
	private function get_order_context_for( $args ) {
		if ( null === $this->order_context || ! is_array( $args ) ) {
			return null;
		}
		if ( ! $this->location_matches( $args, $this->order_context['location'] ) ) {
			return null;
		}
		return $this->order_context;
	}

	/**
	 * Apply a TIC-specific rate to an order line item after WooCommerce
	 * calculated its taxes.
	 *
	 * Order counterpart of apply_tic_rates(), with the same rules: only
	 * product items in the standard tax class whose taxes were keyed by
	 * the order context's ZipTax rate ID are adjusted, so items taxed by a
	 * merchant row (override or class-specific) are left alone. When the
	 * product has a TIC code and the API returns a different
	 * product_tax_rate, the item's total and subtotal taxes are
	 * recalculated at that rate with WC_Tax::calc_tax(), keyed by the same
	 * rate ID, and rounded the way WooCommerce rounds line taxes (see the
	 * comment below). update_taxes() then sums them into the order tax
	 * lines.
	 *
	 * On API failure the item keeps the general rate.
	 *
	 * @param WC_Order_Item $item              Item whose taxes were just calculated.
	 * @param array         $calculate_tax_for Location the taxes were calculated for.
	 */
	public function apply_order_item_tic_rate( $item, $calculate_tax_for ) {
		if ( self::$is_calculating || null === $this->order_context ) {
			return;
		}

		if ( ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		$context = $this->get_order_context_for( $calculate_tax_for );
		if ( null === $context || null === $context['rate_id'] ) {
			return;
		}

		$rate_id = $context['rate_id'];
		$taxes   = $item->get_taxes();
		if ( ! isset( $taxes['total'][ $rate_id ] ) ) {
			return;
		}

		$tic_info = $this->get_order_item_tic_rate( $item, $context );
		if ( null === $tic_info ) {
			return; // Keep the general rate.
		}

		$tic        = $tic_info['tic'];
		$tic_rate   = $tic_info['rate'];
		$sales_rate = (float) $context['rate_data']['sales_tax_rate'];

		self::$is_calculating = true;

		try {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d TIC %d: adjusting item %d rate from %.4f to %.4f', $context['order_id'], $tic, $item->get_id(), $sales_rate, $tic_rate ) );

			$tic_rates = array(
				$rate_id => array(
					'rate'     => round( $tic_rate * 100, 4 ),
					'label'    => __( 'Sales Tax', 'ziptax-sales-tax' ),
					'shipping' => $context['tax_shipping'] ? 'yes' : 'no',
					'compound' => 'no',
				),
			);

			$total_taxes    = WC_Tax::calc_tax( $item->get_total(), $tic_rates, false );
			$subtotal_taxes = WC_Tax::calc_tax( $item->get_subtotal(), $tic_rates, false );

			// Round like WooCommerce rounds line taxes, so block checkout
			// orders match the cart (apply_tic_rates() has WooCommerce
			// calculate TIC items at the TIC rate). With "round tax at
			// subtotal" off (the default), each line is rounded, as
			// update_taxes() does. With it on, line taxes stay unrounded
			// and the order total is rounded once, like the cart.
			if ( 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
				$total_taxes    = array_map( 'wc_round_tax_total', $total_taxes );
				$subtotal_taxes = array_map( 'wc_round_tax_total', $subtotal_taxes );
			}

			$item->set_taxes( array(
				'total'    => $total_taxes,
				'subtotal' => $subtotal_taxes,
			) );
		} catch ( Throwable $e ) {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d TIC %d: adjustment failed: %s', $context['order_id'], $tic, $e->getMessage() ), 'error' );
		} finally {
			self::$is_calculating = false;
		}
	}

	/**
	 * The TIC-specific rate for an order line item in an order context.
	 *
	 * Shared by apply_order_item_tic_rate() and the coupon discount lookups
	 * in inject_tax_rate(). Returns null, so the item keeps the general
	 * rate, when the item is not in the standard tax class, its product has
	 * no TIC code, the API lookup fails or the TIC rate equals the general
	 * rate, or when called during another rate calculation.
	 *
	 * @param WC_Order_Item_Product $item    Order line item.
	 * @param array                 $context Order context.
	 * @return array|null Array with tic (int) and rate (float, decimal), or null.
	 */
	private function get_order_item_tic_rate( $item, array $context ) {
		if ( self::$is_calculating ) {
			return null;
		}

		$item_tax_class = $item->get_tax_class();
		if ( '' !== $item_tax_class && 'standard' !== $item_tax_class ) {
			return null;
		}

		$product = $item->get_product();
		if ( ! $product ) {
			return null;
		}

		$tic = (int) $product->get_meta( '_ziptax_tic_code' );
		if ( $tic <= 0 ) {
			return null;
		}

		$sales_rate = (float) $context['rate_data']['sales_tax_rate'];

		self::$is_calculating = true;

		try {
			$tic_data = $this->get_tax_rate( $context['address'], $tic );
			if ( ! $tic_data || ! isset( $tic_data['product_tax_rate'] ) ) {
				return null;
			}

			$tic_rate = (float) $tic_data['product_tax_rate'];
			if ( abs( $tic_rate - $sales_rate ) < 0.000001 ) {
				return null; // Same as general rate, no adjustment needed.
			}

			return array(
				'tic'  => $tic,
				'rate' => $tic_rate,
			);
		} catch ( Throwable $e ) {
			ZipTax_WooCommerce::log( sprintf( 'Order #%d TIC %d: rate lookup failed: %s', $context['order_id'], $tic, $e->getMessage() ), 'error' );
			return null;
		} finally {
			self::$is_calculating = false;
		}
	}

	// ------------------------------------------------------------------
	// Hook: woocommerce_checkout_create_order_line_item
	// ------------------------------------------------------------------

	/**
	 * Transfer per-item tax data to order line items during checkout.
	 *
	 * @param WC_Order_Item_Product $item
	 * @param string                $cart_key
	 * @param array                 $values
	 * @param WC_Order              $order
	 */
	public function set_order_line_item_tax( $item, $cart_key, $values, $order ) {
		if ( isset( $values['line_tax_data'] ) ) {
			$item->set_taxes( $values['line_tax_data'] );
		}
	}
}
