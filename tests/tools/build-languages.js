// Builds languages/siteferry-<locale>.po and the admin page's .json from siteferry.pot and one file
// of translations: { "English text": "translation" or [singular, plural] } (context + \u0004 first).
// node tests/tools/build-languages.js es_ES translations.json ; then `wp i18n make-mo languages`.
'use strict';
const fs = require( 'fs' );
const path = require( 'path' );
const dir = path.join( __dirname, '..', '..', 'languages' );
const [ , , locale, from ] = process.argv;
const given = JSON.parse( fs.readFileSync( from, 'utf8' ) );
const plural = /^fr/.test( locale ) ? 'nplurals=2; plural=(n > 1);' : 'nplurals=2; plural=(n != 1);';
const read = ( block, key ) => {
	const found = block.match( new RegExp( '^' + key + ' ((?:".*"\\n?)+)', 'm' ) );
	return found ? found[ 1 ].trim().split( '\n' ).map( ( line ) => JSON.parse( line ) ).join( '' ) : null;
};
const quote = ( text ) => '"' + text.replace( /\\/g, '\\\\' ).replace( /"/g, '\\"' ).replace( /\n/g, '\\n' ).replace( /\t/g, '\\t' ) + '"';
const [ head, ...blocks ] = fs.readFileSync( path.join( dir, 'siteferry.pot' ), 'utf8' ).replace( /\r/g, '' ).split( /\n\n+/ );
const messages = { '': { domain: 'messages', lang: locale, 'plural-forms': plural } };
let missing = 0;
const out = blocks.filter( ( block ) => /^msgid /m.test( block ) ).map( ( block ) => {
	const text = read( block, 'msgid' );
	const context = read( block, 'msgctxt' );
	const many = read( block, 'msgid_plural' );
	const key = ( context ? context + '\u0004' : '' ) + text;
	const forms = [].concat( given[ key ] || [] );
	if ( ! forms.length ) {
		missing++;
	} else if ( /^#: assets\/admin\.js/m.test( block ) ) {
		messages[ key ] = forms;
	}
	const top = block.replace( /^msg(?:id_plural|id|ctxt|str(?:\[\d\])?) (?:".*"\n?)+/gm, '' ).trim();
	return [ top, context ? 'msgctxt ' + quote( context ) : '', 'msgid ' + quote( text ), many ? 'msgid_plural ' + quote( many ) : '', many ? [ 0, 1 ].map( ( i ) => `msgstr[${ i }] ` + quote( forms[ i ] || '' ) ).join( '\n' ) : 'msgstr ' + quote( forms[ 0 ] || '' ) ].filter( Boolean ).join( '\n' );
} );
const header = head
	.replace( /"Last-Translator:.*\n/, '' )
	.replace( /"Language-Team:.*\n/, `"Language: ${ locale }\\n"\n"Plural-Forms: ${ plural }\\n"\n` )
	.replace( /"PO-Revision-Date:.*\n/, ( line ) => line.replace( 'YEAR-MO-DA HO:MI+ZONE', ( head.match( /POT-Creation-Date: (.*?)\\n/ ) || [] )[ 1 ] ) );
fs.writeFileSync( path.join( dir, `siteferry-${ locale }.po` ), [ header, ...out ].join( '\n\n' ) + '\n' );
fs.writeFileSync( path.join( dir, `siteferry-${ locale }-siteferry-admin.json` ), JSON.stringify( { domain: 'messages', locale_data: { messages } } ) );
console.log( locale, out.length, 'texts,', missing, 'not translated,', Object.keys( messages ).length - 1, 'for the admin page' );
