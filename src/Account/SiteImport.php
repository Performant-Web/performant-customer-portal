<?php
/**
 * Importing job sites from a CSV file (SPEC §8 F9, import).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Account;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\SiteCsv;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;

/**
 * Checks the whole file first and adds nothing unless every row passes. The file is read into memory from PHP's
 * temp upload and never stored. Every row is a new active job site of the session's customer.
 */
final class SiteImport {

	const MAX_BYTES    = 102400;
	const MAX_ROWS     = 200;
	const MAX_MESSAGES = 20;
	const REQUIRED     = array( 'name', 'address_1', 'city', 'country' );

	/**
	 * Hook the handler in: after NoCache (1) and Endpoint::resolve() (5), before SiteForms (10).
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ), 9 );
	}

	/**
	 * Act only on a logged-in customer's import POST to our endpoint.
	 */
	public static function maybe_handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification -- The nonce is verified in handle(), once we know the request is ours.
		if ( 'POST' !== $method || ! isset( $_POST['perfportal_action'] ) || 'import' !== $_POST['perfportal_action'] ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( Endpoint::KEY ) || ! Settings::enabled_for_user( $user_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked in handle(); the file is read, never trusted, there.
		$result = self::handle( $user_id, wp_unslash( $_POST ), isset( $_FILES['perfportal_file'] ) && is_array( $_FILES['perfportal_file'] ) ? $_FILES['perfportal_file'] : array() );
		if ( $result['imported'] > 0 ) {
			/* translators: %d: number of job sites added. */
			wc_add_notice( sprintf( _n( '%d job site imported.', '%d job sites imported.', $result['imported'], 'performant-customer-portal-for-woocommerce' ), $result['imported'] ) );
			wp_safe_redirect( Endpoint::url() );
			exit;
		}
		foreach ( $result['errors'] as $error ) {
			wc_add_notice( $error, 'error' );
		}
		wp_safe_redirect( Endpoint::url( 'import/' ) );
		exit;
	}

	/**
	 * Check the nonce and the file, then add the rows.
	 *
	 * @param int                 $customer_id Customer id, from the session.
	 * @param array<string,mixed> $post        Unslashed POST data.
	 * @param array<string,mixed> $file        The $_FILES entry.
	 * @param bool                $uploaded    Whether to require a real upload (tests pass false).
	 * @return array{imported: int, errors: array<int,string>} How many were added, or why none were.
	 */
	public static function handle( int $customer_id, array $post, array $file, bool $uploaded = true ): array {
		$nonce = isset( $post['perfportal_nonce'] ) && is_string( $post['perfportal_nonce'] ) ? $post['perfportal_nonce'] : '';
		if ( ! wp_verify_nonce( $nonce, SitesPage::NONCE ) ) {
			return self::refuse( __( 'This page has expired. Please try again.', 'performant-customer-portal-for-woocommerce' ) );
		}
		if ( ! Lifecycle::ready() ) {
			return self::refuse( __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ) );
		}
		$read = self::read_upload( $file, $uploaded );
		if ( '' !== $read['error'] ) {
			return self::refuse( $read['error'] );
		}
		$parsed = SiteCsv::read( $read['contents'] );
		if ( array_diff( self::REQUIRED, $parsed['header'] ) || ! $parsed['rows'] ) {
			return self::refuse( self::unusable() );
		}
		if ( count( $parsed['rows'] ) > self::MAX_ROWS ) {
			return self::refuse( __( 'A file can have at most 200 rows.', 'performant-customer-portal-for-woocommerce' ) );
		}
		return self::add( $customer_id, $parsed['rows'] );
	}

