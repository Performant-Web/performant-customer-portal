<?php
/**
 * The few WP-CLI functions we call; WP-CLI has no stubs here (no new dependency).
 *
 * @package Performant\CustomerPortal
 */

namespace {
	class WP_CLI { // phpcs:ignore
		/**
		 * @param string $name Command name.
		 * @param mixed  $command Callable.
		 * @param array<string,mixed> $args Options.
		 */
		public static function add_command( string $name, $command, array $args = array() ): bool {
			return true;
		}
		public static function log( string $message ): void {}
		public static function error( string $message, bool $exit = true ): void {}
		public static function halt( int $code ): void {}
	}
}

namespace WP_CLI\Utils {
	/**
	 * @param string $format Format.
	 * @param array<int,array<string,string>> $items Rows.
	 * @param array<int,string> $fields Columns.
	 */
	function format_items( string $format, array $items, array $fields ): void {}
}
