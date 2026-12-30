<?php
/**
 * The messages quoted in readme.txt's FAQ must appear verbatim in src/, so the FAQ cannot drift from the code.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use WP_UnitTestCase;

/**
 * Every double-quoted sentence in the FAQ section is found in a PHP file under src/.
 */
class ReadmeMessagesTest extends WP_UnitTestCase {

	private const MIN_LENGTH = 20;

	public function test_every_quoted_faq_message_appears_verbatim_in_src() {
		$root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of this repo, read in a test.
		$readme  = (string) file_get_contents( $root . '/readme.txt' );
		$faq     = $this->faq_section( $readme );
		$src     = $this->src_text( $root . '/src' );
		$missing = array();

		$messages = $this->quoted_messages( $faq );
		$this->assertNotEmpty( $messages, 'The FAQ should quote at least one message.' );

		foreach ( $messages as $message ) {
			if ( false === strpos( $src, $message ) ) {
				$missing[] = $message;
			}
		}

		$this->assertSame( array(), $missing, "These FAQ messages are not in src/:\n- " . implode( "\n- ", $missing ) );
	}

	/**
	 * The text between the FAQ heading and the Privacy heading.
	 *
	 * @param string $readme The whole readme.txt.
	 */
	private function faq_section( string $readme ): string {
		$start = strpos( $readme, '== Frequently Asked Questions ==' );
		$end   = strpos( $readme, '== Privacy ==' );
		if ( false === $start || false === $end || $end < $start ) {
			$this->fail( 'readme.txt has no FAQ section between the FAQ and Privacy headings.' );
		}
		return substr( $readme, $start, $end - $start );
	}

	/**
	 * Double-quoted text that is a sentence: at least MIN_LENGTH characters and ending in . ? or !.
	 *
	 * @param string $faq The FAQ section.
	 * @return string[] In readme order, without repeats.
	 */
	private function quoted_messages( string $faq ): array {
		preg_match_all( '/"([^"\r\n]+)"/', $faq, $matches );
		$messages = array();
		foreach ( $matches[1] as $text ) {
			if ( strlen( $text ) >= self::MIN_LENGTH && preg_match( '/[.?!]$/', $text ) && ! in_array( $text, $messages, true ) ) {
				$messages[] = $text;
			}
		}
		return $messages;
	}

	/**
	 * All PHP source under $dir as one string, with \'-escaped quotes in PHP strings decoded.
	 *
	 * @param string $dir A directory to search.
	 */
	private function src_text( string $dir ): string {
		$text     = '';
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir ) );
		foreach ( $iterator as $file ) {
			if ( 'php' === $file->getExtension() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file of this repo, read in a test.
				$text .= str_replace( "\\'", "'", (string) file_get_contents( $file->getPathname() ) ) . "\n";
			}
		}
		return $text;
	}
}
