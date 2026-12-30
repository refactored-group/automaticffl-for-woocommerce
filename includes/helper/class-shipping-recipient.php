<?php
/**
 * Recipient supplied by the Automatic FFL map for a single dealer selection.
 *
 * @package AutomaticFFL
 */

namespace RefactoredGroup\AutomaticFFL\Helper;

defined( 'ABSPATH' ) || exit;

class Shipping_Recipient {
	/**
	 * The map supplies actual names only after a pick. Read the store switch
	 * once per checkout page so both renderers know whether to ask for names.
	 * An unavailable setting leaves the shopper fields usable until the pick.
	 */
	public static function enabled_for_checkout(): bool {
		static $enabled = array();

		if ( ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' )
			|| ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ! Config::get_store_hash() || ! Config::get_google_maps_api_key() ) {
			return false;
		}

		$url = Config::get_ffl_store_url();
		if ( ! isset( $enabled[ $url ] ) ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'             => 2,
					'redirection'         => 0,
					'limit_response_size' => 65536,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			$enabled[ $url ] = false;
			if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
				$store = json_decode( wp_remote_retrieve_body( $response ), true );
				$enabled[ $url ] = true === ( $store['use_generic_ffl_recipient_name'] ?? false );
			}
		}

		return $enabled[ $url ];
	}

	/**
	 * Return a shipping override, an empty array for customer naming, or null
	 * for an incomplete selection. Only an explicit empty company paired with
	 * both resolved names means the dealer is already on the recipient line.
	 *
	 * @param array $data   Current checkout fields.
	 * @param bool  $blocks Whether the fields use Store API extension keys.
	 * @return array|null
	 */
	public static function from_selection( array $data, $blocks = false ) {
		$first   = $blocks ? 'fflRecipientFirstName' : 'ffl_recipient_first_name';
		$last    = $blocks ? 'fflRecipientLastName' : 'ffl_recipient_last_name';
		$company = $blocks ? 'fflCompanyName' : 'ffl_company_name';

		if ( ! isset( $data[ $company ] ) ) {
			return null;
		}

		$recipient = array();
		foreach ( array( 'first_name' => $first, 'last_name' => $last, 'company' => $company ) as $field => $key ) {
			$value = array_key_exists( $key, $data ) ? $data[ $key ] : '';
			if ( ! is_string( $value ) ) {
				return null;
			}
			$recipient[ $field ] = sanitize_text_field( $value );
			if ( '' !== trim( $value ) && '' === $recipient[ $field ] ) {
				return null;
			}
		}

		if ( '' === $recipient['first_name'] && '' === $recipient['last_name'] ) {
			return '' === $recipient['company'] ? null : array();
		}
		if ( '' === $recipient['first_name'] || '' === $recipient['last_name'] ) {
			return null;
		}
		return $recipient;
	}
}
