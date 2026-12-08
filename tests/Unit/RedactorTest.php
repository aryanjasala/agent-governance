<?php
/**
 * Tests for redaction and size caps.
 *
 * @package AryanX\Axle\AgentApprovals
 */

namespace AryanX\Axle\AgentApprovals\Tests\Unit;

use AryanX\Axle\AgentApprovals\Redactor;
use Brain\Monkey\Filters;

/**
 * Covers Redactor.
 */
final class RedactorTest extends AgentTestCase {

	public function test_secret_keys_are_masked_at_any_depth(): void {
		$out = Redactor::redact(
			array(
				'title'    => 'Hello',
				'password' => 'hunter2',
				'meta'     => array(
					'api_key'       => 'k',
					'client_secret' => 's',
					'apiKey'        => 'camel',
					'X-Auth-Token'  => 't',
				),
				'user'     => (object) array( 'user_pass' => 'p' ),
				'author'   => 3,
				'passport' => 'AB123',
				'empty'    => array( 'token' => '' ),
			)
		);

		$this->assertSame( 'Hello', $out['title'] );
		$this->assertSame( Redactor::MASK, $out['password'] );
		$this->assertSame( Redactor::MASK, $out['meta']['api_key'] );
		$this->assertSame( Redactor::MASK, $out['meta']['client_secret'] );
		$this->assertSame( Redactor::MASK, $out['meta']['apiKey'] );
		$this->assertSame( Redactor::MASK, $out['meta']['X-Auth-Token'] );
		$this->assertSame( Redactor::MASK, $out['user']['user_pass'] );
		$this->assertSame( 3, $out['author'], '"author" is not "auth".' );
		$this->assertSame( 'AB123', $out['passport'], '"passport" is not "pass".' );
		$this->assertSame( '', $out['empty']['token'], 'Nothing to hide in an empty value.' );
	}

	public function test_scalars_pass_through(): void {
		$this->assertSame( 'x', Redactor::redact( 'x' ) );
		$this->assertNull( Redactor::redact( null ) );
	}

	public function test_the_redact_keys_filter_adds_keys(): void {
		Filters\expectApplied( 'axle_agent_approvals_redact_keys' )->once()->andReturnUsing(
			static function ( array $keys ) {
				$keys[] = 'Phone-Number';
				return $keys;
			}
		);

		$out = Redactor::redact( array( 'billing_phone_number' => '555' ) );

		$this->assertSame( Redactor::MASK, $out['billing_phone_number'] );
	}

	public function test_encode_redacts_by_default(): void {
		$this->assertSame( '{"pwd":"[redacted]"}', Redactor::encode( array( 'pwd' => 'x' ), 'input' ) );
	}

	public function test_encode_cuts_big_payloads_to_a_marked_preview(): void {
		Filters\expectApplied( 'axle_agent_approvals_payload_limit' )->once()->with( 16384, 'input' )->andReturn( 600 );

		$json = Redactor::encode( array( 'content' => str_repeat( 'a', 5000 ) ), 'input' );
		$data = json_decode( $json, true );

		$this->assertTrue( $data['_truncated'] );
		$this->assertSame( 5014, $data['_bytes'] );
		$this->assertLessThanOrEqual( 600, strlen( $data['_preview'] ) );
	}

	public function test_a_secret_inside_a_json_string_under_a_harmless_key_is_hidden(): void {
		$after = (string) wp_json_encode(
			array(
				'name'   => 'Connector',
				'config' => wp_json_encode( array( 'api_key' => 'abc123', 'nested' => array( 'token' => 'deep' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			)
		);

		$out = Redactor::redact( array( 'value' => $after ) );

		$this->assertStringNotContainsString( 'abc123', $out['value'] );
		$this->assertStringNotContainsString( 'deep', $out['value'] );
		$this->assertStringContainsString( 'Connector', $out['value'], 'The rest stays readable.' );
	}

	public function test_a_preview_change_with_json_in_it_is_redacted_for_the_webhook_and_screens(): void {
		$preview = Redactor::preview(
			array(
				'summary' => 'Saves the connector. Authorization: Bearer abcdefghijklmnop1234',
				'changes' => array(
					array(
						'field'  => 'settings',
						'before' => '{"provider":"x","credentials":{"secret":"old-secret"}}',
						'after'  => '{"provider":"x","credentials":{"secret":"new-secret"}}',
					),
					array(
						'field'  => 'Client secret',
						'before' => 'plain-old',
						'after'  => 'plain-new',
					),
				),
			)
		);
		$json = (string) wp_json_encode( $preview );

		foreach ( array( 'old-secret', 'new-secret', 'plain-old', 'plain-new', 'abcdefghijklmnop1234' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
		$this->assertStringContainsString( 'provider', $preview['changes'][0]['after'] );
	}

	public function test_credential_looking_values_are_hidden_under_any_key(): void {
		$values = array(
			'Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
			'sk-proj-AbCdEf0123456789abcdefGHIJ',
			'sk-ant-api03-AbCdEf0123456789abcdef',
			'ghp_abcdefghijklmnopqrstuvwxyz0123456789',
			'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
			'abcd EFGH 1234 ijkl MNOP 5678',
			'9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08',
			'QWxhZGRpbjpvcGVuIHNlc2FtZQ0K9xYzAbCdEfGh1234567890ZZ',
		);

		foreach ( $values as $value ) {
			$out = Redactor::redact( array( 'note' => 'value: ' . $value ) );
			$this->assertStringNotContainsString( $value, $out['note'], $value );
			$this->assertStringContainsString( Redactor::MASK, $out['note'] );
		}

		$this->assertSame( 'A normal sentence about the 2026 sale.', Redactor::redact( 'A normal sentence about the 2026 sale.' ) );
		$this->assertSame( 'https://example.com/2026/11/spring-sale/', Redactor::redact( 'https://example.com/2026/11/spring-sale/' ) );
	}

	public function test_serialized_php_is_never_unserialized_and_hidden_when_a_key_is_secret(): void {
		$secret = 'a:2:{s:4:"name";s:3:"Bob";s:7:"api_key";s:6:"abc123";}';
		$plain  = 'a:1:{s:4:"name";s:3:"Bob";}';

		$this->assertSame( Redactor::MASK, Redactor::redact( $secret ) );
		$this->assertSame( $plain, Redactor::redact( $plain ) );
		$this->assertSame( Redactor::MASK, Redactor::redact( array( 'data' => 'O:8:"stdClass":1:{s:5:"token";s:1:"x";}' ) )['data'] );
	}

	public function test_new_key_names_match_as_words(): void {
		$out = Redactor::redact(
			array(
				'license_key'    => 'k',
				'signature'      => 's',
				'auth_salt'      => 'salt',
				'session_id'     => 'sid',
				'credentials'    => array( 'user' => 'u' ),
				'private_note'   => 'p',
				'author'         => 3,
				'keyboard'       => 'qwerty',
				'passport_photo' => 'photo.jpg',
			)
		);

		foreach ( array( 'license_key', 'signature', 'auth_salt', 'session_id', 'credentials', 'private_note' ) as $key ) {
			$this->assertSame( Redactor::MASK, $out[ $key ], $key );
		}
		$this->assertSame( 3, $out['author'] );
		$this->assertSame( 'qwerty', $out['keyboard'] );
		$this->assertSame( 'photo.jpg', $out['passport_photo'] );
	}
}
