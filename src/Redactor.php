<?php
/**
 * Keeps secrets out of the log, the queue, previews and every message, and big payloads small.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that decides what is a secret. The log, stored previews, the
 * screens, emails, the webhook, the privacy export and the evidence file all
 * go through it.
 *
 * - A value whose key looks secret ("api_key", "client_secret", "Authorization")
 *   is replaced with "[redacted]", at any depth.
 * - A string that holds JSON is decoded, redacted the same way and encoded again,
 *   so a secret inside a JSON string under a harmless key is still hidden.
 * - A string that holds serialized PHP is never unserialized: it is hidden whole
 *   when one of its keys looks secret.
 * - Anything that looks like a credential is hidden wherever it appears: bearer
 *   and basic tokens, prefixed API keys, JWTs, application passwords, and long
 *   random hex or base64 strings.
 */
final class Redactor {

	public const MASK = '[redacted]';

	/**
	 * How deep JSON inside strings is followed.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * Default secret key names. A key matches when it is the name, or has it as
	 * one of its words: "user_pass" and "client_secret" match, "passport" does not.
	 */
	private const KEYS = array( 'key', 'secret', 'token', 'password', 'passwd', 'pass', 'pwd', 'auth', 'authorization', 'bearer', 'credential', 'credentials', 'private', 'signature', 'salt', 'api', 'apikey', 'cookie', 'session', 'nonce', 'card_number', 'cvv', 'cvc', 'otp' );

	/**
	 * Key names whose values are hidden.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		/**
		 * Filters the key names whose values are hidden everywhere: the log, previews,
		 * the screens, emails and the webhook.
		 *
		 * A key matches when it is one of these, or has one as a word: with the
		 * default "pass", "user_pass" and "pass-1" match but "passport" does not.
		 * Case, dashes and camelCase are ignored.
		 *
		 * @param string[] $keys Key names.
		 */
		$keys = (array) apply_filters( 'axle_agent_approvals_redact_keys', self::KEYS );

