<?php
/**
 * The translations that come with SiteFerry.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress looks for a translation in wp-content/languages first (from WordPress.org, or the site
 * owner's own). Only when there is none, the one in SiteFerry's languages folder is used, also for
 * the language's other countries: Spanish of Mexico gets es_ES.
 */
final class Translations {

	/** Language => the locale whose files come with SiteFerry. */
	const BUNDLED = array(
		'de' => 'de_DE',
		'es' => 'es_ES',
		'fr' => 'fr_FR',
	);

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'load' ), 0 );
		add_filter( 'load_script_translation_file', array( self::class, 'script' ), 10, 3 );
	}

	/**
	 * Loads SiteFerry's own file when WordPress has none for this language.
	 */
	public static function load(): void {
		$locale = determine_locale();
		if ( '' !== self::file( $locale, '.mo' ) && ! is_readable( WP_LANG_DIR . '/plugins/siteferry-' . $locale . '.mo' ) ) {
			load_textdomain( 'siteferry', self::file( $locale, '.mo' ), $locale );
		}
	}

	/**
	 * The admin page's texts: WordPress asks with false once it has found no file.
	 *
	 * @param string|false $file   File, or false.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function script( $file, $handle, $domain ) {
		if ( $file || 'siteferry' !== $domain || 'siteferry-admin' !== $handle ) {
			return $file;
		}
		$own = self::file( determine_locale(), '-siteferry-admin.json' );
		return '' === $own ? $file : $own;
	}

	/**
	 * Path of a file that comes with SiteFerry for a locale, or ''.
	 *
	 * @param string $locale Locale, such as es_MX.
	 * @param string $end    End of the file's name.
	 */
	public static function file( string $locale, string $end ): string {
		$language = strtolower( explode( '_', $locale )[0] );
		$file     = isset( self::BUNDLED[ $language ] ) ? SITEFERRY_DIR . '/languages/siteferry-' . self::BUNDLED[ $language ] . $end : '';
		return '' !== $file && is_readable( $file ) ? $file : '';
	}
}
