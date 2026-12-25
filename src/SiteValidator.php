<?php
/**
 * Job site fields, locale rules and caps (SPEC §8 F1, §9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Turns a posted form into clean fields or per-field errors. No HTML, no writes.
 */
final class SiteValidator {

	/**
	 * Character limits from SPEC F1's field table, by column.
	 */
	const LIMITS = array(
		'name'      => 100,
		'reference' => 50,
		'company'   => 100,
		'address_1' => 200,
		'address_2' => 200,
		'city'      => 100,
		'state'     => 100,
		'postcode'  => 20,
	);

	/**
	 * WooCommerce address fields a job site uses (never names or phone: a job site is a place).
	 */
	const ADDRESS_FIELDS = array( 'company', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode' );

	/**
	 * The form's fields in order, keyed by our column names.
	 *
	 * @param string $country Two-letter country code.
	 * @return array<string,array<string,mixed>>
	 */
	public static function fields( string $country ): array {
		$fields = array(
			'name'      => array(
				'label'     => __( 'Job site name', 'performant-customer-portal-for-woocommerce' ),
				'required'  => true,
				'type'      => 'text',
				'input'     => 'perfportal_name',
				'maxlength' => self::LIMITS['name'],
			),
			'reference' => array(
				'label'     => __( 'Your reference (job or PO number)', 'performant-customer-portal-for-woocommerce' ),
				'required'  => false,
				'type'      => 'text',
				'input'     => 'perfportal_reference',
				'maxlength' => self::LIMITS['reference'],
			),
		);
		$wc     = WC()->countries->get_address_fields( $country, 'shipping_' );
		foreach ( self::ADDRESS_FIELDS as $column ) {
			$key = 'shipping_' . $column;
			if ( ! isset( $wc[ $key ] ) ) {
				continue;
			}
			$field          = $wc[ $key ];
			$field['input'] = $key;
			if ( isset( self::LIMITS[ $column ] ) ) {
				$field['maxlength'] = self::LIMITS[ $column ];
			}
			if ( 'state' === $column ) {
				$states = WC()->countries->get_states( $country );
				if ( is_array( $states ) && $states ) {
					$field['options'] = $states;
				}
			}
			$fields[ $column ] = $field;
		}
		return $fields;
	}

	/**
	 * Clean the posted values and check them.
	 *
	 * @param array<string,mixed> $post        Posted data.
	 * @param int                 $customer_id Customer id.
	 * @param int                 $except_id   The job site being edited.
	 * @param array<int,string>   $names       Lower-case names already taken, read once (an import); null asks the database.
	 * @return array{fields: array<string,string>, errors: array<string,string>}
	 */
	public static function validate( array $post, int $customer_id, int $except_id = 0, ?array $names = null ): array {
		$values = array();
		foreach ( self::inputs() as $column => $input ) {
			$values[ $column ] = isset( $post[ $input ] ) && is_scalar( $post[ $input ] ) ? trim( (string) wc_clean( wp_unslash( $post[ $input ] ) ) ) : '';
		}
		$values['country'] = strtoupper( $values['country'] );
		$defs              = self::fields( $values['country'] );
		$errors            = array();

		foreach ( array( 'name', 'reference', 'company' ) as $column ) {
			$error = self::text_error( $column, $values[ $column ], $defs );
			if ( '' === $error && 'name' === $column && ( null === $names ? SiteRepository::name_in_use( $customer_id, $values['name'], $except_id ) : in_array( mb_strtolower( $values['name'] ), $names, true ) ) ) {
				/* translators: %s: the job site name as entered. */
				$error = sprintf( __( 'You already have a job site called “%s”.', 'performant-customer-portal-for-woocommerce' ), $values['name'] );
			}
			if ( '' !== $error ) {
				$errors[ $column ] = $error;
			}
		}

		if ( '' === $values['country'] || ! array_key_exists( $values['country'], WC()->countries->get_shipping_countries() ) ) {
			$errors['country'] = __( 'Choose a country the store delivers to.', 'performant-customer-portal-for-woocommerce' );
		} else {
			$errors += self::address_errors( $values, $defs );
			if ( '' !== $values['postcode'] && ! isset( $errors['postcode'] ) ) {
				$values['postcode'] = wc_format_postcode( $values['postcode'], $values['country'] );
			}
		}
		return array(
			'fields' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Which cap stops a new job site: '', 'customer' or 'store'. The store is counted only when the customer is under their cap.
	 *
	 * @param int $customer_id Customer id.
	 */
	public static function cap_reached( int $customer_id ): string {
		if ( SiteRepository::counts_for_customer( $customer_id )['total'] >= self::customer_cap() ) {
			return 'customer';
		}
		return SiteRepository::store_count() >= self::store_cap() ? 'store' : '';
	}

	/**
	 * Job sites one customer may have, of any status.
	 */
	public static function customer_cap(): int {
		return (int) apply_filters( 'perfportal_max_sites_per_customer', 200 );
	}

	/**
	 * Job sites the store may have in all.
	 */
	public static function store_cap(): int {
		return (int) apply_filters( 'perfportal_max_sites', 100000 );
	}

	/**
	 * Why an archived job site can't be restored: its name is now used by an active one.
	 *
	 * @param array<string,mixed> $site        The job site.
	 * @param int                 $customer_id Customer id.
	 */
	public static function restore_error( array $site, int $customer_id ): string {
		$name = (string) ( $site['name'] ?? '' );
		if ( ! SiteRepository::name_in_use( $customer_id, $name, (int) ( $site['id'] ?? 0 ) ) ) {
			return '';
		}
		/* translators: %s: the job site name. */
		return sprintf( __( 'You already have an active job site called “%s”. Rename one first.', 'performant-customer-portal-for-woocommerce' ), $name );
	}

	/**
	 * A CSV row as the posted form would have sent it, for validate(). The slashes are added back because
	 * validate() removes them, as it does for a real POST.
	 *
	 * @param array<string,string> $row One row of the file, by column name.
	 * @return array<string,string>
	 */
	public static function post_from_row( array $row ): array {
		$post = array();
		foreach ( self::inputs() as $column => $input ) {
			$post[ $input ] = wp_slash( (string) ( $row[ $column ] ?? '' ) );
		}
		return $post;
	}

	/**
	 * Posted input name for each column.
	 *
	 * @return array<string,string>
	 */
	private static function inputs(): array {
		$inputs = array(
			'name'      => 'perfportal_name',
			'reference' => 'perfportal_reference',
		);
		foreach ( self::ADDRESS_FIELDS as $column ) {
			$inputs[ $column ] = 'shipping_' . $column;
		}
		return $inputs;
	}

	/**
	 * Required and length errors for a plain text column ('' when fine).
	 *
	 * @param string                            $column Column.
	 * @param string                            $value  Value.
	 * @param array<string,array<string,mixed>> $defs   Field definitions.
	 */
	private static function text_error( string $column, string $value, array $defs ): string {
		$label = isset( $defs[ $column ]['label'] ) ? (string) $defs[ $column ]['label'] : $column;
		if ( '' === $value ) {
			if ( 'name' === $column ) {
				return __( 'Enter a name for the job site.', 'performant-customer-portal-for-woocommerce' );
			}
			if ( in_array( $column, array( 'address_1', 'city' ), true ) ) {
				/* translators: %s: the field's label in lower case. */
				return sprintf( __( 'Enter the %s.', 'performant-customer-portal-for-woocommerce' ), mb_strtolower( $label ) );
			}
			return '';
		}
		if ( isset( self::LIMITS[ $column ] ) && mb_strlen( $value ) > self::LIMITS[ $column ] ) {
			/* translators: 1: field label, 2: character limit. */
			return sprintf( __( '%1$s can be at most %2$d characters.', 'performant-customer-portal-for-woocommerce' ), $label, self::LIMITS[ $column ] );
		}
		return '';
	}

	/**
	 * Errors for the address columns once the country is known good.
	 *
	 * @param array<string,string>              $values Cleaned values.
	 * @param array<string,array<string,mixed>> $defs   Field definitions.
	 * @return array<string,string>
	 */
	private static function address_errors( array $values, array $defs ): array {
		$errors = array();
		foreach ( array( 'address_1', 'address_2', 'city' ) as $column ) {
			$error = self::text_error( $column, $values[ $column ], $defs );
			if ( '' !== $error ) {
				$errors[ $column ] = $error;
			}
		}

		$country  = $values['country'];
		$state    = $values['state'];
		$states   = WC()->countries->get_states( $country );
		$required = ! empty( $defs['state']['required'] );
		if ( ( '' === $state && $required ) || ( '' !== $state && is_array( $states ) && $states && ! array_key_exists( $state, $states ) ) ) {
			$errors['state'] = __( 'Choose a state or county.', 'performant-customer-portal-for-woocommerce' );
		} elseif ( mb_strlen( $state ) > self::LIMITS['state'] ) {
			$errors['state'] = self::text_error( 'state', $state, $defs );
		}

		$postcode = $values['postcode'];
		$required = ! empty( $defs['postcode']['required'] );
		if ( ( '' === $postcode && $required ) || ( '' !== $postcode && ! \WC_Validation::is_postcode( $postcode, $country ) ) ) {
			$errors['postcode'] = __( 'Enter a valid postcode.', 'performant-customer-portal-for-woocommerce' );
		}
		return $errors;
	}
}