		return array_values( array_filter( array_map( array( self::class, 'normalize' ), $keys ) ) );
	}

	/**
	 * Patterns of values that are hidden wherever they appear in a string.
	 *
	 * @return string[] Regular expressions.
	 */
	public static function patterns(): array {
		$patterns = array(
			// Authorization header values.
			'/\b(?:Bearer|Basic|Token)\s+[A-Za-z0-9._~+\/=-]{12,}/i',
			// Prefixed API keys: OpenAI, Anthropic, Stripe, GitHub, Slack, AWS, Google.
			'/\b(?:sk|pk|rk)[-_](?:[A-Za-z]+[-_])?[A-Za-z0-9_-]{16,}/',
			'/\bgh[pousr]_[A-Za-z0-9]{30,}/',
			'/\bxox[abposr]-[A-Za-z0-9-]{10,}/',
			'/\bAKIA[0-9A-Z]{16}\b/',
			'/\bAIza[0-9A-Za-z_-]{35}/',
			// JSON Web Tokens.
			'/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/',
		);

		/**
		 * Filters the patterns of values hidden wherever they appear, under any key.
		 *
		 * Application passwords and long random hex or base64 strings are always
		 * hidden as well.
		 *
		 * @param string[] $patterns Regular expressions.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'axle_agent_approvals_redact_patterns', $patterns ) ) ) );
	}

	/**
	 * Replaces secret values, at any depth, inside JSON strings too.
	 *
	 * @param mixed         $value Input.
	 * @param string[]|null $keys  Key names, or null for keys().
	 * @param int           $depth How deep this is, for JSON inside strings.
	 * @return mixed
	 */
	public static function redact( $value, ?array $keys = null, int $depth = 0 ) {
		$keys = null === $keys ? self::keys() : $keys;

		if ( is_string( $value ) ) {
			return self::text( $value, $keys, $depth );
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}

		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::matches( $key, $keys ) && null !== $item && '' !== $item && array() !== $item && false !== $item ) {
				$value[ $key ] = self::MASK;
			} else {
				$value[ $key ] = self::redact( $item, $keys, $depth + 1 );
			}
		}

		return $value;
	}

	/**
	 * A string with its secrets hidden: JSON in it decoded and redacted,
	 * serialized PHP with a secret key hidden whole, credentials masked.
	 *
	 * @param string        $text  Text.
	 * @param string[]|null $keys  Key names, or null for keys().
	 * @param int           $depth How deep this is.
	 * @return string
	 */
	public static function text( string $text, ?array $keys = null, int $depth = 0 ): string {
		$keys    = null === $keys ? self::keys() : $keys;
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return $text;
		}

		if ( $depth < self::MAX_DEPTH && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
			$decoded = json_decode( $trimmed, true );
			if ( is_array( $decoded ) ) {
				return (string) wp_json_encode( self::redact( $decoded, $keys, $depth + 1 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			}
		}

		// Serialized PHP is never unserialized here: one secret-looking key hides all of it.
		if ( is_serialized( $trimmed ) ) {
			if ( preg_match_all( '/s:\d+:"([^"]*)";/', $trimmed, $found ) ) {
				foreach ( $found[1] as $name ) {
					if ( self::matches( $name, $keys ) ) {
						return self::MASK;
					}
				}
			}
		}

		return self::mask_values( $text );
	}

	/**
	 * A preview with its secrets hidden: fields whose name looks secret are
	 * masked on both sides, and every text in it goes through text().
	 *
	 * @param array $preview supported, summary, object and changes.
	 * @return array
	 */
	public static function preview( array $preview ): array {
		$keys = self::keys();

		if ( isset( $preview['summary'] ) && is_string( $preview['summary'] ) ) {
			$preview['summary'] = self::text( $preview['summary'], $keys );
		}
		if ( isset( $preview['object']['label'] ) && is_string( $preview['object']['label'] ) ) {
			$preview['object']['label'] = self::text( $preview['object']['label'], $keys );
		}

		$changes = isset( $preview['changes'] ) && is_array( $preview['changes'] ) ? $preview['changes'] : array();
		foreach ( $changes as $i => $change ) {
			if ( ! is_array( $change ) ) {
				unset( $changes[ $i ] );
				continue;
			}

			$secret = self::matches( (string) ( $change['field'] ?? '' ), $keys );
			foreach ( array( 'before', 'after' ) as $side ) {
				$value = $change[ $side ] ?? '';
				if ( is_array( $value ) || is_object( $value ) ) {
					$value = (string) wp_json_encode( self::redact( $value, $keys ) );
				}
				$value = (string) $value;

				$changes[ $i ][ $side ] = $secret && '' !== $value ? self::MASK : self::text( $value, $keys );
			}
		}
		if ( isset( $preview['changes'] ) ) {
			$preview['changes'] = array_values( $changes );
		}

		return $preview;
	}

	/**
	 * Hides credential-looking values inside a string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_values( string $text ): string {
		foreach ( self::patterns() as $pattern ) {
			$masked = preg_replace( $pattern, self::MASK, $text );
			if ( is_string( $masked ) ) {
				$text = $masked;
			}
		}

		// Application passwords: six groups of four letters and digits, with at least one digit.
		$text = (string) preg_replace_callback(
			'/\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b/',
			static function ( array $m ): string {
				return preg_match( '/\d/', $m[0] ) && preg_match( '/[A-Za-z]/', $m[0] ) ? self::MASK : $m[0];
			},
			$text
		);

		// Long random strings: hex of 32 or more, base64 of 40 or more, with mixed characters.
		return (string) preg_replace_callback(
			'/(?<![A-Za-z0-9+\/])(?:[A-Fa-f0-9]{32,}|[A-Za-z0-9+\/]{40,}={0,2})(?![A-Za-z0-9+\/])/',
			static function ( array $m ): string {
				$token = $m[0];
				if ( preg_match( '/^[A-Fa-f0-9]+$/', $token ) ) {
					return preg_match( '/\d/', $token ) && preg_match( '/[A-Fa-f]/', $token ) ? self::MASK : $token;
				}

				return preg_match( '/\d/', $token ) && preg_match( '/[a-z]/', $token ) && preg_match( '/[A-Z]/', $token ) ? self::MASK : $token;
			},
			$text
		);
	}

	/**
	 * Whether a key is secret.
	 *
	 * @param string   $key  Key.
	 * @param string[] $keys Normalised secret names.
	 * @return bool
	 */
	public static function matches( string $key, array $keys ): bool {
		$key = self::normalize( $key );
		if ( '' === $key ) {
			return false;
		}

		foreach ( $keys as $name ) {
			if ( $key === $name || false !== strpos( '_' . $key . '_', '_' . $name . '_' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * JSON for storage: redacted, and cut to a preview when over the limit.
	 *
	 * @param mixed  $value   Value.
	 * @param string $context input, result or dry_run, for the size limit.
	 * @return string
	 */
	public static function encode( $value, string $context ): string {
		$json  = (string) wp_json_encode( 'dry_run' === $context && is_array( $value ) ? self::preview( $value ) : self::redact( $value ) );
		$limit = Settings::payload_limit( $context );

		if ( strlen( $json ) <= $limit ) {
			return $json;
		}

		return (string) wp_json_encode(
			array(
				'_truncated' => true,
				'_bytes'     => strlen( $json ),
				'_preview'   => function_exists( 'mb_strcut' ) ? mb_strcut( $json, 0, $limit - 200 ) : substr( $json, 0, $limit - 200 ),
			)
		);
	}

	/**
	 * Lower case, words joined by underscores.
	 *
	 * @param mixed $key Key.
	 * @return string
	 */
	private static function normalize( $key ): string {
		$key = preg_replace( '/([a-z])([A-Z])/', '$1_$2', (string) $key );

		return trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( (string) $key ) ), '_' );
	}
}
