<?php
/**
 * Records what a WP-CLI command prints.
 *
 * @package AryanX\Axle\AgentApprovals
 */

// phpcs:ignoreFile -- Stands in for WP-CLI's own classes.

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			/** @var string[] Lines on standard output. */
			public static $lines = array();

			public static function line( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function success( $message ) {
				self::$lines[] = 'Success: ' . $message;
			}

			// Warnings go to standard error.
			public static function warning( $message ) {}

			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}

			public static function confirm( $message, $assoc_args = array() ) {}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		function format_items( $format, $items, $fields ) {}
	}
}
