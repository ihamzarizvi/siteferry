<?php
/**
 * Messages about backups to a Slack or Discord channel.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Schedule;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text: they are returned as JSON (the admin page shows them with textContent), never echoed into HTML.

use SiteFerry\Jobs\Job_Exception;
use SiteFerry\Security\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the text of the schedule's emails to a webhook of the user's own Slack or Discord channel.
 * Nothing is sent anywhere until an address is entered, and only to that address.
 *
 * The address works like a password (whoever has it can post to the channel), so it is stored
 * encrypted and never sent back to the page.
 */
final class Alerts {

	const OPTION = 'siteferry_alert_webhook';

	/** The only addresses accepted, so a setting can never make the server call something else. */
	const SERVICES = array(
		'slack'   => '#^https://hooks\.slack\.com/(services|workflows|triggers)/[A-Za-z0-9/_-]{10,300}$#',
		'discord' => '#^https://((ptb|canary)\.)?discord(app)?\.com/api/(v\d+/)?webhooks/\d{5,30}/[A-Za-z0-9_-]{10,200}$#',
	);

	/** Longest text; Discord refuses more than 2000 characters. */
	const MAX = 1800;

	/**
	 * Which service an address belongs to, or null.
	 *
	 * @param string $url Address.
	 */
	public static function service( string $url ): ?string {
		foreach ( self::SERVICES as $service => $pattern ) {
			if ( preg_match( $pattern, $url ) ) {
				return $service;
			}
		}
		return null;
	}

	/**
	 * Saves the address ('' removes it).
	 *
	 * @param string $url Address.
	 * @throws Job_Exception If it is not a Slack or Discord webhook.
	 */
	public static function save(
		#[\SensitiveParameter]
		string $url
	): void {
		$url = trim( $url );
		if ( '' === $url ) {
			delete_option( self::OPTION );
			return;
		}
		if ( null === self::service( $url ) ) {
			throw new Job_Exception( __( 'That is not a webhook address of Slack (https://hooks.slack.com/services/...) or Discord (https://discord.com/api/webhooks/...).', 'siteferry' ), Job_Exception::STEP );
		}
		update_option( self::OPTION, Secrets::site()->encrypt( $url ), false );
	}

	/**
	 * The saved address, or null.
	 */
	private static function url(): ?string {
		$stored = get_option( self::OPTION );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return null;
		}
		try {
			$url = Secrets::site()->decrypt( $stored );
		} catch ( \Throwable $e ) {
			return null; // Saved with other salts: it has to be entered again.
		}
		return null === self::service( $url ) ? null : $url;
	}

	/**
	 * The service in use ("slack" or "discord"), or null.
	 */
	public static function active(): ?string {
		$url = self::url();
		return null === $url ? null : self::service( $url );
	}

	/**
	 * What is posted for a text.
	 *
	 * @param string $service Service.
	 * @param string $title   First line.
	 * @param string $text    The rest.
	 * @return array<string,mixed>
	 */
	public static function payload( string $service, string $title, string $text ): array {
		$text = trim( $text );
		if ( function_exists( 'mb_substr' ) ? mb_strlen( $text ) > self::MAX : strlen( $text ) > self::MAX ) {
			$text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX ) : substr( $text, 0, self::MAX ) ) . '...';
		}
		if ( 'discord' === $service ) {
			return array(
				'content'          => '**' . $title . "**\n" . $text,
				'allowed_mentions' => array( 'parse' => array() ), // An error text never pings anybody.
			);
		}
		$escape = static function ( string $part ): string {
			return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $part );
		};
		return array( 'text' => '*' . $escape( $title ) . "*\n" . $escape( $text ) );
	}

	/**
	 * Posts a message; a failure never disturbs the backup.
	 *
	 * @param string $title First line.
	 * @param string $text  The rest.
	 * @return string|null '' when it was accepted, null when no address is saved, else what went wrong.
	 */
	public static function send( string $title, string $text ): ?string {
		$url = self::url();
		if ( null === $url ) {
			return null;
		}
		$answer = wp_remote_post(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => (string) wp_json_encode( self::payload( (string) self::service( $url ), $title, $text ) ),
			)
		);
		if ( is_wp_error( $answer ) ) {
			return str_replace( $url, '...', $answer->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $answer );
		if ( $code >= 200 && $code < 300 ) {
			return '';
		}
		/* translators: %d: an HTTP status code */
		return in_array( $code, array( 401, 403, 404, 410 ), true ) ? __( 'The webhook does not exist any more. Make a new one and enter its address.', 'siteferry' ) : sprintf( __( 'The channel refused the message (HTTP %d).', 'siteferry' ), $code );
	}

	/**
	 * Sends a test message.
	 *
	 * @throws Job_Exception If it did not arrive.
	 */
	public static function test(): void {
		$site  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$error = self::send(
			/* translators: %s: site address */
			sprintf( __( '[%s] Test message from SiteFerry', 'siteferry' ), $site ),
			__( 'Messages about the backups of this site will arrive here.', 'siteferry' )
		);
		if ( null === $error ) {
			throw new Job_Exception( __( 'Save a webhook address first.', 'siteferry' ), Job_Exception::STEP );
		}
		if ( '' !== $error ) {
			throw new Job_Exception( $error, Job_Exception::STEP );
		}
	}
}
