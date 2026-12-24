<?php
/**
 * The languages that come with SiteFerry: which file a locale gets, and that every translation is
 * there with the placeholders of its English text (a wrong one stops sprintf() on PHP 8).
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

require __DIR__ . '/bootstrap.php';

use SiteFerry\Translations;

defined( 'SITEFERRY_DIR' ) || define( 'SITEFERRY_DIR', dirname( __DIR__ ) );

echo "Languages\n";

/**
 * Entries of a .po or .pot file: key (context, \x04, text) => array( plural or '', translations ).
 */
function sf_po( string $file ): array {
	$out = array();
	foreach ( preg_split( '/\n\n+/', str_replace( "\r", '', (string) file_get_contents( $file ) ) ) as $n => $block ) {
		if ( 0 === $n || ! preg_match_all( '/^(msgctxt|msgid|msgid_plural|msgstr(?:\[\d\])?) ((?:".*"\n?)+)/m', $block . "\n", $found, PREG_SET_ORDER ) ) {
			continue;
		}
		$entry = array( 'msgctxt' => '', 'msgid_plural' => '' );
		$texts = array();
		foreach ( $found as $line ) {
			$text = implode( '', array_map( static function ( string $part ): string {
				return stripcslashes( substr( trim( $part ), 1, -1 ) );
			}, explode( "\n", trim( $line[2] ) ) ) );
			if ( 0 === strpos( $line[1], 'msgstr' ) ) {
				$texts[] = $text;
			} else {
				$entry[ $line[1] ] = $text;
			}
		}
		$out[ ( '' === $entry['msgctxt'] ? '' : $entry['msgctxt'] . "\x04" ) . $entry['msgid'] ] = array( $entry['msgid_plural'], $texts );
	}
	return $out;
}

/** The arguments a text takes: position => type. */
function sf_places( string $text ): array {
	$out  = array();
	$next = 1;
	preg_match_all( '/%(?:(\d+)\$)?([a-zA-Z%])/', str_replace( '%%', '', $text ), $found, PREG_SET_ORDER );
	foreach ( $found as $place ) {
		if ( 1 === preg_match( '/[sd]/', $place[2] ) ) {
			$out[ '' === $place[1] ? $next++ : (int) $place[1] ] = $place[2];
		}
	}
	ksort( $out );
	return $out;
}

$sf_dir = dirname( __DIR__ ) . '/languages';
$sf_pot = sf_po( $sf_dir . '/siteferry.pot' );

Sf_Test::run(
	'a locale gets its language\'s file, others none',
	static function () {
		Sf_Test::same( 'siteferry-es_ES.mo', basename( Translations::file( 'es_MX', '.mo' ) ) );
		Sf_Test::same( 'siteferry-de_DE.mo', basename( Translations::file( 'de_DE_formal', '.mo' ) ) );
		Sf_Test::same( 'siteferry-fr_FR-siteferry-admin.json', basename( Translations::file( 'fr_CA', '-siteferry-admin.json' ) ) );
		foreach ( array( 'en_US', 'pt_BR', 'est', '' ) as $locale ) {
			Sf_Test::same( '', Translations::file( $locale, '.mo' ), $locale );
		}
	}
);

foreach ( Translations::BUNDLED as $sf_locale ) {
	Sf_Test::run(
		$sf_locale . ': every text, with its placeholders; the admin page\'s file says the same',
		static function () use ( $sf_locale, $sf_dir, $sf_pot ) {
			$po = sf_po( "$sf_dir/siteferry-$sf_locale.po" );
			Sf_Test::same( array(), array_keys( array_diff_key( $sf_pot, $po ) ), 'not in the file:' );
			$wrong = array();
			foreach ( $po as $key => list( $plural, $texts ) ) {
				$parts  = explode( "\x04", (string) $key );
				$single = (string) end( $parts );
				foreach ( $texts as $i => $text ) {
					$from = '' !== $plural && $i > 0 ? $plural : $single;
					$need = sf_places( $from );
					// The singular may name the number although the English one does not.
					if ( '' === trim( $text ) || ( sf_places( $text ) !== $need && ( '' === $plural || sf_places( $text ) !== sf_places( $plural ) ) ) ) {
						$wrong[] = "$from => $text";
					}
				}
				if ( count( $texts ) !== ( '' === $plural ? 1 : 2 ) ) {
					$wrong[] = "$single: number of forms";
				}
			}
			Sf_Test::same( array(), $wrong );
			$json = json_decode( (string) file_get_contents( "$sf_dir/siteferry-$sf_locale-siteferry-admin.json" ), true )['locale_data']['messages'];
			unset( $json[''] );
			Sf_Test::ok( count( $json ) > 900, 'the page\'s texts' );
			foreach ( $json as $key => $texts ) {
				Sf_Test::same( $po[ $key ][1], $texts, (string) $key );
			}
			Sf_Test::ok( filemtime( "$sf_dir/siteferry-$sf_locale.mo" ) > 0 && false !== strpos( (string) file_get_contents( "$sf_dir/siteferry-$sf_locale.mo" ), (string) end( $po )[1][0] ), 'the .mo is of the same texts' );
		}
	);
}

exit( Sf_Test::finish( 'test-languages' ) );
