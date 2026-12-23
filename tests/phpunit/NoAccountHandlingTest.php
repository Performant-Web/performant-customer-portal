<?php
/**
 * The plugin never handles accounts (SPEC §6.4, §12 "Must never 4"): a static check of the code.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use WP_UnitTestCase;

/**
 * Tokenises what ships and fails on a call to a function that makes or logs in an account.
 */
class NoAccountHandlingTest extends WP_UnitTestCase {

	private const FORBIDDEN = array( 'wp_insert_user', 'wp_set_password', 'add_role', 'wp_signon' );

	/**
	 * Every shipped PHP file.
	 *
	 * @return string[]
	 */
	private function files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/performant-customer-portal-for-woocommerce.php', $root . '/uninstall.php' );
		foreach ( array( 'src', 'templates' ) as $dir ) {
			if ( ! is_dir( $root . '/' . $dir ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}
		return array_values( array_filter( $files, 'is_file' ) );
	}

	/**
	 * Calls to the forbidden functions in one source string, as "line: name".
	 *
	 * @param string $code PHP source.
	 * @return string[]
	 */
	private function breaches( string $code ): array {
		$tokens = token_get_all( $code );
		$found  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_STRING !== $tokens[ $i ][0] || ! in_array( strtolower( $tokens[ $i ][1] ), self::FORBIDDEN, true ) ) {
				continue;
			}
			$next = $i + 1;
			while ( $next < $count && is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
				++$next;
			}
			$prev = $i - 1;
			while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && T_WHITESPACE === $tokens[ $prev ][0] ) {
				--$prev;
			}
			$is_call       = '(' === ( $tokens[ $next ] ?? '' );
			$is_definition = $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true );
			if ( $is_call && ! $is_definition ) {
				$found[] = $tokens[ $i ][2] . ': ' . $tokens[ $i ][1];
			}
		}
		return $found;
	}

	public function test_the_code_never_creates_or_signs_in_an_account(): void {
		$files = $this->files();
		$this->assertNotEmpty( $files );
		$found = array();
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A local file.
			foreach ( $this->breaches( $code ) as $breach ) {
				$found[] = basename( dirname( $file ) ) . '/' . basename( $file ) . ':' . $breach;
			}
		}
		$this->assertSame( array(), $found, 'Account handling found (SPEC §6.4).' );
	}

	public function test_the_check_sees_a_call_and_ignores_comments_and_strings(): void {
		$this->assertSame( array( '3: add_role' ), $this->breaches( "<?php\n// wp_signon( 1 );\nadd_role( 'x', 'X' );\n\$a = 'wp_set_password( 1 )';" ) );
	}
}