	/**
	 * Check the caps and every row, then add them with one INSERT.
	 *
	 * @param int                             $customer_id Customer id.
	 * @param array<int,array<string,string>> $rows        The file's rows.
	 * @return array{imported: int, errors: array<int,string>}
	 */
	private static function add( int $customer_id, array $rows ): array {
		$context = SiteRepository::import_context( $customer_id );
		$room    = SiteValidator::customer_cap() - $context['total'];
		if ( count( $rows ) > $room ) {
			/* translators: 1: how many more job sites the customer can add, 2: how many rows the file has. */
			return self::refuse( sprintf( __( 'You can add %1$d more job sites; this file has %2$d.', 'performant-customer-portal-for-woocommerce' ), max( 0, $room ), count( $rows ) ) );
		}
		if ( $context['store'] >= SiteValidator::store_cap() ) {
			return self::refuse( __( "Job sites can't be added right now. Please contact the store.", 'performant-customer-portal-for-woocommerce' ) );
		}
		$names  = $context['names'];
		$errors = array();
		$clean  = array();
		foreach ( $rows as $i => $row ) {
			$checked = SiteValidator::validate( SiteValidator::post_from_row( $row ), $customer_id, 0, $names );
			foreach ( $checked['errors'] as $message ) {
				/* translators: 1: row number in the file, 2: what is wrong. */
				$errors[] = sprintf( __( 'Row %1$d: %2$s', 'performant-customer-portal-for-woocommerce' ), $i + 1, $message );
			}
			$names[] = mb_strtolower( $checked['fields']['name'] );
			$clean[] = $checked['fields'];
		}
		if ( $errors ) {
			$more = count( $errors ) - self::MAX_MESSAGES;
			$out  = array_slice( $errors, 0, self::MAX_MESSAGES );
			if ( $more > 0 ) {
				/* translators: %d: how many more problems there are. */
				$out[] = sprintf( __( 'and %d more', 'performant-customer-portal-for-woocommerce' ), $more );
			}
			return array(
				'imported' => 0,
				'errors'   => $out,
			);
		}
		$ids = SiteRepository::insert_many( $customer_id, $clean );
		if ( ! $ids ) {
			return self::refuse( __( "Job sites aren't available right now. Please try again later.", 'performant-customer-portal-for-woocommerce' ) );
		}
		return array(
			'imported' => count( $ids ),
			'errors'   => array(),
		);
	}

	/**
	 * The upload's contents, or the text to show. Reads the temp file once; it is not copied anywhere.
	 *
	 * @param array<string,mixed> $file     The $_FILES entry.
	 * @param bool                $uploaded Whether to require a real upload.
	 * @return array{contents: string, error: string}
	 */
	private static function read_upload( array $file, bool $uploaded ): array {
		$none = array(
			'contents' => '',
			'error'    => __( 'Choose a CSV file to import.', 'performant-customer-portal-for-woocommerce' ),
		);
		$code = isset( $file['error'] ) && is_scalar( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_NO_FILE === $code || empty( $file['tmp_name'] ) || ! is_string( $file['tmp_name'] ) ) {
			return $none;
		}
		$bad = array(
			'contents' => '',
			'error'    => self::unusable(),
		);
		if ( UPLOAD_ERR_INI_SIZE === $code || UPLOAD_ERR_FORM_SIZE === $code ) {
			return $bad;
		}
		if ( UPLOAD_ERR_OK !== $code || ( $uploaded && ! is_uploaded_file( $file['tmp_name'] ) ) ) {
			return array(
				'contents' => '',
				'error'    => __( "The file couldn't be uploaded. Please try again.", 'performant-customer-portal-for-woocommerce' ),
			);
		}
		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
		if ( ! str_ends_with( strtolower( $name ), '.csv' ) || (int) filesize( $file['tmp_name'] ) > self::MAX_BYTES ) {
			return $bad;
		}
		$contents = (string) file_get_contents( $file['tmp_name'], false, null, 0, self::MAX_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- PHP's own temp upload, read once.
		if ( strlen( $contents ) > self::MAX_BYTES || ! mb_check_encoding( $contents, 'UTF-8' ) ) {
			return $bad;
		}
		return array(
			'contents' => $contents,
			'error'    => '',
		);
	}

	/**
	 * The text for a file that is the wrong kind.
	 */
	private static function unusable(): string {
		return __( "This file can't be imported. Use a CSV exported from this page, up to 100 KB, with the columns name, address_1, city and country.", 'performant-customer-portal-for-woocommerce' );
	}

	/**
	 * A refusal with one text.
	 *
	 * @param string $error The text.
	 * @return array{imported: int, errors: array<int,string>}
	 */
	private static function refuse( string $error ): array {
		return array(
			'imported' => 0,
			'errors'   => array( $error ),
		);
	}
}
