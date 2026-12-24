<?php
/**
 * The last known list of backups on each storage.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Asking a storage what it holds takes seconds, so the answer is remembered: the admin page shows
 * the remembered list at once and asks again in the background. Only file names, sizes and dates
 * are kept. A list belongs to the settings and account it was made with; any other is ignored.
 */
final class Remote_Lists {

	/** Option name (never part of a backup, like all of SiteFerry's options). */
	const OPTION = 'siteferry_remote_lists';

	/** Longer lists are not remembered; the page then waits for the storage. */
	const MAX = 500;

	/**
	 * The remembered lists of the storages that are ready.
	 *
	 * @param array[] $storages Destinations::overview().
	 * @param mixed   $saved    The stored option.
	 * @return array<string,array{time:int,backups:array}> By storage id.
	 */
	public static function pick( array $storages, $saved ): array {
		$out = array();
		foreach ( $storages as $storage ) {
			$id = (string) $storage['id'];
			if ( empty( $storage['ready'] ) || ! is_array( $saved ) || ! isset( $saved[ $id ]['for'], $saved[ $id ]['backups'] ) ) {
				continue;
			}
			if ( ! is_array( $saved[ $id ]['backups'] ) || self::key( $storage ) !== $saved[ $id ]['for'] ) {
				continue; // Made with other settings, or another account.
			}
			$out[ $id ] = array(
				'time'    => (int) $saved[ $id ]['time'],
				'backups' => $saved[ $id ]['backups'],
			);
		}
		return $out;
	}

	/**
	 * The remembered lists, for the admin page.
	 *
	 * @param array[] $storages Destinations::overview().
	 */
	public static function all( array $storages ): array {
		return self::pick( $storages, get_option( self::OPTION ) );
	}

	/**
	 * Remembers what a storage just answered.
	 *
	 * @param string $id      Storage id.
	 * @param array  $backups Its backups, as the page gets them.
	 */
	public static function remember( string $id, array $backups ): void {
		$saved = get_option( self::OPTION );
		$saved = is_array( $saved ) ? $saved : array();
		unset( $saved[ $id ] );
		foreach ( Destinations::overview() as $storage ) {
			if ( $storage['id'] === $id && count( $backups ) <= self::MAX ) {
				$saved[ $id ] = array(
					'for'     => self::key( $storage ),
					'time'    => time(),
					'backups' => $backups,
				);
			}
		}
		update_option( self::OPTION, $saved, false );
	}

	/**
	 * Takes a deleted backup off a remembered list.
	 *
	 * @param string $id   Storage id.
	 * @param string $name Backup.
	 */
	public static function forget( string $id, string $name ): void {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) || ! isset( $saved[ $id ]['backups'] ) || ! is_array( $saved[ $id ]['backups'] ) ) {
			return;
		}
		$saved[ $id ]['backups'] = array_values(
			array_filter(
				$saved[ $id ]['backups'],
				static function ( $backup ) use ( $name ): bool {
					return ! isset( $backup['name'] ) || $backup['name'] !== $name;
				}
			)
		);
		update_option( self::OPTION, $saved, false );
	}

	/**
	 * What a list belongs to: the storage's settings (no secrets) and account.
	 *
	 * @param array $storage One entry of Destinations::overview().
	 */
	private static function key( array $storage ): string {
		return md5( (string) json_encode( array( $storage['id'], $storage['settings'], isset( $storage['oauth']['account'] ) ? $storage['oauth']['account'] : '' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
