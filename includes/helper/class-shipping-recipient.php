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
