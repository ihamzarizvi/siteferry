<?php
/**
 * HTTP through WordPress.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), printed by WP-CLI or sent in plain-text emails, never echoed into HTML.

defined( 'ABSPATH' ) || exit;

/**
 * Sends storage requests with the WordPress HTTP API (which honours the site's proxy settings and
 * CA bundle). Requests go only to the endpoint the administrator configured; redirects are not
 * followed, responses are not decompressed and the user agent does not name the site.
 */
final class Wp_Transport implements Transport {

	/**
	 * More arguments for wp_remote_request() (for links: a size limit, no private addresses).
	 *
	 * @var array
	 */
	private $extra;

	/**
	 * Constructor.
	 *
	 * @param array $extra More arguments for wp_remote_request().
	 */
	public function __construct( array $extra = array() ) {
		$this->extra = $extra;
	}

	/**
	 * A transport for links pasted by the user: answers are cut off after one range (8 MB, plus
	 * room), and addresses on this server's private network are refused unless the
	 * siteferry_link_allow_private filter allows them.
	 */
	public static function for_links(): self {
		return new self(
			array(
				'limit_response_size' => 9437184,
				'reject_unsafe_urls'  => ! apply_filters( 'siteferry_link_allow_private', false ),
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $url     Full URL.
	 * @param array<string,string> $headers Request headers.
	 * @param string               $body    Request body.
	 * @param int                  $timeout Seconds.
	 * @throws Storage_Exception On network errors.
	 */
	public function request( string $method, string $url, array $headers, string $body = '', int $timeout = 60 ): array {
		if ( ! empty( $this->extra['reject_unsafe_urls'] ) && ! wp_http_validate_url( $url ) ) {
			throw new Storage_Exception( sprintf( /* translators: %s: a host name */ __( 'SiteFerry does not download from %s: links must lead to a public address on port 80, 443 or 8080, not to this server or its private network.', 'siteferry' ), (string) wp_parse_url( $url, PHP_URL_HOST ) ), Storage_Exception::CONFIG );
		}
		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => '' === $body ? null : $body,
				'timeout'     => $timeout,
				'redirection' => 0,
				'decompress'  => false,
				'sslverify'   => true,
				'user-agent'  => 'SiteFerry/' . SITEFERRY_VERSION,
			) + $this->extra
		);
		if ( is_wp_error( $response ) ) {
			throw new Storage_Exception( sprintf( /* translators: %s: the reason */ __( 'Network error: %s', 'siteferry' ), $response->get_error_message() ), Storage_Exception::TRANSIENT );
		}
		$headers = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);
	}
}
