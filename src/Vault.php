<?php
/**
 * Keeps the input of a held request unreadable while it waits.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * A held request stores what the agent sent, unredacted, so it can run as sent
 * once a person approves it. That text can carry a key or a password, so it is
 * sealed with a key derived from the site's salts and opened only when the
 * request is read. A decided request is redacted and stored as plain text.
 *
 * The seal protects a copy of the database, such as a backup, that does not
 * come with wp-config.php. It does not stop code that runs on the site.
 */
final class Vault {

	private const PREFIX = 'aa1:';

	/**
	 * Seals a text.
	 *
	 * @param string $plain Text.
	 * @return string The sealed text, or the text itself when sodium is missing.
	 */
	public static function seal( string $plain ): string {
		if ( '' === $plain || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}

		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		} catch ( \Throwable $e ) {
			return $plain;
		}

		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary to text for storage, not obfuscation.
	}

	/**
	 * Opens a text that seal() made. Plain text passes through.
	 *
	 * @param string $stored Stored text.
	 * @return string The text, or an empty string when it cannot be opened, such as after the salts changed.
	 */
	public static function open( string $stored ): string {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return $stored;
		}

		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary from storage, not obfuscation.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}

		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		} catch ( \Throwable $e ) {
			return '';
		}

		return false === $plain ? '' : $plain;
	}

	/**
	 * Whether a stored text is sealed.
	 *
	 * @param string $stored Stored text.
	 * @return bool
	 */
	public static function is_sealed( string $stored ): bool {
		return 0 === strpos( $stored, self::PREFIX );
	}

	/**
	 * The key, 32 bytes.
	 *
	 * @return string
	 */
	private static function key(): string {
		/**
		 * Filters the secret the input of held requests is sealed with.
		 *
		 * Changing it makes requests that are still waiting unreadable: they can
		 * no longer be approved, only rejected or left to expire.
		 *
		 * @param string $secret Default derived from the site's secret-key salt.
		 */
		$secret = (string) apply_filters( 'axle_agent_approvals_input_key', wp_salt( 'secure_auth' ) . '|axle-agent-approvals-held-input' );

		return hash( 'sha256', $secret, true );
	}
}
