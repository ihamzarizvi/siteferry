/**
 * SiteFerry admin page: backs up, lists and restores through the siteferry/v1 REST API, and drives
 * the jobs, uploads and downloads. Vanilla JavaScript; all server data is inserted with textContent.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
( function () {
	'use strict';

	const cfg = window.SiteFerryConfig || {};
	const { __, _n, _x, sprintf } = wp.i18n;
	const $ = ( id ) => document.getElementById( id );
	/** Whether this user may do something (view, backup, restore, settings); the server checks again. */
	const can = ( cap ) => ! cfg.caps || !! cfg.caps[ cap ];
	const JOB_KEY = 'siteferry.job';
	const JOB_NAMES = {
		export: __( 'A backup', 'siteferry' ),
		import: __( 'A restore', 'siteferry' ),
		send: __( 'A copy to storage', 'siteferry' ),
		fetch: __( 'A copy from storage', 'siteferry' ),
		check: __( 'A check of a backup', 'siteferry' ),
		staging: __( 'A staging copy', 'siteferry' ),
		'staging-delete': __( 'Deleting the staging copy', 'siteferry' ),
		checklist: __( 'Updating addresses from the checklist', 'siteferry' ),
		reset: __( 'A site reset', 'siteferry' ),
		'staging-compare': __( 'Comparing with the staging copy', 'siteferry' ),
		'staging-push': __( 'Bringing the staging copy live', 'siteferry' ),
		domain: __( 'Changing the address', 'siteferry' ),
	};
	const JOB_TYPES = {
		export: __( 'Backup', 'siteferry' ),
		import: __( 'Restore', 'siteferry' ),
		send: __( 'Copy to storage', 'siteferry' ),
		fetch: __( 'Copy from storage', 'siteferry' ),
		check: __( 'Verify backup', 'siteferry' ),
		staging: __( 'Staging copy', 'siteferry' ),
		'staging-delete': __( 'Delete staging copy', 'siteferry' ),
		checklist: __( 'Update addresses (checklist)', 'siteferry' ),
		reset: __( 'Site reset', 'siteferry' ),
		'staging-compare': __( 'Compare with staging copy', 'siteferry' ),
		'staging-push': __( 'Staging copy to live', 'siteferry' ),
		domain: __( 'Change of address', 'siteferry' ),
	};
	const JOB_STATES = {
		pending: [ __( 'Not started', 'siteferry' ), 'is-busy' ],
		running: [ __( 'Not finished', 'siteferry' ), 'is-busy' ],
		waiting: [ __( 'Waiting for confirmation', 'siteferry' ), 'is-warn' ],
		done: [ __( 'Done', 'siteferry' ), 'is-good' ],
		failed: [ __( 'Failed', 'siteferry' ), 'is-bad' ],
	};
	// Names of the job steps, as the legs of the route the progress box draws.
	const STEP_LABELS = {
		'export.scan': __( 'Find files', 'siteferry' ),
		'export.database': __( 'Database', 'siteferry' ),
		'export.pack': __( 'Pack files', 'siteferry' ),
		'export.finish': __( 'Seal', 'siteferry' ),
		'export.send': __( 'Send', 'siteferry' ),
		'send.upload': __( 'Send', 'siteferry' ),
		'fetch.download': __( 'Download', 'siteferry' ),
		'fetch.link': __( 'Download', 'siteferry' ),
		'import.inspect': __( 'Check', 'siteferry' ),
		'import.confirm': __( 'Confirm', 'siteferry' ),
		'import.extract': __( 'Unpack', 'siteferry' ),
		'import.verify': __( 'Verify', 'siteferry' ),
		'import.database': __( 'Database', 'siteferry' ),
		'import.replace': __( 'Addresses', 'siteferry' ),
		'import.swap': __( 'Switch over', 'siteferry' ),
		'import.finish': __( 'Clean up', 'siteferry' ),
		'import.wpress': __( 'Read .wpress', 'siteferry' ),
		'export.wpress': __( 'Make .wpress', 'siteferry' ),
		'schedule.finish': __( 'Wrap up', 'siteferry' ),
		'import.safety': __( 'Safety backup', 'siteferry' ),
		'check.download': __( 'Download', 'siteferry' ),
		'check.verify': __( 'Verify', 'siteferry' ),
		'staging.files': __( 'Files', 'siteferry' ),
		'staging.tables': __( 'Tables', 'siteferry' ),
		'staging.base': __( 'Take note', 'siteferry' ),
		'staging.seal': __( 'Take note', 'siteferry' ),
		'push.compare': __( 'Compare', 'siteferry' ),
		'push.backup': __( 'Backup', 'siteferry' ),
		'push.files': __( 'Copy files', 'siteferry' ),
		'push.apply': __( 'Go live', 'siteferry' ),
		'staging.fix': __( 'Addresses', 'siteferry' ),
		'staging.finish': __( 'Finish', 'siteferry' ),
		'staging.delete': __( 'Delete', 'siteferry' ),
		'reset.backup': __( 'Backup', 'siteferry' ),
		'reset.apply': __( 'Reset', 'siteferry' ),
		'domain.copy': __( 'Copy tables', 'siteferry' ),
		'domain.replace': __( 'Addresses', 'siteferry' ),
		upload: __( 'Upload', 'siteferry' ),
	};
	// Files at the top of a backup that describe it rather than being site content.
	const OWN_FILES = {
		'database.sql': __( 'the database dump', 'siteferry' ),
		'siteferry.json': __( 'its description', 'siteferry' ),
		'siteferry.sha256': __( 'its checksums', 'siteferry' ),
		'package.json': __( 'its package.json', 'siteferry' ),
	};
	const DROP_INS = [ 'advanced-cache.php', 'object-cache.php', 'db.php', 'db-error.php' ];
	const WEEKDAYS = [
		__( 'Sunday', 'siteferry' ),
		__( 'Monday', 'siteferry' ),
		__( 'Tuesday', 'siteferry' ),
		__( 'Wednesday', 'siteferry' ),
		__( 'Thursday', 'siteferry' ),
		__( 'Friday', 'siteferry' ),
		__( 'Saturday', 'siteferry' ),
	];
	// Older links to the page still land on the right part of it.
	const OLD_TABS = {
		export: 'backups',
		options: 'backups',
		import: 'restore',
		upload: 'restore',
		move: 'restore',
		drive: 'restore',
		staging: 'tools',
		domain: 'tools',
		reset: 'tools',
		checklist: 'tools',
		access: 'tools',
		log: 'activity',
		history: 'activity',
	};
	const FRESH_FOR = 60; // Seconds a list of backups is taken as up to date.
	const ROWS_FIRST = 20; // Rows shown before "Show all".
	/** What came with the page (Rest::first_view()), so nothing has to be asked for first. */
	const first = cfg.first || {};
	let currentTab = '';
	let listedAt = 0; // When the backups were last asked for.
	let showAllRows = false;
	let parked = false; // A running restore put aside to use the rest of the page.
	let taskScroll = 0;
	let importJob = null;
	let destinations = [];
	let localBackups = null;
	let remote = {};
	let labels = {};
	let checks = {};
	let filter = { text: '', tag: '', place: '' };
	let editing = '';
	let restore = null;
	let noticeTimer = null;
	let schedule = null;
	let watching = '';
	let choices = cfg.choices || null; // The choices of "Back up now" as last saved (never a password).
	let choicesTimer = null;
	let wantedSendTo = null; // A remembered storage, kept until the list of storages has loaded.
	let destinationsLoaded = false;
	let justMade = ''; // The backup made on this page, marked New in the list.
	let tablesLoaded = false;

	// ---------------------------------------------------------------- helpers

	const store = {
		get( key ) {
			try {
				return JSON.parse( window.localStorage.getItem( key ) );
			} catch ( e ) {
				return null;
			}
		},
		set( key, value ) {
			try {
				window.localStorage.setItem( key, JSON.stringify( value ) );
			} catch ( e ) {}
		},
		remove( key ) {
			try {
				window.localStorage.removeItem( key );
			} catch ( e ) {}
		},
	};

	const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

	function url( path, query ) {
		let u = cfg.root + path;
		if ( query ) {
			u += ( u.indexOf( '?' ) === -1 ? '?' : '&' ) + new URLSearchParams( query ).toString();
		}
		return u;
	}

	/**
	 * Calls the REST API. Job requests send the job token instead of the login nonce, so they keep
	 * working after an import has replaced the users table.
	 */
	async function api( method, path, options = {} ) {
		const headers = Object.assign( {}, options.headers || {} );
		if ( options.nonce !== false ) {
			headers[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		if ( options.token ) {
			headers[ 'X-SiteFerry-Job' ] = options.token;
		}
		let body;
		if ( options.json !== undefined ) {
			headers[ 'Content-Type' ] = 'application/json';
			body = JSON.stringify( options.json );
		} else if ( options.raw !== undefined ) {
			headers[ 'Content-Type' ] = 'application/octet-stream';
			body = options.raw;
		}
		const response = await fetch( url( path, options.query ), { method, headers, body, credentials: 'same-origin' } );
		let data = null;
		const answer = await response.text();
		try {
			data = JSON.parse( answer );
		} catch ( e ) {
			if ( response.ok ) {
				// An answer that is not JSON (often a PHP warning printed before it): say what came back.
				const error = new Error(
					sprintf(
						/* translators: %s: the start of the server's answer */
						__( 'The server sent an answer SiteFerry cannot read: %s', 'siteferry' ),
						answer.replace( /<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ).trim().slice( 0, 300 ) || __( '(an empty answer)', 'siteferry' )
					)
				);
				error.status = response.status;
				error.code = 'siteferry_unreadable';
				throw error;
			}
		}
		if ( ! response.ok ) {
			const error = new Error(
				( data && data.message ) ||
					sprintf(
						/* translators: %d: HTTP status code, such as 500 */
						__( 'Request failed (HTTP %d).', 'siteferry' ),
						response.status
					)
			);
			error.status = response.status;
			error.code = data && data.code ? data.code : '';
			throw error;
		}
		return data;
	}

	function el( tag, attrs, children ) {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ key, value ] ) => {
			if ( key === 'text' ) {
				node.textContent = value;
			} else if ( key === 'onclick' ) {
				node.addEventListener( 'click', value );
			} else {
				node.setAttribute( key, value );
			}
		} );
		( children || [] ).forEach( ( child ) => node.appendChild( typeof child === 'string' ? document.createTextNode( child ) : child ) );
		return node;
	}

	/**
	 * Children for an element whose translated sentence holds a node (such as a file name in its
	 * own span): the sentence is made with NODE_MARK where the node goes.
	 */
	const NODE_MARK = '\u0001';
	function around( text, node ) {
		const [ before, after ] = text.split( NODE_MARK );
		return [ before, node, after ].filter( ( part ) => part );
	}

	/** Whether a backup is protected with a password. */
	const isEncrypted = ( item ) => !! item && ! item.unlocked && ( !! item.encrypted || /\.enc$/i.test( item.name || '' ) );

	/**
	 * Asks for the password of a protected backup in a dialog. Resolves to the password, or null
	 * when cancelled. The password stays in this page only for the action it is asked for.
	 */
	function askPassword( title, text, error ) {
		const dialog = $( 'siteferry-password-dialog' );
		const input = $( 'siteferry-password-dialog-input' );
		$( 'siteferry-password-dialog-title' ).textContent = title;
		$( 'siteferry-password-dialog-text' ).textContent = text;
		$( 'siteferry-password-dialog-error' ).textContent = error || '';
		$( 'siteferry-password-dialog-error' ).hidden = ! error;
		input.value = '';
		return new Promise( ( resolve ) => {
			const done = () => {
				dialog.removeEventListener( 'close', done );
				const value = dialog.returnValue === 'ok' && input.value !== '' ? input.value : null;
				input.value = '';
				resolve( value );
			};
			dialog.addEventListener( 'close', done );
			dialog.returnValue = '';
			dialog.showModal();
			input.focus();
		} );
	}

	function button( text, onclick, className ) {
		return el( 'button', { type: 'button', class: className || 'button button-small', text, onclick } );
	}

	function bytes( n ) {
		const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		let i = 0;
		while ( n >= 1024 && i < units.length - 1 ) {
			n /= 1024;
			i++;
		}
		return ( i === 0 ? n : n.toFixed( 1 ) ) + ' ' + units[ i ];
	}

	function date( value ) {
		const d = typeof value === 'number' ? new Date( value * 1000 ) : new Date( value );
		return isNaN( d ) ? '' : d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
	}

	/** "media, plugins and themes", in the page's language. */
	function listOf( words ) {
		try {
			return new Intl.ListFormat( document.documentElement.lang || undefined, { style: 'long', type: 'conjunction' } ).format( words );
		} catch ( e ) {
			return words.join( ', ' );
		}
	}

	/** "12 plugins and 3 themes", leaving out a count of 0; '' when both are 0. */
	function samePluginsThemes( plugins, themes ) {
		const words = [];
		if ( plugins ) {
			/* translators: %d: a number of plugins */
			words.push( sprintf( _n( '%d plugin', '%d plugins', plugins, 'siteferry' ), plugins ) );
		}
		if ( themes ) {
			/* translators: %d: a number of themes */
			words.push( sprintf( _n( '%d theme', '%d themes', themes, 'siteferry' ), themes ) );
		}
		return listOf( words );
	}

	/** A message above the tabs; success messages go away by themselves. */
	function notice( message, type ) {
		const box = $( 'siteferry-notice' );
		box.className = 'sf-notice' + ( type === 'success' ? ' is-good' : type === 'error' ? ' is-bad' : '' );
		box.setAttribute( 'role', type === 'error' ? 'alert' : 'status' );
		box.replaceChildren(
			el( 'p', { text: message } ),
			el( 'button', { type: 'button', class: 'sf-notice-close', 'aria-label': __( 'Dismiss this message', 'siteferry' ), text: '×', onclick: () => ( box.hidden = true ) } )
		);
		box.hidden = false;
		const sheet = $( 'siteferry-options' );
		if ( sheet && sheet.open ) {
			// The page is behind the sheet: say it there too.
			const line = $( 'siteferry-options-message' );
			line.textContent = message;
			line.className = 'sf-sheet-message' + ( type === 'success' ? ' is-good' : '' );
			line.hidden = false;
		}
		clearTimeout( noticeTimer );
		if ( type === 'success' ) {
			noticeTimer = setTimeout( () => ( box.hidden = true ), 8000 );
		}
	}

	// ------------------------------------------------------------ the route

	function ferryNode() {
		const ns = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 32 20' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		[ 'M9 3h9l3 5H6z', 'M1 9h30l-4 8H5z' ].forEach( ( d ) => {
			const path = document.createElementNS( ns, 'path' );
			path.setAttribute( 'd', d );
			svg.appendChild( path );
		} );
		return el( 'span', { class: 'sf-ferry' }, [ svg ] );
	}

	const stepLabel = ( name ) => STEP_LABELS[ name ] || name;

	// A restore runs nine steps; the route shows them as four stages (the caption names the step).
	const STAGES = {
		'import.wpress': 'check',
		'import.inspect': 'check',
		'import.confirm': 'check',
		'import.safety': 'safety',
		'import.extract': 'restore',
		'import.verify': 'restore',
		'import.database': 'restore',
		'import.replace': 'restore',
		'import.swap': 'restore',
		'import.finish': 'finish',
	};
	const STAGE_LABELS = {
		check: __( 'Check', 'siteferry' ),
		safety: __( 'Safety backup', 'siteferry' ),
		restore: __( 'Restore', 'siteferry' ),
		finish: __( 'Finish', 'siteferry' ),
	};

	/** The job's steps as stages: their names, the current one, and how far into it the job is. */
	function stagesOf( names, index, fraction ) {
		if ( ! names.some( ( name ) => STAGES[ name ] ) ) {
			return { names, index, fraction, labels: names.map( stepLabel ) };
		}
		const stages = [];
		const members = [];
		names.forEach( ( name ) => {
			const stage = STAGES[ name ] || name;
			if ( stages[ stages.length - 1 ] !== stage ) {
				stages.push( stage );
				members.push( [] );
			}
			members[ members.length - 1 ].push( name );
		} );
		let before = 0;
		let at = stages.length;
		let within = 0;
		for ( let i = 0; i < stages.length; i++ ) {
			if ( index < before + members[ i ].length ) {
				at = i;
				within = ( index - before + fraction ) / members[ i ].length;
				break;
			}
			before += members[ i ].length;
		}
		return { names: stages, index: at, fraction: within, labels: stages.map( ( stage ) => STAGE_LABELS[ stage ] || stepLabel( stage ) ) };
	}

	/**
	 * Progress box: a title, the job's steps drawn as the legs of a route with the ferry where the
	 * job is, and the outcome below. `ends` names where the crossing starts and ends.
	 */
	function progressView( id, ends ) {
		const box = $( id );
		let leg = null;
		let alone = false; // The server goes on without this page.
		const pace = paceMeter();
		const part = ( name ) => box.querySelector( '.' + name );

		function frame( state, title ) {
			if ( ! part( 'sf-progress-head' ) ) {
				box.replaceChildren(
					el( 'div', { class: 'sf-progress-head' }, [ el( 'p', { class: 'sf-progress-title' } ), el( 'span', { class: 'sf-progress-percent' } ) ] ),
					el( 'div', { class: 'sf-route-wrap' } ),
					el( 'p', { class: 'sf-route-caption' } ),
					el( 'p', { class: 'sf-progress-pace', hidden: true }, [ el( 'span', { class: 'sf-pace-speed' } ), el( 'span', { class: 'sf-pace-alone' } ) ] ),
					el( 'div', { class: 'sf-progress-body' } )
				);
			}
			box.className = 'sf-progress is-' + state;
			if ( title !== undefined ) {
				part( 'sf-progress-title' ).textContent = title;
			}
			box.hidden = false;
		}

		function draw( names, index, fraction, arrived, labels, detail ) {
			labels = labels || names.map( stepLabel );
			leg = { names, index, fraction, labels };
			const wrap = part( 'sf-route-wrap' );
			const key = names.join( ' ' );
			let route = wrap.querySelector( '.sf-route' );
			if ( ! route || route.dataset.key !== key ) {
				route = el( 'div', { class: 'sf-route', 'data-key': key, style: '--legs:' + names.length, 'aria-hidden': 'true' }, [
					...names.map( ( name, i ) => el( 'div', { class: 'sf-leg' }, [ el( 'span', { class: 'sf-leg-track' } ), el( 'span', { class: 'sf-leg-fill' } ), el( 'span', { class: 'sf-leg-label', text: labels[ i ] } ) ] ) ),
					ferryNode(),
				] );
				const top = ends ? [ el( 'div', { class: 'sf-route-ends', 'aria-hidden': 'true' }, [ el( 'span', { text: ends[ 0 ] } ), el( 'span', { text: ends[ 1 ] } ) ] ) ] : [];
				wrap.replaceChildren( ...top, route );
			}
			route.classList.toggle( 'is-arrived', !! arrived );
			route.querySelectorAll( '.sf-leg' ).forEach( ( node, i ) => {
				node.className = 'sf-leg' + ( i < index ? ' is-done' : '' ) + ( i === index ? ' is-current' : '' );
				node.style.setProperty( '--fill', ( i === index ? Math.round( fraction * 100 ) : 0 ) + '%' );
			} );
			const at = Math.min( 1, ( index + fraction ) / names.length );
			route.querySelector( '.sf-ferry' ).style.setProperty( '--at', ( at * 100 ).toFixed( 2 ) + '%' );
			part( 'sf-progress-percent' ).textContent = Math.round( at * 100 ) + '%';
			part( 'sf-route-caption' ).textContent =
				index < names.length
					? sprintf(
							/* translators: 1: number of the current step, 2: number of steps, 3: name of the step, such as Database */
							__( 'Step %1$d of %2$d: %3$s', 'siteferry' ),
							index + 1,
							names.length,
							detail && detail !== labels[ index ]
								? sprintf(
										/* translators: 1: a stage of a restore, such as Restore, 2: the step it is at, such as Database */
										_x( '%1$s (%2$s)', 'stage and step', 'siteferry' ),
										labels[ index ],
										detail
								  )
								: labels[ index ]
					  )
					: sprintf(
							/* translators: %d: number of steps */
							_n( '%d step done', '%d steps done', names.length, 'siteferry' ),
							names.length
					  );
		}

		/** The line under the route: speed and time left, and whether the page may be closed. */
		function tempo( text ) {
			const line = part( 'sf-progress-pace' );
			part( 'sf-pace-speed' ).textContent = text;
			part( 'sf-pace-alone' ).textContent = alone ? __( 'You can close this page: this goes on by itself.', 'siteferry' ) : '';
			line.hidden = ! text && ! alone;
		}

		return {
			start( title ) {
				leg = null;
				alone = false;
				pace.reset();
				box.replaceChildren();
				frame( 'running', title );
				box.scrollIntoView( { block: 'nearest' } );
			},
			job( job ) {
				const p = job.progress || {};
				const step = job.step || {};
				const names = step.names && step.names.length ? step.names : [ step.name || job.type ];
				const index = Math.min( step.index || 0, names.length );
				const fraction = index < names.length && p.total > 0 ? Math.min( 1, ( p.done || 0 ) / p.total ) : 0;
				frame( 'running', p.message || __( 'Working...', 'siteferry' ) );
				const route = stagesOf( names, index, fraction );
				draw( route.names, route.index, route.fraction, false, route.labels, index < names.length ? stepLabel( names[ index ] ) : '' );
				tempo( BYTE_STEPS.includes( names[ index ] ) ? pace.read( p.done || 0, p.total || 0 ) : '' );
			},
			/** The server carries this job on by itself, with or without the page. */
			unattended() {
				alone = true;
			},
			note( message ) {
				frame( 'running', message );
			},
			update( done, total, message ) {
				frame( 'running', message );
				draw( [ 'upload' ], 0, total > 0 ? Math.min( 1, done / total ) : 0, false );
				tempo( pace.read( done, total ) );
			},
			/** Ends the crossing: arrived (every leg done), or stopped where the job is. */
			finish( ok, title, nodes, arrived = ok ) {
				frame( ok ? 'done' : 'failed', title );
				part( 'sf-progress-pace' ).hidden = true;
				if ( part( 'sf-progress-cancel' ) ) {
					part( 'sf-progress-cancel' ).remove();
				}
				if ( leg ) {
					if ( arrived ) {
						draw( leg.names, leg.names.length, 0, true, leg.labels );
					} else {
						draw( leg.names, leg.index, leg.fraction, false, leg.labels );
					}
					if ( ! ok || ! arrived ) {
						part( 'sf-progress-percent' ).textContent = ''; // Stopped, or waiting for a decision.
					}
				}
				part( 'sf-progress-body' ).replaceChildren( ...( nodes || [] ) );
				// A finished crossing can be put away (it also goes when another panel opens).
				if ( ! part( 'sf-progress-close' ) ) {
					part( 'sf-progress-head' ).appendChild( el( 'button', { type: 'button', class: 'sf-notice-close sf-progress-close', 'aria-label': __( 'Close', 'siteferry' ), text: '×', onclick: () => ( box.hidden = true ) } ) );
				}
			},
			hide() {
				box.hidden = true;
			},
			/** Puts a Cancel button in the box; `onCancel` runs once, when it is clicked. */
			cancellable( onCancel ) {
				frame( 'running' );
				const stop = button(
					__( 'Cancel', 'siteferry' ),
					() => {
						stop.disabled = true;
						stop.textContent = __( 'Cancelling...', 'siteferry' );
						onCancel();
					},
					'button sf-quiet sf-quiet-small sf-progress-cancel'
				);
				if ( part( 'sf-progress-cancel' ) ) {
					part( 'sf-progress-cancel' ).remove(); // The used one, after a cancel that was refused.
				}
				part( 'sf-progress-head' ).append( stop );
			},
		};
	}

	/** Steps whose progress counts bytes that travel. */
	const BYTE_STEPS = [ 'fetch.download', 'fetch.link', 'check.download' ];

	/**
	 * Speed and time left, from the last half minute (the data arrives in pieces, so it is measured
	 * from piece to piece). Says nothing until it can tell, or while nothing arrives.
	 */
	function paceMeter() {
		let seen = [];
		return {
			reset() {
				seen = [];
			},
			read( done, total ) {
				const now = Date.now();
				const last = seen[ seen.length - 1 ];
				if ( last && done < last.done ) {
					seen = []; // Another file, or a piece again.
				}
				if ( ! seen.length || done > seen[ seen.length - 1 ].done ) {
					seen.push( { at: now, done } );
				}
				while ( seen.length > 3 && now - seen[ 0 ].at > 30000 ) {
					seen.shift();
				}
				const first = seen[ 0 ];
				const end = seen[ seen.length - 1 ];
				if ( seen.length < 2 || end.at - first.at < 4000 || now - end.at > 20000 || total <= done ) {
					return '';
				}
				const rate = ( ( end.done - first.done ) * 1000 ) / ( end.at - first.at );
				return sprintf(
					/* translators: 1: amount per second, such as 4.2 MB, 2: time left, such as about 3 minutes left */
					__( '%1$s per second, %2$s', 'siteferry' ),
					bytes( rate ),
					timeLeft( Math.max( 0, ( total - done ) / rate - ( now - end.at ) / 1000 ) )
				);
			},
		};
	}

	/** "less than a minute left", "about 4 minutes left" or "about 2.5 hours left". */
	function timeLeft( seconds ) {
		if ( seconds < 60 ) {
			return __( 'less than a minute left', 'siteferry' );
		}
		if ( seconds < 5400 ) {
			const minutes = Math.round( seconds / 60 );
			/* translators: %d: number of minutes */
			return sprintf( _n( 'about %d minute left', 'about %d minutes left', minutes, 'siteferry' ), minutes );
		}
		/* translators: %s: number of hours, such as 2.5 */
		return sprintf( __( 'about %s hours left', 'siteferry' ), ( seconds / 3600 ).toFixed( 1 ) );
	}

	function warningList( job ) {
		if ( ! job.warnings || ! job.warnings.count ) {
			return [];
		}
		const list = el( 'ul', { class: 'sf-warnings' } );
		job.warnings.first.forEach( ( text ) => list.appendChild( el( 'li', { text } ) ) );
		if ( job.warnings.count > job.warnings.first.length ) {
			const more = job.warnings.count - job.warnings.first.length;
			list.appendChild(
				el( 'li', {
					text: sprintf(
						/* translators: %d: number of further warnings not shown */
						_n( '... and %d more (see the log in History).', '... and %d more (see the log in History).', more, 'siteferry' ),
						more
					),
				} )
			);
		}
		return [
			el( 'p', {
				text: sprintf(
					/* translators: %d: number of warnings */
					_n( '%d warning:', '%d warnings:', job.warnings.count, 'siteferry' ),
					job.warnings.count
				),
			} ),
			list,
		];
	}

	// ------------------------------------------------------------ SHA-256

	/**
	 * SHA-256 for pages without crypto.subtle (plain http on a domain). Round constants are
	 * derived from the primes as the standard defines them (FIPS 180-4).
	 */
	const sha256Fallback = ( function () {
		const primes = [];
		for ( let n = 2; primes.length < 64; n++ ) {
			if ( primes.every( ( p ) => n % p !== 0 ) ) {
				primes.push( n );
			}
		}
		const frac = ( x ) => Math.floor( ( x - Math.floor( x ) ) * 0x100000000 ) >>> 0;
		const K = primes.map( ( p ) => frac( Math.cbrt( p ) ) );
		const H0 = primes.slice( 0, 8 ).map( ( p ) => frac( Math.sqrt( p ) ) );
		const ror = ( x, n ) => ( x >>> n ) | ( x << ( 32 - n ) );

		return function ( input ) {
			const length = input.length;
			const padded = new Uint8Array( ( ( length + 9 + 63 ) >> 6 ) << 6 );
			padded.set( input );
			padded[ length ] = 0x80;
			const view = new DataView( padded.buffer );
			view.setUint32( padded.length - 8, Math.floor( length / 0x20000000 ) );
			view.setUint32( padded.length - 4, ( length * 8 ) >>> 0 );

			const H = H0.slice();
			const W = new Uint32Array( 64 );
			for ( let offset = 0; offset < padded.length; offset += 64 ) {
				for ( let i = 0; i < 16; i++ ) {
					W[ i ] = view.getUint32( offset + i * 4 );
				}
				for ( let i = 16; i < 64; i++ ) {
					const s0 = ror( W[ i - 15 ], 7 ) ^ ror( W[ i - 15 ], 18 ) ^ ( W[ i - 15 ] >>> 3 );
					const s1 = ror( W[ i - 2 ], 17 ) ^ ror( W[ i - 2 ], 19 ) ^ ( W[ i - 2 ] >>> 10 );
					W[ i ] = ( W[ i - 16 ] + s0 + W[ i - 7 ] + s1 ) >>> 0;
				}
				let [ a, b, c, d, e, f, g, h ] = H;
				for ( let i = 0; i < 64; i++ ) {
					const t1 = ( h + ( ror( e, 6 ) ^ ror( e, 11 ) ^ ror( e, 25 ) ) + ( ( e & f ) ^ ( ~e & g ) ) + K[ i ] + W[ i ] ) >>> 0;
					const t2 = ( ( ror( a, 2 ) ^ ror( a, 13 ) ^ ror( a, 22 ) ) + ( ( a & b ) ^ ( a & c ) ^ ( b & c ) ) ) >>> 0;
					h = g;
					g = f;
					f = e;
					e = ( d + t1 ) >>> 0;
					d = c;
					c = b;
					b = a;
					a = ( t1 + t2 ) >>> 0;
				}
				[ a, b, c, d, e, f, g, h ].forEach( ( value, i ) => {
					H[ i ] = ( H[ i ] + value ) >>> 0;
				} );
			}
			return H.map( ( x ) => x.toString( 16 ).padStart( 8, '0' ) ).join( '' );
		};
	} )();

	async function sha256( buffer ) {
		if ( window.crypto && window.crypto.subtle ) {
			const digest = await window.crypto.subtle.digest( 'SHA-256', buffer );
			return Array.from( new Uint8Array( digest ), ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		}
		return sha256Fallback( new Uint8Array( buffer ) );
	}

	// ------------------------------------------------------------ jobs

	/** The jobs that go on by themselves on the server when the page is closed. */
	const ALONE = [ 'fetch', 'export', 'send' ];

	/** Drives a job with its token, or only watches one that another browser started. */
	const follow = ( id, token, view ) => ( token ? driveJob( id, token, progressHandler( view ), view ) : watchJob( id, view ) );

	const wasCancelled = ( job ) => job.cancelled || job.error === 'Cancelled.';

	function remember( job, token ) {
		store.set( JOB_KEY, { id: job.id, type: job.type, token } );
	}

	/**
	 * Runs slices until the job finishes or waits for confirmation. Busy answers and network
	 * errors are retried with growing pauses, so a dropped connection does not lose the job.
	 */
	async function driveJob( id, token, onProgress, view ) {
		let failures = 0;
		let stopping = null; // The cancelling, once someone has clicked Cancel.
		if ( view ) {
			view.cancellable( () => ( stopping = stopJob( id, token ) ) );
		}
		// Slices start short (3 s), so the first steps show as they happen; after 15 seconds they grow
		// to 8 s, so long transfers spend their time moving data (each slice opens its storage
		// connection once). Where the server answers the live reads while a slice runs, slices go to
		// full length at once: the live reads show the progress.
		let seconds = 3;
		const began = Date.now();
		for ( ;; ) {
			if ( stopping ) {
				const ended = await stopping;
				if ( ended ) {
					return ended;
				}
				stopping = null; // Could not be cancelled (the notice says why): it goes on.
				view.cancellable( () => ( stopping = stopJob( id, token ) ) );
			}
			let job;
			let gotLive = false;
			// While a slice runs (up to 15 seconds), its live step and progress are read every 0.7
			// seconds, so the ferry crosses leg by leg instead of jumping at the end of the slice.
			let inFlight = true;
			( async () => {
				while ( inFlight ) {
					await sleep( 700 );
					if ( ! inFlight ) {
						break;
					}
					try {
						const live = await api( 'GET', 'jobs/' + id, { token, nonce: false } );
						if ( inFlight && live && ( live.status === 'running' || live.status === 'pending' ) ) {
							gotLive = true;
							onProgress( live );
						}
					} catch ( error ) {} // Only the picture; the slice itself goes on.
				}
			} )();
			try {
				job = await api( 'POST', 'jobs/' + id + '/run', seconds ? { token, nonce: false, json: { seconds } } : { token, nonce: false } );
				failures = 0;
				if ( gotLive ) {
					seconds = 0; // Live reads work here: full-length slices.
				} else if ( seconds && Date.now() - began > 15000 ) {
					seconds = 8;
				}
			} catch ( error ) {
				inFlight = false;
				if ( stopping ) {
					continue; // The answer to the cancelling decides.
				}
				if ( error.status === 409 ) {
					// The site's own request is running it (some jobs go on by themselves), or this page's
					// earlier one still is: show how far it is, and try again.
					try {
						const live = await api( 'GET', 'jobs/' + id, { token, nonce: false } );
						if ( live && ( live.status === 'running' || live.status === 'pending' ) ) {
							if ( view && ALONE.includes( live.type ) ) {
								view.unattended();
							}
							onProgress( live );
						}
					} catch ( e ) {} // Only the picture.
					await sleep( 1500 );
					continue;
				}
				if ( error.status === 403 || error.status === 404 || ++failures > 6 ) {
					throw error;
				}
				onProgress(
					null,
					sprintf(
						/* translators: %d: number of the retry attempt */
						__( 'Connection problem; retrying (%d)...', 'siteferry' ),
						failures
					)
				);
				await sleep( Math.min( 30000, 1000 * 2 ** failures ) );
				continue;
			}
			inFlight = false;
			if ( stopping && job.status !== 'done' ) {
				continue;
			}
			onProgress( job );
			if ( job.status === 'done' || job.status === 'failed' || job.status === 'waiting' ) {
				return job;
			}
		}
	}

	/**
	 * Watches a job that runs by itself and that another browser started: no slices from here, only
	 * the picture, and Cancel. Resolves to the ended job, as driveJob does.
	 */
	async function watchJob( id, view ) {
		let stopping = null;
		let failures = 0;
		const offer = () => view.cancellable( () => ( stopping = stopJob( id, null ) ) );
		view.unattended();
		offer();
		for ( ;; ) {
			if ( stopping ) {
				const ended = await stopping;
				if ( ended ) {
					return ended;
				}
				stopping = null;
				offer();
			}
			try {
				const job = await api( 'GET', 'jobs/' + id );
				failures = 0;
				if ( ! stopping ) {
					view.job( job );
					if ( job.status === 'done' || job.status === 'failed' ) {
						return job;
					}
				}
			} catch ( error ) {
				if ( error.status === 403 || error.status === 404 || ++failures > 6 ) {
					throw error;
				}
			}
			await sleep( 1500 );
		}
	}

	/**
	 * Cancels a job this page is running. The server asks the running piece to end first. Resolves
	 * to the ended job (with `cancelled`, unless it finished just before), or null when it cannot be
	 * cancelled.
	 */
	async function stopJob( id, token ) {
		for ( let attempt = 0; ; attempt++ ) {
			try {
				const job = await api( 'POST', 'jobs/' + id + '/cancel', { token } );
				return { ...job, cancelled: job.status !== 'done' };
			} catch ( error ) {
				if ( error.status === 409 && attempt < 8 ) {
					await sleep( 700 ); // Still in the middle of a piece.
					continue;
				}
				/* translators: %s: error message */
				notice( sprintf( __( 'Could not cancel: %s', 'siteferry' ), error.message ), 'error' );
				return null;
			}
		}
	}

	function progressHandler( view ) {
		return ( job, message ) => ( job ? view.job( job ) : view.note( message ) );
	}

	// ------------------------------------------------------------ dates and sites

	const DAY = 86400000;

	/** "Today, 7:21 PM", "Yesterday, 9:02 AM" or "Nov 2, 2026, 3:05 AM"; lower-cased inside a sentence. */
	function when( seconds, inSentence ) {
		if ( ! seconds ) {
			return '';
		}
		const d = new Date( seconds * 1000 );
		const time = d.toLocaleTimeString( undefined, { hour: 'numeric', minute: '2-digit' } );
		const start = new Date();
		start.setHours( 0, 0, 0, 0 );
		if ( d >= start ) {
			if ( inSentence ) {
				/* translators: %s: a time of day, such as 9:00 AM; used inside a sentence */
				return sprintf( __( 'today, %s', 'siteferry' ), time );
			}
			/* translators: %s: a time of day, such as 7:21 PM */
			return sprintf( __( 'Today, %s', 'siteferry' ), time );
		}
		if ( d >= new Date( start.getTime() - DAY ) ) {
			if ( inSentence ) {
				/* translators: %s: a time of day, such as 9:02 AM; used inside a sentence */
				return sprintf( __( 'yesterday, %s', 'siteferry' ), time );
			}
			/* translators: %s: a time of day, such as 9:02 AM */
			return sprintf( __( 'Yesterday, %s', 'siteferry' ), time );
		}
		return d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
	}

	/** A time to come: "today, 9:00 AM", "tomorrow, 3:00 AM" or "Monday, Nov 9, 9:00 AM". */
	function upcoming( seconds ) {
		if ( ! seconds ) {
			return '';
		}
		const d = new Date( seconds * 1000 );
		const time = d.toLocaleTimeString( undefined, { hour: 'numeric', minute: '2-digit' } );
		const start = new Date();
		start.setHours( 0, 0, 0, 0 );
		const days = Math.floor( ( new Date( d ).setHours( 0, 0, 0, 0 ) - start.getTime() ) / DAY );
		if ( days === 0 ) {
			/* translators: %s: a time of day, such as 9:00 AM; used inside a sentence */
			return sprintf( __( 'today, %s', 'siteferry' ), time );
		}
		if ( days === 1 ) {
			/* translators: %s: a time of day, such as 3:00 AM; used inside a sentence */
			return sprintf( __( 'tomorrow, %s', 'siteferry' ), time );
		}
		return sprintf(
			/* translators: 1: a date, such as Monday, Nov 9, 2: a time of day, such as 9:00 AM */
			__( '%1$s, %2$s', 'siteferry' ),
			d.toLocaleDateString( undefined, { weekday: 'long', month: 'short', day: 'numeric' } ),
			time
		);
	}

	/** The next scheduled run; with the site's own time when the viewer's time zone differs. */
	function nextRun() {
		const text = upcoming( schedule.next );
		const viewer = -new Date( schedule.next * 1000 ).getTimezoneOffset() * 60;
		return schedule.next_site && viewer !== schedule.next_offset
			? sprintf(
					/* translators: 1: date and time in the viewer's time zone, 2: the same moment in the site's time zone */
					__( '%1$s your time (%2$s site time)', 'siteferry' ),
					text,
					schedule.next_site
			  )
			: text;
	}

	/** A site address without scheme, "www." or trailing slash, for comparing sites. */
	function siteKey( address ) {
		return String( address || '' ).toLowerCase().replace( /^[a-z]+:\/\//, '' ).replace( /^www\./, '' ).replace( /\/+$/, '' );
	}

	function hostOf( address ) {
		return String( address || '' ).replace( /^[a-z]+:\/\//i, '' ).replace( /\/+$/, '' );
	}

	/** The start of the file names SiteFerry gives this site's backups (as Export::archive_name). */
	const OWN_LABEL = ( function () {
		try {
			const u = new URL( cfg.home );
			const label = ( u.hostname + ( u.port ? '-' + u.port : '' ) + ( u.pathname && u.pathname !== '/' ? '-' + u.pathname : '' ) )
				.toLowerCase()
				.replace( /[^a-z0-9]+/g, '-' )
				.replace( /^-+|-+$/g, '' );
			return ( label || 'site' ).slice( 0, 40 ).replace( /-+$/, '' );
		} catch ( e ) {
			return '';
		}
	} )();

	/** Whether a backup was made from this site (its manifest says so, or its file name does). */
	function ours( item ) {
		if ( item.source ) {
			return siteKey( item.source ) === siteKey( cfg.home );
		}
		return '' !== OWN_LABEL && new RegExp( '^' + OWN_LABEL.replace( /[-]/g, '\\-' ) + '-\\d{4}-\\d{2}-\\d{2}-[a-f0-9]{12}\\.' ).test( item.name );
	}

	// ------------------------------------------------------------ back up

	async function loadTables() {
		if ( ! can( 'backup' ) ) {
			return;
		}
		const box = $( 'siteferry-tables' );
		try {
			const tables = await api( 'GET', 'tables' );
			box.replaceChildren(
				...tables.map( ( t ) =>
					el( 'label', {}, [
						el( 'input', { type: 'checkbox', name: 'exclude_tables', value: t.name } ),
						' ' + t.name + ' ',
						el( 'span', {
							class: 'sf-table-size',
							text: sprintf(
								/* translators: 1: number of rows, 2: size such as 12 MB */
								_n( '%1$d row, %2$s', '%1$d rows, %2$s', t.rows, 'siteferry' ),
								t.rows,
								bytes( t.data )
							),
						} ),
					] )
				)
			);
			// Tables left out before stay left out (when they still exist).
			const left = choices ? choices.exclude_tables : [];
			box.querySelectorAll( 'input[name=exclude_tables]' ).forEach( ( input ) => {
				input.checked = left.indexOf( input.value ) !== -1;
			} );
			tablesLoaded = true;
			countLeftOutTables();
			renderNowLine();
			if ( space ) {
				renderSpace();
			}
		} catch ( error ) {
			box.textContent = error.message;
		}
	}

	function countLeftOutTables() {
		const n = document.querySelectorAll( '#siteferry-tables input:checked' ).length;
		const badge = $( 'siteferry-tables-count' );
		/* translators: %d: number of database tables left out of the backup */
		badge.textContent = sprintf( _n( '%d left out', '%d left out', n, 'siteferry' ), n );
		badge.hidden = n === 0;
	}

	/** "Where it goes": this server, or one of the storages that are ready. */
	function renderSendOptions() {
		const box = $( 'siteferry-send-options' );
		const checked = box.querySelector( 'input:checked' );
		const current = null !== wantedSendTo ? wantedSendTo : checked ? checked.value : '';
		const ready = destinations.filter( ( d ) => d.ready );
		box.replaceChildren(
			box.querySelector( '.sf-choice' ),
			...ready.map( ( d ) =>
				el( 'label', { class: 'sf-choice' }, [
					el( 'input', { type: 'radio', name: 'send_to', value: d.id } ),
					el( 'span', { class: 'sf-choice-name', text: d.label } ),
					el( 'span', { class: 'sf-choice-note', text: d.description } ),
				] )
			)
		);
		const keep = Array.from( box.querySelectorAll( 'input' ) ).find( ( input ) => input.value === current ) || box.querySelector( 'input' );
		keep.checked = true;
		if ( destinationsLoaded ) {
			// A remembered storage that is no longer ready falls back to this server, as shown.
			wantedSendTo = null;
		}
		$( 'siteferry-no-storage' ).hidden = ready.length > 0;
		syncDeleteAfter();
		renderNowLine();
	}

	function syncDeleteAfter() {
		const choice = $( 'siteferry-export-form' ).querySelector( 'input[name=send_to]:checked' );
		$( 'siteferry-delete-after' ).hidden = ! choice || ! choice.value;
	}

	/** Compression applies to SiteFerry's own format only. */
	function syncFormat() {
		const format = $( 'siteferry-export-form' ).querySelector( 'input[name=format]:checked' );
		const wpress = !! format && format.value === 'wpress';
		const row = $( 'siteferry-compress-row' );
		if ( row ) {
			row.hidden = wpress;
		}
		// SiteFerry protects only its own format with a password.
		if ( $( 'siteferry-encrypt-row' ) ) {
			$( 'siteferry-encrypt-row' ).hidden = wpress;
			$( 'siteferry-encrypt-fields' ).hidden = wpress || ! $( 'siteferry-encrypt' ).checked;
			// Sent to a storage without a password: recommend one.
			const sendTo = $( 'siteferry-export-form' ).querySelector( 'input[name=send_to]:checked' );
			$( 'siteferry-encrypt-hint' ).hidden = wpress || $( 'siteferry-encrypt' ).checked || ! sendTo || ! sendTo.value;
		}
		syncChangesOnly();
	}

	/** The full backup "Back up now" builds on with these choices, or null when it makes a full one. */
	function changesOnlyBase( c ) {
		if ( ! c.changes_only || c.format === 'wpress' || c.encrypt ) {
			return null;
		}
		return changesBase();
	}

	/** The newest full backup on this server a changes-only backup can be built on, or null. */
	function changesBase() {
		let best = null;
		( localBackups || [] ).forEach( ( b ) => {
			if ( b.can_be_base && ( ! best || String( b.created ) > String( best.created ) ) ) {
				best = b;
			}
		} );
		return best;
	}

	/** "Only changes since the last full backup": possible with a full backup here, in SiteFerry's format, without a password. */
	function syncChangesOnly() {
		const box = $( 'siteferry-changes-only' );
		if ( ! box ) {
			return;
		}
		const format = $( 'siteferry-export-form' ).querySelector( 'input[name=format]:checked' );
		const wpress = !! format && format.value === 'wpress';
		const encrypt = !! $( 'siteferry-encrypt' ) && $( 'siteferry-encrypt' ).checked;
		const base = changesBase();
		let reason = '';
		if ( wpress ) {
			reason = __( 'Not for .wpress files: changes-only backups are always SiteFerry backups.', 'siteferry' );
		} else if ( encrypt ) {
			reason = __( 'Not with a password yet: untick “Protect the backup with a password” to use it.', 'siteferry' );
		} else if ( localBackups && ! base ) {
			reason = __( 'There is no full backup of this site on this server yet. Make one first; the next backups can then hold only the changes.', 'siteferry' );
		}
		box.disabled = !! reason;
		const base_label = base ? base.title || when( Math.round( Date.parse( base.created ) / 1000 ) ) : '';
		$( 'siteferry-changes-note' ).textContent =
			reason ||
			( base
				? sprintf(
						/* translators: %s: the full backup, such as its name or date */
						__( 'Much smaller and quicker: the whole database, and only the files added or changed since the full backup of %s. It takes that backup’s choices of what to leave out, and restoring it needs that full backup too.', 'siteferry' ),
						base_label
				  )
				: __( 'Much smaller and quicker: the whole database, and only the files added or changed since then. Restoring it needs that full backup too, so it stays on this server.', 'siteferry' ) );
	}

	/** Back up now: the choices in Options (closed or open) go to the export. */
	/** The buttons that start a backup are off while one runs. */
	function setBackingUp( on ) {
		const now = $( 'siteferry-backup-now' );
		if ( ! now ) {
			return;
		}
		[ now, ...document.querySelectorAll( '#siteferry-export-form button[type=submit]' ) ].forEach( ( starter ) => ( starter.disabled = on ) );
		now.querySelector( '.sf-btn-label' ).textContent = on ? __( 'Backing up...', 'siteferry' ) : __( 'Back up now', 'siteferry' );
	}

	async function startExport( event ) {
		event.preventDefault();
		const form = event.target;
		// The same choices the line under the buttons shows (also before the tables or storages are listed).
		const options = currentChoices();
		const downloadWhenReady = options.download;
		const changesFrom = changesOnlyBase( options );
		if ( changesFrom ) {
			options.changes_since = changesFrom.name; // Built on the newest full backup here.
		}
		delete options.encrypt; // Page-only choices, not export options.
		delete options.download;
		delete options.changes_only;
		options.title = form.elements.title.value;
		options.note = form.elements.note.value;
		options.tags = form.elements.tags.value;
		if ( $( 'siteferry-encrypt' ) && $( 'siteferry-encrypt' ).checked && options.format !== 'wpress' ) {
			const password = $( 'siteferry-password' ).value;
			const problem =
				password === ''
					? __( 'Enter a password for the backup, or untick “Protect the backup with a password”.', 'siteferry' )
					: password.length < 8
					? __( 'The password needs at least 8 characters.', 'siteferry' )
					: password !== $( 'siteferry-password-again' ).value
					? __( 'The two passwords are not the same.', 'siteferry' )
					: '';
			if ( problem ) {
				toggleDrawer( 'options', true );
				notice( problem, 'error' );
				$( 'siteferry-password' ).focus();
				return;
			}
			options.password = password;
		}
		const target = destination( options.send_to );
		const view = progressView( 'siteferry-job-progress', [ __( 'This site', 'siteferry' ), target ? target.short : __( 'This server', 'siteferry' ) ] );
		setBackingUp( true );
		// The choices are made; close Options so the progress shows right under the header.
		toggleDrawer( 'options', false );
		view.start( __( 'Starting the backup...', 'siteferry' ) );
		try {
			const started = await api( 'POST', 'exports', { json: options } );
			remember( started.job, started.token );
			// A name, note and tags belong to this backup only.
			[ 'title', 'note', 'tags' ].forEach( ( field ) => {
				form.elements[ field ].value = '';
			} );
			await finishExport( started.job.id, started.token, view, downloadWhenReady );
		} catch ( error ) {
			view.finish( false, __( 'The backup was not made', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			setBackingUp( false );
		}
	}

	async function finishExport( id, token, view, downloadWhenReady ) {
		const job = await follow( id, token, view );
		store.remove( JOB_KEY );
		if ( wasCancelled( job ) ) {
			view.hide();
			notice( __( 'The backup was cancelled. What it had made so far is deleted.', 'siteferry' ), 'success' );
			return;
		}
		if ( job.status !== 'done' ) {
			view.finish( false, __( 'The backup was not made', 'siteferry' ), [ el( 'p', { text: job.error } ), ...warningList( job ) ] );
			return;
		}
		const r = job.result;
		if ( r.moved ) {
			view.finish(
				true,
				sprintf(
					/* translators: %s: where it went, such as Dropbox or another site's host name */
					__( 'Sent to %s', 'siteferry' ),
					hostOf( r.moved.to )
				),
				[
					el( 'p', {
						text: sprintf(
							/* translators: 1: size such as 12 MB, 2: address of the other site */
							__( 'This site (%1$s, encrypted with the key) is now on %2$s. Nothing on that site has changed yet.', 'siteferry' ),
							bytes( r.moved.size ),
							r.moved.to
						),
					} ),
					el( 'p', { text: __( 'To finish, open SiteFerry there and click "Move it here" under "Restore or move".', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions' }, [
						el( 'a', {
							class: 'button button-primary',
							// The other site says where its SiteFerry page is (SiteFerry 0.20.0 and later).
							href: r.moved.admin || r.moved.to.replace( /\/+$/, '' ) + '/wp-admin/admin.php?page=siteferry',
							target: '_blank',
							rel: 'noopener',
							text: __( 'Open SiteFerry there', 'siteferry' ),
						} ),
					] ),
				]
			);
			loadBackups();
			return;
		}
		let stored;
		if ( ! r.sent ) {
			stored = sprintf(
				/* translators: 1: size such as 12 MB, 2: number of files */
				_n( '%1$s · %2$d file, stored on this server.', '%1$s · %2$d files, stored on this server.', r.files, 'siteferry' ),
				bytes( r.size ),
				r.files
			);
		} else if ( r.deleted_local ) {
			stored = sprintf(
				/* translators: 1: size such as 12 MB, 2: number of files, 3: name of the storage, such as Dropbox */
				_n( '%1$s · %2$d file, stored on %3$s.', '%1$s · %2$d files, stored on %3$s.', r.files, 'siteferry' ),
				bytes( r.size ),
				r.files,
				r.sent.where
			);
		} else {
			stored = sprintf(
				/* translators: 1: size such as 12 MB, 2: number of files, 3: name of the storage, such as Dropbox */
				_n( '%1$s · %2$d file, stored on this server and on %3$s.', '%1$s · %2$d files, stored on this server and on %3$s.', r.files, 'siteferry' ),
				bytes( r.size ),
				r.files,
				r.sent.where
			);
		}
		const nodes = [
			el( 'p', { text: stored } ),
			el( 'p', {}, [ el( 'span', { class: 'sf-result-name', text: r.name } ) ] ),
		];
		if ( r.base ) {
			nodes.splice(
				1,
				0,
				el( 'p', {
					text: sprintf(
						/* translators: %s: file name of the full backup */
						__( 'Changes only: the files changed since the full backup %s, and the whole database. Keep that full backup; restoring this one needs it.', 'siteferry' ),
						r.base
					),
				} )
			);
		}
		const actions = [];
		if ( ! r.deleted_local ) {
			actions.push( el( 'a', { class: 'button button-primary', href: downloadUrl( r.name ), text: __( 'Download', 'siteferry' ) } ) );
			destinations
				.filter( ( d ) => d.ready && ! ( r.sent && r.sent.destination === d.id ) )
				.forEach( ( d ) =>
					actions.push(
						button(
							sprintf(
								/* translators: %s: name of the storage, such as Dropbox */
								__( 'Also send to %s', 'siteferry' ),
								d.short
							),
							() => sendTo( d, r.name ),
							'button sf-quiet'
						)
					)
				);
		}
		actions.push( button( __( 'Add a name or note', 'siteferry' ), () => editByName( r.sent && r.deleted_local ? r.sent.name : r.name ), 'button sf-quiet' ) );
		if ( actions.length ) {
			nodes.push( el( 'p', { class: 'sf-actions' }, actions ) );
		}
		justMade = r.deleted_local ? '' : r.name;
		view.finish( true, __( 'Backup ready', 'siteferry' ), [ ...nodes, ...warningList( job ) ] );
		loadBackups();
		if ( downloadWhenReady && ! r.deleted_local ) {
			window.location.assign( downloadUrl( r.name ) );
		}
	}

	// ------------------------------------------------------------ remembered choices

	/** The choices of "Back up now" as Options shows them (never the name, note, tags or password). */
	function currentChoices() {
		const form = $( 'siteferry-export-form' );
		const out = { exclude_tables: [] };
		form.querySelectorAll( 'input[type=checkbox][name]' ).forEach( ( input ) => {
			if ( input.name === 'exclude_tables' ) {
				if ( input.checked ) {
					out.exclude_tables.push( input.value );
				}
			} else {
				out[ input.name ] = input.checked;
			}
		} );
		if ( ! tablesLoaded && choices ) {
			out.exclude_tables = choices.exclude_tables.slice(); // The tables are not listed yet.
		}
		const format = form.querySelector( 'input[name=format]:checked' );
		out.format = format ? format.value : 'tar';
		const where = form.querySelector( 'input[name=send_to]:checked' );
		out.send_to = null !== wantedSendTo ? wantedSendTo : where ? where.value : '';
		out.encrypt = !! $( 'siteferry-encrypt' ) && $( 'siteferry-encrypt' ).checked;
		out.download = $( 'siteferry-download-ready' ).checked;
		if ( out.format === 'wpress' ) {
			out.compress = false;
			out.encrypt = false;
			out.changes_only = false;
		}
		if ( out.encrypt ) {
			out.changes_only = false;
		}
		if ( ! out.send_to ) {
			out.delete_after_send = false;
		}
		return out;
	}

	/** Puts choices into Options: as the page loads, or when going back to the defaults. */
	function applyChoices( c ) {
		choices = c;
		const form = $( 'siteferry-export-form' );
		form.querySelectorAll( 'input[type=checkbox][name]' ).forEach( ( input ) => {
			if ( input.name === 'exclude_tables' ) {
				input.checked = c.exclude_tables.indexOf( input.value ) !== -1;
			} else if ( Object.prototype.hasOwnProperty.call( c, input.name ) ) {
				input.checked = !! c[ input.name ];
			}
		} );
		const format = form.querySelector( 'input[name=format][value="' + ( c.format === 'wpress' ? 'wpress' : 'tar' ) + '"]' );
		if ( format ) {
			format.checked = true;
		}
		if ( $( 'siteferry-encrypt' ) ) {
			$( 'siteferry-encrypt' ).checked = !! c.encrypt;
		}
		$( 'siteferry-download-ready' ).checked = !! c.download;
		wantedSendTo = c.send_to || '';
		renderSendOptions();
		syncFormat();
		countLeftOutTables();
		if ( space ) {
			renderSpace();
		}
		renderNowLine();
	}

	/** A choice in Options changed: the line under the buttons shows it, and it is remembered. */
	function choicesChanged( event ) {
		const target = event ? event.target : null;
		if ( target && ( target.type === 'text' || target.type === 'password' || target.tagName === 'TEXTAREA' ) ) {
			return; // The name, note, tags and password belong to one backup.
		}
		if ( target && target.name === 'send_to' ) {
			wantedSendTo = null;
		}
		renderNowLine(); // Kept only when "Save as my settings" is clicked.
	}

	let choicesSaving = Promise.resolve(); // Saves go one after the other, so the last one wins.

	function saveChoices() {
		choicesTimer = null;
		const json = currentChoices();
		choicesSaving = choicesSaving.then( () => storeChoices( json ) );
		return choicesSaving;
	}

	async function storeChoices( json ) {
		try {
			choices = await api( 'POST', 'choices', { json } );
			renderNowLine();
			notice( __( 'Saved. “Back up now” uses these settings from now on.', 'siteferry' ), 'success' );
		} catch ( error ) {
			notice(
				sprintf(
					/* translators: %s: error message */
					__( 'Your backup choices could not be remembered: %s', 'siteferry' ),
					error.message
				),
				'error'
			);
		}
	}

	async function useDefaultChoices() {
		clearTimeout( choicesTimer );
		choicesTimer = null;
		await choicesSaving; // A save still on its way must not bring the old choices back.
		try {
			applyChoices( await api( 'DELETE', 'choices' ) );
			notice( __( 'Reset to defaults: the whole site, kept on this server.', 'siteferry' ), 'success' );
		} catch ( error ) {
			notice( error.message, 'error' );
		}
	}

	/** Words for the parts a backup leaves out ("media", "inactive plugins", "2 database tables"). */
	function leftOutWords( c, tables ) {
		const left = [];
		if ( c.exclude_media ) {
			left.push( __( 'media', 'siteferry' ) );
		}
		if ( c.exclude_plugins ) {
			left.push( __( 'plugins', 'siteferry' ) );
		} else if ( c.exclude_inactive_plugins ) {
			left.push( __( 'inactive plugins', 'siteferry' ) );
		}
		if ( c.exclude_themes ) {
			left.push( __( 'themes', 'siteferry' ) );
		} else if ( c.exclude_inactive_themes ) {
			left.push( __( 'inactive themes', 'siteferry' ) );
		}
		if ( tables ) {
			/* translators: %d: number of database tables left out */
			left.push( sprintf( _n( '%d database table', '%d database tables', tables, 'siteferry' ), tables ) );
		}
		return left;
	}

	/** The line under the buttons: what "Back up now" makes with the choices in Options. */
	function renderNowLine() {
		const line = $( 'siteferry-now-line' );
		if ( ! destinationsLoaded ) {
			return; // Where it goes is known once the storages are.
		}
		const c = currentChoices();
		const left = leftOutWords( c, c.exclude_tables.length );
		const what = left.length
			? sprintf(
					/* translators: %s: list of parts left out, such as media and plugins */
					__( 'the site without %s', 'siteferry' ),
					listOf( left )
			  )
			: __( 'the whole site', 'siteferry' );
		let file;
		if ( c.format === 'wpress' ) {
			file = __( 'a .wpress file', 'siteferry' );
		} else {
			file = c.compress ? __( 'a .tar.gz file', 'siteferry' ) : __( 'a .tar file', 'siteferry' );
		}
		if ( c.encrypt ) {
			/* translators: %s: a kind of file, such as a .tar file */
			file = sprintf( __( '%s protected with a password', 'siteferry' ), file );
		}
		const target = c.send_to ? destination( c.send_to ) : null;
		let where = __( 'kept on this server', 'siteferry' );
		if ( target ) {
			where = c.delete_after_send
				? /* translators: %s: name of the storage, such as Dropbox */
				  sprintf( __( 'sent to %s and then deleted here', 'siteferry' ), target.short )
				: /* translators: %s: name of the storage, such as Dropbox */
				  sprintf( __( 'sent to %s and kept here too', 'siteferry' ), target.short );
		}
		const changesFrom = changesOnlyBase( c );
		let text = changesFrom
			? sprintf(
					/* translators: 1: the file, such as a .tar file, 2: where it goes, such as kept on this server */
					__( '“Back up now” saves the whole database and only the files changed since the last full backup, as %1$s, %2$s.', 'siteferry' ),
					file,
					where
			  )
			: sprintf(
					/* translators: 1: what is backed up, such as the whole site, 2: the file, such as a .tar file, 3: where it goes, such as kept on this server */
					__( '“Back up now” saves %1$s as %2$s, %3$s.', 'siteferry' ),
					what,
					file,
					where
			  );
		const downloads = c.download && ! ( target && c.delete_after_send ); // (A backup deleted here is not there to download.)
		if ( downloads ) {
			text += ' ' + __( 'It is also downloaded to your computer.', 'siteferry' );
		}
		// What it makes, at a glance: one chip per choice. The full sentence is for screen readers.
		const chip = ( label, icon, extra ) => el( 'span', { class: 'sf-pill' + ( extra ? ' ' + extra : '' ) }, [ el( 'span', { class: 'dashicons dashicons-' + icon, 'aria-hidden': 'true' } ), label ] );
		const chips = [
			chip(
				left.length
					? sprintf(
							/* translators: %s: list of left-out parts, such as "media and plugins" */
							__( 'Without %s', 'siteferry' ),
							listOf( left )
					  )
					: __( 'Whole site', 'siteferry' ),
				'admin-site-alt3'
			),
			chip( c.format === 'wpress' ? __( '.wpress file', 'siteferry' ) : c.compress ? __( '.tar.gz file', 'siteferry' ) : __( '.tar file', 'siteferry' ), 'media-archive' ),
		];
		if ( changesFrom ) {
			chips.push( chip( __( 'Changes only', 'siteferry' ), 'update' ) );
		}
		if ( c.encrypt ) {
			chips.push( chip( __( 'Password', 'siteferry' ), 'lock' ) );
		}
		if ( target ) {
			chips.push(
				chip(
					c.delete_after_send
						? target.short
						: sprintf(
								/* translators: %s: name of the storage, such as Dropbox */
								__( '%s and this server', 'siteferry' ),
								target.short
						  ),
					'cloud-upload'
				)
			);
		} else {
			chips.push( chip( __( 'This server', 'siteferry' ), 'database' ) );
		}
		if ( downloads ) {
			chips.push( chip( __( 'Downloaded too', 'siteferry' ), 'download' ) );
		}
		if ( forecast && forecast.make ) {
			// About how long, from the last backup of this kind (and the last upload there).
			const make = forecast.send ? [ forecast.make[ 0 ] + forecast.send[ 0 ], forecast.make[ 1 ] + forecast.send[ 1 ] ] : forecast.make;
			chips.push( chip( duration( make, true ), 'clock', 'is-forecast' ) );
		}
		if ( choicesDirty() ) {
			chips.push( el( 'span', { class: 'sf-pill is-unsaved', text: __( 'Not saved', 'siteferry' ) } ) );
		}
		line.replaceChildren( el( 'span', { class: 'screen-reader-text', text } ), ...chips );
		line.hidden = false;
		syncChoicesState();
	}

	/** Whether the choices in Backup options differ from the saved ones. */
	function choicesDirty() {
		if ( ! choices ) {
			return false;
		}
		const now = currentChoices();
		return Object.keys( now ).some( ( key ) => JSON.stringify( now[ key ] ) !== JSON.stringify( choices[ key ] ) );
	}

	/** The Save button and the note at the end of Backup options. */
	function syncChoicesState() {
		const dirty = choicesDirty();
		$( 'siteferry-options-save' ).disabled = ! dirty;
		$( 'siteferry-options-state' ).textContent = dirty
			? __( 'These changes apply to your next backup only, until you save them.', 'siteferry' )
			: __( 'These are your saved settings. The name, note, tags and password are only ever used for one backup.', 'siteferry' );
	}

	// ------------------------------------------------------------ storage

	async function loadDestinations( given ) {
		try {
			destinations = given || ( await api( 'GET', 'storage' ) );
		} catch ( error ) {
			destinations = [];
			notice(
				sprintf(
					/* translators: %s: error message */
					__( 'Cannot read the storage settings: %s', 'siteferry' ),
					error.message
				),
				'error'
			);
		}
		destinationsLoaded = true;
		renderSendOptions();
		renderDrive();
		if ( schedule ) {
			renderScheduleWhere( false );
			renderScheduleLine();
		}
		document.querySelectorAll( '.siteferry-storage-form' ).forEach( ( form ) => fillStorageForm( form ) );
		return destinations.filter( ( d ) => d.ready );
	}

	function destination( id ) {
		return destinations.find( ( d ) => d.id === id ) || null;
	}

	/**
	 * Shows a destination's saved settings in its form and its state on its card. Password fields
	 * always stay empty; unsaved checkboxes and selects take their data-default.
	 */
	/**
	 * The card's badge and line. Complete settings are only "Working" once a connection test
	 * with them has passed; before that they are "Not tested", after a failed test "Test failed".
	 */
	function renderDestState( form, d ) {
		const card = form.closest( '.sf-dest' );
		const state = card.querySelector( '[data-role=state]' );
		const chip = card.querySelector( '[data-role=chip]' );
		let text = state.dataset.about;
		let label = __( 'Not set up', 'siteferry' );
		let tone = '';
		const tested = d.tested;
		if ( d.oauth && ! d.oauth.connected ) {
			if ( d.configured ) {
				[ text, label, tone ] = [ __( 'Saved, but not signed in yet.', 'siteferry' ), __( 'Not connected', 'siteferry' ), 'is-warn' ];
			}
		} else if ( d.configured ) {
			text = d.description;
			if ( ! d.ready ) {
				[ label, tone ] = [ __( 'Incomplete', 'siteferry' ), 'is-warn' ];
			} else if ( tested && tested.ok ) {
				[ label, tone ] = [ __( 'Working', 'siteferry' ), 'is-good' ];
				text = sprintf(
					/* translators: 1: description of the storage, 2: date and time of the last connection test */
					__( '%1$s · tested %2$s', 'siteferry' ),
					d.description,
					date( tested.time )
				);
			} else if ( tested ) {
				[ label, tone ] = [ __( 'Test failed', 'siteferry' ), 'is-bad' ];
				text = sprintf(
					/* translators: 1: description of the storage, 2: date and time of the last connection test */
					__( '%1$s · test failed %2$s', 'siteferry' ),
					d.description,
					date( tested.time )
				);
			} else {
				[ label, tone ] = [ __( 'Not tested', 'siteferry' ), 'is-warn' ];
				if ( d.updated ) {
					text = sprintf(
						/* translators: 1: description of the storage, 2: date and time the settings were saved */
						__( '%1$s · saved %2$s', 'siteferry' ),
						d.description,
						date( d.updated )
					);
				}
			}
		}
		state.textContent = text;
		chip.textContent = label;
		chip.className = 'sf-chip' + ( tone ? ' ' + tone : '' );
	}

	function fillStorageForm( form ) {
		const d = destination( form.dataset.destination );
		if ( ! d ) {
			return;
		}
		const settings = ( d.configured && d.settings ) || {};
		Array.from( form.elements ).forEach( ( input ) => {
			if ( ! input.name ) {
				return;
			}
			const saved = settings[ input.name ];
			if ( input.type === 'password' ) {
				input.value = '';
			} else if ( input.type === 'checkbox' ) {
				input.checked = saved !== undefined ? !! saved : input.dataset.default === '1';
			} else if ( input.tagName === 'SELECT' ) {
				if ( saved !== undefined ) {
					input.value = saved;
				} else if ( input.dataset.default ) {
					input.value = input.dataset.default;
				}
			} else {
				input.value = saved !== undefined ? String( saved ) : '';
			}
		} );
		if ( form.elements.preset ) {
			applyPreset( form, d.configured ? settings.path_style : null );
		}
		if ( form.elements.parent_id ) {
			renderPlace( form );
			// Your own OAuth client lives under Advanced: open it when that is the saved way in.
			form.querySelector( '[data-role=gd-advanced]' ).open = settings.mode === 'own';
		}
		const names = Object.keys( d.secrets_set || {} );
		const set = names.length > 0 && names.every( ( name ) => d.secrets_set[ name ] );
		const secretNote = form.querySelector( '[data-role=secret-note]' );
		if ( secretNote ) {
			secretNote.textContent = set ? __( 'Saved (not shown). Leave this empty to keep it, or enter a new one.', 'siteferry' ) : __( 'Stored encrypted. It is never shown again.', 'siteferry' );
		}

		renderDestState( form, d );

		form.querySelector( '[data-role=test]' ).disabled = ! d.ready;
		// A greyed-out Test button says why.
		let testNote = form.querySelector( '[data-role=test-note]' );
		if ( ! testNote ) {
			testNote = el( 'p', { class: 'description', 'data-role': 'test-note' } );
			form.querySelector( '.sf-form-actions' ).after( testNote );
		}
		testNote.textContent = d.oauth ? __( '“Test connection” works once you have signed in.', 'siteferry' ) : __( '“Test connection” works once the settings are saved and complete.', 'siteferry' );
		testNote.hidden = !! d.ready;
		form.querySelector( '[data-role=remove]' ).hidden = ! d.configured;
		if ( form.querySelector( '[data-role=disconnect]' ) ) {
			form.querySelector( '[data-role=disconnect]' ).hidden = ! ( d.oauth && d.oauth.connected );
		}
		applyMode( form );
	}

	// ------------------------------------------------------------ Google Drive folder

	/** Where in Google Drive the backups go: the picked folder, or the top of My Drive. */
	function renderPlace( form ) {
		const place = form.querySelector( '[data-role=place]' );
		if ( ! place ) {
			return;
		}
		const id = form.elements.parent_id.value;
		// My Drive › the chosen folder › the folders SiteFerry keeps (made when missing).
		const ours = ( form.elements.folder.value || form.elements.folder.placeholder || 'SiteFerry' )
			.split( '/' )
			.map( ( part ) => part.trim() )
			.filter( Boolean );
		const crumbs = [ el( 'span', { class: 'sf-gd-crumb is-drive', text: __( 'My Drive', 'siteferry' ) } ) ];
		if ( id ) {
			crumbs.push( el( 'span', { class: 'sf-gd-crumb is-picked', text: form.elements.parent_path.value || __( 'Chosen folder', 'siteferry' ) } ) );
		}
		ours.forEach( ( part ) => crumbs.push( el( 'span', { class: 'sf-gd-crumb is-ours', text: part } ) ) );
		place.replaceChildren(
			el( 'span', { class: 'dashicons dashicons-portfolio', 'aria-hidden': 'true' } ),
			...crumbs.flatMap( ( crumb, i ) => ( i ? [ el( 'span', { class: 'sf-gd-sep', 'aria-hidden': 'true', text: '›' } ), crumb ] : [ crumb ] ) )
		);
		place.setAttribute(
			'aria-label',
			sprintf(
				/* translators: %s: a folder path in Google Drive, such as My Drive / Backups / My site */
				__( 'Backups go to %s', 'siteferry' ),
				crumbs.map( ( crumb ) => crumb.textContent ).join( ' / ' )
			)
		);
		const d = destination( form.dataset.destination );
		const connected = !! ( d && d.oauth && d.oauth.connected );
		const pick = form.querySelector( '[data-role=pick]' );
		// Before signing in the button stays usable: it signs in first, then opens the picker.
		pick.disabled = false;
		let label = __( 'Sign in to choose a folder', 'siteferry' );
		if ( connected ) {
			label = id ? __( 'Change folder', 'siteferry' ) : __( 'Choose a folder in Drive', 'siteferry' );
		}
		pick.lastChild.textContent = ' ' + label;
		form.querySelector( '[data-role=unpick]' ).hidden = ! id;
		form.querySelector( '[data-role=pick-note]' ).hidden = connected;
	}

	/** What signing in to Google was for, picked up when Google sends the browser back (this tab only). */
	const AFTER_SIGN_IN = 'siteferry-after-sign-in';

	/** Remembers it: 'folder' (choose where backups go), 'import' (choose a backup) or '' (nothing). */
	function rememberAfterSignIn( what ) {
		try {
			if ( what ) {
				window.sessionStorage.setItem( AFTER_SIGN_IN, what );
			} else {
				window.sessionStorage.removeItem( AFTER_SIGN_IN );
			}
		} catch ( e ) {} // Storage blocked: the button works again after signing in.
	}

	function afterSignIn() {
		try {
			return window.sessionStorage.getItem( AFTER_SIGN_IN ) || '';
		} catch ( e ) {
			return '';
		}
	}

	/** The backup folder's suggested name: the site's title (no slashes), then backups. */
	function defaultFolderName() {
		const site = ( cfg.siteName || hostOf( cfg.home ) || 'SiteFerry' ).replace( /[/\\]+/g, '-' ).trim();
		/* translators: %s: the site's title */
		return sprintf( __( '%s backups', 'siteferry' ), site ).slice( 0, 100 );
	}

	let pickerLoaded = null;

	/** Google's picker script, loaded from Google only when a folder or file is chosen there. */
	function loadPicker() {
		if ( ! pickerLoaded ) {
			pickerLoaded = new Promise( ( resolve, reject ) => {
				const fail = () => {
					pickerLoaded = null;
					reject( new Error( __( 'Google’s picker could not be loaded. Check the connection and try again.', 'siteferry' ) ) );
				};
				const script = document.createElement( 'script' );
				script.src = 'https://apis.google.com/js/api.js';
				script.async = true;
				script.onload = () => window.gapi.load( 'picker', { callback: resolve, onerror: fail } );
				script.onerror = fail;
				document.head.appendChild( script );
			} );
		}
		return pickerLoaded;
	}

	/**
	 * Shows a built Google picker. It takes the focus before it moves into place, which scrolls a
	 * long page to its end; the page goes back to where the dialog is.
	 *
	 * Google's window has no way out when it asks to sign in first, so it gets one here: a Close
	 * button next to it, Escape, and a click beside it.
	 */
	function showPicker( picker ) {
		const y = window.scrollY;
		const opened = Date.now();
		let seen = false;
		let timer = 0;
		const closer = button( __( 'Close', 'siteferry' ), () => close(), 'button sf-picker-close' );
		closer.prepend( el( 'span', { class: 'dashicons dashicons-no-alt', 'aria-hidden': 'true' } ) );
		const tidy = () => {
			clearInterval( timer );
			closer.remove();
			document.removeEventListener( 'keydown', onKey );
			document.removeEventListener( 'click', onClick );
		};
		const close = () => {
			tidy();
			picker.setVisible( false );
		};
		const onKey = ( event ) => {
			if ( event.key === 'Escape' ) {
				close();
			}
		};
		const onClick = ( event ) => {
			if ( event.target.classList && event.target.classList.contains( 'picker-dialog-bg' ) ) {
				close();
			}
		};
		/** Keeps the button next to Google's window, and removes it once that window has closed. */
		const follow = () => {
			const dialog = Array.from( document.querySelectorAll( '.picker-dialog' ) ).find( ( node ) => node.getClientRects().length && getComputedStyle( node ).visibility !== 'hidden' );
			if ( ! dialog ) {
				if ( seen || Date.now() - opened > 20000 ) {
					tidy();
				}
				return;
			}
			seen = true;
			if ( ! closer.isConnected ) {
				document.body.append( closer );
			}
			const box = dialog.getBoundingClientRect();
			const bar = $( 'wpadminbar' );
			const least = ( bar ? Math.max( 0, bar.getBoundingClientRect().bottom ) : 0 ) + 6;
			const above = box.top - closer.offsetHeight - 8;
			const below = box.bottom + 8;
			// Above the window; under it when there is no room; over its lower edge on a small screen.
			closer.style.top = ( above >= least ? above : Math.min( below, window.innerHeight - closer.offsetHeight - 8 ) ) + 'px';
			closer.style.right = Math.max( 8, document.documentElement.clientWidth - box.right ) + 'px';
		};
		document.addEventListener( 'keydown', onKey );
		document.addEventListener( 'click', onClick );
		timer = setInterval( follow, 150 );
		picker.setVisible( true );
		follow();
		[ 0, 150, 500 ].forEach( ( ms ) =>
			setTimeout( () => {
				if ( document.querySelector( '.picker-dialog' ) ) {
					window.scrollTo( 0, y );
				}
			}, ms )
		);
	}

	/**
	 * Opens Google's folder picker. Picking a folder gives SiteFerry access to that folder only
	 * (drive.file); the backup folder is created inside it when the settings are saved.
	 */
	async function pickDriveFolder( form ) {
		const d = destination( form.dataset.destination );
		if ( ! ( d && d.oauth && d.oauth.connected ) ) {
			// The picker shows your own Drive, so Google needs you to sign in first.
			rememberAfterSignIn( 'folder' );
			await connectStorage( form );
			return;
		}
		const pick = form.querySelector( '[data-role=pick]' );
		pick.disabled = true;
		try {
			const details = await api( 'GET', 'storage/gdrive/picker' );
			await loadPicker();
			const g = window.google.picker;
			const view = new g.DocsView( g.ViewId.FOLDERS ).setIncludeFolders( true ).setSelectFolderEnabled( true ).setMimeTypes( 'application/vnd.google-apps.folder' ).setParent( 'root' );
			showPicker( new g.PickerBuilder()
				.addView( view )
				.setOAuthToken( details.token )
				.setDeveloperKey( details.api_key )
				.setAppId( details.app_id )
				.setTitle( __( 'Choose where SiteFerry makes its backup folder', 'siteferry' ) )
				.setCallback( ( data ) => {
					if ( data[ g.Response.ACTION ] !== g.Action.PICKED ) {
						return;
					}
					const doc = data[ g.Response.DOCUMENTS ][ 0 ];
					const before = form.elements.parent_id.value;
					form.elements.parent_id.value = doc[ g.Document.ID ];
					form.elements.parent_path.value = doc[ g.Document.NAME ];
					const name = form.elements.folder;
					if ( ! name.value.trim() || name.value.trim() === 'SiteFerry' ) {
						name.value = defaultFolderName();
					}
					renderPlace( form );
					storageResult( form, null, [
						el( 'p', {
							text: sprintf(
								/* translators: 1: name of the folder chosen in Google Drive, 2: name of the backup folder */
								__( 'Chosen: %1$s. SiteFerry will keep the backups in a new folder %2$s inside it. Rename it below if you like (Backups/My site makes two folders), then click Save.', 'siteferry' ),
								doc[ g.Document.NAME ],
								name.value
							),
						} ),
						...( before !== doc[ g.Document.ID ] && destination( form.dataset.destination ).configured
							? [ el( 'p', { text: __( 'Backups already stored in the old folder stay there; the list shows the new folder once it is saved.', 'siteferry' ) } ) ]
							: [] ),
					] );
					name.focus();
					name.select();
				} )
				.build() );
		} catch ( error ) {
			storageResult( form, false, [ el( 'p', { text: error.message } ) ] );
		} finally {
			renderPlace( form );
		}
	}

	/** Back to a backup folder at the top of My Drive. */
	function unpickDriveFolder( form ) {
		form.elements.parent_id.value = '';
		form.elements.parent_path.value = '';
		renderPlace( form );
		storageResult( form, null, [ el( 'p', { text: __( 'The backup folder will be at the top of My Drive. Click Save to keep this.', 'siteferry' ) } ) ] );
	}

	/** Shows the fields of the chosen sign-in mode (data-mode) and names the sign-in button. */
	function applyMode( form ) {
		if ( ! form.elements.mode ) {
			return;
		}
		const mode = form.elements.mode.value;
		form.querySelectorAll( '[data-mode]' ).forEach( ( part ) => {
			part.hidden = part.dataset.mode !== mode;
		} );
		const d = destination( form.dataset.destination );
		const connected = d && d.oauth && d.oauth.connected;
		const connect = form.querySelector( '[data-role=connect]' );
		if ( mode === 'relay' ) {
			connect.textContent = connected ? __( 'Use another account', 'siteferry' ) : connect.dataset.labelRelay;
		} else {
			connect.textContent = connected ? __( 'Connect again', 'siteferry' ) : connect.dataset.labelOwn;
		}
		// Signing in saves the settings too, so "Save" is only needed to change them afterwards.
		form.querySelector( 'button[type=submit]' ).hidden = ! connected;
		renderAccount( form, d, mode );
	}

	/**
	 * The account line of a storage you sign in to (Google Drive): who is connected, with the
	 * sign-in as the main button until then; and the summary line of its Advanced section.
	 */
	function renderAccount( form, d, mode ) {
		const who = form.querySelector( '[data-role=who]' );
		if ( ! who ) {
			return;
		}
		const connected = !! ( d && d.oauth && d.oauth.connected );
		const account = connected ? d.oauth.account : '';
		const connect = form.querySelector( '[data-role=connect]' );
		form.querySelector( '.sf-gd-account' ).classList.toggle( 'is-connected', connected );
		who.textContent = connected ? account || __( 'Connected', 'siteferry' ) : __( 'Not connected yet', 'siteferry' );
		form.querySelector( '[data-role=who-note]' ).textContent = connected
			? __( 'Connected to Google Drive', 'siteferry' )
			: __( 'Sign in with the Google account whose Drive should keep the backups.', 'siteferry' );
		form.querySelector( '[data-role=avatar]' ).textContent = account ? account.charAt( 0 ).toUpperCase() : 'G';
		connect.classList.toggle( 'button-primary', ! connected );
		connect.classList.toggle( 'button-link', connected );
		connect.classList.toggle( 'button', ! connected );

		const split = form.elements.split_mb;
		const sum = [
			mode === 'own' ? __( 'own OAuth client', 'siteferry' ) : __( 'sign in with Google', 'siteferry' ),
			split && split.value !== '0' ? split.selectedOptions[ 0 ].textContent.trim() : __( 'no size limit', 'siteferry' ),
		];
		form.querySelector( '[data-role=advanced-sum]' ).textContent = '· ' + sum.join( ' · ' );
	}

	function formData( form ) {
		const data = {};
		Array.from( form.elements ).forEach( ( input ) => {
			if ( input.name ) {
				data[ input.name ] = input.type === 'checkbox' ? input.checked : input.value.trim();
			}
		} );
		return data;
	}

	/**
	 * Saves the form, then sends the browser to the consent page (through SiteFerry's sign-in
	 * service in one-click mode). The one-time state stays on the server.
	 */
	/** Resolves to '' (the browser is leaving for the sign-in page) or to what went wrong. */
	async function connectStorage( form ) {
		const id = form.dataset.destination;
		const connect = form.querySelector( '[data-role=connect]' );
		connect.disabled = true;
		storageResult( form, null, [ el( 'p', { text: __( 'Opening the sign-in page...', 'siteferry' ) } ) ] );
		try {
			await api( 'POST', 'storage/' + id, { json: formData( form ) } );
			const result = await api( 'POST', 'storage/' + id + '/authorize' );
			window.location.assign( result.url );
			return '';
		} catch ( error ) {
			connect.disabled = false;
			storageResult( form, false, [
				el( 'p', {
					text: sprintf(
						/* translators: %s: error message */
						__( 'Cannot sign in: %s', 'siteferry' ),
						error.message
					),
				} ),
			] );
			return error.message;
		}
	}

	async function disconnectStorage( form ) {
		const d = destination( form.dataset.destination );
		// eslint-disable-next-line no-alert
		if (
			! d ||
			! window.confirm(
				sprintf(
					/* translators: %s: name of the storage, such as Dropbox */
					__( 'Disconnect %s? SiteFerry revokes its access and forgets the tokens; backups stored there stay.', 'siteferry' ),
					d.label
				)
			)
		) {
			return;
		}
		try {
			await api( 'POST', 'storage/' + d.id + '/disconnect' );
			await loadDestinations();
			storageResult( form, true, [ el( 'p', { text: __( 'Disconnected. Backups stored there stay.', 'siteferry' ) } ) ] );
		} catch ( error ) {
			storageResult( form, false, [ el( 'p', { text: error.message } ) ] );
		}
	}

	/**
	 * Back from the provider's consent page (?oauth=<id>&code=...&state=...): the GET changed
	 * nothing; the code and state are handed to the REST API with the nonce, then removed from
	 * the address bar. Resolves to the part of the page to show ('' when there is nothing to finish).
	 */
	async function finishOauth() {
		const params = new URLSearchParams( window.location.search );
		const id = params.get( 'oauth' );
		if ( ! id ) {
			return '';
		}
		const code = params.get( 'code' );
		const state = params.get( 'state' );
		const failure = params.get( 'error' ) || cfg.oauthError;
		const next = 'gdrive' === id ? afterSignIn() : '';
		rememberAfterSignIn( '' );
		const tab = 'import' === next ? 'restore' : 'storage';
		window.history.replaceState( null, '', window.location.pathname + '?page=siteferry#' + tab );
		showTab( tab );
		const form = document.querySelector( '.siteferry-storage-form[data-destination="' + CSS.escape( id ) + '"]' );
		if ( ! form ) {
			return tab;
		}
		form.closest( '.sf-dest' ).open = true;
		const failed = ( reason ) => {
			storageResult( form, false, [ el( 'p', { text: reason } ) ] );
			if ( 'import' === next ) {
				driveError( reason );
			}
		};
		if ( failure || ! code || ! state ) {
			if ( failure === 'access_denied' ) {
				failed( __( 'Not connected: access was not allowed.', 'siteferry' ) );
			} else if ( failure ) {
				/* translators: %s: error message */
				failed( sprintf( __( 'Not connected: %s', 'siteferry' ), failure ) );
			} else {
				failed( __( 'Not connected: the answer had no authorization code.', 'siteferry' ) );
			}
			return tab;
		}
		storageResult( form, null, [ el( 'p', { text: __( 'Finishing the connection...', 'siteferry' ) } ) ] );
		const pick = $( 'siteferry-drive-pick' );
		if ( 'import' === next ) {
			pick.disabled = true;
			pick.textContent = __( 'Finishing the connection...', 'siteferry' );
		}
		try {
			await api( 'POST', 'storage/' + id + '/connect', { json: { code, state } } );
			await loadDestinations();
			if ( 'import' === next ) {
				// Signed in to bring a backup in: go straight on to choosing it.
				storageResult( form, true, [ el( 'p', { text: __( 'Connected to Google Drive', 'siteferry' ) } ) ] );
				loadBackups();
				loadDriveFound();
				pickDriveBackup();
				return tab;
			}
			// Connected: checked at once, so the card says "Working" (or what fails) straight away.
			await testStorage( form, false, __( 'Connected. Testing the connection...', 'siteferry' ) );
			if ( 'folder' === next ) {
				pickDriveFolder( form ); // Signed in from "Sign in to choose a folder".
			}
		} catch ( error ) {
			/* translators: %s: error message */
			failed( sprintf( __( 'Not connected: %s', 'siteferry' ), error.message ) );
			renderDrive();
		}
		return tab;
	}

	/** Hint, placeholders and path-style default of the chosen provider. */
	function applyPreset( form, pathStyle ) {
		const option = form.elements.preset.selectedOptions[ 0 ];
		const region = form.elements.region.value.trim() || option.dataset.region;
		form.querySelector( '[data-role=help]' ).textContent = option.dataset.help;
		form.elements.region.placeholder = option.dataset.region;
		form.elements.endpoint.placeholder = option.dataset.endpoint.replace( '{region}', region );
		form.elements.folder.placeholder = 'siteferry';
		form.elements.path_style.checked = pathStyle === null || pathStyle === undefined ? option.dataset.pathStyle === '1' : !! pathStyle;
		// Endpoint and addressing only when the provider needs them, or on request.
		const open = form.dataset.advanced === '1';
		const needsEndpoint = ! option.dataset.endpoint || option.dataset.endpoint.indexOf( '<' ) !== -1;
		form.querySelector( '[data-advanced=endpoint]' ).hidden = ! ( open || needsEndpoint || form.elements.endpoint.value.trim() !== '' );
		form.querySelector( '[data-advanced=addressing]' ).hidden = ! ( open || option.value === 'custom' );
		form.querySelector( '[data-role=advanced]' ).closest( 'p' ).hidden = open || option.value === 'custom';
	}

	/** The message box at the bottom of a storage form: ok (true), failed (false) or busy (null). */
	function storageResult( form, ok, nodes ) {
		const box = form.querySelector( '[data-role=result]' );
		box.className = 'sf-result' + ( ok === true ? ' is-done' : ok === false ? ' is-failed' : '' );
		box.replaceChildren( ...nodes );
		box.hidden = false;
	}

	async function saveStorage( event ) {
		event.preventDefault();
		const form = event.target;
		const id = form.dataset.destination;
		const submit = form.querySelector( 'button[type=submit]' );
		submit.disabled = true;
		try {
			await api( 'POST', 'storage/' + id, { json: formData( form ) } );
			form.querySelectorAll( 'input[type=password]' ).forEach( ( input ) => {
				input.value = '';
			} );
			await loadDestinations();
			const d = destination( id );
			if ( d && d.ready ) {
				// Saved settings are tried at once; when they work, the card closes and says so.
				if ( await testStorage( form, true ) ) {
					form.closest( 'details' ).open = false;
					notice(
						sprintf(
							/* translators: %s: name of the storage, such as FTP server */
							__( '%s is saved and works: a test file was written, read and deleted.', 'siteferry' ),
							d.label
						),
						'success'
					);
				}
				return;
			}
			storageResult( form, true, [
				el( 'p', {
					text:
						d && d.oauth && ! d.oauth.connected
							? sprintf(
									/* translators: %s: label of the sign-in button, such as Connect Dropbox */
									__( 'Saved. Now click "%s" and allow access.', 'siteferry' ),
									form.querySelector( '[data-role=connect]' ).textContent
							  )
							: __( 'Saved, but not complete yet: fill in the missing fields.', 'siteferry' ),
				} ),
			] );
		} catch ( error ) {
			storageResult( form, false, [
				el( 'p', {
					text: sprintf(
						/* translators: %s: error message */
						__( 'Not saved: %s', 'siteferry' ),
						error.message
					),
				} ),
			] );
		} finally {
			submit.disabled = false;
		}
	}

	/**
	 * The connection test, shown live: a bar and the list of checks so far (done, running or
	 * failed), read from the server every half second while the test runs.
	 */
	async function testStorage( form, justSaved, heading ) {
		const id = form.dataset.destination;
		const test = form.querySelector( '[data-role=test]' );
		test.disabled = true;
		const lead = heading || ( justSaved ? __( 'Saved. Testing the connection...', 'siteferry' ) : __( 'Testing the connection...', 'siteferry' ) );
		let last = { total: 0, steps: [] };
		const show = ( progress, state, head ) => storageResult( form, state, [ el( 'p', {}, [ el( 'strong', { text: head } ) ] ), testSteps( progress ) ] );
		show( last, null, lead );
		let running = true;
		const watch = ( async () => {
			while ( running ) {
				await sleep( 500 );
				if ( ! running ) {
					break;
				}
				try {
					const progress = await api( 'GET', 'storage/' + id + '/test' );
					if ( running && progress && progress.steps ) {
						last = progress;
						show( last, null, lead );
					}
				} catch ( error ) {} // Only the picture of the test; the test itself goes on.
			}
		} )();
		try {
			const result = ( await api( 'POST', 'storage/' + id + '/test' ) ) || {};
			running = false;
			await watch;
			markTested( form, true );
			storageResult( form, true, [ el( 'p', {}, [ el( 'strong', { text: __( 'The storage works.', 'siteferry' ) } ) ] ), el( 'ul', { class: 'sf-test-lines' }, ( result.lines || [] ).map( ( line ) => el( 'li', { text: line } ) ) ) ] );
			return true;
		} catch ( error ) {
			running = false;
			await watch;
			markTested( form, false );
			// The last picture of the checks, with the one that failed marked.
			try {
				last = await api( 'GET', 'storage/' + id + '/test' );
			} catch ( e ) {}
			storageResult( form, false, [
				el( 'p', {}, [ el( 'strong', { text: justSaved ? __( 'The settings are saved, but the connection test failed:', 'siteferry' ) : __( 'The connection test failed:', 'siteferry' ) } ) ] ),
				el( 'p', { text: error.message } ),
				...( last && last.steps && last.steps.length ? [ testSteps( last ) ] : [] ),
			] );
			return false;
		} finally {
			test.disabled = false;
		}
	}

	/** The badge of a storage after a connection test (the server keeps the same outcome). */
	function markTested( form, ok ) {
		const d = destination( form.dataset.destination );
		if ( d && d.configured ) {
			d.tested = { ok, time: Math.round( Date.now() / 1000 ) };
			renderDestState( form, d );
		}
	}

	/** A bar and the checks of a connection test: done, running or failed. */
	function testSteps( progress ) {
		const steps = progress.steps || [];
		const done = steps.filter( ( step ) => step.state === 'done' ).length;
		const total = Math.max( progress.total || 0, steps.length, 1 );
		const marks = { done: '✓', running: '', failed: '✕' };
		return el( 'div', { class: 'sf-test' }, [
			el( 'div', { class: 'sf-test-bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': String( total ), 'aria-valuenow': String( done ) }, [ el( 'span', { style: 'width:' + Math.round( ( 100 * done ) / total ) + '%' } ) ] ),
			el(
				'ol',
				{ class: 'sf-test-steps' },
				steps.map( ( step ) =>
					el( 'li', { class: 'is-' + step.state }, [
						el( 'span', { class: 'sf-test-mark', 'aria-hidden': 'true', text: marks[ step.state ] || '' } ),
						step.state === 'running' ? step.label + '...' : step.label,
					] )
				)
			),
		] );
	}

	async function removeStorage( form ) {
		const d = destination( form.dataset.destination );
		// eslint-disable-next-line no-alert
		if (
			! d ||
			! window.confirm(
				sprintf(
					/* translators: %s: name of the storage, such as Dropbox */
					__( 'Remove the settings and key for %s? Backups already stored there are not deleted.', 'siteferry' ),
					d.label
				)
			)
		) {
			return;
		}
		try {
			await api( 'DELETE', 'storage/' + d.id );
			await loadDestinations();
			form.reset();
			fillStorageForm( form );
			storageResult( form, true, [ el( 'p', { text: __( 'Settings removed. Backups stored there stay.', 'siteferry' ) } ) ] );
		} catch ( error ) {
			storageResult( form, false, [ el( 'p', { text: error.message } ) ] );
		}
	}

	// ------------------------------------------------------------ transfers

	/** Runs a send or fetch job in the progress box above the list. */
	async function runTransfer( id, token, message, ends ) {
		const view = progressView( 'siteferry-job-progress', ends );
		view.start( message );
		let job;
		try {
			job = await follow( id, token, view );
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
			return null;
		}
		store.remove( JOB_KEY );
		if ( wasCancelled( job ) ) {
			view.hide();
			notice(
				job.type === 'check'
					? __( 'The check was cancelled.', 'siteferry' )
					: job.type === 'send'
					? __( 'Copying was cancelled. The backup itself is still where it was.', 'siteferry' )
					: __( 'The download was cancelled. What had arrived is deleted.', 'siteferry' ),
				'success'
			);
			return null;
		}
		if ( job.type === 'check' ) {
			const checked = job.result && job.result.checked;
			if ( job.status === 'done' ) {
				view.finish( true, __( 'Intact', 'siteferry' ), [
					el( 'p', {
						text: sprintf(
							/* translators: 1: where the copy is, such as Dropbox, 2: summary of the check */
							__( 'The copy on %1$s is intact. %2$s', 'siteferry' ),
							checked.where,
							checked.summary
						),
					} ),
				] );
			} else {
				view.finish( false, checked && checked.ok === false ? __( 'Damaged', 'siteferry' ) : __( 'Not checked', 'siteferry' ), [
					el( 'p', { text: job.error } ),
					...( checked && checked.ok === false ? [ el( 'p', { text: __( 'Do not rely on this copy: make a new backup, or use another copy of this one.', 'siteferry' ) } ) ] : [] ),
				] );
			}
		} else if ( job.status !== 'done' ) {
			view.finish( false, job.type === 'send' ? __( 'Not sent', 'siteferry' ) : __( 'Not downloaded', 'siteferry' ), [ el( 'p', { text: job.error } ), ...warningList( job ) ] );
		} else if ( job.type === 'send' ) {
			view.finish( true, __( 'Sent', 'siteferry' ), [
				el(
					'p',
					{},
					around(
						sprintf(
							/* translators: 1: file name of the backup, 2: name of the storage, such as Dropbox */
							__( '%1$s is now on %2$s.', 'siteferry' ),
							NODE_MARK,
							job.result.sent.where
						),
						el( 'span', { class: 'sf-result-name', text: job.result.sent.name } )
					)
				),
			] );
		} else {
			view.finish( true, __( 'Downloaded to this server', 'siteferry' ), [
				el(
					'p',
					{},
					around(
						sprintf(
							/* translators: %s: file name of the backup */
							__( '%s is now also on this server.', 'siteferry' ),
							NODE_MARK
						),
						el( 'span', { class: 'sf-result-name', text: job.result.fetched.name } )
					)
				),
			] );
		}
		loadBackups();
		return job;
	}

	async function startTransfer( path, body, message, ends, onLocked ) {
		try {
			const started = await api( 'POST', path, { json: body } );
			remember( started.job, started.token );
			return await runTransfer( started.job.id, started.token, message, ends );
		} catch ( error ) {
			if ( onLocked && error.code === 'siteferry_locked' ) {
				return onLocked( error.message ); // Asks for the password again.
			}
			const view = progressView( 'siteferry-job-progress' );
			view.start( message );
			view.finish( false, __( 'Could not start', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
			return null;
		}
	}

	function sendTo( d, name ) {
		return startTransfer(
			'storage/' + d.id + '/send',
			{ backup: name },
			sprintf(
				/* translators: 1: file name of the backup, 2: name of the storage, such as Dropbox */
				__( 'Sending %1$s to %2$s...', 'siteferry' ),
				name,
				d.label
			),
			[ __( 'This server', 'siteferry' ), d.short ]
		);
	}

	/** Reads one copy of a backup from start to end and compares it with its checksums. */
	async function checkCopy( item, place, error ) {
		const d = place === 'local' ? null : destination( place );
		const body = { name: item.name, place };
		if ( isEncrypted( item ) ) {
			const password = await askPassword(
				sprintf(
					/* translators: %s: name of the backup */
					__( 'Check %s', 'siteferry' ),
					called( item )
				),
				__( 'This backup is protected with a password. The check needs it to compare every file with its checksums.', 'siteferry' ),
				error
			);
			if ( null === password ) {
				return null;
			}
			body.password = password;
		}
		return startTransfer(
			'checks',
			body,
			d
				? sprintf(
						/* translators: 1: name of the backup, 2: name of the storage, such as Dropbox */
						__( 'Checking the copy of %1$s on %2$s; nothing changes...', 'siteferry' ),
						called( item ),
						d.label
				  )
				: sprintf(
						/* translators: %s: name of the backup */
						__( 'Checking the copy of %s on this server; nothing changes...', 'siteferry' ),
						called( item )
				  ),
			d ? [ d.short, __( 'Checked', 'siteferry' ) ] : [ __( 'Backup', 'siteferry' ), __( 'Checked', 'siteferry' ) ],
			( message ) => checkCopy( item, place, message )
		);
	}

	function fetchFrom( d, name ) {
		return startTransfer(
			'storage/' + d.id + '/fetch',
			{ name },
			sprintf(
				/* translators: 1: file name of the backup, 2: name of the storage, such as Dropbox */
				__( 'Downloading %1$s from %2$s...', 'siteferry' ),
				name,
				d.label
			),
			[ d.short, __( 'This server', 'siteferry' ) ]
		);
	}

	function downloadUrl( name ) {
		return url( 'backups/' + encodeURIComponent( name ) + '/download', { _wpnonce: cfg.nonce } );
	}

	// ------------------------------------------------------------ the list

	/** Asks for everything the list shows again; it stays as it is until the answers arrive. */
	function loadBackups() {
		listedAt = Date.now();
		loadRemote();
		return Promise.all( [ loadLocalBackups(), loadLabels(), loadChecks() ] );
	}

	/** The list as it came with the page; false when a part of it is missing. */
	function useFirstBackups() {
		if ( ! Array.isArray( first.backups ) || ! first.labels || ! first.checks ) {
			return false;
		}
		localBackups = first.backups;
		labels = Array.isArray( first.labels ) ? {} : first.labels;
		checks = Array.isArray( first.checks ) ? {} : first.checks;
		listedAt = Date.now();
		// What the storages held when last asked; those asked a while ago are asked again behind it.
		const stale = [];
		destinations.filter( ( d ) => d.ready ).forEach( ( d ) => {
			const known = first.remote && first.remote[ d.id ];
			remote[ d.id ] = known ? { backups: known.backups } : {};
			if ( ! known || first.now - known.time > FRESH_FOR ) {
				stale.push( d );
			}
		} );
		syncChangesOnly();
		askStorages( stale );
		return true;
	}

	/** Outcomes of the checks of backup copies: name => place => { time, ok, size, summary }. */
	async function loadChecks() {
		try {
			const data = await api( 'GET', 'checks' );
			checks = data && ! Array.isArray( data ) ? data : {};
		} catch ( error ) {
			checks = {};
		}
		renderSoon();
	}

	/** Names, notes and tags by file name (also for backups that are only on a storage). */
	async function loadLabels() {
		try {
			const data = await api( 'GET', 'labels' );
			labels = data && ! Array.isArray( data ) ? data : {};
		} catch ( error ) {
			labels = {};
		}
		renderSoon();
	}

	async function loadLocalBackups() {
		try {
			localBackups = await api( 'GET', 'backups' );
		} catch ( error ) {
			localBackups = localBackups || [];
			notice(
				sprintf(
					/* translators: %s: error message */
					__( 'Cannot list the backups on this server: %s', 'siteferry' ),
					error.message
				),
				'error'
			);
		}
		renderSoon();
		syncChangesOnly(); // Possible only with a full backup here.
		renderNowLine();
	}

	/** Lists every storage that is ready; each one's backups join the list as they arrive. */
	function loadRemote() {
		const ready = destinations.filter( ( d ) => d.ready );
		remote = Object.fromEntries( ready.map( ( d ) => [ d.id, remote[ d.id ] || {} ] ) );
		askStorages( ready );
	}

	function askStorages( list ) {
		list.forEach( async ( d ) => {
			// (An older answer stays in the list until the new one is here.)
			remote[ d.id ] = { backups: remote[ d.id ] && remote[ d.id ].backups, loading: true };
			try {
				const result = await api( 'GET', 'storage/' + d.id + '/backups' );
				remote[ d.id ] = { backups: result.backups };
			} catch ( error ) {
				remote[ d.id ] = { error: error.message };
			}
			renderSoon();
		} );
		renderSoon();
	}

	let renderTimer = 0;

	/** Draws the list once for everything that arrives at about the same time. */
	function renderSoon() {
		if ( ! renderTimer ) {
			renderTimer = setTimeout( renderList, 16 );
		}
	}

	/** Backups on this server and on every storage, merged by file name, newest first. */
	function items() {
		const map = new Map();
		( localBackups || [] ).forEach( ( b ) => {
			map.set( b.name, {
				name: b.name,
				size: b.size,
				time: b.created ? Math.round( Date.parse( b.created ) / 1000 ) : b.modified,
				source: b.source,
				wordpress: b.wordpress,
				format: b.format,
				contents: b.contents,
				error: b.error,
				encrypted: !! b.encrypted,
				unlocked: !! b.unlocked,
				title: b.title || '',
				note: b.note || '',
				tags: b.tags || [],
				local: true,
				places: [],
				sizes: { local: b.size },
				base: b.base || null,
				dependents: b.dependents || [],
				holds: b.holds || null,
			} );
		} );
		Object.keys( remote ).forEach( ( id ) => {
			( remote[ id ].backups || [] ).forEach( ( b ) => {
				let item = map.get( b.name );
				if ( ! item ) {
					const label = labels[ b.name ] || {};
					item = {
						name: b.name,
						size: b.size,
						time: b.modified,
						format: /\.wpress$/.test( b.name ) ? 'wpress' : 'siteferry',
						title: label.title || '',
						note: label.note || '',
						tags: label.tags || [],
						local: false,
						places: [],
						sizes: {},
					};
					map.set( b.name, item );
				}
				item.places.push( id );
				item.sizes[ id ] = b.size;
				item.parts = item.parts || {};
				item.parts[ id ] = { count: b.parts || 1, complete: b.complete !== false };
			} );
		} );
		return Array.from( map.values() ).sort( ( a, b ) => ( b.time || 0 ) - ( a.time || 0 ) );
	}

	/** The places backups can be in: this server, then every storage that is ready. */
	function placesNow() {
		return [
			{ id: 'local', name: __( 'This server', 'siteferry' ), loading: null === localBackups },
			...destinations
				.filter( ( d ) => d.ready )
				.map( ( d ) => {
					const state = remote[ d.id ] || {};
					return { id: d.id, name: d.short, loading: !! state.loading && ! state.backups, asking: !! state.loading, error: state.error || '' };
				} ),
		];
	}

	const isAt = ( item, place ) => ( place === 'local' ? item.local : ( item.places || [] ).indexOf( place ) !== -1 );

	/**
	 * The top of the page: how this site stands, in a sentence, and one light per place. A light
	 * is green where the newest backup is, amber where only older ones are, and out where there are
	 * none.
	 */
	function renderHarbour( all ) {
		const mine = all.filter( ours );
		const newest = mine[ 0 ] || null;
		const places = placesNow();
		const looking = places.some( ( place ) => place.loading );
		const last = schedule && schedule.settings.enabled ? schedule.last : null;
		const failed = !! last && last.status === 'failed' && ( ! newest || last.time > newest.time );
		const days = newest ? Math.floor( ( Date.now() / 1000 - newest.time ) / 86400 ) : 0;
		let title = __( 'This site has no backup yet', 'siteferry' );
		let lead = [];
		let tone = 'is-none';
		if ( ! newest && looking ) {
			title = __( 'Looking for your backups...', 'siteferry' );
			tone = '';
		} else if ( ! newest ) {
			lead = [ all.length ? __( 'The backups in the list come from other sites. Make one of this site now: files and database, in one file.', 'siteferry' ) : __( 'Make one now: files and database, in one file you can restore here or on another site.', 'siteferry' ) ];
		} else if ( failed ) {
			title = __( 'The last automatic backup failed', 'siteferry' );
			tone = 'is-bad';
			lead = [
				sprintf(
					/* translators: 1: the reason a backup failed, 2: when the newest backup was made, such as yesterday, 3:00 AM */
					__( '%1$s The newest backup is from %2$s.', 'siteferry' ),
					last.message,
					when( newest.time, true )
				),
			];
		} else {
			title =
				days > 30
					? /* translators: %d: number of days */
					  sprintf( _n( 'The last backup is %d day old', 'The last backup is %d days old', days, 'siteferry' ), days )
					: /* translators: %s: when the last backup was made, such as today, 7:21 PM */
					  sprintf( __( 'Last backup %s', 'siteferry' ), when( newest.time, true ) );
			tone = days > 30 ? 'is-warn' : 'is-good';
			const at = places.filter( ( place ) => isAt( newest, place.id ) );
			if ( at.length > 1 || ( at.length && at[ 0 ].id !== 'local' ) ) {
				lead = [
					sprintf(
						/* translators: %s: where a backup is kept, such as this server and Google Drive */
						__( 'Kept on %s.', 'siteferry' ),
						listOf( at.map( ( place ) => ( place.id === 'local' ? __( 'this server', 'siteferry' ) : place.name ) ) )
					),
				];
			} else if ( ! looking ) {
				// Only here: say what that means, and offer the one step that helps.
				tone = tone === 'is-good' ? 'is-warn' : tone;
				lead = [ __( 'It is only on this server. If the server fails, the backup goes with it.', 'siteferry' ) + ' ' ];
				const spare = destinations.find( ( d ) => d.ready && ! ( remote[ d.id ] && remote[ d.id ].error ) );
				if ( spare && can( 'backup' ) && ! newest.error ) {
					lead.push(
						button(
							sprintf(
								/* translators: %s: name of the storage, such as Dropbox */
								__( 'Copy it to %s', 'siteferry' ),
								spare.short
							),
							() => sendTo( spare, newest.name ),
							'sf-harbour-link'
						)
					);
				} else if ( ! spare && can( 'settings' ) ) {
					lead.push( button( __( 'Add a second place', 'siteferry' ), () => showTab( 'storage' ), 'sf-harbour-link' ) );
				}
			}
		}
		$( 'siteferry-headline' ).textContent = title;
		$( 'siteferry-harbour' ).className = 'sf-harbour ' + tone;
		$( 'siteferry-summary' ).replaceChildren( ...lead.map( ( part ) => ( typeof part === 'string' ? document.createTextNode( part ) : part ) ) );
		$( 'siteferry-summary' ).hidden = ! lead.length;

		const lights = places.map( ( place ) => {
			const here = all.filter( ( item ) => isAt( item, place.id ) );
			const own = here.filter( ours );
			let state = 'is-out';
			let note = __( 'No backups yet', 'siteferry' );
			if ( place.loading ) {
				[ state, note ] = [ 'is-looking', __( 'Looking...', 'siteferry' ) ];
			} else if ( place.error ) {
				[ state, note ] = [ 'is-red', __( 'Cannot be reached', 'siteferry' ) ];
			} else if ( here.length ) {
				state = newest && isAt( newest, place.id ) ? 'is-green' : own.length ? 'is-amber' : 'is-out';
				/* translators: %d: number of backups */
				note = sprintf( _n( '%d backup', '%d backups', here.length, 'siteferry' ), here.length );
				if ( own.length ) {
					note = sprintf(
						/* translators: 1: number of backups, such as 3 backups, 2: when the newest was made, such as today, 7:21 PM */
						__( '%1$s, newest %2$s', 'siteferry' ),
						note,
						when( own[ 0 ].time, true )
					);
				}
			}
			const on = filter.place === place.id;
			const light = el(
				'button',
				{
					type: 'button',
					class: 'sf-light ' + state + ( on ? ' is-on' : '' ) + ( place.asking ? ' is-asking' : '' ),
					'aria-pressed': on ? 'true' : 'false',
					title: place.error || ( on ? __( 'Show the backups of every place', 'siteferry' ) : __( 'Show only the backups kept there', 'siteferry' ) ),
					onclick: () => {
						if ( place.error ) {
							/* translators: 1: name of the storage, such as Dropbox, 2: error message */
							notice( sprintf( __( '%1$s: %2$s', 'siteferry' ), place.name, place.error ), 'error' );
							return;
						}
						filter.place = on ? '' : place.id;
						renderList();
					},
				},
				[ el( 'span', { class: 'sf-lamp', 'aria-hidden': 'true' } ), el( 'span', { class: 'sf-light-name', text: place.name } ), el( 'span', { class: 'sf-light-note', text: note } ) ]
			);
			return light;
		} );
		if ( destinationsLoaded && places.length < 2 && can( 'settings' ) ) {
			lights.push(
				el( 'button', { type: 'button', class: 'sf-light is-empty', onclick: () => showTab( 'storage' ) }, [
					el( 'span', { class: 'sf-lamp', 'aria-hidden': 'true' } ),
					el( 'span', { class: 'sf-light-name', text: __( 'Add a second place', 'siteferry' ) } ),
					el( 'span', { class: 'sf-light-note', text: __( 'Google Drive, Dropbox, S3, WebDAV or FTP', 'siteferry' ) } ),
				] )
			);
		}
		// A light being used with the keyboard keeps the focus when it is drawn again.
		const box = $( 'siteferry-lights' );
		const focused = Array.from( box.children ).indexOf( document.activeElement );
		box.replaceChildren( ...lights );
		if ( focused !== -1 && lights[ focused ] ) {
			lights[ focused ].focus( { preventScroll: true } );
		}
	}

	/** The heading a backup is listed under: Today, Yesterday, or its month. */
	function groupOf( item ) {
		if ( ! item.time ) {
			return __( 'Without a date', 'siteferry' );
		}
		const start = new Date();
		start.setHours( 0, 0, 0, 0 );
		const d = new Date( item.time * 1000 );
		if ( d >= start ) {
			return __( 'Today', 'siteferry' );
		}
		if ( d >= new Date( start.getTime() - 86400000 ) ) {
			return __( 'Yesterday', 'siteferry' );
		}
		return d.toLocaleDateString( undefined, { month: 'long', year: 'numeric' } );
	}

	function renderList() {
		clearTimeout( renderTimer );
		renderTimer = 0;
		const list = $( 'siteferry-backups' );
		const all = items();
		renderHarbour( all );

		const tags = allTags( all );
		if ( filter.tag && ! tags.some( ( tag ) => same( tag, filter.tag ) ) ) {
			filter.tag = '';
		}
		const visible = all.filter( matches );
		const filtering = '' !== filter.text || '' !== filter.tag || '' !== filter.place;
		$( 'siteferry-filter' ).hidden = all.length < 2 && ! filtering;
		renderTagFilter( tags );

		const looking = placesNow().filter( ( place ) => place.asking || place.loading );
		let counted = '';
		if ( looking.length && looking[ 0 ].id !== 'local' ) {
			counted = sprintf(
				/* translators: %s: comma-separated names of the storages, such as Dropbox, Amazon S3 */
				__( 'Looking on %s...', 'siteferry' ),
				looking.map( ( place ) => place.name ).join( ', ' )
			);
		} else if ( filtering ) {
			counted = sprintf(
				/* translators: 1: number of backups shown, 2: number of backups in all */
				_n( '%1$d of %2$d backup', '%1$d of %2$d backups', all.length, 'siteferry' ),
				visible.length,
				all.length
			);
		} else if ( all.length ) {
			/* translators: %d: number of backups */
			counted = sprintf( _n( '%d backup', '%d backups', all.length, 'siteferry' ), all.length );
		}
		$( 'siteferry-backups-summary' ).textContent = counted;

		renderTimeline();
		const more = $( 'siteferry-more-rows' );
		more.hidden = true;
		if ( null === localBackups ) {
			list.replaceChildren( el( 'li', { class: 'sf-empty', text: __( 'Loading...', 'siteferry' ) } ) );
			return;
		}
		if ( ! all.length ) {
			const ways = [];
			if ( can( 'backup' ) ) {
				ways.push( button( __( 'Restore from a file', 'siteferry' ), () => toggleDrawer( 'upload', true ), 'button' ) );
			}
			if ( can( 'restore' ) ) {
				ways.unshift( button( __( 'Import from Google Drive', 'siteferry' ), () => toggleDrawer( 'drive', true ), 'button' ) );
			}
			list.replaceChildren(
				el( 'li', { class: 'sf-empty' }, [
					el( 'p', { text: looking.length ? __( 'Looking for backups on your storage...', 'siteferry' ) : __( 'Backups you make appear here. Have one already, from this or another site? Bring it in.', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions sf-empty-actions' }, ways ),
				] )
			);
			return;
		}
		if ( ! visible.length ) {
			list.replaceChildren(
				el( 'li', { class: 'sf-empty' }, [
					el( 'p', { text: __( 'No backups match this search.', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions sf-empty-actions' }, [ button( __( 'Show all backups', 'siteferry' ), clearFilter, 'button' ) ] ),
				] )
			);
			return;
		}
		const shown = showAllRows || visible.length <= ROWS_FIRST + 5 ? visible : visible.slice( 0, ROWS_FIRST );
		if ( shown.length < visible.length ) {
			more.hidden = false;
			/* translators: %d: number of backups */
			$( 'siteferry-show-all' ).textContent = sprintf( _n( 'Show all %d backup', 'Show all %d backups', visible.length, 'siteferry' ), visible.length );
		}
		// A row being edited stays as it is while the list around it updates.
		const open = editing ? list.querySelector( '[data-name="' + CSS.escape( editing ) + '"]' ) : null;
		const nodes = [];
		let group = '';
		shown.forEach( ( item ) => {
			const name = groupOf( item );
			if ( name !== group ) {
				group = name;
				nodes.push( el( 'li', { class: 'sf-group', text: name } ) );
			}
			nodes.push( open && item.name === editing ? open : row( item ) );
		} );
		list.replaceChildren( ...nodes );
	}

	/** A backup's row, showing all of the list (and clearing a filter) when it is not there yet. */
	function rowOf( name ) {
		const find = () => $( 'siteferry-backups' ).querySelector( '[data-name="' + CSS.escape( name ) + '"]' );
		if ( ! find() ) {
			showAllRows = true;
			clearFilter();
		}
		return find();
	}

	const same = ( a, b ) => String( a ).toLowerCase() === String( b ).toLowerCase();

	/** Every tag in use, first spelling wins, in alphabetical order. */
	function allTags( all ) {
		const tags = [];
		all.forEach( ( item ) => ( item.tags || [] ).forEach( ( tag ) => {
			if ( ! tags.some( ( known ) => same( known, tag ) ) ) {
				tags.push( tag );
			}
		} ) );
		return tags.sort( ( a, b ) => a.localeCompare( b ) );
	}

	function matches( item ) {
		if ( filter.tag && ! ( item.tags || [] ).some( ( tag ) => same( tag, filter.tag ) ) ) {
			return false;
		}
		if ( filter.place && ! isAt( item, filter.place ) ) {
			return false;
		}
		if ( ! filter.text ) {
			return true;
		}
		const haystack = [ item.title, item.note, ( item.tags || [] ).join( ' ' ), item.name, item.source, when( item.time ) ].join( ' ' ).toLowerCase();
		return filter.text.toLowerCase().split( /\s+/ ).filter( Boolean ).every( ( word ) => haystack.indexOf( word ) !== -1 );
	}

	function renderTagFilter( tags ) {
		const box = $( 'siteferry-tag-filter' );
		const place = filter.place ? placesNow().find( ( p ) => p.id === filter.place ) : null;
		box.hidden = ! tags.length && ! place;
		box.replaceChildren(
			...( place
				? [
						el( 'button', {
							type: 'button',
							class: 'sf-tag is-on',
							'aria-pressed': 'true',
							/* translators: %s: where backups are kept, such as This server or Dropbox */
							text: sprintf( __( 'On: %s', 'siteferry' ), place.name ),
							onclick: () => {
								filter.place = '';
								renderList();
							},
						} ),
				  ]
				: [] ),
			...tags.map( ( tag ) =>
				el( 'button', {
					type: 'button',
					class: 'sf-tag' + ( same( tag, filter.tag ) ? ' is-on' : '' ),
					'aria-pressed': same( tag, filter.tag ) ? 'true' : 'false',
					text: tag,
					onclick: () => setTagFilter( tag ),
				} )
			)
		);
	}

	function setTagFilter( tag ) {
		filter.tag = same( tag, filter.tag ) ? '' : tag;
		renderList();
	}

	function clearFilter() {
		filter = { text: '', tag: '', place: '' };
		$( 'siteferry-search' ).value = '';
		renderList();
	}

	/** The file format from the name: SiteFerry .tar or .tar.gz, or .wpress. */
	function formatOf( name ) {
		if ( /\.tar\.gz\.enc$/i.test( name ) ) {
			return { ext: '.tar.gz.enc', note: __( 'SiteFerry, compressed, password', 'siteferry' ) };
		}
		if ( /\.tar\.enc$/i.test( name ) ) {
			return { ext: '.tar.enc', note: __( 'SiteFerry, password', 'siteferry' ) };
		}
		if ( /\.tar\.gz$/i.test( name ) ) {
			return { ext: '.tar.gz', note: __( 'SiteFerry, compressed', 'siteferry' ) };
		}
		if ( /\.wpress$/i.test( name ) ) {
			return { ext: '.wpress', note: 'All-in-One WP Migration' };
		}
		return { ext: '.tar', note: 'SiteFerry' };
	}

	function badge( text, tone ) {
		return el( 'span', { class: 'sf-badge' + ( tone ? ' ' + tone : '' ), text } );
	}

	/** Where a copy is, with the outcome of its last check (if it is about this very copy). */
	function placeBadge( item, place, text ) {
		const outcome = checks[ item.name ] && checks[ item.name ][ place ];
		if ( ! outcome || ( item.sizes && item.sizes[ place ] !== undefined && item.sizes[ place ] !== outcome.size ) ) {
			return badge( text, 'is-place' );
		}
		const when = sprintf(
			/* translators: 1: date and time of the check, 2: summary of the check */
			__( 'Checked %1$s: %2$s', 'siteferry' ),
			date( outcome.time ),
			outcome.summary
		);
		return el( 'span', { class: 'sf-badge is-place ' + ( outcome.ok ? 'is-checked' : 'is-bad' ), title: when }, [
			el( 'span', { class: 'sf-check-mark', 'aria-hidden': 'true', text: outcome.ok ? '✓' : '!' } ),
			text,
			// Health at a glance: "· checked 3 days ago", or "· damaged" in red.
			el( 'span', { class: 'sf-check-when', text: ' · ' + ( outcome.ok ? checkedAgo( outcome.time ) : __( 'damaged', 'siteferry' ) ) } ),
			el( 'span', { class: 'screen-reader-text', text: outcome.ok ? __( ', checked: intact', 'siteferry' ) : __( ', checked: damaged', 'siteferry' ) } ),
		] );
	}

	/** Places where the weekly re-check found a scheduled copy missing (not in the listing any more). */
	function missingBadges( item ) {
		const outcomes = checks[ item.name ] || {};
		return Object.keys( outcomes )
			.filter( ( place ) => outcomes[ place ].state === 'missing' && ( item.places || [] ).indexOf( place ) === -1 )
			.map( ( place ) => {
				const d = destination( place );
				return el( 'span', {
					class: 'sf-badge is-place is-bad',
					title: sprintf(
						/* translators: %s: date and time of the check */
						__( 'Not found on the storage by the check of %s.', 'siteferry' ),
						date( outcomes[ place ].time )
					),
					text: sprintf(
						/* translators: %s: name of the storage, such as Dropbox */
						__( 'Missing on %s', 'siteferry' ),
						d ? d.short : place
					),
				} );
			} );
	}

	function row( item ) {
		const mine = ours( item );
		const title = item.title || ( mine ? when( item.time ) : hostOf( item.source ) || __( 'Another site', 'siteferry' ) );
		const meta = [];
		if ( ( item.title || ! mine ) && item.time ) {
			meta.push( el( 'span', { text: when( item.time ) } ) );
		}
		if ( item.title && ! mine && item.source ) {
			meta.push(
				el( 'span', {
					text: sprintf(
						/* translators: %s: address of the site the backup was made from */
						__( 'from %s', 'siteferry' ),
						hostOf( item.source )
					),
				} )
			);
		}
		if ( item.contents ) {
			meta.push( el( 'span', { text: item.contents } ) );
		}
		if ( item.wordpress ) {
			meta.push(
				el( 'span', {
					text: sprintf(
						/* translators: %s: WordPress version number */
						__( 'WordPress %s', 'siteferry' ),
						item.wordpress
					),
				} )
			);
		}
		const format = formatOf( item.name );
		if ( ! /^\.tar(\.enc)?$/.test( format.ext ) ) {
			meta.push( el( 'span', { text: format.ext } ) );
		}
		meta.push( el( 'span', { class: 'sf-narrow-only', text: bytes( item.size ) } ) );

		const flags = [];
		if ( item.name === justMade ) {
			flags.push( badge( __( 'New', 'siteferry' ), 'is-good' ) );
		}
		if ( ! mine ) {
			flags.push( badge( __( 'From another site', 'siteferry' ), 'is-warn' ) );
		}
		if ( item.error ) {
			flags.push( badge( __( 'Cannot be restored', 'siteferry' ), 'is-bad' ) );
		}
		if ( isEncrypted( item ) ) {
			flags.push( badge( __( 'Password', 'siteferry' ), 'is-lock' ) );
		}
		if ( item.base ) {
			flags.push( badge( __( 'Changes only', 'siteferry' ), 'is-changes' ) );
			const full = ( localBackups || [] ).find( ( b ) => b.name === item.base.name );
			const fullLabel = full && full.title ? full.title : item.base.created ? when( Math.round( Date.parse( item.base.created ) / 1000 ) ) : item.base.name;
			meta.push(
				el( 'span', {
					class: item.base.present ? '' : 'sf-row-warn',
					text: item.base.present
						? sprintf(
								/* translators: %s: the full backup, such as its name or date */
								__( 'based on the full backup of %s', 'siteferry' ),
								fullLabel
						  )
						: sprintf(
								/* translators: %s: the full backup's file name */
								__( 'its full backup %s is not on this server', 'siteferry' ),
								item.base.name
						  ),
				} )
			);
		}
		if ( item.dependents && item.dependents.length ) {
			meta.push(
				el( 'span', {
					text: sprintf(
						/* translators: %d: a number of backups */
						_n( '%d changes-only backup depends on it', '%d changes-only backups depend on it', item.dependents.length, 'siteferry' ),
						item.dependents.length
					),
				} )
			);
		}

		const places = [];
		if ( item.local ) {
			places.push( placeBadge( item, 'local', __( 'This server', 'siteferry' ) ) );
		}
		item.places.forEach( ( id ) => {
			const set = item.parts && item.parts[ id ];
			const short = ( destination( id ) || { short: id } ).short;
			if ( set && ! set.complete ) {
				places.push(
					el( 'span', { class: 'sf-badge is-place is-bad', title: __( 'Some of its parts are missing there', 'siteferry' ) }, [
						sprintf(
							/* translators: %s: name of the storage, such as Dropbox */
							__( '%s: parts missing', 'siteferry' ),
							short
						),
					] )
				);
				return;
			}
			places.push(
				placeBadge(
					item,
					id,
					set && set.count > 1
						? sprintf(
								/* translators: 1: name of the storage, such as Dropbox, 2: number of parts */
								_n( '%1$s · %2$d part', '%1$s · %2$d parts', set.count, 'siteferry' ),
								short,
								set.count
						  )
						: short
				)
			);
		} );
		places.push( ...missingBadges( item ) );

		const actions = [];
		if ( ! item.error && can( 'restore' ) ) {
			actions.push( button( mine ? __( 'Restore', 'siteferry' ) : __( 'Move here', 'siteferry' ), () => openRestore( item ), 'button sf-quiet' ) );
		}
		actions.push( menu( item ) );

		const tags = ( item.tags || [] ).map( ( tag ) =>
			el( 'button', {
				type: 'button',
				class: 'sf-tag' + ( same( tag, filter.tag ) ? ' is-on' : '' ),
				/* translators: %s: a tag */
				title: sprintf( __( 'Show only backups tagged %s', 'siteferry' ), tag ),
				text: tag,
				onclick: () => setTagFilter( tag ),
			} )
		);

		return el( 'li', { class: 'sf-row sf-backup' + ( item.name === justMade ? ' is-new' : '' ) + ( mine ? '' : ' is-foreign' ) + ( item.error ? ' is-broken' : '' ), 'data-name': item.name }, [
			el( 'div', { class: 'sf-backup-main' }, [
				el( 'div', { class: 'sf-backup-headline' }, [ el( 'span', { class: 'sf-row-title', text: title, title: item.name } ), ...flags, ...tags ] ),
				meta.length ? el( 'div', { class: 'sf-row-meta' }, meta ) : document.createTextNode( '' ),
				item.note ? el( 'p', { class: 'sf-row-note', text: item.note } ) : document.createTextNode( '' ),
				item.error ? el( 'p', { class: 'sf-row-error', text: item.error } ) : document.createTextNode( '' ),
			] ),
			el( 'div', { class: 'sf-backup-where' }, places ),
			el( 'div', { class: 'sf-backup-size', text: bytes( item.size ) } ),
			el( 'div', { class: 'sf-row-actions' }, actions ),
		] );
	}

	/** Opens the name, note and tags editor in a backup's row. */
	function editByName( name ) {
		const item = items().find( ( entry ) => entry.name === name );
		if ( item ) {
			showTab( 'backups' );
			openEditor( item );
		}
	}

	function openEditor( item ) {
		closeMenus();
		const li = rowOf( item.name );
		if ( ! li ) {
			return;
		}
		editing = item.name;
		const id = 'siteferry-edit-' + Math.random().toString( 36 ).slice( 2, 8 );
		const fallback = ours( item ) ? when( item.time, true ) : hostOf( item.source );
		let shows = __( 'Left empty, the list shows the site address.', 'siteferry' );
		if ( ours( item ) || fallback ) {
			shows = sprintf(
				/* translators: %s: what the list shows instead of a name: a date and time, or a site address */
				__( 'Left empty, the list shows %s.', 'siteferry' ),
				fallback
			);
		}
		const title = el( 'input', { type: 'text', id: id + '-title', maxlength: '100', placeholder: __( 'Give this backup a name', 'siteferry' ) } );
		/* translators: example tags, separated with commas */
		const tags = el( 'input', { type: 'text', id: id + '-tags', maxlength: '200', placeholder: __( 'before-update, monthly', 'siteferry' ) } );
		const note = el( 'textarea', { id: id + '-note', rows: '2', maxlength: '1000' } );
		title.value = item.title || '';
		tags.value = ( item.tags || [] ).join( ', ' );
		note.value = item.note || '';
		const message = el( 'p', { class: 'sf-row-error', hidden: 'hidden' } );
		const cancel = () => {
			editing = '';
			renderList();
		};
		const form = el(
			'form',
			{
				class: 'sf-edit',
				'aria-label': sprintf(
					/* translators: %s: file name of the backup */
					__( 'Name, note and tags of %s', 'siteferry' ),
					item.name
				),
			},
			[
				el( 'div', { class: 'sf-edit-head' }, [
					el( 'span', { class: 'sf-edit-title', text: __( 'Name, note and tags', 'siteferry' ) } ),
					el( 'span', { class: 'sf-row-name', text: item.name } ),
				] ),
				el( 'div', { class: 'sf-label-fields' }, [
					el( 'p', { class: 'sf-field' }, [ el( 'label', { for: title.id, text: __( 'Name', 'siteferry' ) } ), title, el( 'span', { class: 'description', text: shows } ) ] ),
					el( 'p', { class: 'sf-field' }, [ el( 'label', { for: tags.id, text: __( 'Tags', 'siteferry' ) } ), tags, el( 'span', { class: 'description', text: __( 'Separate tags with commas.', 'siteferry' ) } ) ] ),
					el( 'p', { class: 'sf-field sf-field-wide' }, [ el( 'label', { for: note.id, text: __( 'Note', 'siteferry' ) } ), note ] ),
				] ),
				message,
				el( 'p', { class: 'sf-actions' }, [ el( 'button', { type: 'submit', class: 'button button-primary', text: __( 'Save', 'siteferry' ) } ), button( __( 'Cancel', 'siteferry' ), cancel, 'button sf-quiet' ) ] ),
			]
		);
		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			form.querySelector( 'button[type=submit]' ).disabled = true;
			try {
				await api( 'POST', 'labels/' + encodeURIComponent( item.name ), { json: { title: title.value, note: note.value, tags: tags.value } } );
				editing = '';
				await Promise.all( [ loadLabels(), loadLocalBackups() ] );
				notice( __( 'Saved the name, note and tags.', 'siteferry' ), 'success' );
			} catch ( error ) {
				/* translators: %s: error message */
				message.textContent = sprintf( __( 'Not saved: %s', 'siteferry' ), error.message );
				message.hidden = false;
				form.querySelector( 'button[type=submit]' ).disabled = false;
			}
		} );
		form.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' ) {
				cancel();
			}
		} );
		li.classList.add( 'is-editing' );
		li.replaceChildren( form );
		title.focus();
	}

	/** The "..." menu of a row: browse files, download, copy, verify, delete. */
	function menuEntries( item ) {
		const entries = can( 'backup' ) ? [ menuItem( __( 'Rename / add note', 'siteferry' ), () => openEditor( item ) ) ] : [];
		const ready = can( 'backup' ) ? destinations.filter( ( d ) => d.ready ) : [];
		if ( item.local ) {
			entries.push( menuItem( __( 'Browse files', 'siteferry' ), () => openContents( item ) ) );
			if ( ! item.error && item.format !== 'wpress' && comparable().length > 1 ) {
				entries.push( menuItem( __( 'Compare with…', 'siteferry' ), () => openCompare( item ) ) );
			}
			if ( can( 'backup' ) && ! item.error && item.holds && item.holds.network && ! item.encrypted ) {
				entries.push( menuItem( __( 'Take one site out…', 'siteferry' ), () => extractSite( item ) ) );
			}
			if ( can( 'backup' ) ) {
				entries.push( el( 'a', { class: 'sf-menu-item', href: downloadUrl( item.name ), text: __( 'Download', 'siteferry' ), role: 'menuitem' } ) );
			}
			if ( can( 'backup' ) && item.size > 100 * 1048576 ) {
				entries.push( menuItem( __( 'Download in parts', 'siteferry' ), () => openParts( item ) ) );
			}
			if ( ! item.error ) {
				ready
					.filter( ( d ) => item.places.indexOf( d.id ) === -1 )
					.forEach( ( d ) =>
						entries.push(
							menuItem(
								sprintf(
									/* translators: %s: name of the storage, such as Dropbox */
									__( 'Copy to %s', 'siteferry' ),
									d.short
								),
								() => sendTo( d, item.name )
							)
						)
					);
			}
		}
		item.places.forEach( ( id ) => {
			const d = destination( id );
			if ( d && ! item.local && can( 'backup' ) ) {
				entries.push( menuItem( __( 'Copy to this server', 'siteferry' ), () => fetchFrom( d, item.name ) ) );
			}
		} );
		if ( item.local && can( 'backup' ) ) {
			entries.push( menuItem( item.places.length ? __( 'Verify the copy on this server', 'siteferry' ) : __( 'Verify backup', 'siteferry' ), () => checkCopy( item, 'local' ) ) );
		}
		item.places.forEach( ( id ) => {
			const d = destination( id );
			if ( d && d.ready && can( 'backup' ) ) {
				entries.push(
					menuItem(
						sprintf(
							/* translators: %s: name of the storage, such as Dropbox */
							__( 'Verify the copy on %s', 'siteferry' ),
							d.short
						),
						() => checkCopy( item, id )
					)
				);
			}
		} );
		if ( item.local && can( 'restore' ) ) {
			entries.push( menuItem( __( 'Delete from this server', 'siteferry' ), () => deleteBackup( item ), true ) );
		}
		item.places.forEach( ( id ) => {
			const d = destination( id );
			if ( d && can( 'restore' ) ) {
				entries.push(
					menuItem(
						sprintf(
							/* translators: %s: name of the storage, such as Dropbox */
							__( 'Delete from %s', 'siteferry' ),
							d.short
						),
						() => deleteRemote( d, item ),
						true
					)
				);
			}
		} );
		return entries;
	}

	/** The "..." button of a row. Its entries are only made when it is opened. */
	function menu( item ) {
		const list = el( 'div', { class: 'sf-menu-list', role: 'menu' } );
		const details = el( 'details', { class: 'sf-menu' }, [
			el(
				'summary',
				{
					class: 'sf-icon-button',
					title: __( 'More actions', 'siteferry' ),
					'aria-label': sprintf(
						/* translators: %s: name of the backup */
						__( 'More actions for %s', 'siteferry' ),
						called( item )
					),
				},
				[ dotsIcon() ]
			),
			list,
		] );
		details.addEventListener( 'toggle', () => {
			if ( details.open ) {
				list.replaceChildren( el( 'span', { class: 'sf-menu-name', text: item.name } ), ...menuEntries( item ) );
				// Near the end of the window it opens upwards.
				list.classList.toggle( 'is-up', list.getBoundingClientRect().bottom > window.innerHeight );
			} else {
				list.classList.remove( 'is-up' );
			}
		} );
		return details;
	}

	/** Three dots, drawn centred (the icon font's glyph sits low). */
	function dotsIcon() {
		const ns = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( ns, 'svg' );
		svg.setAttribute( 'viewBox', '0 0 16 4' );
		svg.setAttribute( 'width', '16' );
		svg.setAttribute( 'height', '4' );
		svg.setAttribute( 'aria-hidden', 'true' );
		svg.setAttribute( 'focusable', 'false' );
		[ 2, 8, 14 ].forEach( ( x ) => {
			const dot = document.createElementNS( ns, 'circle' );
			dot.setAttribute( 'cx', String( x ) );
			dot.setAttribute( 'cy', '2' );
			dot.setAttribute( 'r', '1.6' );
			svg.appendChild( dot );
		} );
		return svg;
	}

	function menuItem( text, action, danger ) {
		return el( 'button', {
			type: 'button',
			class: 'sf-menu-item' + ( danger ? ' is-danger' : '' ),
			role: 'menuitem',
			text,
			onclick: ( event ) => {
				event.target.closest( 'details' ).open = false;
				action();
			},
		} );
	}

	function closeMenus( except ) {
		document.querySelectorAll( '.sf-menu[open]' ).forEach( ( open ) => {
			if ( open !== except ) {
				open.open = false;
			}
		} );
	}

	/** The display name of a backup in messages. */
	const called = ( item ) =>
		item.title ? '"' + item.title + '"' : item.name;

	async function deleteBackup( item ) {
		const last = ! item.places.length;
		const question = last
			? sprintf(
					/* translators: %s: name of the backup */
					__( 'Delete %s from this server? It is the only copy; this cannot be undone.', 'siteferry' ),
					called( item )
			  )
			: sprintf(
					/* translators: %s: name of the backup */
					__( 'Delete %s from this server? The copies on storage stay.', 'siteferry' ),
					called( item )
			  );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( question ) ) {
			return;
		}
		try {
			await api( 'DELETE', 'backups/' + encodeURIComponent( item.name ) );
			if ( last ) {
				await forgetLabel( item );
			}
			/* translators: %s: name of the backup */
			notice( sprintf( __( 'Deleted %s from this server.', 'siteferry' ), called( item ) ), 'success' );
		} catch ( error ) {
			/* translators: %s: error message */
			notice( sprintf( __( 'Could not delete: %s', 'siteferry' ), error.message ), 'error' );
		}
		loadLocalBackups();
	}

	async function deleteRemote( d, item ) {
		const last = ! item.local && item.places.length === 1;
		const question = last
			? sprintf(
					/* translators: 1: name of the backup, 2: name of the storage, such as Dropbox */
					__( 'Delete %1$s from %2$s? It is the only copy; this cannot be undone.', 'siteferry' ),
					called( item ),
					d.label
			  )
			: sprintf(
					/* translators: 1: name of the backup, 2: name of the storage, such as Dropbox */
					__( 'Delete %1$s from %2$s?', 'siteferry' ),
					called( item ),
					d.label
			  );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( question ) ) {
			return;
		}
		try {
			await api( 'DELETE', 'storage/' + d.id + '/backups/' + encodeURIComponent( item.name ) );
			if ( last ) {
				await forgetLabel( item );
			}
			notice(
				sprintf(
					/* translators: 1: name of the backup, 2: name of the storage, such as Dropbox */
					__( 'Deleted %1$s from %2$s.', 'siteferry' ),
					called( item ),
					d.label
				),
				'success'
			);
		} catch ( error ) {
			/* translators: %s: error message */
			notice( sprintf( __( 'Could not delete: %s', 'siteferry' ), error.message ), 'error' );
		}
		loadRemote();
	}

	/** With the last copy gone, its name, note and tags go too. */
	async function forgetLabel( item ) {
		if ( item.title || item.note || ( item.tags && item.tags.length ) || labels[ item.name ] ) {
			try {
				await api( 'POST', 'labels/' + encodeURIComponent( item.name ), { json: { title: '', note: '', tags: [] } } );
			} catch ( error ) {}
			delete labels[ item.name ];
		}
	}

	// ------------------------------------------------------------ uploads

	/**
	 * XORs a chunk with the session's 32-byte mask, aligned to the chunk's place in the file. Web
	 * firewalls refuse request bodies that contain PHP or SQL (a backup is full of both); a masked
	 * chunk carries no such patterns. The server removes the mask before checking the hash.
	 */
	function masked( buffer, maskHex, offset ) {
		const key = new Uint8Array( 32 );
		for ( let i = 0; i < 32; i++ ) {
			key[ i ] = parseInt( maskHex.substr( i * 2, 2 ), 16 );
		}
		const bytes = new Uint8Array( buffer.byteLength );
		bytes.set( new Uint8Array( buffer ) );
		for ( let i = 0; i < bytes.length; i++ ) {
			bytes[ i ] ^= key[ ( offset + i ) % 32 ];
		}
		return bytes.buffer;
	}

	/**
	 * Uploads a file in chunks. Each chunk carries its offset and SHA-256; the server accepts it
	 * only at the current end of the file. After a reload, choosing the same file again resumes.
	 */
	async function uploadFile( file, onProgress ) {
		const key = 'siteferry.upload.' + [ file.name, file.size, file.lastModified ].join( '|' );
		let session = null;
		const savedId = store.get( key );
		if ( savedId ) {
			try {
				session = await api( 'GET', 'uploads/' + savedId );
			} catch ( error ) {
				session = null;
			}
		}
		if ( ! session || session.size !== file.size ) {
			session = await api( 'POST', 'uploads/new', { json: { name: file.name, size: file.size } } );
			store.set( key, session.id );
		}

		let offset = session.offset;
		let failures = 0;
		while ( offset < file.size ) {
			const buffer = await file.slice( offset, Math.min( file.size, offset + cfg.chunk ) ).arrayBuffer();
			const hash = await sha256( buffer );
			const mask = /^[a-f0-9]{64}$/.test( session.mask || '' ) ? session.mask : '';
			const headers = { 'X-SiteFerry-Offset': String( offset ), 'X-SiteFerry-Sha256': hash };
			if ( mask ) {
				headers[ 'X-SiteFerry-Masked' ] = '1';
			}
			try {
				const result = await api( 'POST', 'uploads/' + session.id + '/chunk', {
					raw: mask ? masked( buffer, mask, offset ) : buffer,
					headers,
				} );
				offset = result.offset;
				failures = 0;
				onProgress( offset, file.size );
			} catch ( error ) {
				if ( error.status === 409 ) {
					offset = ( await api( 'GET', 'uploads/' + session.id ) ).offset;
					continue;
				}
				if ( error.status === 403 || ++failures > 6 ) {
					throw error;
				}
				await sleep( Math.min( 30000, 1000 * 2 ** failures ) );
			}
		}
		const done = await api( 'POST', 'uploads/' + session.id + '/finish' );
		store.remove( key );
		return done.backup;
	}

	/** Unfinished uploads, each with Discard; choosing the same file again continues one. */
	function renderUnfinished( list ) {
		const box = $( 'siteferry-unfinished-uploads' );
		const unfinished = list || [];
		box.replaceChildren(
			...unfinished.map( ( u ) =>
				el( 'span', { class: 'sf-unfinished' }, [
					sprintf(
						/* translators: 1: file name, 2: size uploaded so far, 3: size of the file; sizes such as 12 MB */
						__( 'Unfinished upload: %1$s (%2$s of %3$s). Choose the same file to continue.', 'siteferry' ),
						u.name,
						bytes( u.offset ),
						bytes( u.size )
					),
					' ',
					button( __( 'Discard', 'siteferry' ), () => discardUpload( u ), 'button-link button-link-delete' ),
				] )
			)
		);
		box.hidden = ! unfinished.length;
	}

	async function refreshUnfinished() {
		try {
			renderUnfinished( await api( 'GET', 'uploads' ) );
		} catch ( error ) {}
	}

	/** Deletes what is already uploaded of an unfinished upload, and this browser's note of it. */
	async function discardUpload( u ) {
		const question = sprintf(
			/* translators: 1: size uploaded so far, such as 170 MB, 2: file name */
			__( 'Discard the %1$s of %2$s that are already uploaded? Choosing the file again then starts from the beginning.', 'siteferry' ),
			bytes( u.offset ),
			u.name
		);
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( question ) ) {
			return;
		}
		try {
			await api( 'POST', 'uploads/' + encodeURIComponent( u.id ) + '/cancel' );
		} catch ( error ) {
			if ( error.status !== 404 ) {
				/* translators: %s: error message */
				notice( sprintf( __( 'Could not discard the upload: %s', 'siteferry' ), error.message ), 'error' );
				return;
			}
		}
		try {
			Object.keys( window.localStorage )
				.filter( ( key ) => key.indexOf( 'siteferry.upload.' ) === 0 && store.get( key ) === u.id )
				.forEach( ( key ) => store.remove( key ) );
		} catch ( e ) {}
		await refreshUnfinished();
	}

	async function uploadChosen( file ) {
		$( 'siteferry-unfinished-uploads' ).hidden = true; // The upload shows its own progress.
		try {
			await uploadAndOpen( file );
		} finally {
			refreshUnfinished();
		}
	}

	/** Uploads the chosen backup and opens the restore check for it. */
	async function uploadAndOpen( file ) {
		const view = progressView( 'siteferry-upload-progress', [ __( 'Your computer', 'siteferry' ), __( 'This server', 'siteferry' ) ] );
		/* translators: %s: name of the file being uploaded */
		view.start( sprintf( __( 'Uploading %s...', 'siteferry' ), file.name ) );
		try {
			const name = await uploadFile( file, ( done, total ) =>
				view.update(
					done,
					total,
					sprintf(
						/* translators: 1: name of the file being uploaded, 2: size uploaded so far, such as 12 MB, 3: size of the file */
						__( 'Uploading %1$s: %2$s of %3$s', 'siteferry' ),
						file.name,
						bytes( done ),
						bytes( total )
					)
				)
			);
			await openArrived( view, name, false );
		} catch ( error ) {
			// A 403 without WordPress's own answer comes from a firewall in front of the site.
			const firewall = 403 === error.status && ! error.code;
			view.finish( false, __( 'Upload stopped', 'siteferry' ), [
				el( 'p', {
					text: firewall
						? __( "The server's firewall refused part of the file (HTTP 403); WordPress never saw it. This happens on hosts that scan uploads for code (ModSecurity, Imunify360, Cloudflare and others). Choose the same file again to continue where it stopped. If it stops again at the same place, ask your host to allow requests to /wp-json/siteferry/ for this site, or send the backup with Move instead.", 'siteferry' )
						: sprintf(
							/* translators: %s: error message */
							__( '%s Choose the same file again to continue where it stopped.', 'siteferry' ),
							error.message
						),
				} ),
			] );
		}
	}

	/**
	 * A backup that has just arrived (uploaded, or downloaded from a link or Google Drive): it was
	 * chosen to restore it, so straight on to the check and what would change.
	 */
	async function openArrived( view, name, downloaded ) {
		const title = downloaded ? __( 'Downloaded and checked', 'siteferry' ) : __( 'Uploaded and checked', 'siteferry' );
		await loadLocalBackups();
		const item = items().find( ( entry ) => entry.name === name );
		if ( item && ! item.error && ! ( restore && ( restore.phase === 'running' || restore.phase === 'fetch' ) ) ) {
			view.finish( true, title, [] );
			notice(
				sprintf(
					downloaded
						? /* translators: %s: file name of the downloaded backup */
						  __( '%s is downloaded and kept in the list of backups. Nothing on this site has changed yet.', 'siteferry' )
						: /* translators: %s: file name of the uploaded backup */
						  __( '%s is uploaded and kept in the list of backups. Nothing on this site has changed yet.', 'siteferry' ),
					name
				),
				'success'
			);
			view.hide(); // The restore check takes over.
			openRestore( item );
			return;
		}
		const nodes = [
			el(
				'p',
				{},
				around(
					sprintf(
						/* translators: %s: file name of the backup */
						__( '%s is in the list of backups. Nothing on this site has changed.', 'siteferry' ),
						NODE_MARK
					),
					el( 'span', { class: 'sf-result-name', text: name } )
				)
			),
		];
		if ( item && item.error ) {
			nodes.push( el( 'p', { text: item.error } ) );
		}
		view.finish( true, title, nodes );
	}

	let fetchingArrival = false;

	/** One download at a time: the ways to start one are off while it runs. */
	function syncArrivalButtons() {
		document.querySelectorAll( '#siteferry-link-go, #siteferry-drive-pick, #siteferry-drive-found button' ).forEach( ( node ) => ( node.disabled = fetchingArrival ) );
	}

	/**
	 * Downloads a backup from a link or a file chosen in Google Drive into the backups folder,
	 * then opens the restore check for it.
	 */
	async function fetchAndOpen( path, body, message, from ) {
		if ( fetchingArrival ) {
			return false;
		}
		fetchingArrival = true;
		syncArrivalButtons();
		$( 'siteferry-unfinished-uploads' ).hidden = true; // The download shows its own progress.
		const view = progressView( 'siteferry-upload-progress', [ from, __( 'This server', 'siteferry' ) ] );
		view.start( message );
		let ok = false;
		try {
			const started = await api( 'POST', path, { json: body } );
			remember( started.job, started.token );
			const job = await driveJob( started.job.id, started.token, progressHandler( view ), view );
			store.remove( JOB_KEY );
			if ( job.cancelled ) {
				view.hide();
				notice( __( 'The download was cancelled. What had arrived is deleted.', 'siteferry' ), 'success' );
			} else if ( job.status !== 'done' ) {
				view.finish( false, __( 'Not downloaded', 'siteferry' ), [ el( 'p', { text: job.error } ), ...warningList( job ) ] );
			} else {
				ok = true;
				await openArrived( view, job.result.fetched.name, true );
			}
		} catch ( error ) {
			view.finish( false, __( 'Not downloaded', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			fetchingArrival = false;
			syncArrivalButtons();
			refreshUnfinished();
		}
		return ok;
	}

	/** Shows how a download ended that went on while the page was closed, or was started elsewhere. */
	async function showFetched( view, job ) {
		if ( wasCancelled( job ) ) {
			view.hide();
			notice( __( 'The download was cancelled. What had arrived is deleted.', 'siteferry' ), 'success' );
			return;
		}
		if ( job.status !== 'done' ) {
			view.finish( false, __( 'Not downloaded', 'siteferry' ), [ el( 'p', { text: job.error } ), ...warningList( job ) ] );
			return;
		}
		const name = job.result.fetched.name;
		await loadLocalBackups();
		const item = items().find( ( entry ) => entry.name === name );
		const said = el( 'p', {}, around(
			sprintf(
				/* translators: %s: file name of the backup */
				__( '%s is in the list of backups. Nothing on this site has changed.', 'siteferry' ),
				NODE_MARK
			),
			el( 'span', { class: 'sf-result-name', text: name } )
		) );
		const nodes = [ said ];
		if ( item && item.error ) {
			nodes.push( el( 'p', { text: item.error } ) );
		} else if ( item && can( 'restore' ) ) {
			nodes.push( el( 'p', { class: 'sf-actions' }, [
				button( __( 'Check and restore...', 'siteferry' ), () => {
					view.hide();
					openRestore( item );
				}, 'button button-primary' ),
			] ) );
		}
		view.finish( true, __( 'Downloaded to this server', 'siteferry' ), nodes );
	}

	/** Back on the page while a download runs: shows it again, with Cancel. */
	async function followFetch( active, token ) {
		if ( fetchingArrival ) {
			return;
		}
		fetchingArrival = true;
		syncArrivalButtons();
		const view = progressView( 'siteferry-job-progress' );
		view.start( ( active.progress && active.progress.message ) || __( 'Downloading...', 'siteferry' ) );
		view.job( active );
		try {
			const job = await follow( active.id, token, view );
			store.remove( JOB_KEY );
			await showFetched( view, job );
		} catch ( error ) {
			view.finish( false, __( 'Lost track of the download', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			fetchingArrival = false;
			syncArrivalButtons();
		}
	}

	/** A download this browser started has ended since: says how. */
	/** A backup or a copy to a storage that goes on by itself: shows it, or how it ended. */
	async function followBackup( job, token ) {
		if ( job.type === 'send' ) {
			await runTransfer( job.id, token, ( job.progress && job.progress.message ) || __( 'Copying...', 'siteferry' ) );
			return;
		}
		const view = progressView( 'siteferry-job-progress' );
		view.start( ( job.progress && job.progress.message ) || __( 'Backing up...', 'siteferry' ) );
		setBackingUp( true );
		try {
			await finishExport( job.id, token, view, false );
		} catch ( error ) {
			view.finish( false, __( 'Lost track of the backup', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			setBackingUp( false );
		}
	}

	async function showEndedFetch( saved ) {
		try {
			const job = await api( 'GET', 'jobs/' + saved.id );
			if ( job.type === 'fetch' && ( job.status === 'done' || job.status === 'failed' ) ) {
				await showFetched( progressView( 'siteferry-job-progress' ), job );
			} else if ( ALONE.includes( job.type ) && ( job.status === 'done' || job.status === 'failed' ) ) {
				await followBackup( job, null );
			}
		} catch ( error ) {} // Too old, or cleaned up: nothing to say.
	}

	/** What to call the place a pasted link points to, for the progress bar. */
	function linkPlace( link ) {
		const host = hostOf( link ).split( /[/?#]/ )[ 0 ].replace( /^www\./, '' ); // Only the server's name, not the whole link.
		if ( /^(drive|docs|drive\.usercontent)\.google\.com$/.test( host ) ) {
			return 'Google Drive';
		}
		if ( host === 'dropbox.com' ) {
			return 'Dropbox';
		}
		return host || __( 'The link', 'siteferry' );
	}

	async function onLinkSubmitted( event ) {
		event.preventDefault();
		const input = $( 'siteferry-link' );
		const link = input.value.trim();
		if ( ! link ) {
			input.focus();
			return;
		}
		const from = linkPlace( link );
		const done = await fetchAndOpen(
			'fetch-link',
			{ url: link },
			sprintf(
				/* translators: %s: where the link points, such as Google Drive or example.com */
				__( 'Downloading the backup from %s...', 'siteferry' ),
				from
			),
			from
		);
		if ( done ) {
			input.value = '';
		}
	}

	/** What went wrong with Google Drive, next to its button ('' clears it). */
	function driveError( message ) {
		$( 'siteferry-drive-error' ).textContent = message;
		$( 'siteferry-drive-error' ).hidden = ! message;
	}

	const driveConnected = () => {
		const d = destination( 'gdrive' );
		return !! ( d && d.ready && d.oauth && d.oauth.connected );
	};

	/**
	 * "Import from Google Drive": signs in first when Drive is not connected yet (the picker opens
	 * by itself on the way back), then chooses a backup.
	 */
	async function importFromDrive() {
		driveError( '' );
		if ( driveConnected() ) {
			await pickDriveBackup();
			return;
		}
		const form = document.querySelector( '.siteferry-storage-form[data-destination="gdrive"]' );
		if ( ! can( 'settings' ) || ! form ) {
			driveError( __( 'Google Drive is not connected yet. Ask an administrator to connect it under Storage, or use a link to the file.', 'siteferry' ) );
			return;
		}
		const pick = $( 'siteferry-drive-pick' );
		pick.disabled = true;
		pick.textContent = __( 'Opening the sign-in page...', 'siteferry' );
		rememberAfterSignIn( 'import' );
		const problem = await connectStorage( form );
		if ( problem ) {
			rememberAfterSignIn( '' );
			/* translators: %s: error message */
			driveError( sprintf( __( 'Cannot sign in: %s', 'siteferry' ), problem ) );
			renderDrive();
		}
	}

	/** Downloads a backup file from Google Drive, then opens the restore check for it. */
	function fetchDriveFile( id, name ) {
		return fetchAndOpen(
			'storage/gdrive/fetch-file',
			{ id },
			sprintf(
				/* translators: %s: file name of the backup */
				__( 'Downloading %s from Google Drive...', 'siteferry' ),
				name
			),
			'Google Drive'
		);
	}

	/**
	 * Opens Google's file picker to choose a backup anywhere in the Drive. Choosing a file gives
	 * SiteFerry access to that one file (drive.file); then it is downloaded and checked.
	 */
	async function pickDriveBackup() {
		const pick = $( 'siteferry-drive-pick' );
		pick.disabled = true;
		try {
			const details = await api( 'GET', 'storage/gdrive/picker' );
			await loadPicker();
			const g = window.google.picker;
			const view = new g.DocsView( g.ViewId.DOCS ).setIncludeFolders( true ).setSelectFolderEnabled( false ).setMode( g.DocsViewMode.LIST );
			showPicker( new g.PickerBuilder()
				.addView( view )
				.setOAuthToken( details.token )
				.setDeveloperKey( details.api_key )
				.setAppId( details.app_id )
				.setTitle( __( 'Choose a backup file to restore', 'siteferry' ) )
				.setCallback( ( data ) => {
					if ( data[ g.Response.ACTION ] === g.Action.PICKED ) {
						const doc = data[ g.Response.DOCUMENTS ][ 0 ];
						fetchDriveFile( doc[ g.Document.ID ], doc[ g.Document.NAME ] );
					}
				} )
				.build() );
		} catch ( error ) {
			driveError( error.message );
		} finally {
			renderDrive();
		}
	}

	let driveFoundAt = 0;

	/** Backups SiteFerry can already see in the connected Drive (also from other sites): one click each. */
	async function loadDriveFound() {
		const box = $( 'siteferry-drive-found' );
		if ( ! can( 'restore' ) || ! driveConnected() ) {
			box.hidden = true;
			return;
		}
		if ( Date.now() - driveFoundAt < FRESH_FOR * 1000 ) {
			return;
		}
		driveFoundAt = Date.now();
		if ( ! box.children.length ) {
			box.replaceChildren( el( 'li', { class: 'sf-found-wait', text: __( 'Looking for backups in your Drive...', 'siteferry' ) } ) );
			box.hidden = false;
		}
		let files;
		try {
			files = ( await api( 'GET', 'storage/gdrive/find' ) ).files;
		} catch ( error ) {
			driveFoundAt = 0;
			box.hidden = true;
			driveError( error.message );
			return;
		}
		const here = ( localBackups || [] ).map( ( b ) => b.name );
		const rows = files.filter( ( file ) => here.indexOf( file.name ) === -1 );
		const line = ( file ) =>
			el( 'li', {}, [
				el( 'span', { class: 'sf-found-name', text: file.name, title: file.name } ),
				el( 'span', { class: 'sf-found-meta', text: bytes( file.size ) + ' · ' + when( file.modified ) } ),
				button( __( 'Import', 'siteferry' ), () => fetchDriveFile( file.id, file.name ), 'button sf-quiet sf-quiet-small' ),
			] );
		const few = rows.slice( 0, 4 ).map( line );
		if ( rows.length > 4 ) {
			const all = el( 'li', { class: 'sf-found-more' }, [
				button(
					/* translators: %d: number of backups */
					sprintf( _n( 'Show %d more', 'Show %d more', rows.length - 4, 'siteferry' ), rows.length - 4 ),
					() => all.replaceWith( ...rows.slice( 4 ).map( line ) ),
					'button-link'
				),
			] );
			few.push( all );
		}
		box.replaceChildren( ...few );
		box.hidden = ! few.length;
		syncArrivalButtons();
	}

	/** The Google Drive card: who is signed in, and what its button does. */
	function renderDrive() {
		const on = driveConnected();
		const d = destination( 'gdrive' );
		const pick = $( 'siteferry-drive-pick' );
		pick.disabled = fetchingArrival;
		pick.textContent = on ? __( 'Choose a file in Google Drive', 'siteferry' ) : __( 'Import from Google Drive', 'siteferry' );
		if ( on ) {
			$( 'siteferry-drive-note' ).textContent = d.oauth.account
				? sprintf(
						/* translators: %s: a Google account */
						__( 'Signed in as %s. Pick a backup anywhere in this Drive, and it comes straight to this server.', 'siteferry' ),
						d.oauth.account
				  )
				: __( 'Pick a backup anywhere in your Drive, and it comes straight to this server.', 'siteferry' );
		}
	}

	/** "Download in parts": links to each part of the backup on this server. */
	function openParts( item ) {
		closeMenus();
		const dialog = $( 'siteferry-parts-dialog' );
		const size = $( 'siteferry-parts-size' );
		const render = () => {
			const limit = Number( size.value ) * 1048576;
			const count = Math.max( 1, Math.ceil( item.size / limit ) );
			$( 'siteferry-parts-list' ).replaceChildren(
				...Array.from( { length: count }, ( _, i ) => {
					const number = String( i + 1 ).padStart( 3, '0' );
					const length = Math.min( limit, item.size - i * limit );
					return el( 'li', {}, [
						el( 'a', { href: url( 'backups/' + encodeURIComponent( item.name ) + '/download', { part: i + 1, part_mb: size.value, _wpnonce: cfg.nonce } ), text: item.name + '.' + number } ),
						el( 'span', { class: 'sf-space-size', text: bytes( length ) } ),
					] );
				} )
			);
		};
		size.onchange = render;
		/* translators: %s: name of the backup */
		$( 'siteferry-parts-dialog-title' ).textContent = sprintf( __( 'Download %s in parts', 'siteferry' ), called( item ) );
		render();
		dialog.showModal();
	}

	/**
	 * Files chosen or dropped for upload: one backup, or all parts of one (".001", ".002", ...),
	 * which are joined in order into one upload without reading them into memory.
	 */
	function chosenBackup( files ) {
		const list = Array.from( files || [] );
		if ( list.length < 2 ) {
			return list[ 0 ] || null;
		}
		const parts = list.map( ( file ) => /^(.+)\.(\d{3})$/.exec( file.name ) );
		const base = parts[ 0 ] && parts[ 0 ][ 1 ];
		if ( ! base || parts.some( ( match ) => ! match || match[ 1 ] !== base ) ) {
			notice( __( 'Choose one backup file, or all the parts of one backup (name.001, name.002, ...).', 'siteferry' ), 'error' );
			return null;
		}
		const sorted = list.map( ( file, i ) => [ Number( parts[ i ][ 2 ] ), file ] ).sort( ( a, b ) => a[ 0 ] - b[ 0 ] );
		const missing = sorted.findIndex( ( [ number ], i ) => number !== i + 1 );
		if ( missing !== -1 ) {
			notice(
				sprintf(
					/* translators: 1: number of the missing part, such as 002, 2: file name of the backup */
					__( 'Part %1$s of %2$s is missing: choose all its parts.', 'siteferry' ),
					String( missing + 1 ).padStart( 3, '0' ),
					base
				),
				'error'
			);
			return null;
		}
		return new File( sorted.map( ( [ , file ] ) => file ), base, { type: 'application/octet-stream' } );
	}
	function onFileChosen( event ) {
		const file = chosenBackup( event.target.files );
		event.target.value = '';
		if ( file ) {
			uploadChosen( file );
		}
	}

	/** The drop zone takes a file dragged onto it like one chosen with the file picker. */
	function setUpDropZone() {
		const zone = $( 'siteferry-drop' );
		const over = ( on ) => ( event ) => {
			event.preventDefault();
			zone.classList.toggle( 'is-over', on );
		};
		zone.addEventListener( 'dragenter', over( true ) );
		zone.addEventListener( 'dragover', over( true ) );
		zone.addEventListener( 'dragleave', over( false ) );
		zone.addEventListener( 'drop', ( event ) => {
			over( false )( event );
			const file = chosenBackup( event.dataTransfer && event.dataTransfer.files );
			if ( file ) {
				uploadChosen( file );
			}
		} );
	}

	// ------------------------------------------------------------ restore

	/**
	 * Opens the restore panel for a backup and checks it straight away (nothing on the site changes
	 * until "Restore now"). A backup that is only on a storage is downloaded to this server first.
	 */
	/**
	 * Opens the restore dialog for a backup. `partial` ({ options, label }) restores only the parts
	 * ticked in "Browse files".
	 */
	function openRestore( item, partial ) {
		if ( restore && ( restore.phase === 'running' || restore.phase === 'fetch' ) ) {
			notice( __( 'A restore is already under way.', 'siteferry' ), 'error' );
			showRestore();
			return;
		}
		if ( restore && restore.job && restore.phase === 'ready' ) {
			cancelJob( restore.job.id, restore.job.token, true );
		}
		closeMenus();
		closePanels( 'restore' );
		restore = { item, mine: ours( item ), host: hostOf( item.source ), name: item.local ? item.name : null, job: null, phase: 'open', seq: 0, partial: partial || null, password: null, holds: item.holds || null };
		const paths = partial ? partial.options.restore_paths || [] : [];
		$( 'siteferry-safety' ).checked = false;
		$( 'siteferry-replace-url' ).value = '';
		// Must-use plugins and drop-ins ticked on purpose are copied.
		$( 'siteferry-include-mu' ).checked = paths.indexOf( 'mu-plugins' ) !== -1;
		$( 'siteferry-include-dropins' ).checked = paths.some( ( path ) => DROP_INS.indexOf( path ) !== -1 );
		$( 'siteferry-restore-what-chosen' ).hidden = ! partial;
		$( 'siteferry-restore-what-label' ).textContent = partial
			? sprintf(
					/* translators: %s: list of the parts ticked in "Browse files", such as the table wp_posts and the plugin akismet */
					__( 'Only what was ticked: %s', 'siteferry' ),
					partial.label
			  )
			: '';
		document.querySelector( 'input[name=siteferry_restore_what][value=' + ( partial ? 'chosen' : 'all' ) + ']' ).checked = true;
		$( 'siteferry-restore-advanced' ).open = !! partial;
		$( 'siteferry-restore-advanced' ).hidden = false;
		// On a network, a single-site backup can only become a new site of it.
		const merging = !! cfg.network && !! restore.holds && restore.holds.network === false && ! partial;
		$( 'siteferry-new-site-row' ).hidden = ! merging;
		$( 'siteferry-new-site' ).value = merging
			? ( hostOf( item.source ) || 'site' )
					.split( '.' )[ 0 ]
					.toLowerCase()
					.replace( /[^a-z0-9-]+/g, '-' )
					.replace( /^-+|-+$/g, '' )
					.slice( 0, 40 ) || 'site'
			: '';
		syncRestoreChoices();
		$( 'siteferry-inspection' ).hidden = true;
		$( 'siteferry-preview' ).hidden = true;
		$( 'siteferry-inspection-warnings' ).replaceChildren();
		$( 'siteferry-crossing' ).hidden = true;
		$( 'siteferry-import-cancel' ).hidden = false;
		$( 'siteferry-import-cancel' ).textContent = __( 'Cancel', 'siteferry' );
		setWording( restore.mine, restore.host );
		setConfirm( false );
		openTask( 'siteferry-restore' );
		if ( restore.name ) {
			startCheck();
		} else {
			fetchForRestore();
		}
	}

	/** Title, explanation and button text: restoring this site, or moving another one here. */
	function setWording( mine, host ) {
		const item = restore.item;
		let fromStorage = '';
		if ( item && ! item.local && item.places.length ) {
			const source = destination( item.places[ 0 ] );
			fromStorage =
				' ' +
				( source
					? sprintf(
							/* translators: %s: name of the storage, such as Dropbox */
							__( 'It is downloaded from %s to this server first.', 'siteferry' ),
							source.label
					  )
					: __( 'It is downloaded from the storage to this server first.', 'siteferry' ) );
		}
		const part = restoreWhat().label;
		let then = '';
		if ( item ) {
			then = item.title
				? sprintf(
						/* translators: 1: name given to the backup, 2: when it was made, such as today, 7:21 PM */
						__( '“%1$s” (%2$s)', 'siteferry' ),
						item.title,
						when( item.time, true )
				  )
				: when( item.time, true );
		}
		// The other site's address, or words for it when the backup does not say.
		/* translators: used inside sentences such as "Move the other site here" when the backup does not name its site */
		const name = host || __( 'the other site', 'siteferry' );
		if ( mine && part ) {
			$( 'siteferry-restore-title' ).textContent = item
				? sprintf(
						/* translators: %s: the backup, such as “Before the update” (today, 7:21 PM) */
						__( 'Restore part of this site from %s', 'siteferry' ),
						then
				  )
				: __( 'Restore part of a backup', 'siteferry' );
			$( 'siteferry-restore-lead' ).textContent =
				sprintf(
					/* translators: %s: what is restored, such as the database */
					__( 'This restores only %s, as it was then; everything else on this site stays as it is now.', 'siteferry' ),
					part
				) + fromStorage;
			$( 'siteferry-confirm' ).textContent = __( 'Restore now', 'siteferry' );
			$( 'siteferry-confirm-text' ).textContent = sprintf(
				/* translators: %s: what is restored, such as the database */
				__( 'I understand that this replaces %s on this site with the backup’s.', 'siteferry' ),
				part
			);
		} else if ( mine ) {
			$( 'siteferry-restore-title' ).textContent = item
				? sprintf(
						/* translators: %s: the backup, such as “Before the update” (today, 7:21 PM) */
						__( 'Restore this site to %s', 'siteferry' ),
						then
				  )
				: __( 'Restore a backup', 'siteferry' );
			$( 'siteferry-restore-lead' ).textContent = wholeRestoreText( restore.holds ) + fromStorage;
			$( 'siteferry-confirm' ).textContent = __( 'Restore now', 'siteferry' );
			$( 'siteferry-confirm-text' ).textContent = __( 'I understand that this replaces this site’s content with the backup.', 'siteferry' );
		} else if ( part ) {
			$( 'siteferry-restore-title' ).textContent = sprintf(
				/* translators: %s: address of the other site, such as example.com */
				__( 'Copy part of %s here', 'siteferry' ),
				name
			);
			$( 'siteferry-restore-lead' ).textContent =
				sprintf(
					/* translators: 1: what is copied, such as the database, 2: address of the other site, 3: address of this site */
					__( 'This copies only %1$s from %2$s, replacing what this site has; everything else here stays as it is. Addresses in what is copied are changed to this site’s (%3$s).', 'siteferry' ),
					part,
					name,
					hostOf( cfg.home )
				) + fromStorage;
			$( 'siteferry-confirm' ).textContent = __( 'Copy here now', 'siteferry' );
			$( 'siteferry-confirm-text' ).textContent = sprintf(
				/* translators: 1: what is copied, such as the database, 2: address of the other site */
				__( 'I understand that this replaces %1$s on this site with %2$s’s.', 'siteferry' ),
				part,
				name
			);
		} else {
			$( 'siteferry-restore-title' ).textContent = sprintf(
				/* translators: %s: address of the other site, such as example.com */
				__( 'Move %s here', 'siteferry' ),
				name
			);
			const filesOnly = !! restore.holds && restore.holds.tables === 0;
			$( 'siteferry-restore-lead' ).textContent =
				[
					filesOnly
						? sprintf(
								/* translators: %s: address of the other site, such as example.com */
								__( 'The files of %s replace this site’s; its database is not in the backup. SiteFerry and its storage settings stay as they are.', 'siteferry' ),
								name
						  )
						: sprintf(
								/* translators: 1: address of the other site, 2: address of this site */
								__( 'This site’s content is replaced by the content of %1$s, and its addresses are changed to this site’s (%2$s). SiteFerry and its storage settings stay as they are. Afterwards you log in with that site’s users.', 'siteferry' ),
								name,
								hostOf( cfg.home )
						  ),
					staysText( restore.holds ),
				]
					.filter( ( sentence ) => sentence )
					.join( ' ' ) + fromStorage;
			$( 'siteferry-confirm' ).textContent = __( 'Move here now', 'siteferry' );
			$( 'siteferry-confirm-text' ).textContent = sprintf(
				/* translators: %s: address of the other site, such as example.com */
				__( 'I understand that this replaces this site’s content with %s’s.', 'siteferry' ),
				name
			);
		}
		if ( item && item.base ) {
			$( 'siteferry-restore-lead' ).textContent +=
				' ' +
				sprintf(
					/* translators: %s: file name of a full backup */
					__( 'This backup holds only the changes since a full backup, so the restore uses both: this one, and the full backup %s for the files that did not change.', 'siteferry' ),
					item.base.name
				);
		}
	}

	/**
	 * What restoring all of this backup does, from what it holds (known from the list, or once it
	 * has been checked): what is put back, what stays because the backup does not have it, and that
	 * plugins and themes added since stay.
	 */
	function wholeRestoreText( holds ) {
		const own = __( 'SiteFerry and its storage settings stay as they are.', 'siteferry' );
		if ( ! holds ) {
			return __( 'SiteFerry checks the backup first and then shows what it holds. Nothing on this site changes until you confirm.', 'siteferry' ) + ' ' + own;
		}
		const parts = [];
		if ( holds.tables > 0 ) {
			parts.push( __( 'the database (posts, pages, settings, users)', 'siteferry' ) );
		}
		const left = holds.left_out || [];
		let pluginsBack = false;
		if ( holds.files > 0 && ! holds.left_out ) {
			// The backup does not record what was left out (a .wpress file): it puts back what it has.
			parts.push( __( 'the files in its wp-content folder', 'siteferry' ) );
			pluginsBack = true;
		} else if ( holds.files > 0 ) {
			[
				[ 'media', __( 'media', 'siteferry' ) ],
				[ 'plugins', __( 'plugins', 'siteferry' ) ],
				[ 'themes', __( 'themes', 'siteferry' ) ],
			].forEach( ( [ key, word ] ) => {
				if ( left.indexOf( key ) === -1 ) {
					parts.push( word );
					pluginsBack = pluginsBack || key !== 'media';
				}
			} );
			parts.push( __( 'the other files in wp-content', 'siteferry' ) );
		}
		const sentences = [];
		if ( parts.length ) {
			sentences.push(
				sprintf(
					/* translators: %s: list of what is put back, such as the database (posts, pages, settings, users), media, plugins and themes */
					__( 'This puts back %s from the backup; changes made since are lost.', 'siteferry' ),
					listOf( parts )
				)
			);
		}
		sentences.push( staysText( holds ) );
		if ( pluginsBack ) {
			sentences.push( __( 'Plugins and themes installed since the backup are not deleted.', 'siteferry' ) );
		}
		sentences.push( own );
		return sentences.filter( ( sentence ) => sentence ).join( ' ' );
	}

	/** What a whole restore leaves as it is because the backup does not have it ('' when it has everything). */
	function staysText( holds ) {
		if ( ! holds ) {
			return '';
		}
		if ( holds.tables === 0 ) {
			return __( 'The backup has no database, so posts, pages, settings and users stay as they are on this site.', 'siteferry' );
		}
		if ( holds.files === 0 ) {
			return __( 'The backup has no files, so media, plugins and themes stay as they are on this site.', 'siteferry' );
		}
		const words = {
			media: __( 'media', 'siteferry' ),
			plugins: __( 'plugins', 'siteferry' ),
			themes: __( 'themes', 'siteferry' ),
			tables: __( 'the database tables left out', 'siteferry' ),
		};
		const parts = ( holds.left_out || [] ).filter( ( part ) => words[ part ] ).map( ( part ) => words[ part ] );
		return parts.length
			? sprintf(
					/* translators: %s: list of parts, such as media and plugins */
					__( 'Not in the backup, so they stay as they are on this site: %s.', 'siteferry' ),
					listOf( parts )
			  )
			: '';
	}

	/**
	 * Shows only the restore choices this backup and this site can take: no "only the files"
	 * without files (or "only the database" without one), no new address on a network or without
	 * the options table, no must-use plugins or drop-ins without files.
	 *
	 * @return {boolean} Whether a choice that no longer applies was changed (so the check runs again).
	 */
	function syncRestoreChoices() {
		const holds = restore ? restore.holds : null;
		const radio = ( value ) => document.querySelector( 'input[name=siteferry_restore_what][value=' + value + ']' );
		const noFiles = !! holds && holds.files === 0;
		const noTables = !! holds && holds.tables === 0;
		let changed = false;
		radio( 'files' ).closest( 'label' ).hidden = noFiles;
		radio( 'database' ).closest( 'label' ).hidden = noTables;
		if ( ( noFiles && radio( 'files' ).checked ) || ( noTables && radio( 'database' ).checked ) ) {
			radio( 'all' ).checked = true;
			changed = true;
		}
		const partial = !! ( restore && restore.partial );
		// A network is restored whole; a backup of only the database (or only files) has nothing to split.
		$( 'siteferry-restore-what' ).hidden = !! cfg.network || ( ( noFiles || noTables ) && ! partial );
		const options = restoreWhat().options;
		const tables = options.restore_tables || [];
		const addressOk = ! cfg.network && ! noTables && options.restore_database !== false && ( ! tables.length || !! ( restore && restore.partial && restore.partial.optionsTable ) );
		$( 'siteferry-replace-url-row' ).hidden = ! addressOk;
		if ( ! addressOk && $( 'siteferry-replace-url' ).value !== '' ) {
			$( 'siteferry-replace-url' ).value = '';
			changed = true;
		}
		const filesOk = ! noFiles && options.restore_files !== false;
		const cleared = restore ? ( restore.cleared = restore.cleared || {} ) : {};
		[ 'siteferry-include-mu', 'siteferry-include-dropins' ].forEach( ( id ) => {
			$( id + '-row' ).hidden = ! filesOk;
			if ( ! filesOk && $( id ).checked ) {
				$( id ).checked = false;
				cleared[ id ] = true; // Ticked again when files are restored again.
				changed = true;
			} else if ( filesOk && cleared[ id ] ) {
				$( id ).checked = true;
				delete cleared[ id ];
				changed = true;
			}
		} );
		$( 'siteferry-restore-whole-note' ).hidden = ! cfg.network;
		return changed;
	}

	/** Shows the confirm button; moving another site here also needs the tick. */
	function setConfirm( ready ) {
		const tick = $( 'siteferry-confirm-check' );
		$( 'siteferry-safety-row' ).hidden = ! ready;
		$( 'siteferry-confirm-row' ).hidden = ! ready || restore.mine;
		tick.checked = false;
		$( 'siteferry-confirm' ).hidden = false;
		$( 'siteferry-confirm' ).disabled = ! ready || ! restore.mine;
	}

	async function fetchForRestore() {
		const d = destination( restore.item.places[ 0 ] );
		restore.phase = 'fetch';
		const view = progressView( 'siteferry-import-progress', [ d ? d.short : __( 'Storage', 'siteferry' ), __( 'This server', 'siteferry' ) ] );
		view.start(
			d
				? sprintf(
						/* translators: %s: name of the storage, such as Dropbox */
						__( 'Downloading the backup from %s...', 'siteferry' ),
						d.label
				  )
				: __( 'Downloading the backup from the storage...', 'siteferry' )
		);
		try {
			const started = await api( 'POST', 'storage/' + d.id + '/fetch', { json: { name: restore.item.name } } );
			remember( started.job, started.token );
			restore.job = { id: started.job.id, token: started.token };
			const job = await driveJob( started.job.id, started.token, progressHandler( view ) );
			store.remove( JOB_KEY );
			if ( ! restore ) {
				return; // Closed meanwhile, which cancelled the download.
			}
			restore.job = null;
			if ( job.status !== 'done' ) {
				restore.phase = 'failed'; syncTask();
				view.finish( false, __( 'The backup could not be downloaded', 'siteferry' ), [ el( 'p', { text: job.error } ) ] );
				return;
			}
			restore.name = job.result.fetched.name;
			loadLocalBackups();
			await startCheck();
		} catch ( error ) {
			restore.phase = 'failed'; syncTask();
			view.finish( false, __( 'The backup could not be downloaded', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		}
	}

	/** Starts (or restarts, after an Advanced change) the check: an import job that stops before changing anything. */
	async function startCheck() {
		const seq = ++restore.seq;
		const previous = restore.job;
		restore.job = null;
		restore.phase = 'check';
		setConfirm( false );
		$( 'siteferry-inspection' ).hidden = true;
		$( 'siteferry-preview' ).hidden = true;
		$( 'siteferry-inspection-warnings' ).replaceChildren();
		if ( previous ) {
			await cancelJob( previous.id, previous.token );
		}
		if ( isEncrypted( { ...( restore.item || {} ), name: restore.name || '' } ) && ! restore.password ) {
			const password = await askPassword( __( 'Password of the backup', 'siteferry' ), __( 'This backup is protected with a password. Enter it to check and restore the backup.', 'siteferry' ), restore.locked || '' );
			if ( ! restore || seq !== restore.seq ) {
				return;
			}
			if ( null === password ) {
				closeRestore();
				return;
			}
			restore.password = password;
		}
		const view = progressView( 'siteferry-import-progress', [ __( 'Backup', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
		view.start( __( 'Checking the backup; nothing on this site changes yet...', 'siteferry' ) );
		try {
			const started = await api( 'POST', 'imports', {
				json: {
					...( restore.password ? { password: restore.password } : {} ),
					backup: restore.name,
					...( $( 'siteferry-new-site-row' ).hidden
						? {
								replace_url: $( 'siteferry-replace-url' ).value.trim(),
								include_mu_plugins: $( 'siteferry-include-mu' ).checked,
								include_drop_ins: $( 'siteferry-include-dropins' ).checked,
								...restoreWhat().options,
						  }
						: { new_site: $( 'siteferry-new-site' ).value.trim(), safety: false } ),
				},
			} );
			if ( ! restore || seq !== restore.seq ) {
				await cancelJob( started.job.id, started.token );
				return;
			}
			restore.job = { id: started.job.id, token: started.token };
			importJob = restore.job;
			remember( started.job, started.token );
			await continueImport( view, seq );
		} catch ( error ) {
			if ( restore && seq === restore.seq && error.code === 'siteferry_locked' ) {
				// No password, or a wrong one: ask (again).
				restore.password = null;
				restore.locked = error.message;
				$( 'siteferry-import-progress' ).hidden = true;
				startCheck();
				return;
			}
			if ( restore && seq === restore.seq ) {
				restore.phase = 'failed'; syncTask();
				view.finish( false, __( 'This backup cannot be restored here', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
			}
		}
	}

	let recheckTimer = null;
	function recheckSoon() {
		if ( ! restore || ( restore.phase !== 'ready' && restore.phase !== 'check' ) ) {
			return;
		}
		clearTimeout( recheckTimer );
		recheckTimer = setTimeout( startCheck, 700 );
	}

	async function continueImport( view, seq ) {
		let job;
		try {
			job = await driveJob( importJob.id, importJob.token, progressHandler( view ) );
		} catch ( error ) {
			if ( restore && seq !== undefined && seq !== restore.seq ) {
				return;
			}
			throw error;
		}
		if ( restore && seq !== undefined && seq !== restore.seq ) {
			return; // An older check, replaced by a newer one.
		}
		if ( job.status === 'waiting' ) {
			restore.phase = 'ready';
			showInspection( job.result.inspection );
			view.finish( true, __( 'Checked: ready', 'siteferry' ), [ el( 'p', { text: __( 'Nothing on this site has changed yet.', 'siteferry' ) } ) ], false );
			return;
		}
		store.remove( JOB_KEY );
		$( 'siteferry-inspection-warnings' ).replaceChildren(); // The job's own warnings, shown below, include the check's.
		$( 'siteferry-import-cancel' ).textContent = __( 'Close', 'siteferry' );
		$( 'siteferry-import-cancel' ).hidden = false;
		$( 'siteferry-confirm' ).hidden = true;
		$( 'siteferry-confirm-row' ).hidden = true;
		$( 'siteferry-safety-row' ).hidden = true;
		$( 'siteferry-restore-advanced' ).hidden = true;
		if ( job.status === 'done' ) {
			const r = job.result.imported;
			const safety = job.result.safety;
			restore.phase = 'done'; syncTask();
			const moved = siteKey( r.from ) !== siteKey( r.to );
			let done;
			let title;
			if ( r.partial ) {
				// The server's words for the part ("Only the database"), lower-cased inside the sentence in English.
				const what = r.partial.replace( /^Only /, 'only ' );
				done = moved
					? sprintf(
							/* translators: 1: what was copied, such as only the database, 2: address of the other site */
							__( 'Copied %1$s from %2$s; everything else on this site stayed as it was.', 'siteferry' ),
							what,
							hostOf( r.from )
					  )
					: sprintf(
							/* translators: %s: what was restored, such as only the database */
							__( 'Restored %s; everything else on this site stayed as it was.', 'siteferry' ),
							what
					  );
				title = moved
					? sprintf(
							/* translators: %s: address of the other site, such as example.com */
							__( 'Copied part of %s here', 'siteferry' ),
							hostOf( r.from )
					  )
					: __( 'Restored part of the site', 'siteferry' );
			} else if ( moved ) {
				done = sprintf(
					/* translators: 1: address of the other site, 2: address of this site */
					__( 'This site now has the content of %1$s, at %2$s.', 'siteferry' ),
					hostOf( r.from ),
					hostOf( r.to )
				);
				title = sprintf(
					/* translators: %s: address of the other site, such as example.com */
					__( 'Moved %s here', 'siteferry' ),
					hostOf( r.from )
				);
			} else {
				done = __( 'This site is back to how it was when the backup was made.', 'siteferry' );
				title = __( 'Restored', 'siteferry' );
			}
			view.finish( true, title, [
				el( 'p', { text: done } ),
				...( job.result.merged
					? []
					: [
							el( 'p', {
								text: __( 'The site as it was before is kept on this server for 7 days: "Undo this restore" on the Backups tab puts it back in seconds.', 'siteferry' ),
							} ),
					  ] ),
				...( safety
					? [
							el( 'p', {
								text: sprintf(
									/* translators: %s: size such as 12 MB */
									__( 'A safety backup file of the site as it was before (%s) is in the list too.', 'siteferry' ),
									bytes( safety.size )
								),
							} ),
					  ]
					: [] ),
				el( 'p', { text: moved ? __( 'Log in with one of that site’s users.', 'siteferry' ) : __( 'You may need to log in again.', 'siteferry' ) } ),
				...( moved && ! r.partial ? [ el( 'p', { text: __( 'After you log in, the Backups tab offers a short checklist for the moved site: its address, old links, permalinks, email and caches.', 'siteferry' ) } ) ] : [] ),
				el( 'p', { class: 'sf-actions' }, [ el( 'a', { class: 'button button-primary', href: cfg.loginUrl, text: __( 'Log in', 'siteferry' ) } ) ] ),
				...warningList( job ),
			] );
			return;
		}
		restore.phase = 'failed'; syncTask();
		showImportFailure( view, job, restore.mine );
	}

	/** A restore that stopped: why, whether the site is as it was, and what to do if it is not. */
	function showImportFailure( view, job, mine, retried ) {
		const rolledBack = ! ( job.result && job.result.rollback_errors );
		let state;
		if ( rolledBack ) {
			state = [ el( 'p', { text: retried ? __( 'Everything is back: this site is as it was before the restore.', 'siteferry' ) : __( 'This site was left as it was before.', 'siteferry' ) } ) ];
		} else {
			state = [ el( 'p', { text: __( 'Putting the previous site back did not fully succeed.', 'siteferry' ) } ), ...rollbackLeft( job, ( updated ) => showImportFailure( view, updated, mine, true ) ) ];
		}
		view.finish( false, mine ? __( 'The restore did not finish', 'siteferry' ) : __( 'The move did not finish', 'siteferry' ), [ el( 'p', { text: job.error } ), ...state, ...warningList( job ) ] );
	}

	/**
	 * What a failed restore could not put back (a program kept a file open), where this site's
	 * own copy is, and a button to try again. `after` gets the job as it is afterwards.
	 */
	function rollbackLeft( job, after ) {
		const left = ( job.result && job.result.rollback_left ) || [];
		const parts = [];
		if ( left.length ) {
			parts.push( el( 'p', { text: __( 'Not back as it was:', 'siteferry' ) } ) );
			parts.push(
				el(
					'ul',
					{ class: 'sf-warnings' },
					left.slice( 0, 10 ).map( ( item ) =>
						el( 'li', {
							text: item.kept
								? sprintf(
										/* translators: 1: a folder, such as wp-content/plugins/akismet, 2: the folder where this site's own copy is kept */
										__( '%1$s: the copy from the backup is in its place. This site\'s own copy is kept in %2$s.', 'siteferry' ),
										item.path,
										item.kept
								  )
								: sprintf(
										/* translators: %s: a folder, such as wp-content/plugins/akismet */
										__( '%s: from the backup; this site did not have it.', 'siteferry' ),
										item.path
								  ),
						} )
					)
				)
			);
			if ( left.length > 10 ) {
				parts.push(
					el( 'p', {
						text: sprintf(
							/* translators: %d: number of further items not shown */
							_n( '... and %d more (see the log in History).', '... and %d more (see the log in History).', left.length - 10, 'siteferry' ),
							left.length - 10
						),
					} )
				);
			}
		}
		const again = button(
			__( 'Try again', 'siteferry' ),
			async () => {
				again.disabled = true;
				again.textContent = __( 'Putting things back...', 'siteferry' );
				try {
					after( await api( 'POST', 'jobs/' + job.id + '/rollback' ) );
				} catch ( error ) {
					again.disabled = false;
					again.textContent = __( 'Try again', 'siteferry' );
					notice( error.message, 'error' );
				}
			},
			'button button-primary'
		);
		parts.push( el( 'p', { text: __( 'Usually another program had a file in it open. Close that program, then try again.', 'siteferry' ) } ) );
		if ( can( 'restore' ) ) {
			parts.push( el( 'p', { class: 'sf-actions' }, [ again ] ) );
		}
		return parts;
	}

	/** The check's findings, and whether this is the same site or a move (decided by the backup itself). */
	function showInspection( info ) {
		const mine = siteKey( info.from ) === siteKey( info.to );
		restore.host = hostOf( info.from );
		restore.mine = mine;
		// The check knows what the backup holds (also a .wpress, or one that was only on a storage).
		restore.holds = info.holds || restore.holds;
		const changed = syncRestoreChoices();
		setWording( mine, restore.host );
		const end = ( label, value ) => el( 'div', { class: 'sf-crossing-end' }, [ el( 'small', { text: label } ), el( 'code', { text: value } ) ] );
		$( 'siteferry-crossing' ).replaceChildren( end( __( 'From', 'siteferry' ), info.from ), el( 'span', { class: 'sf-crossing-line', 'aria-hidden': 'true' } ), end( __( 'Into', 'siteferry' ), info.to ) );
		$( 'siteferry-crossing' ).hidden = mine;
		const rows = [
			[ __( 'Backup made', 'siteferry' ), date( info.created ) ],
			[
				__( 'Made with', 'siteferry' ),
				sprintf(
					/* translators: 1: WordPress version, 2: PHP version, 3: MySQL version */
					__( 'WordPress %1$s, PHP %2$s, MySQL %3$s', 'siteferry' ),
					info.wordpress,
					info.php,
					info.mysql
				),
			],
			[
				__( 'Contents', 'siteferry' ),
				sprintf(
					/* translators: 1: number of tables, such as 12 tables, 2: number of files, such as 3400 files, 3: size such as 12 MB */
					__( '%1$s, %2$s, %3$s', 'siteferry' ),
					/* translators: %d: number of database tables */
					sprintf( _n( '%d table', '%d tables', info.tables, 'siteferry' ), info.tables ),
					/* translators: %d: a number */
					sprintf( _n( '%d file', '%d files', info.files, 'siteferry' ), info.files ),
					bytes( info.bytes )
				),
			],
			[ __( 'File', 'siteferry' ), info.backup ],
		];
		if ( ! mine ) {
			rows.splice( 3, 0, [
				__( 'Address changes', 'siteferry' ),
				sprintf(
					/* translators: %d: number of search/replace pairs for the site addresses */
					_n( '%d search/replace pair', '%d search/replace pairs', info.replacements, 'siteferry' ),
					info.replacements
				),
			] );
		}
		if ( info.restores ) {
			rows.unshift( [ __( 'Restores', 'siteferry' ), info.restores ] );
		}
		$( 'siteferry-inspection-rows' ).replaceChildren( ...rows.map( ( [ k, v ] ) => el( 'tr', {}, [ el( 'th', { scope: 'row', text: k } ), el( 'td', { text: v } ) ] ) ) );
		$( 'siteferry-inspection' ).hidden = false;
		$( 'siteferry-inspection-warnings' ).replaceChildren( ...( info.warnings || [] ).map( ( w ) => el( 'li', { text: w } ) ) );
		renderPreview( info.preview );
		if ( info.new_site ) {
			// Adding a new site replaces nothing: no safety backup, and its own words.
			$( 'siteferry-preview' ).hidden = true;
			$( 'siteferry-safety-row' ).hidden = true;
			$( 'siteferry-safety' ).checked = false;
			$( 'siteferry-restore-title' ).textContent = __( 'Add this backup as a new site', 'siteferry' );
			$( 'siteferry-restore-lead' ).textContent = sprintf(
				/* translators: 1: address of the new site, 2: its number in the network */
				__( 'A new site of this network is made at %1$s (site %2$s) from this backup: its content, users, media, and the plugins and themes the network does not have yet. The network\'s other sites, plugins and users stay as they are.', 'siteferry' ),
				info.new_site.url,
				info.new_site.id
			);
			$( 'siteferry-confirm' ).textContent = __( 'Add the new site', 'siteferry' );
			$( 'siteferry-confirm-text' ).textContent = sprintf(
				/* translators: %s: address of the new site */
				__( 'I understand that this adds a new site at %s and adds the backup\'s users to the network.', 'siteferry' ),
				info.new_site.url
			);
		}
		setConfirm( true );
		if ( changed ) {
			recheckSoon(); // A choice this backup cannot take was set back: check again with the new ones.
		}
	}

	/**
	 * What the restore would change, from the check: plugins and themes put back in another
	 * version, coming back or turned on or off, the theme in use, and how much content there is.
	 */
	function renderPreview( preview ) {
		const box = $( 'siteferry-preview' );
		if ( ! preview ) {
			box.hidden = true;
			box.replaceChildren();
			return;
		}
		const tags = {
			older: [ __( 'Older', 'siteferry' ), 'is-warn' ],
			newer: [ __( 'Newer', 'siteferry' ), 'is-info' ],
			back: [ __( 'Comes back', 'siteferry' ), 'is-good' ],
			on: [ __( 'Turned on', 'siteferry' ), 'is-info' ],
			off: [ __( 'Turned off', 'siteferry' ), 'is-warn' ],
		};
		const versions = ( item ) => {
			if ( item.change === 'older' || item.change === 'newer' ) {
				return sprintf(
					/* translators: 1: version now, such as 9.2.1, 2: version after the restore, such as 8.7.0 */
					__( '%1$s → %2$s', 'siteferry' ),
					item.now || '?',
					item.then || '?'
				);
			}
			return item.change === 'back' ? item.then : item.now || '';
		};
		const line = ( item, kind ) => {
			const chips = [ item.change, item.activity ]
				.filter( ( key ) => tags[ key ] )
				.map( ( key ) => el( 'span', { class: 'sf-pv-tag ' + tags[ key ][ 1 ], text: tags[ key ][ 0 ] } ) );
			let note = '';
			if ( item.change === 'stays' && item.activity === 'off' ) {
				note = __( 'not in this backup: it stays installed, but is turned off', 'siteferry' );
			}
			return el( 'li', {}, [
				el( 'span', { class: 'sf-pv-kind', text: kind } ),
				el( 'strong', { text: item.name } ),
				...( versions( item ) ? [ el( 'span', { class: 'sf-pv-ver', text: versions( item ) } ) ] : [] ),
				...( note ? [ el( 'span', { class: 'sf-pv-note', text: note } ) ] : [] ),
				...chips,
			] );
		};

		const parts = [ el( 'h4', { id: 'siteferry-preview-title', text: __( 'What this restore changes', 'siteferry' ) } ) ];
		if ( preview.theme ) {
			parts.push(
				el( 'p', { class: 'sf-pv-theme' }, [
					el( 'span', { class: 'dashicons dashicons-admin-appearance', 'aria-hidden': 'true' } ),
					el( 'span', {
						text: sprintf(
							/* translators: 1: the theme in use before, 2: the theme in use after */
							__( 'Theme in use: %1$s → %2$s', 'siteferry' ),
							preview.theme.now,
							preview.theme.then
						),
					} ),
				] )
			);
		}
		const items = [ ...preview.plugins.map( ( item ) => line( item, __( 'Plugin', 'siteferry' ) ) ), ...preview.themes.map( ( item ) => line( item, __( 'Theme', 'siteferry' ) ) ) ];
		if ( items.length ) {
			parts.push( el( 'ul', { class: 'sf-pv-list' }, items ) );
		}
		const contentChanges = !! preview.content && Object.keys( preview.content ).some( ( key ) => preview.content[ key ].now !== preview.content[ key ].then );
		if ( contentChanges ) {
			const labels = {
				posts: __( 'Posts', 'siteferry' ),
				pages: __( 'Pages', 'siteferry' ),
				media: __( 'Media items', 'siteferry' ),
				users: __( 'Users', 'siteferry' ),
				comments: __( 'Comments', 'siteferry' ),
			};
			const rows = Object.keys( labels )
				.filter( ( key ) => preview.content[ key ] )
				.map( ( key ) => {
					const { now, then } = preview.content[ key ];
					const diff = then - now;
					return el( 'tr', {}, [
						el( 'th', { scope: 'row', text: labels[ key ] } ),
						el( 'td', { text: String( now ) } ),
						el( 'td', { text: String( then ) } ),
						el( 'td', { class: diff < 0 ? 'is-less' : diff > 0 ? 'is-more' : '', text: diff === 0 ? '=' : ( diff > 0 ? '+' : '−' ) + Math.abs( diff ) } ),
					] );
				} );
			parts.push(
				el( 'table', { class: 'sf-pv-content' }, [
					el( 'thead', {}, [
						el( 'tr', {}, [
							el( 'th', { scope: 'col', text: preview.network ? __( 'Main site', 'siteferry' ) : '' } ),
							el( 'th', { scope: 'col', text: __( 'Now', 'siteferry' ) } ),
							el( 'th', { scope: 'col', text: __( 'After', 'siteferry' ) } ),
							el( 'th', { scope: 'col', text: __( 'Change', 'siteferry' ) } ),
						] ),
					] ),
					el( 'tbody', {}, rows ),
				] )
			);
		}
		const notes = [];
		if ( preview.content && ! contentChanges ) {
			notes.push( __( 'The number of posts, pages, media items, users and comments is the same.', 'siteferry' ) );
		}
		const same = samePluginsThemes( preview.plugins_same, preview.themes_same );
		if ( same ) {
			const total = ( preview.plugins_same || 0 ) + ( preview.themes_same || 0 );
			notes.push(
				sprintf(
					items.length
						? /* translators: %s: plugins and themes, such as 12 plugins and 3 themes */
						  _n( 'The other %s stays as it is.', 'The other %s stay as they are.', total, 'siteferry' )
						: /* translators: %s: plugins and themes, such as 12 plugins and 3 themes */
						  _n( '%s stays as it is.', 'All %s stay as they are.', total, 'siteferry' ),
					same
				)
			);
		}
		if ( ! preview.known ) {
			notes.push( __( 'This backup does not record plugin and theme versions (it was made before SiteFerry 0.29.0, or by another plugin), so only which plugins are turned on is compared.', 'siteferry' ) );
		}
		if ( ! items.length && ! preview.theme && ! contentChanges ) {
			notes.unshift( __( 'No plugin or theme changes found.', 'siteferry' ) );
		}
		notes.forEach( ( text ) => parts.push( el( 'p', { class: 'sf-pv-foot', text } ) ) );
		box.replaceChildren( ...parts );
		box.hidden = false;
	}

	async function confirmImport() {
		if ( ! restore || restore.phase !== 'ready' ) {
			return;
		}
		restore.phase = 'running';
		const view = progressView( 'siteferry-import-progress', [ __( 'Backup', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
		const safety = $( 'siteferry-safety' ).checked;
		$( 'siteferry-confirm' ).hidden = true;
		$( 'siteferry-confirm-row' ).hidden = true;
		$( 'siteferry-safety-row' ).hidden = true;
		$( 'siteferry-import-cancel' ).hidden = true;
		$( 'siteferry-restore-advanced' ).hidden = true;
		$( 'siteferry-inspection' ).hidden = true;
		$( 'siteferry-preview' ).hidden = true;
		view.start( safety ? __( 'Making a safety backup of this site first...', 'siteferry' ) : restore.mine ? __( 'Restoring...', 'siteferry' ) : __( 'Moving the site here...', 'siteferry' ) );
		try {
			await api( 'POST', 'jobs/' + importJob.id + '/confirm', { token: importJob.token, json: { safety } } );
			await continueImport( view );
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		}
	}

	/** The parts to restore, from "What to restore": import options and words for them ('' for everything). */
	function restoreWhat() {
		const checked = document.querySelector( 'input[name=siteferry_restore_what]:checked' );
		const what = checked ? checked.value : 'all';
		if ( what === 'database' ) {
			/* translators: what is restored; used inside sentences such as "This restores only the database, as it was then" */
			return { options: { restore_files: false }, label: __( 'the database', 'siteferry' ) };
		}
		if ( what === 'files' ) {
			/* translators: what is restored; used inside sentences such as "This restores only the files, as it was then" */
			return { options: { restore_database: false }, label: __( 'the files', 'siteferry' ) };
		}
		if ( what === 'chosen' && restore && restore.partial ) {
			return restore.partial;
		}
		return { options: {}, label: '' };
	}

	/** Cancel (before anything changed) or Close (afterwards). */
	async function closeRestore() {
		if ( restore && restore.phase === 'running' ) {
			return;
		}
		clearTimeout( recheckTimer );
		const open = restore;
		restore = null;
		$( 'siteferry-restore' ).hidden = true;
		syncTask();
		if ( open && open.job && ( open.phase === 'ready' || open.phase === 'check' || open.phase === 'fetch' ) ) {
			// Only checked, nothing changed: the restore leaves no entry in History.
			await cancelJob( open.job.id, open.job.token, true );
		}
	}

	/**
	 * Cancels a job. `discard`: a restore that was only checked is removed instead of being listed
	 * in History as cancelled (the server decides whether it was only checked).
	 */
	async function cancelJob( id, token, discard ) {
		try {
			await api( 'POST', 'jobs/' + id + '/cancel', discard ? { token, json: { discard: true } } : { token } );
		} catch ( error ) {
			if ( error.status !== 404 ) {
				/* translators: %s: error message */
				notice( sprintf( __( 'Could not cancel: %s', 'siteferry' ), error.message ), 'error' );
			}
			return false;
		}
		store.remove( JOB_KEY );
		return true;
	}

	// ------------------------------------------------------------ space report

	let space = null;
	let spaceLoading = false;

	/** Measures the site (in a few requests for a big one), then shows the estimate. */
	async function loadSpace( fresh ) {
		if ( spaceLoading ) {
			return;
		}
		spaceLoading = true;
		const line = $( 'siteferry-space-line' );
		try {
			for ( let round = 0; round < 200; round++ ) {
				const data = await api( 'GET', 'space', { query: fresh && round === 0 ? { fresh: 1 } : {} } );
				if ( data.complete ) {
					space = data.report;
					break;
				}
				line.textContent = sprintf(
					/* translators: 1: number of files measured so far, 2: size such as 12 MB */
					_n( 'Measuring the site... %1$d file, %2$s so far.', 'Measuring the site... %1$d files, %2$s so far.', data.files, 'siteferry' ),
					data.files,
					bytes( data.bytes )
				);
			}
		} catch ( error ) {
			/* translators: %s: error message */
			line.textContent = sprintf( __( 'The site could not be measured: %s', 'siteferry' ), error.message );
		} finally {
			spaceLoading = false;
		}
		renderSpace();
	}

	/** About how big a backup with the current choices will be (before compression). */
	function estimate( form ) {
		const checked = ( name ) => {
			const input = form.querySelector( 'input[name=' + name + ']' );
			return !! input && input.checked;
		};
		const f = space.files;
		let files = f.bytes;
		if ( checked( 'exclude_media' ) ) {
			files -= f.parts.uploads.bytes;
		}
		files -= checked( 'exclude_plugins' ) ? f.parts.plugins.bytes : checked( 'exclude_inactive_plugins' ) ? f.parts.plugins.inactive : 0;
		files -= checked( 'exclude_themes' ) ? f.parts.themes.bytes : checked( 'exclude_inactive_themes' ) ? f.parts.themes.inactive : 0;
		if ( checked( 'exclude_cache' ) ) {
			files -= f.parts.cache.bytes;
		}
		const db = space.database;
		const left = Array.from( form.querySelectorAll( 'input[name=exclude_tables]:checked' ) ).map( ( input ) => input.value );
		let database = db.bytes - db.tables.filter( ( t ) => left.indexOf( t.name ) !== -1 ).reduce( ( sum, t ) => sum + t.bytes, 0 );
		if ( checked( 'exclude_revisions' ) ) {
			database -= db.revisions.bytes;
		}
		if ( checked( 'exclude_spam_comments' ) ) {
			database -= db.spam.bytes;
		}
		return { files: Math.max( 0, files ), database: Math.max( 0, database ) };
	}

	function renderSpace() {
		const line = $( 'siteferry-space-line' );
		if ( ! space ) {
			return;
		}
		const form = $( 'siteferry-export-form' );
		const e = estimate( form );
		const total = e.files + e.database;
		const whole = space.files.bytes + space.database.bytes;
		const format = form.querySelector( 'input[name=format]:checked' );
		const wpress = !! format && format.value === 'wpress';
		const compress = form.querySelector( 'input[name=compress]' );
		// The archive is written next to the backups; a .wpress file is made from a TAR first.
		const needed = total * ( wpress ? 2 : 1 ) * 1.02;
		const compressed = compress && compress.checked && ! wpress;
		let sentence;
		if ( total < whole ) {
			sentence = compressed
				? /* translators: 1: estimated size of the backup, 2: size of the database, 3: size of the files, 4: size of the whole site; sizes such as 12 MB */
				  __( '%1$s (database %2$s, files %3$s; the whole site is %4$s), less once compressed.', 'siteferry' )
				: /* translators: 1: estimated size of the backup, 2: size of the database, 3: size of the files, 4: size of the whole site; sizes such as 12 MB */
				  __( '%1$s (database %2$s, files %3$s; the whole site is %4$s).', 'siteferry' );
		} else {
			sentence = compressed
				? /* translators: 1: estimated size of the backup, 2: size of the database, 3: size of the files; sizes such as 12 MB */
				  __( '%1$s (database %2$s, files %3$s), less once compressed.', 'siteferry' )
				: /* translators: 1: estimated size of the backup, 2: size of the database, 3: size of the files; sizes such as 12 MB */
				  __( '%1$s (database %2$s, files %3$s).', 'siteferry' );
		}
		const parts = around(
			sprintf( sentence, NODE_MARK, bytes( e.database ), bytes( e.files ), bytes( whole ) ),
			el( 'strong', {
				text: sprintf(
					/* translators: %s: estimated size of the backup, such as 12 MB */
					__( 'This backup: about %s', 'siteferry' ),
					bytes( total )
				),
			} )
		);
		if ( null !== space.free ) {
			parts.push(
				' ' +
					sprintf(
						/* translators: %s: free disk space, such as 12 GB */
						__( '%s free on this server.', 'siteferry' ),
						bytes( space.free )
					)
			);
			if ( space.free < needed ) {
				parts.push( ' ', el( 'strong', { class: 'sf-space-short', text: __( 'That is not enough room for it.', 'siteferry' ) } ) );
			}
		}
		line.replaceChildren( ...parts );
		$( 'siteferry-space-details' ).hidden = false;
		renderSpaceDetails();
		const where = form.querySelector( 'input[name=send_to]:checked' );
		forecastSoon( total, !! compressed, where ? where.value : '' );
	}

	// ------------------------------------------------------------ forecast

	let forecast = null;
	let forecastTimer = null;
	let forecastSeq = 0;

	/** Asks for the forecast a moment after the choices stop changing. */
	function forecastSoon( total, compressed, sendTo ) {
		window.clearTimeout( forecastTimer );
		forecastTimer = window.setTimeout( () => loadForecast( total, compressed, sendTo ), 300 );
	}

	async function loadForecast( total, compressed, sendTo ) {
		if ( ! can( 'backup' ) ) {
			return;
		}
		const seq = ++forecastSeq;
		try {
			const data = await api( 'GET', 'forecast', { query: { bytes: Math.round( total ), compress: compressed ? 1 : 0, send_to: sendTo } } );
			if ( seq !== forecastSeq ) {
				return;
			}
			forecast = Object.assign( data, { sendTo } );
		} catch ( error ) {
			forecast = null; // Only a forecast: nothing else depends on it.
		}
		renderForecast();
		renderNowLine();
	}

	/** A time range in words: "under a minute", "about 4 minutes", "3 to 6 minutes", "1.2 to 2.0 hours". */
	function duration( range, short ) {
		const [ low, high ] = range;
		if ( high < 60 ) {
			return short ? __( '< 1 min', 'siteferry' ) : __( 'under a minute', 'siteferry' );
		}
		if ( high < 3600 ) {
			const a = Math.max( 1, Math.round( low / 60 ) );
			const b = Math.max( a, Math.round( high / 60 ) );
			if ( short ) {
				return a === b
					? /* translators: %d: a number of minutes, shown short */
					  sprintf( __( '~%d min', 'siteferry' ), a )
					: /* translators: 1: fewest minutes, 2: most minutes, shown short */
					  sprintf( __( '%1$d–%2$d min', 'siteferry' ), a, b );
			}
			return a === b
				? /* translators: %d: a number of minutes */
				  sprintf( _n( 'about %d minute', 'about %d minutes', a, 'siteferry' ), a )
				: /* translators: 1: fewest minutes, 2: most minutes */
				  sprintf( __( '%1$d to %2$d minutes', 'siteferry' ), a, b );
		}
		const hours = short
			? /* translators: 1: fewest hours, 2: most hours, such as 1.5, shown short */
			  __( '%1$s–%2$s h', 'siteferry' )
			: /* translators: 1: fewest hours, 2: most hours, such as 1.5 */
			  __( '%1$s to %2$s hours', 'siteferry' );
		return sprintf( hours, ( low / 3600 ).toFixed( 1 ), ( high / 3600 ).toFixed( 1 ) );
	}

	/** The forecast under the size estimate: how long making and sending it will take. */
	function renderForecast() {
		const box = $( 'siteferry-forecast' );
		if ( ! forecast ) {
			box.hidden = true;
			return;
		}
		const sentences = [];
		sentences.push(
			forecast.make
				? sprintf(
						/* translators: %s: how long, such as 3 to 6 minutes */
						__( 'Making it takes %s, going by the last backup of this kind.', 'siteferry' ),
						duration( forecast.make )
				  )
				: __( 'How long making it takes is shown after the first backup of this kind.', 'siteferry' )
		);
		const target = forecast.sendTo ? destination( forecast.sendTo ) : null;
		if ( target ) {
			sentences.push(
				forecast.send
					? sprintf(
							/* translators: 1: name of the storage, such as Dropbox, 2: how long, such as 3 to 6 minutes */
							__( 'Sending it to %1$s: %2$s.', 'siteferry' ),
							target.short,
							duration( forecast.send )
					  )
					: sprintf(
							/* translators: %s: name of the storage, such as Dropbox */
							__( 'How long sending it to %s takes is shown after the first backup sent there.', 'siteferry' ),
							target.short
					  )
			);
		}
		if ( forecast.bytes[ 0 ] !== forecast.bytes[ 1 ] ) {
			sentences.unshift(
				sprintf(
					/* translators: 1: smallest size, 2: largest size, such as 120 MB */
					__( 'Compressed, the file will be about %1$s to %2$s.', 'siteferry' ),
					bytes( forecast.bytes[ 0 ] ),
					bytes( forecast.bytes[ 1 ] )
				)
			);
		}
		box.textContent = sentences.join( ' ' );
		box.hidden = false;
	}

	function renderSpaceDetails() {
		const f = space.files;
		const db = space.database;
		const whole = f.bytes + db.bytes;
		const bar = ( label, value, note ) =>
			el( 'div', { class: 'sf-space-row' }, [
				el( 'span', { class: 'sf-space-label', text: label } ),
				el( 'span', { class: 'sf-space-bar', 'aria-hidden': 'true' }, [ el( 'span', { style: 'width:' + ( whole ? Math.max( 0.5, ( 100 * value ) / whole ) : 0 ).toFixed( 1 ) + '%' } ) ] ),
				el( 'span', { class: 'sf-space-size', text: bytes( value ) + ( note ? ' · ' + note : '' ) } ),
			] );
		const list = ( title, rows ) =>
			rows.length
				? el( 'div', { class: 'sf-space-list' }, [
						el( 'h4', { text: title } ),
						el( 'ol', {}, rows.map( ( [ name, value, note ] ) => el( 'li', {}, [ el( 'span', { class: 'sf-space-name', text: name } ), el( 'span', { class: 'sf-space-size', text: bytes( value ) + ( note ? ' · ' + note : '' ) } ) ] ) ) ),
				  ] )
				: document.createTextNode( '' );
		const p = f.parts;
		/* translators: %d: a number */
		const files = ( n ) => sprintf( _n( '%d file', '%d files', n, 'siteferry' ), n );
		/* translators: %d: a number */
		const rowCount = ( n ) => sprintf( _n( '%d row', '%d rows', n, 'siteferry' ), n );
		/* translators: %d: number of database tables */
		const tableCount = sprintf( _n( '%d table', '%d tables', db.tables.length, 'siteferry' ), db.tables.length );
		/* translators: %s: size of the inactive plugins or themes, such as 12 MB */
		const inactive = ( n ) => ( n ? sprintf( __( '%s inactive', 'siteferry' ), bytes( n ) ) : '' );
		const revisions = db.revisions.count
			? sprintf(
					/* translators: 1: number of post revisions, 2: their size, such as 12 MB */
					_n( '%1$d post revision (%2$s)', '%1$d post revisions (%2$s)', db.revisions.count, 'siteferry' ),
					db.revisions.count,
					bytes( db.revisions.bytes )
			  )
			: __( 'No post revisions', 'siteferry' );
		const spam = db.spam.count
			? sprintf(
					/* translators: 1: number of spam comments, 2: their size, such as 12 MB */
					_n( '%1$d spam comment (%2$s)', '%1$d spam comments (%2$s)', db.spam.count, 'siteferry' ),
					db.spam.count,
					bytes( db.spam.bytes )
			  )
			: __( 'no spam comments', 'siteferry' );
		const body = [
			bar( __( 'Database', 'siteferry' ), db.bytes, tableCount ),
			bar( __( 'Media (uploads)', 'siteferry' ), p.uploads.bytes, files( p.uploads.files ) ),
			bar( __( 'Plugins', 'siteferry' ), p.plugins.bytes, inactive( p.plugins.inactive ) ),
			bar( __( 'Themes', 'siteferry' ), p.themes.bytes, inactive( p.themes.inactive ) ),
			bar( __( 'Cache', 'siteferry' ), p.cache.bytes, __( 'left out by default', 'siteferry' ) ),
			bar( __( 'Everything else', 'siteferry' ), p.other.bytes, files( p.other.files ) ),
			el( 'div', { class: 'sf-space-lists' }, [
				list( __( 'Largest files', 'siteferry' ), f.largest.map( ( x ) => [ x.path, x.bytes ] ) ),
				list( __( 'Media by year', 'siteferry' ), f.years.slice( 0, 10 ).map( ( x ) => [ x.name, x.bytes ] ) ),
				list( __( 'Largest plugins', 'siteferry' ), f.plugins.slice( 0, 10 ).map( ( x ) => [ x.name, x.bytes, x.active ? '' : __( 'inactive', 'siteferry' ) ] ) ),
				list( __( 'Largest tables', 'siteferry' ), db.tables.slice( 0, 10 ).map( ( x ) => [ x.name, x.bytes, rowCount( x.rows ) ] ) ),
				list( __( 'Largest themes', 'siteferry' ), f.themes.slice( 0, 5 ).map( ( x ) => [ x.name, x.bytes, x.active ? '' : __( 'inactive', 'siteferry' ) ] ) ),
				list( __( 'Largest folders in wp-content', 'siteferry' ), f.items.slice( 0, 10 ).map( ( x ) => [ x.name, x.bytes ] ) ),
			] ),
			el( 'p', { class: 'description' }, [
				sprintf(
					/* translators: 1: post revisions, such as 12 post revisions (3 MB) or No post revisions, 2: spam comments, such as 4 spam comments (1 MB) or no spam comments */
					__( '%1$s and %2$s.', 'siteferry' ),
					revisions,
					spam
				) +
					' ' +
					sprintf(
						/* translators: %s: size such as 12 MB */
						__( 'Backups on this server take %s.', 'siteferry' ),
						bytes( space.backups )
					) +
					' ' +
					__( 'Sizes are of the files as they are, before any compression.', 'siteferry' ) +
					' ' +
					sprintf(
						/* translators: %s: when the site was measured, such as today, 7:21 PM */
						__( 'Measured %s.', 'siteferry' ),
						when( space.time, true )
					) +
					' ',
				button( __( 'Measure again', 'siteferry' ), () => loadSpace( true ), 'button-link' ),
			] ),
		];
		$( 'siteferry-space-body' ).replaceChildren( ...body );
	}

	// ------------------------------------------------------------ move to another server

	let receivePoll = null;
	let moveModeChosen = false;

	/** "Move a site straight from server to server": the sending or the receiving side, one at a time. */
	function setMoveMode( mode ) {
		const radio = document.querySelector( 'input[name=siteferry_move_mode][value=' + mode + ']' );
		if ( radio ) {
			radio.checked = true;
		}
		$( 'siteferry-move-send' ).hidden = mode !== 'send';
		$( 'siteferry-move-receive' ).hidden = mode !== 'receive';
	}

	/** Receiving: the key (when just made), and what has arrived. */
	async function loadReceive( made ) {
		if ( ! can( 'settings' ) ) {
			return;
		}
		const box = $( 'siteferry-receive' );
		let data = made;
		if ( ! data ) {
			try {
				data = await api( 'GET', 'receive' );
			} catch ( error ) {
				box.replaceChildren( el( 'p', { class: 'sf-row-error', text: error.message } ) );
				return;
			}
		}
		clearTimeout( receivePoll );
		if ( ! moveModeChosen && data.state !== 'none' && data.state !== 'expired' ) {
			setMoveMode( 'receive' ); // A key or an arriving site: this is the receiving side.
		}
		const make = button( data.state === 'none' || data.state === 'expired' ? __( 'Make a key', 'siteferry' ) : __( 'Make a new key', 'siteferry' ), makeKey, 'button button-primary' );
		const nodes = [];
		if ( data.key ) {
			const field = el( 'textarea', { class: 'sf-move-key', rows: '3', readonly: 'readonly', spellcheck: 'false' } );
			field.value = data.key;
			nodes.push( field, el( 'p', { class: 'sf-actions' }, [
				button( __( 'Copy the key', 'siteferry' ), async () => {
					field.select();
					try {
						await navigator.clipboard.writeText( data.key );
						notice( __( 'The key is copied. Paste it on the old site, under "Restore or move".', 'siteferry' ), 'success' );
					} catch ( e ) {
						document.execCommand( 'copy' );
					}
				}, 'button button-primary' ),
			] ) );
		}
		if ( data.state === 'waiting' ) {
			nodes.push(
				el( 'p', {
					text: sprintf(
						/* translators: %s: date and time the key expires */
						__( 'Waiting for the old site. The key works until %s.', 'siteferry' ),
						date( data.expires )
					),
				} )
			);
		} else if ( data.state === 'receiving' ) {
			nodes.push(
				el( 'p', {
					text: sprintf(
						/* translators: 1: size received so far, 2: size of the whole backup; sizes such as 12 MB */
						__( 'Arriving: %1$s of %2$s.', 'siteferry' ),
						bytes( data.progress.offset ),
						bytes( data.progress.size )
					),
				} )
			);
		} else if ( data.state === 'expired' ) {
			nodes.push( el( 'p', { text: __( 'The last key has expired.', 'siteferry' ) } ) );
		} else if ( data.state === 'received' ) {
			const name = data.received.name;
			nodes.push(
				el( 'p', {
					text: sprintf(
						/* translators: 1: address of the old site, 2: size such as 12 MB */
						__( 'The site from %1$s has arrived (%2$s). Nothing on this site has changed yet.', 'siteferry' ),
						hostOf( data.received.from ),
						bytes( data.received.size )
					),
				} ),
				el( 'p', { class: 'sf-actions' }, [ button( __( 'Move it here', 'siteferry' ), () => {
					const item = items().find( ( entry ) => entry.name === name );
					if ( item ) {
						openRestore( item );
					}
				}, 'button button-primary' ) ] )
			);
			loadBackups();
		}
		if ( data.state === 'waiting' || data.state === 'receiving' ) {
			nodes.push( el( 'p', { class: 'sf-actions' }, [ button( __( 'Cancel the key', 'siteferry' ), async () => loadReceive( await api( 'DELETE', 'receive' ) ), 'button sf-quiet' ) ] ) );
			receivePoll = setTimeout( () => currentTab === 'restore' && loadReceive( data.key ? { ...data, key: data.key } : null ), 5000 );
		} else {
			nodes.push( el( 'p', { class: 'sf-actions' }, [ make ] ) );
		}
		box.replaceChildren( ...nodes );
	}

	async function makeKey() {
		try {
			loadReceive( await api( 'POST', 'receive', { json: {} } ) );
		} catch ( error ) {
			/* translators: %s: error message */
			notice( sprintf( __( 'No key was made: %s', 'siteferry' ), error.message ), 'error' );
		}
	}

	/** Sending: what the key's site says, then the move. */
	async function checkMoveKey() {
		const target = $( 'siteferry-move-target' );
		const key = $( 'siteferry-move-key' ).value.trim();
		target.hidden = false;
		target.replaceChildren( el( 'p', { text: __( 'Asking the other site...', 'siteferry' ) } ) );
		let hello;
		try {
			hello = await api( 'POST', 'move/check', { json: { key } } );
		} catch ( error ) {
			target.replaceChildren( el( 'p', { class: 'sf-row-error', text: error.message } ) );
			return;
		}
		const keep = el( 'input', { type: 'checkbox' } );
		target.replaceChildren(
			el( 'table', { class: 'sf-facts-table' }, [
				el( 'tbody', {}, [
					[
						__( 'Moving to', 'siteferry' ),
						hello.name
							? sprintf(
									/* translators: 1: address of the other site, 2: its title */
									__( '%1$s (%2$s)', 'siteferry' ),
									hello.site,
									hello.name
							  )
							: hello.site,
					],
					[
						__( 'Runs', 'siteferry' ),
						sprintf(
							/* translators: 1: WordPress version, 2: PHP version, 3: SiteFerry version */
							__( 'WordPress %1$s, PHP %2$s, SiteFerry %3$s', 'siteferry' ),
							hello.wordpress,
							hello.php,
							hello.siteferry
						),
					],
					[ __( 'Free there', 'siteferry' ), null === hello.free ? __( 'unknown', 'siteferry' ) : bytes( hello.free ) ],
				].map( ( [ k, v ] ) => el( 'tr', {}, [ el( 'th', { scope: 'row', text: k } ), el( 'td', { text: v } ) ] ) ) ),
			] ),
			el( 'p', {}, [ el( 'label', {}, [ keep, ' ' + __( 'Also keep the backup on this server', 'siteferry' ) ] ) ] ),
			el( 'p', { class: 'sf-actions' }, [ button( __( 'Move this site there', 'siteferry' ), () => startMove( key, keep.checked, hello.site ), 'button button-primary' ) ] )
		);
	}

	async function startMove( key, keepLocal, site ) {
		const view = progressView( 'siteferry-job-progress', [ __( 'This site', 'siteferry' ), hostOf( site ) ] );
		view.start( __( 'Backing up this site for the move...', 'siteferry' ) );
		try {
			const started = await api( 'POST', 'move/send', { json: { key, keep_local: keepLocal } } );
			remember( started.job, started.token );
			$( 'siteferry-move-key' ).value = '';
			$( 'siteferry-move-target' ).hidden = true;
			await finishExport( started.job.id, started.token, view, false );
		} catch ( error ) {
			view.finish( false, __( 'The site was not moved', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		}
	}

	// ------------------------------------------------------------ look inside a backup

	/**
	 * The contents panel: one folder of a backup at a time, single files to download, and ticks for
	 * the parts a partial restore can bring back on their own: the whole database or single tables;
	 * all files, a top-level item of wp-content, or one plugin or theme.
	 */
	let inside = null;

	async function openContents( item, error ) {
		closeMenus();
		closePanels( 'contents' );
		let unlock = '';
		if ( isEncrypted( item ) ) {
			const password = await askPassword(
				sprintf(
					/* translators: %s: name of the backup */
					__( 'Browse files in %s', 'siteferry' ),
					called( item )
				),
				__( 'This backup is protected with a password. Enter it to see what is inside.', 'siteferry' ),
				error
			);
			if ( null === password ) {
				return;
			}
			try {
				unlock = ( await api( 'POST', 'backups/' + encodeURIComponent( item.name ) + '/unlock', { json: { password } } ) ).unlock;
			} catch ( failure ) {
				if ( failure.code === 'siteferry_locked' ) {
					openContents( item, failure.message );
				} else {
					notice( failure.message, 'error' );
				}
				return;
			}
		}
		inside = { item, dir: '', seq: 0, tables: null, prefix: '', hasDatabase: false, picks: new Map(), unlock };
		/* translators: %s: name of the backup */
		$( 'siteferry-contents-title' ).textContent = sprintf( __( 'Inside %s', 'siteferry' ), called( item ) );
		$( 'siteferry-contents-crumbs' ).replaceChildren();
		$( 'siteferry-contents-result' ).hidden = true;
		$( 'siteferry-contents-body' ).replaceChildren( el( 'p', { class: 'sf-contents-wait', text: __( 'Reading the list of files in the backup...', 'siteferry' ) } ) );
		renderPicks();
		openTask( 'siteferry-contents' );
		browse( '' );
	}

	function closeContents() {
		inside = null;
		$( 'siteferry-contents' ).hidden = true;
		syncTask();
	}

	// ------------------------------------------------------------ Compare two backups

	/** Local backups that can be compared: SiteFerry backups on this server without an error. */
	const comparable = () => items().filter( ( item ) => item.local && ! item.error && item.format !== 'wpress' );

	let comparing = null;

	/**
	 * Takes one site out of a network backup: a choice of its sites (in the compare panel), then a
	 * new single-site backup, made in one request.
	 */
	async function extractSite( item ) {
		closeMenus();
		closePanels( 'compare' );
		const body = $( 'siteferry-compare-body' );
		$( 'siteferry-compare-title' ).textContent = __( 'Take one site out of this network backup', 'siteferry' );
		openTask( 'siteferry-compare' );
		body.replaceChildren( el( 'p', { class: 'sf-lead', text: __( 'Reading the backup...', 'siteferry' ) } ) );
		let sites;
		try {
			sites = ( await api( 'POST', 'backups/' + encodeURIComponent( item.name ) + '/extract', { json: {} } ) ).sites || [];
		} catch ( error ) {
			body.replaceChildren( el( 'p', { class: 'sf-lead', text: error.message } ) );
			return;
		}
		const run = async ( site ) => {
			body.replaceChildren( el( 'p', { class: 'sf-lead', text: sprintf( /* translators: %s: a web address */ __( 'Taking %s out of the backup; this reads and writes the whole backup, so it can take a few minutes...', 'siteferry' ), site.url ) } ) );
			try {
				const made = ( await api( 'POST', 'backups/' + encodeURIComponent( item.name ) + '/extract', { json: { site: site.id } } ) ).extracted;
				body.replaceChildren(
					el( 'p', {
						class: 'sf-lead',
						text: sprintf(
							/* translators: 1: a web address, 2: a file name, 3: a size */
							__( 'Done: %1$s is now a backup of its own (%2$s, %3$s). It imports into any single site; the network backup stays as it was.', 'siteferry' ),
							made.url,
							made.name,
							bytes( made.size )
						),
					} )
				);
				await loadBackups();
			} catch ( error ) {
				body.replaceChildren( el( 'p', { class: 'sf-lead', text: error.message } ) );
			}
		};
		body.replaceChildren(
			el( 'p', { class: 'sf-lead', text: __( 'Choose the site. The new backup holds its tables, its users (super admins become its administrators), its media and all plugins and themes, as a single site. The network backup and this site stay as they are.', 'siteferry' ) } ),
			el(
				'ul',
				{ class: 'sf-compare-choose' },
				sites.map( ( site ) => el( 'li', {}, [ button( site.url, () => run( site ), 'button-link' ), el( 'span', { class: 'sf-compare-choose-meta', text: sprintf( /* translators: %d: a site number */ __( 'site %d', 'siteferry' ), site.id ) } ) ] ) )
			)
		);
	}

	/**
	 * Opens the compare panel for a backup: first a choice of the other one (newest first), then
	 * the differences. With two backups given, it compares them straight away.
	 */
	function openCompare( item, other ) {
		closeMenus();
		closePanels( 'compare' );
		comparing = { item, seq: 0 };
		$( 'siteferry-compare-title' ).textContent = sprintf(
			/* translators: %s: name of the backup */
			__( 'Compare %s with…', 'siteferry' ),
			item.title || when( item.time )
		);
		openTask( 'siteferry-compare' );
		if ( other ) {
			runCompare( item, other );
			return;
		}
		const others = comparable().filter( ( b ) => b.name !== item.name );
		const body = $( 'siteferry-compare-body' );
		if ( ! others.length ) {
			body.replaceChildren( el( 'p', { class: 'sf-lead', text: __( 'There is no other backup on this server to compare it with.', 'siteferry' ) } ) );
			return;
		}
		body.replaceChildren(
			el( 'p', { class: 'sf-lead', text: __( 'Choose the other backup. Only what the backups record about themselves is compared, so this is quick.', 'siteferry' ) } ),
			el(
				'ul',
				{ class: 'sf-compare-choose' },
				others.map( ( b ) =>
					el( 'li', {}, [
						button(
							b.title ? b.title + ' · ' + when( b.time ) : when( b.time ),
							() => runCompare( item, b ),
							'button-link'
						),
						el( 'span', { class: 'sf-compare-choose-meta', text: [ b.base ? __( 'Changes only', 'siteferry' ) : '', bytes( b.size ) ].filter( Boolean ).join( ' · ' ) } ),
					] )
				)
			)
		);
		const first = body.querySelector( 'button' );
		if ( first ) {
			first.focus();
		}
	}

	function closeCompare() {
		comparing = null;
		$( 'siteferry-compare' ).hidden = true;
		syncTask();
	}

	/** An unlock token for a password-protected backup ('' when none is needed, null when cancelled). */
	async function unlockFor( item, error ) {
		if ( ! isEncrypted( item ) ) {
			return '';
		}
		const password = await askPassword(
			sprintf(
				/* translators: %s: name of the backup */
				__( 'Open %s', 'siteferry' ),
				called( item )
			),
			__( 'This backup is protected with a password. Enter it to compare it.', 'siteferry' ),
			error
		);
		if ( null === password ) {
			return null;
		}
		try {
			return ( await api( 'POST', 'backups/' + encodeURIComponent( item.name ) + '/unlock', { json: { password } } ) ).unlock;
		} catch ( failure ) {
			return failure.code === 'siteferry_locked' ? unlockFor( item, failure.message ) : Promise.reject( failure );
		}
	}

	async function runCompare( a, b ) {
		if ( ! comparing ) {
			return;
		}
		const seq = ++comparing.seq;
		const body = $( 'siteferry-compare-body' );
		$( 'siteferry-compare-title' ).textContent = __( 'Compare two backups', 'siteferry' );
		body.replaceChildren( el( 'p', { class: 'sf-contents-wait', text: __( 'Reading the two backups...', 'siteferry' ) } ) );
		try {
			const unlockA = await unlockFor( a );
			const unlockB = null === unlockA ? null : await unlockFor( b );
			if ( null === unlockA || null === unlockB ) {
				closeCompare();
				return;
			}
			const query = { a: a.name, b: b.name };
			if ( unlockA ) {
				query.unlock_a = unlockA;
			}
			if ( unlockB ) {
				query.unlock_b = unlockB;
			}
			const diff = await api( 'GET', 'backups/compare', { query } );
			if ( comparing && seq === comparing.seq ) {
				renderCompare( diff );
			}
		} catch ( error ) {
			if ( comparing && seq === comparing.seq ) {
				body.replaceChildren( el( 'p', { class: 'sf-warn-text', text: error.message } ) );
			}
		}
	}

	/** The differences, from the older backup to the newer, grouped. */
	function renderCompare( diff ) {
		const byName = new Map( items().map( ( item ) => [ item.name, item ] ) );
		const label = ( side ) => {
			const item = byName.get( side.name );
			const at = side.created ? when( Math.round( Date.parse( side.created ) / 1000 ) ) : side.name;
			return item && item.title ? item.title + ' · ' + at : at;
		};
		const kind = ( side ) => {
			const words = [ side.kind === 'changes' ? __( 'Changes only', 'siteferry' ) : __( 'Full backup', 'siteferry' ) ];
			if ( side.tags.indexOf( 'before-update' ) !== -1 ) {
				words.push( __( 'before an update', 'siteferry' ) );
			} else if ( side.tags.indexOf( 'scheduled' ) !== -1 ) {
				words.push( __( 'scheduled', 'siteferry' ) );
			}
			if ( side.encrypted ) {
				words.push( __( 'password-protected', 'siteferry' ) );
			}
			return words.join( ', ' );
		};
		const head = el( 'div', { class: 'sf-compare-head' }, [
			el( 'div', { class: 'sf-compare-side' }, [ el( 'span', { class: 'sf-compare-which', text: __( 'Older', 'siteferry' ) } ), el( 'strong', { text: label( diff.older ) } ), el( 'span', { text: kind( diff.older ) } ) ] ),
			el( 'span', { class: 'sf-compare-arrow', 'aria-hidden': 'true', text: '→' } ),
			el( 'div', { class: 'sf-compare-side' }, [ el( 'span', { class: 'sf-compare-which', text: __( 'Newer', 'siteferry' ) } ), el( 'strong', { text: label( diff.newer ) } ), el( 'span', { text: kind( diff.newer ) } ) ] ),
		] );

		const section = ( title, children, empty ) =>
			el( 'section', { class: 'sf-compare-part' }, [ el( 'h4', { text: title } ), ...( children.length ? children : [ el( 'p', { class: 'sf-pv-foot', text: empty } ) ] ) ] );
		const pair = ( older, newer ) => el( 'span', { class: 'sf-pv-ver', text: ( older === null || older === '' ? '–' : older ) + ' → ' + ( newer === null || newer === '' ? '–' : newer ) } );
		const tags = {
			added: [ __( 'Added', 'siteferry' ), 'is-good' ],
			removed: [ __( 'Removed', 'siteferry' ), 'is-warn' ],
			up: [ __( 'Updated', 'siteferry' ), 'is-info' ],
			down: [ __( 'Older version', 'siteferry' ), 'is-warn' ],
			on: [ __( 'Turned on', 'siteferry' ), 'is-info' ],
			off: [ __( 'Turned off', 'siteferry' ), 'is-warn' ],
		};
		const line = ( item, kindLabel ) =>
			el( 'li', {}, [
				el( 'span', { class: 'sf-pv-kind', text: kindLabel } ),
				el( 'strong', { text: item.name } ),
				...( item.older || item.newer ? [ pair( item.older, item.newer ) ] : [] ),
				...[ item.change, item.activity ].filter( ( key ) => tags[ key ] ).map( ( key ) => el( 'span', { class: 'sf-pv-tag ' + tags[ key ][ 1 ], text: tags[ key ][ 0 ] } ) ),
			] );
		const table = ( rows ) =>
			el( 'table', { class: 'sf-pv-content' }, [
				el( 'thead', {}, [ el( 'tr', {}, [ el( 'th', { scope: 'col', text: '' } ), el( 'th', { scope: 'col', text: __( 'Older', 'siteferry' ) } ), el( 'th', { scope: 'col', text: __( 'Newer', 'siteferry' ) } ), el( 'th', { scope: 'col', text: __( 'Change', 'siteferry' ) } ) ] ) ] ),
				el(
					'tbody',
					{},
					rows.map( ( [ name, older, newer, shown ] ) => {
						const delta = newer - older;
						return el( 'tr', {}, [
							el( 'th', { scope: 'row', text: name } ),
							el( 'td', { text: shown ? shown[ 0 ] : String( older ) } ),
							el( 'td', { text: shown ? shown[ 1 ] : String( newer ) } ),
							el( 'td', { class: delta < 0 ? 'is-less' : delta > 0 ? 'is-more' : '', text: delta === 0 ? '=' : ( delta > 0 ? '+' : '−' ) + ( shown ? bytes( Math.abs( delta ) ) : Math.abs( delta ) ) } ),
						] );
					} )
				),
			] );

		const parts = [ head ];

		// How and where it was made.
		const names = { siteferry: 'SiteFerry', wordpress: 'WordPress', php: 'PHP', mysql: 'MySQL' };
		const made = diff.versions.map( ( v ) => el( 'p', { class: 'sf-compare-line' }, [ el( 'strong', { text: names[ v.what ] || v.what } ), pair( v.older, v.newer ) ] ) );
		if ( diff.address ) {
			made.push( el( 'p', { class: 'sf-compare-line' }, [ el( 'strong', { text: __( 'Site address', 'siteferry' ) } ), pair( diff.address.older, diff.address.newer ) ] ) );
		}
		parts.push( section( __( 'Made with', 'siteferry' ), made, __( 'Same versions of WordPress, PHP, MySQL and SiteFerry, and the same site address.', 'siteferry' ) ) );

		// Plugins and themes.
		const changed = [ ...diff.plugins.map( ( item ) => line( item, __( 'Plugin', 'siteferry' ) ) ), ...diff.themes.map( ( item ) => line( item, __( 'Theme', 'siteferry' ) ) ) ];
		const pluginParts = [];
		if ( diff.theme ) {
			pluginParts.push(
				el( 'p', { class: 'sf-pv-theme' }, [
					el( 'span', { class: 'dashicons dashicons-admin-appearance', 'aria-hidden': 'true' } ),
					el( 'span', {
						text: sprintf(
							/* translators: 1: the theme in use before, 2: the theme in use after */
							__( 'Theme in use: %1$s → %2$s', 'siteferry' ),
							diff.theme.older,
							diff.theme.newer
						),
					} ),
				] )
			);
		}
		if ( changed.length ) {
			pluginParts.push( el( 'ul', { class: 'sf-pv-list' }, changed ) );
		}
		if ( diff.plugins_known && pluginParts.length && ( diff.plugins_same || diff.themes_same ) ) {
			pluginParts.push(
				el( 'p', {
					class: 'sf-pv-foot',
					text: sprintf(
						/* translators: %s: plugins and themes, such as 12 plugins and 3 themes */
						_n( 'Nothing else differs: %s is the same.', 'Nothing else differs: %s are the same.', ( diff.plugins_same || 0 ) + ( diff.themes_same || 0 ), 'siteferry' ),
						samePluginsThemes( diff.plugins_same, diff.themes_same )
					),
				} )
			);
		}
		if ( ! diff.plugins_known ) {
			pluginParts.push( el( 'p', { class: 'sf-pv-foot', text: __( 'At least one of these backups does not record plugin and theme versions (made before SiteFerry 0.29.0), so only which plugins are turned on is compared.', 'siteferry' ) } ) );
		}
		parts.push( section( __( 'Plugins and themes', 'siteferry' ), pluginParts, __( 'Nothing differs: the same plugins and themes, in the same versions, turned on the same way.', 'siteferry' ) ) );

		// Content.
		const labels = { posts: __( 'Posts', 'siteferry' ), pages: __( 'Pages', 'siteferry' ), media: __( 'Media items', 'siteferry' ), users: __( 'Users', 'siteferry' ), comments: __( 'Comments', 'siteferry' ) };
		if ( diff.content ) {
			const rows = Object.keys( labels )
				.filter( ( key ) => diff.content[ key ] && diff.content[ key ].older !== diff.content[ key ].newer )
				.map( ( key ) => [ labels[ key ], diff.content[ key ].older, diff.content[ key ].newer ] );
			parts.push( section( __( 'Content', 'siteferry' ), rows.length ? [ table( rows ) ] : [], __( 'The same number of posts, pages, media items, users and comments.', 'siteferry' ) ) );
		} else {
			parts.push( section( __( 'Content', 'siteferry' ), [], __( 'Not recorded by at least one of these backups (made before SiteFerry 0.29.0).', 'siteferry' ) ) );
		}

		// Database.
		const db = [];
		if ( diff.tables.added.length ) {
			db.push( el( 'p', { class: 'sf-compare-line' }, [ el( 'span', { class: 'sf-pv-tag is-good', text: __( 'Added', 'siteferry' ) } ), el( 'span', { text: diff.tables.added.join( ', ' ) } ) ] ) );
		}
		if ( diff.tables.removed.length ) {
			db.push( el( 'p', { class: 'sf-compare-line' }, [ el( 'span', { class: 'sf-pv-tag is-warn', text: __( 'Removed', 'siteferry' ) } ), el( 'span', { text: diff.tables.removed.join( ', ' ) } ) ] ) );
		}
		const rowsChanged = diff.tables.changed.slice( 0, 10 ).map( ( t ) => [ t.name, t.older, t.newer ] );
		rowsChanged.push( [ __( 'Database size', 'siteferry' ), diff.tables.size.older, diff.tables.size.newer, [ bytes( diff.tables.size.older ), bytes( diff.tables.size.newer ) ] ] );
		db.push( table( rowsChanged ) );
		db.push(
			el( 'p', {
				class: 'sf-pv-foot',
				text:
					( diff.tables.changed.length > 10
						? sprintf(
								/* translators: %d: a number of tables */
								_n( '%d more table has a different number of rows.', '%d more tables have a different number of rows.', diff.tables.changed.length - 10, 'siteferry' ),
								diff.tables.changed.length - 10
						  ) + ' '
						: '' ) +
					sprintf(
						/* translators: %d: a number of tables */
						_n( '%d table has the same number of rows.', '%d tables have the same number of rows.', diff.tables.same, 'siteferry' ),
						diff.tables.same
					),
			} )
		);
		parts.push( section( __( 'Database', 'siteferry' ), db, '' ) );

		// Files.
		const files = [ table( [ [ __( 'Files', 'siteferry' ), diff.files.older.files, diff.files.newer.files ], [ __( 'Size', 'siteferry' ), diff.files.older.bytes, diff.files.newer.bytes, [ bytes( diff.files.older.bytes ), bytes( diff.files.newer.bytes ) ] ] ] ) ];
		[ diff.older, diff.newer ].forEach( ( side, i ) => {
			const f = i ? diff.files.newer : diff.files.older;
			if ( side.kind === 'changes' ) {
				files.push(
					el( 'p', {
						class: 'sf-pv-foot',
						text: sprintf(
							/* translators: %s: Older or Newer */
							__( '%s is a changes-only backup: it holds only the files that changed since its full backup; the rest comes from that one when it is restored.', 'siteferry' ),
							i ? __( 'Newer', 'siteferry' ) : __( 'Older', 'siteferry' )
						),
					} )
				);
			}
			if ( f.left_out && f.left_out.length ) {
				files.push(
					el( 'p', {
						class: 'sf-pv-foot',
						text: sprintf(
							/* translators: 1: Older or Newer, 2: what was left out, such as media, plugins */
							__( '%1$s leaves out: %2$s.', 'siteferry' ),
							i ? __( 'Newer', 'siteferry' ) : __( 'Older', 'siteferry' ),
							f.left_out.join( ', ' )
						),
					} )
				);
			}
		} );
		parts.push( section( __( 'Files', 'siteferry' ), files, '' ) );

		$( 'siteferry-compare-body' ).replaceChildren( ...parts );
	}

	// ------------------------------------------------------------ Timeline

	const TIMELINE_KEY = 'siteferry_timeline';
	let timelineJobs = null;
	let timelinePick = [];

	function timelineOn() {
		try {
			return window.localStorage.getItem( TIMELINE_KEY ) === '1';
		} catch ( e ) {
			return false;
		}
	}

	function setTimeline( on ) {
		try {
			window.localStorage.setItem( TIMELINE_KEY, on ? '1' : '0' );
		} catch ( e ) {}
		renderTimeline();
	}

	/** What kind of backup a marker shows, for its colour and words. */
	function markerKind( item ) {
		const tags = ( item.tags || [] ).map( ( tag ) => String( tag ).toLowerCase() );
		if ( item.base ) {
			return [ 'changes', __( 'Changes only', 'siteferry' ) ];
		}
		if ( tags.indexOf( 'before-update' ) !== -1 ) {
			return [ 'update', __( 'Before an update', 'siteferry' ) ];
		}
		if ( tags.some( ( tag ) => [ 'before-plugin-delete', 'before-theme-delete', 'before-theme-switch' ].indexOf( tag ) !== -1 ) ) {
			return [ 'update', __( 'Before a risky change', 'siteferry' ) ];
		}
		if ( tags.indexOf( 'scheduled' ) !== -1 ) {
			return [ 'scheduled', __( 'Scheduled', 'siteferry' ) ];
		}
		return [ 'full', __( 'Made by you', 'siteferry' ) ];
	}

	/**
	 * A strip with one marker per backup by time (and restores as small diamonds), day or week
	 * labels, keyboard focus (arrows move, Enter shows the backup in the list, Shift+Enter or
	 * Shift+click picks two to compare).
	 */
	async function renderTimeline() {
		const box = $( 'siteferry-timeline' );
		const toggle = $( 'siteferry-timeline-toggle' );
		const all = items().filter( ( item ) => item.time );
		toggle.hidden = all.length < 2;
		const on = timelineOn() && ! toggle.hidden;
		box.hidden = ! on;
		toggle.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		toggle.lastChild.textContent = ' ' + ( on ? __( 'Hide timeline', 'siteferry' ) : __( 'Timeline', 'siteferry' ) );
		if ( ! on ) {
			return;
		}
		if ( null === timelineJobs ) {
			timelineJobs = [];
			try {
				timelineJobs = await api( 'GET', 'jobs' );
			} catch ( e ) {}
		}
		const restores = ( timelineJobs || [] ).filter( ( job ) => job.type === 'import' && job.status === 'done' && job.created );
		const times = all.map( ( item ) => item.time ).concat( restores.map( ( job ) => job.created ) );
		const first = Math.min( ...times );
		const last = Math.max( ...times );
		const span = Math.max( last - first, 3600 );
		const day = 86400;
		const step = span <= 14 * day ? day : span <= 120 * day ? 7 * day : 30 * day;
		// Positions in pixels: by time across the box (at least 60 px per label step), then nudged so
		// markers made close together stay apart; the strip scrolls inside its own box when wider.
		const room = Math.max( 240, ( $( 'siteferry-timeline-scroll' ).clientWidth || 600 ) - 24 );
		const width = Math.min( 6000, Math.max( room, Math.ceil( span / step ) * 60 ) );
		const at = ( t ) => 10 + ( ( width - 20 ) * ( t - first ) ) / span;
		const placed = new Map();
		let lastX = -Infinity;
		all.slice()
			.sort( ( a, b ) => a.time - b.time )
			.forEach( ( item ) => {
				lastX = Math.max( at( item.time ), lastX + 16 );
				placed.set( item.name, lastX );
			} );
		const track = el( 'div', { class: 'sf-tl-track', style: 'width:' + Math.ceil( Math.max( width, lastX + 10 ) ) + 'px' } );

		// Labels at day (or week, or month) starts.
		const start = new Date( first * 1000 );
		start.setHours( 0, 0, 0, 0 );
		let lastTick = -Infinity;
		for ( let t = start.getTime() / 1000; t <= last; t += step ) {
			// The first label (the day of the first backup) sits at the start of the strip; a label
			// too close to the one before it is left out.
			const x = Math.max( 10, at( t ) );
			if ( x - lastTick >= 46 ) {
				lastTick = x;
				const d = new Date( t * 1000 );
				track.appendChild(
					el( 'span', {
						class: 'sf-tl-tick',
						style: 'left:' + x + 'px',
						text: d.toLocaleDateString( undefined, step >= 30 * day ? { month: 'short', year: 'numeric' } : { month: 'short', day: 'numeric' } ),
					} )
				);
			}
		}
		const sorted = all.slice().sort( ( a, b ) => a.time - b.time );
		const markers = sorted.map( ( item, index ) => {
			const [ kind, kindLabel ] = markerKind( item );
			const where = [ item.local ? __( 'this server', 'siteferry' ) : '', ...item.places.map( ( id ) => ( destination( id ) || { short: id } ).short ) ].filter( Boolean ).join( ', ' );
			const text = [ item.title || when( item.time ), kindLabel, bytes( item.size ), where ].filter( Boolean ).join( ' · ' );
			const marker = el( 'button', {
				type: 'button',
				class: 'sf-tl-marker is-' + kind + ( item.local ? '' : ' is-remote' ) + ( timelinePick.indexOf( item.name ) !== -1 ? ' is-picked' : '' ),
				style: 'left:' + placed.get( item.name ) + 'px',
				title: text,
				'aria-label': text,
				tabindex: index === sorted.length - 1 ? '0' : '-1',
				'data-name': item.name,
			} );
			marker.addEventListener( 'click', ( event ) => ( event.shiftKey ? pickMarker( item ) : showRow( item ) ) );
			marker.addEventListener( 'keydown', ( event ) => {
				const move = { ArrowRight: 1, ArrowLeft: -1, Home: -Infinity, End: Infinity }[ event.key ];
				if ( move !== undefined ) {
					event.preventDefault();
					const next = Math.max( 0, Math.min( markers.length - 1, index + ( Number.isFinite( move ) ? move : move > 0 ? markers.length : -markers.length ) ) );
					markers.forEach( ( m ) => m.setAttribute( 'tabindex', '-1' ) );
					markers[ next ].setAttribute( 'tabindex', '0' );
					markers[ next ].focus();
				} else if ( event.key === 'Enter' && event.shiftKey ) {
					event.preventDefault();
					pickMarker( item );
				}
			} );
			return marker;
		} );
		markers.forEach( ( m ) => track.appendChild( m ) );
		restores.forEach( ( job ) => {
			const text = sprintf(
				/* translators: 1: when, such as today, 7:21 PM, 2: name of a backup */
				__( 'Restored %1$s from %2$s', 'siteferry' ),
				when( job.created ),
				job.backup || '?'
			);
			track.appendChild( el( 'span', { class: 'sf-tl-event', style: 'left:' + at( job.created ) + 'px', title: text, role: 'img', 'aria-label': text } ) );
		} );
		$( 'siteferry-timeline-scroll' ).replaceChildren( track );
		$( 'siteferry-timeline-scroll' ).scrollLeft = 99999; // Newest in view.
		const legend = [
			[ 'full', __( 'Made by you', 'siteferry' ) ],
			[ 'scheduled', __( 'Scheduled', 'siteferry' ) ],
			[ 'update', __( 'Before an update or risky change', 'siteferry' ) ],
			[ 'changes', __( 'Changes only', 'siteferry' ) ],
		].map( ( [ kind, text ] ) => el( 'span', { class: 'sf-tl-key' }, [ el( 'span', { class: 'sf-tl-dot is-' + kind, 'aria-hidden': 'true' } ), el( 'span', { text } ) ] ) );
		legend.push( el( 'span', { class: 'sf-tl-key' }, [ el( 'span', { class: 'sf-tl-dot is-remote', 'aria-hidden': 'true' } ), el( 'span', { text: __( 'Only on a storage', 'siteferry' ) } ) ] ) );
		if ( restores.length ) {
			legend.push( el( 'span', { class: 'sf-tl-key' }, [ el( 'span', { class: 'sf-tl-diamond', 'aria-hidden': 'true' } ), el( 'span', { text: __( 'Restore', 'siteferry' ) } ) ] ) );
		}
		legend.push( el( 'span', { class: 'sf-tl-hint', text: __( 'Shift+click two backups to compare them.', 'siteferry' ) } ) );
		$( 'siteferry-timeline-legend' ).replaceChildren( ...legend );
	}

	/** Picks a marker for comparing; the second pick opens Compare. */
	function pickMarker( item ) {
		if ( ! item.local || item.error || item.format === 'wpress' ) {
			notice( __( 'Only SiteFerry backups on this server can be compared.', 'siteferry' ), 'error' );
			return;
		}
		timelinePick = timelinePick.filter( ( name ) => name !== item.name ).concat( item.name ).slice( -2 );
		if ( timelinePick.length === 2 ) {
			const [ a, b ] = timelinePick.map( ( name ) => items().find( ( i ) => i.name === name ) );
			timelinePick = [];
			renderTimeline();
			if ( a && b ) {
				openCompare( a, b );
			}
			return;
		}
		renderTimeline();
	}

	/** Shows a backup's row in the list (clearing a filter that hides it) and focuses it. */
	function showRow( item ) {
		const li = rowOf( item.name );
		if ( ! li ) {
			return;
		}
		li.scrollIntoView( { block: 'center', behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
		li.classList.add( 'is-flash' );
		setTimeout( () => li.classList.remove( 'is-flash' ), 1600 );
		const target = li.querySelector( 'button' );
		if ( target ) {
			target.focus( { preventScroll: true } );
		}
	}

	/** Shows one folder; the first call may need several requests while the backup is read. */
	async function browse( dir ) {
		if ( ! inside ) {
			return;
		}
		const seq = ++inside.seq;
		inside.posts = null;
		const body = $( 'siteferry-contents-body' );
		let data;
		for ( ;; ) {
			try {
				data = await api( 'GET', 'backups/' + encodeURIComponent( inside.item.name ) + '/contents', { query: inside.unlock ? { dir, unlock: inside.unlock } : { dir } } );
			} catch ( error ) {
				if ( inside && seq === inside.seq ) {
					body.replaceChildren(
						el( 'p', {
							class: 'sf-row-error',
							text: sprintf(
								/* translators: %s: error message */
								__( 'The backup cannot be read: %s', 'siteferry' ),
								error.message
							),
						} )
					);
				}
				return;
			}
			if ( ! inside || seq !== inside.seq ) {
				return;
			}
			if ( data.complete ) {
				break;
			}
			const share = data.size ? Math.min( 99, Math.floor( ( 100 * data.read ) / data.size ) ) : 0;
			body.replaceChildren(
				el( 'p', {
					class: 'sf-contents-wait',
					text: sprintf(
						/* translators: 1: percentage read, 2: number of entries found so far */
						_n( 'Reading the list of files in the backup... %1$d%% (%2$d entry so far)', 'Reading the list of files in the backup... %1$d%% (%2$d entries so far)', data.count, 'siteferry' ),
						share,
						data.count
					),
				} )
			);
		}
		inside.dir = data.dir;
		if ( data.dir === '' ) {
			inside.tables = data.tables;
			inside.prefix = data.prefix || '';
			inside.hasDatabase = data.tables !== null || data.entries.some( ( entry ) => entry.path === 'database.sql' );
		}
		renderCrumbs( data.dir );
		renderFolder( data );
		if ( data.dir === '' && data.base ) {
			body.prepend(
				el( 'p', {
					class: 'description sf-contents-changes',
					text: sprintf(
						/* translators: %s: file name of the full backup */
						__( 'Changes only: this lists the files added or changed since the full backup %s. Restoring a file that did not change takes it from that full backup.', 'siteferry' ),
						data.base
					),
				} )
			);
		}
	}

	function renderCrumbs( dir ) {
		const parts = dir ? dir.split( '/' ) : [];
		const crumb = ( text, target, current ) =>
			current ? el( 'span', { class: 'sf-crumb is-current', 'aria-current': 'location', text } ) : el( 'button', { type: 'button', class: 'sf-crumb', text, onclick: () => browse( target ) } );
		const nodes = [ crumb( __( 'Backup', 'siteferry' ), '', ! parts.length ) ];
		parts.forEach( ( part, i ) => {
			nodes.push( el( 'span', { class: 'sf-crumb-sep', 'aria-hidden': 'true', text: '/' } ), crumb( part, parts.slice( 0, i + 1 ).join( '/' ), i === parts.length - 1 ) );
		} );
		$( 'siteferry-contents-crumbs' ).replaceChildren( ...nodes );
	}

	function renderFolder( data ) {
		const nodes = [];
		if ( data.dir === '' && inside.hasDatabase ) {
			nodes.push( databaseBlock() );
		}
		// SiteFerry's own files at the top of the backup are not site content: one line, not rows.
		const own = data.dir === '' ? data.entries.filter( ( entry ) => entry.type === 'file' && OWN_FILES[ entry.path ] ) : [];
		const entries = data.entries.filter( ( entry ) => own.indexOf( entry ) === -1 );
		if ( entries.length ) {
			nodes.push( el( 'table', { class: 'sf-tree' }, [ el( 'tbody', {}, entries.map( entryRow ) ) ] ) );
		} else {
			nodes.push( el( 'p', { class: 'description', text: __( 'This folder is empty.', 'siteferry' ) } ) );
		}
		if ( own.length ) {
			const links = [];
			own.forEach( ( entry, i ) => {
				if ( i ) {
					links.push( ', ' );
				}
				links.push(
					el( 'a', {
						href: fileUrl( inside.item.name, entry.path ),
						text: OWN_FILES[ entry.path ],
						title: entry.path + ', ' + bytes( entry.size ),
					} )
				);
			} );
			nodes.push( el( 'p', { class: 'description sf-contents-own' }, [ __( 'Also in the backup, for downloading:', 'siteferry' ) + ' ', ...links ] ) );
		}
		$( 'siteferry-contents-body' ).replaceChildren( ...nodes );
	}

	function databaseBlock() {
		const tables = inside.tables;
		const rows = tables ? tables.reduce( ( n, t ) => n + t.rows, 0 ) : 0;
		const block = el( 'div', { class: 'sf-contents-db' }, [
			el( 'label', { class: 'sf-contents-db-all' }, [
				/* translators: a part of a backup; used inside sentences such as "Restore the whole database" */
				cfg.network ? document.createTextNode( '' ) : pickBox( 'db', __( 'the whole database', 'siteferry' ) ),
				el( 'span', { class: 'dashicons dashicons-database', 'aria-hidden': 'true' } ),
				el( 'strong', { text: __( 'Database', 'siteferry' ) } ),
				el( 'span', {
					class: 'sf-tree-what',
					text: tables
						? sprintf(
								/* translators: 1: number of tables, such as 12 tables, 2: number of rows, such as 3400 rows */
								_x( '%1$s, %2$s', 'tables and rows', 'siteferry' ),
								/* translators: %d: number of database tables */
								sprintf( _n( '%d table', '%d tables', tables.length, 'siteferry' ), tables.length ),
								/* translators: %d: a number */
								sprintf( _n( '%d row', '%d rows', rows, 'siteferry' ), rows )
						  )
						: __( 'its tables are listed when the backup is checked for restoring', 'siteferry' ),
				} ),
			] ),
		] );
		// One post or page on its own: from SiteFerry backups of this site.
		const item = inside.item;
		if ( item.format === 'wpress' ) {
			block.appendChild( el( 'p', { class: 'description', text: __( 'Single posts can be restored from SiteFerry backups, not from .wpress files.', 'siteferry' ) } ) );
		} else if ( ! ours( item ) ) {
			block.appendChild( el( 'p', { class: 'description', text: __( 'Single posts can only be restored from backups of this site.', 'siteferry' ) } ) );
		} else {
			block.appendChild(
				el( 'p', { class: 'sf-contents-posts' }, [
					el( 'button', { type: 'button', class: 'button', onclick: () => openPosts( '' ) }, [ el( 'span', { class: 'dashicons dashicons-admin-post', 'aria-hidden': 'true' } ), ' ' + __( 'Posts and pages', 'siteferry' ) ] ),
					el( 'span', { class: 'description', text: ' ' + __( 'Put back one post or page on its own.', 'siteferry' ) } ),
				] )
			);
		}
		if ( tables && tables.length ) {
			block.appendChild(
				el( 'details', { class: 'sf-more' }, [
					el( 'summary', { text: __( 'Single tables', 'siteferry' ) } ),
					el(
						'div',
						{ class: 'sf-tables' },
						tables.map( ( t ) =>
							el( 'label', {}, [
								/* translators: %s: name of a database table; used inside sentences such as "Restore table wp_posts" */
								cfg.network ? document.createTextNode( '' ) : pickBox( 't:' + t.name, sprintf( __( 'table %s', 'siteferry' ), t.name ) ),
								' ' + t.name + ' ',
								/* translators: %d: a number */
								el( 'span', { class: 'sf-table-size', text: sprintf( _n( '%d row', '%d rows', t.rows, 'siteferry' ), t.rows ) } ),
							] )
						)
					),
				] )
			);
		}
		return block;
	}

	function fileUrl( name, path ) {
		const query = { path, _wpnonce: cfg.nonce };
		if ( inside && inside.unlock ) {
			query.unlock = inside.unlock; // Stands for the key for 15 minutes; not the password.
		}
		return url( 'backups/' + encodeURIComponent( name ) + '/file', query );
	}

	function entryRow( entry ) {
		const dir = entry.type === 'dir';
		const key = pickKey( entry.path );
		const name = dir
			? el( 'button', { type: 'button', class: 'sf-tree-open', text: entry.name, onclick: () => browse( entry.path ) } )
			: el( 'span', { class: 'sf-tree-file', text: entry.name } );
		const action =
			entry.type === 'file'
				? el( 'span', { class: 'sf-tree-actions' }, [
						el( 'a', {
							class: 'sf-tree-download',
							href: fileUrl( inside.item.name, entry.path ),
							text: __( 'Download', 'siteferry' ),
							/* translators: %s: name of a file in the backup */
							'aria-label': sprintf( __( 'Download %s', 'siteferry' ), entry.name ),
						} ),
						...( restorableFile( entry.path )
							? [
									el( 'button', {
										type: 'button',
										class: 'button-link sf-tree-restore',
										text: __( 'Restore', 'siteferry' ),
										/* translators: %s: name of a file in the backup */
										'aria-label': sprintf( __( 'Restore %s on the site', 'siteferry' ), entry.name ),
										onclick: () => restoreFile( entry ),
									} ),
							  ]
							: [] ),
				  ] )
				: document.createTextNode( '' );
		let what;
		if ( dir ) {
			/* translators: %d: a number */
			what = sprintf( _n( '%d file', '%d files', entry.files, 'siteferry' ), entry.files );
		} else {
			/* translators: a symbolic link in a list of files */
			what = entry.type === 'link' ? __( 'link', 'siteferry' ) : date( entry.mtime );
		}
		return el( 'tr', { class: dir ? 'is-dir' : 'is-file' }, [
			/* translators: a part of a backup; used inside sentences such as "Restore all files" */
			el( 'td', { class: 'sf-tree-pick' }, [ key ? pickBox( key, key === 'files' ? __( 'all files', 'siteferry' ) : entry.path ) : document.createTextNode( '' ) ] ),
			el( 'td', { class: 'sf-tree-name' }, [ el( 'span', { class: 'dashicons ' + ( dir ? 'dashicons-category' : 'dashicons-media-default' ), 'aria-hidden': 'true' } ), name ] ),
			el( 'td', { class: 'sf-tree-what', text: what } ),
			el( 'td', { class: 'sf-tree-size', text: bytes( entry.size ) } ),
			el( 'td', { class: 'sf-tree-action' }, [ action ] ),
		] );
	}

	/** Whether a file of the backup can be put back on its own (the server checks again). */
	function restorableFile( path ) {
		if ( path.indexOf( 'wp-content/' ) !== 0 ) {
			return false;
		}
		const parts = path.slice( 'wp-content/'.length ).split( '/' );
		if ( parts.length < 2 ) {
			return DROP_INS.indexOf( parts[ 0 ] ) === -1;
		}
		return ! ( ( parts[ 0 ] === 'plugins' && parts[ 1 ] === 'siteferry' ) || parts[ 0 ].indexOf( 'siteferry-' ) === 0 || parts[ 0 ] === 'upgrade' || parts[ 0 ] === 'upgrade-temp-backup' );
	}

	/** The line above the list after putting something back, with an Undo button. */
	function insideResult( ok, text, token ) {
		const box = $( 'siteferry-contents-result' );
		box.className = 'sf-result' + ( ok === true ? ' is-done' : ok === false ? ' is-failed' : '' );
		const nodes = [ el( 'p', { text } ) ];
		if ( token ) {
			const undo = el( 'button', {
				type: 'button',
				class: 'button button-small',
				text: __( 'Undo', 'siteferry' ),
				onclick: async () => {
					undo.disabled = true;
					try {
						const done = await api( 'POST', 'undo/' + token );
						insideResult(
							true,
							done.type === 'file'
								? /* translators: %s: path of a file */
								  sprintf( __( 'Undone: %s is as it was before.', 'siteferry' ), done.path )
								: /* translators: %s: title of a post */
								  sprintf( __( 'Undone: “%s” is as it was before.', 'siteferry' ), done.title || __( '(no title)', 'siteferry' ) )
						);
						if ( done.type === 'post' && inside && inside.posts ) {
							openPosts( inside.posts.search );
						}
					} catch ( error ) {
						undo.disabled = false;
						insideResult( false, error.message );
					}
				},
			} );
			nodes.push( el( 'p', {}, [ undo ] ) );
		}
		box.replaceChildren( ...nodes );
		box.hidden = false;
	}

	async function restoreFile( entry ) {
		// eslint-disable-next-line no-alert
		const sure = window.confirm(
			sprintf(
				/* translators: %s: path of a file, such as wp-content/themes/x/style.css */
				__( 'Put %s from this backup back on the site? The file there now is kept, so you can undo this.', 'siteferry' ),
				entry.path
			)
		);
		if ( ! sure || ! inside ) {
			return;
		}
		insideResult( null, __( 'Restoring the file...', 'siteferry' ) );
		try {
			const result = await api( 'POST', 'backups/' + encodeURIComponent( inside.item.name ) + '/restore-file', { json: inside.unlock ? { path: entry.path, unlock: inside.unlock } : { path: entry.path } } );
			insideResult(
				true,
				( result.replaced
					? /* translators: %s: path of a file */
					  sprintf( __( 'Restored %s; the file that was there is kept for undoing.', 'siteferry' ), result.path )
					: /* translators: %s: path of a file */
					  sprintf( __( 'Restored %s; there was no such file on the site.', 'siteferry' ), result.path ) ) +
					( result.checked ? ' ' + __( 'It matches the backup’s checksum.', 'siteferry' ) : '' ),
				result.undo
			);
		} catch ( error ) {
			insideResult( false, error.message );
		}
	}

	/** Posts and pages in the backup's database, to put one back on its own. */
	async function openPosts( search ) {
		if ( ! inside ) {
			return;
		}
		const seq = ++inside.seq;
		inside.posts = { search: search || '' };
		const back = el( 'button', { type: 'button', class: 'sf-crumb', text: __( 'Backup', 'siteferry' ), onclick: () => browse( '' ) } );
		$( 'siteferry-contents-crumbs' ).replaceChildren( back, el( 'span', { class: 'sf-crumb-sep', 'aria-hidden': 'true', text: '/' } ), el( 'span', { class: 'sf-crumb is-current', 'aria-current': 'location', text: __( 'Posts and pages', 'siteferry' ) } ) );
		const field = el( 'input', { type: 'search', class: 'regular-text', value: inside.posts.search, placeholder: __( 'Search titles', 'siteferry' ), 'aria-label': __( 'Search titles', 'siteferry' ) } );
		const form = el( 'form', { class: 'sf-posts-search' }, [ field, el( 'button', { type: 'submit', class: 'button', text: __( 'Search', 'siteferry' ) } ) ] );
		form.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			openPosts( field.value.trim() );
		} );
		const body = $( 'siteferry-contents-body' );
		body.replaceChildren( form, el( 'p', { class: 'sf-contents-wait', text: __( 'Reading the posts in the backup’s database...', 'siteferry' ) } ) );
		let data;
		try {
			data = await api( 'GET', 'backups/' + encodeURIComponent( inside.item.name ) + '/posts', { query: Object.assign( { search: inside.posts.search }, inside.unlock ? { unlock: inside.unlock } : {} ) } );
		} catch ( error ) {
			if ( inside && seq === inside.seq ) {
				body.replaceChildren( form, el( 'p', { class: 'sf-row-error', text: error.message } ) );
			}
			return;
		}
		if ( ! inside || seq !== inside.seq ) {
			return;
		}
		const states = {
			missing: [ __( 'Not on the site', 'siteferry' ), 'is-warn' ],
			changed: [ __( 'Changed since', 'siteferry' ), 'is-info' ],
			same: [ __( 'Same', 'siteferry' ), 'is-good' ],
		};
		const rows = data.posts.map( ( post ) =>
			el( 'tr', {}, [
				el( 'td', { class: 'sf-tree-name' }, [ el( 'strong', { text: post.title || __( '(no title)', 'siteferry' ) } ), el( 'span', { class: 'sf-posts-type', text: post.type + ( post.status === 'publish' ? '' : ', ' + post.status ) } ) ] ),
				el( 'td', { class: 'sf-tree-what', text: post.date } ),
				el( 'td', {}, [ el( 'span', { class: 'sf-pv-tag ' + states[ post.now ][ 1 ], text: states[ post.now ][ 0 ] } ) ] ),
				el( 'td', { class: 'sf-tree-action' }, [
					post.now === 'same'
						? document.createTextNode( '' )
						: el( 'button', {
								type: 'button',
								class: 'button-link sf-tree-restore',
								text: __( 'Restore', 'siteferry' ),
								/* translators: %s: title of a post */
								'aria-label': sprintf( __( 'Restore “%s”', 'siteferry' ), post.title ),
								onclick: () => restorePost( post ),
						  } ),
				] ),
			] )
		);
		const nodes = [ form ];
		if ( rows.length ) {
			nodes.push( el( 'table', { class: 'sf-tree sf-posts' }, [ el( 'tbody', {}, rows ) ] ) );
		} else {
			nodes.push( el( 'p', { class: 'description', text: inside.posts.search ? __( 'No post or page in the backup has that in its title.', 'siteferry' ) : __( 'The backup has no posts or pages.', 'siteferry' ) } ) );
		}
		if ( data.more ) {
			nodes.push(
				el( 'p', {
					class: 'description',
					text: sprintf(
						/* translators: 1: number shown, 2: number in the backup */
						__( 'Showing the newest %1$s of %2$s. Search to find others.', 'siteferry' ),
						data.posts.length,
						data.total
					),
				} )
			);
		}
		nodes.push( el( 'p', { class: 'description', text: __( 'Restoring one puts back its text, custom fields and categories or tags as they were in the backup; the rest of the site stays as it is.', 'siteferry' ) } ) );
		body.replaceChildren( ...nodes );
	}

	async function restorePost( post ) {
		const title = post.title || __( '(no title)', 'siteferry' );
		// eslint-disable-next-line no-alert
		const sure = window.confirm(
			post.now === 'missing'
				? sprintf(
						/* translators: %s: title of a post */
						__( 'Put “%s” back on the site, as it was in this backup? You can undo this.', 'siteferry' ),
						title
				  )
				: sprintf(
						/* translators: %s: title of a post */
						__( 'Replace “%s” on the site with how it was in this backup? Its text, custom fields and categories or tags are replaced; what is there now is kept, so you can undo this.', 'siteferry' ),
						title
				  )
		);
		if ( ! sure || ! inside ) {
			return;
		}
		insideResult( null, __( 'Restoring...', 'siteferry' ) );
		try {
			const result = await api( 'POST', 'backups/' + encodeURIComponent( inside.item.name ) + '/posts/' + post.id + '/restore', { json: inside.unlock ? { unlock: inside.unlock } : {} } );
			let text = sprintf(
				/* translators: 1: title of a post, 2: number of custom fields, such as 3 custom fields, 3: number of categories and tags, such as 2 categories or tags */
				__( 'Restored “%1$s” with %2$s and %3$s.', 'siteferry' ),
				result.title || title,
				/* translators: %d: a number */
				sprintf( _n( '%d custom field', '%d custom fields', result.meta, 'siteferry' ), result.meta ),
				/* translators: %d: a number */
				sprintf( _n( '%d category or tag', '%d categories or tags', result.terms, 'siteferry' ), result.terms )
			);
			if ( result.skipped_terms ) {
				text +=
					' ' +
					sprintf(
						/* translators: %d: a number */
						_n( '%d category or tag no longer exists on the site and was left out.', '%d categories or tags no longer exist on the site and were left out.', result.skipped_terms, 'siteferry' ),
						result.skipped_terms
					);
			}
			insideResult( true, text, result.undo );
			openPosts( inside.posts ? inside.posts.search : '' );
		} catch ( error ) {
			insideResult( false, error.message );
		}
	}

	/** The pick a path in the backup stands for on its own ('files' or 'p:<path in wp-content>'), or ''. */
	function pickKey( path ) {
		if ( cfg.network ) {
			return ''; // A network is restored whole.
		}
		if ( path === 'wp-content' ) {
			return 'files';
		}
		if ( path.indexOf( 'wp-content/' ) !== 0 ) {
			return '';
		}
		const rel = path.slice( 'wp-content/'.length );
		const parts = rel.split( '/' );
		if ( rel === 'plugins/siteferry' || parts[ 0 ].indexOf( 'siteferry-' ) === 0 ) {
			return ''; // SiteFerry itself and its storage folder are never replaced.
		}
		return parts.length === 1 || ( parts.length === 2 && ( parts[ 0 ] === 'plugins' || parts[ 0 ] === 'themes' ) ) ? 'p:' + rel : '';
	}

	/** The wider pick that already includes this one (the whole database, all files, a whole folder), or ''. */
	function coveredBy( key ) {
		const picks = inside.picks;
		if ( key.indexOf( 't:' ) === 0 ) {
			return picks.has( 'db' ) ? 'db' : '';
		}
		if ( key.indexOf( 'p:' ) === 0 ) {
			if ( picks.has( 'files' ) ) {
				return 'files';
			}
			const top = 'p:' + key.slice( 2 ).split( '/' )[ 0 ];
			return top !== key && picks.has( top ) ? top : '';
		}
		return '';
	}

	function pickBox( key, label ) {
		/* translators: %s: a part of the backup, such as the whole database, table wp_posts or wp-content/plugins/akismet */
		const box = el( 'input', { type: 'checkbox', 'data-key': key, 'aria-label': sprintf( __( 'Restore %s', 'siteferry' ), label ) } );
		box.addEventListener( 'change', () => setPick( key, box.checked, label ) );
		syncBox( box );
		return box;
	}

	function syncBox( box ) {
		const wider = coveredBy( box.dataset.key );
		box.checked = wider !== '' || inside.picks.has( box.dataset.key );
		box.disabled = wider !== '';
		box.title = wider
			? sprintf(
					/* translators: %s: a wider part of the backup that is ticked, such as the whole database or all files */
					__( 'Included in %s', 'siteferry' ),
					inside.picks.get( wider )
			  )
			: '';
	}

	function setPick( key, on, label ) {
		const picks = inside.picks;
		if ( on ) {
			picks.set( key, label );
			// A wider pick replaces the narrower ones it includes.
			[ ...picks.keys() ].forEach( ( other ) => {
				const narrower =
					( key === 'db' && other.indexOf( 't:' ) === 0 ) || ( key === 'files' && other.indexOf( 'p:' ) === 0 ) || ( key.indexOf( 'p:' ) === 0 && other.indexOf( key + '/' ) === 0 );
				if ( narrower ) {
					picks.delete( other );
				}
			} );
		} else {
			picks.delete( key );
		}
		document.querySelectorAll( '#siteferry-contents-body input[data-key]' ).forEach( syncBox );
		renderPicks();
	}

	function clearPicks() {
		if ( inside ) {
			inside.picks.clear();
			document.querySelectorAll( '#siteferry-contents-body input[data-key]' ).forEach( syncBox );
			renderPicks();
		}
	}

	/** "the whole database, wp-content/plugins/akismet and 2 more". */
	function describePicks( picks ) {
		const names = [ ...picks.values() ];
		const shown = names.slice( 0, 6 );
		const more = names.length - shown.length;
		if ( more > 0 ) {
			return sprintf(
				/* translators: 1: a comma-separated list of names, 2: how many more are not listed */
				_n( '%1$s and %2$d more', '%1$s and %2$d more', more, 'siteferry' ),
				shown.join( ', ' ),
				more
			);
		}
		return shown.join( ', ' );
	}

	function renderPicks() {
		const count = inside ? inside.picks.size : 0;
		$( 'siteferry-contents-foot' ).hidden = ! count;
		$( 'siteferry-contents-picked' ).textContent = count
			? sprintf(
					/* translators: %s: list of the ticked parts of the backup, such as the whole database, wp-content/plugins/akismet */
					__( 'To restore: %s.', 'siteferry' ),
					describePicks( inside.picks )
			  )
			: '';
	}

	/** The import options for the picks. */
	function partialOptions( picks ) {
		const keys = [ ...picks.keys() ];
		const tables = keys.filter( ( k ) => k.indexOf( 't:' ) === 0 ).map( ( k ) => k.slice( 2 ) );
		const paths = keys.filter( ( k ) => k.indexOf( 'p:' ) === 0 ).map( ( k ) => k.slice( 2 ) );
		return {
			restore_database: picks.has( 'db' ) || tables.length > 0,
			restore_tables: picks.has( 'db' ) ? [] : tables,
			restore_files: picks.has( 'files' ) || paths.length > 0,
			restore_paths: picks.has( 'files' ) ? [] : paths,
		};
	}

	function restorePicked() {
		if ( ! inside || ! inside.picks.size ) {
			return;
		}
		const item = inside.item;
		const options = partialOptions( inside.picks );
		const partial = {
			options,
			label: describePicks( inside.picks ),
			// A new site address is stored in the options table, so it can only be set along with it.
			optionsTable: inside.picks.has( 'db' ) || ( '' !== inside.prefix && options.restore_tables.indexOf( inside.prefix + 'options' ) !== -1 ),
		};
		closeContents();
		openRestore( item, partial );
	}

	// ------------------------------------------------------------ schedule

	async function loadSchedule( given ) {
		try {
			schedule = given || ( await api( 'GET', 'schedule' ) );
		} catch ( error ) {
			$( 'siteferry-schedule-line' ).hidden = true;
			return;
		}
		fillScheduleForm();
		renderScheduleLine();
		if ( schedule.running ) {
			watchScheduled( schedule.running );
		}
	}

	// The automatic backups' password: advice, first-time default, reminder (from the schedule).
	const passwordState = { advise: false, newSetup: false, touched: false, autoTicked: false };

	function renderPasswordState() {
		const p = ( schedule && schedule.password ) || {};
		passwordState.advise = !! p.advise;
		passwordState.newSetup = !! p.new_setup;
		const reminder = $( 'siteferry-password-reminder' );
		if ( reminder ) {
			reminder.hidden = ! p.remind || ! can( 'settings' );
		}
	}

	/** Checks the typed password against the stored one (the answer is only yes or no). */
	async function testPassword() {
		const form = $( 'siteferry-schedule-form' );
		const input = $( 'siteferry-password-test' );
		const result = form.querySelector( '[data-role=password-test-result]' );
		const go = form.querySelector( '[data-role=password-test-go]' );
		if ( ! input.value ) {
			input.focus();
			return;
		}
		go.disabled = true;
		try {
			const answer = await api( 'POST', 'schedule/password-test', { json: { password: input.value } } );
			result.textContent = answer.ok ? __( 'Correct: that is the password of your automatic backups.', 'siteferry' ) : __( 'That is not the password. Look for where you wrote it down, or set a new one above (backups made before keep the old one).', 'siteferry' );
			result.classList.toggle( 'is-good', !! answer.ok );
			result.classList.toggle( 'is-bad', ! answer.ok );
			if ( answer.ok ) {
				$( 'siteferry-password-reminder' ).hidden = true;
			}
		} catch ( error ) {
			result.textContent = error.message;
			result.classList.remove( 'is-good' );
			result.classList.add( 'is-bad' );
		} finally {
			input.value = '';
			go.disabled = false;
		}
	}

	/** The Slack or Discord channel: which one is saved, never its address. */
	function renderAlerts() {
		const input = $( 'siteferry-alert-url' );
		const names = { slack: 'Slack', discord: 'Discord' };
		input.value = '';
		/* translators: %s: Slack or Discord */
		input.placeholder = schedule.alerts ? sprintf( __( '%s channel saved', 'siteferry' ), names[ schedule.alerts ] ) : 'https://hooks.slack.com/services/...';
		$( 'siteferry-alert-test' ).textContent = schedule.alerts ? __( 'Send a test', 'siteferry' ) : __( 'Save and send a test', 'siteferry' );
		$( 'siteferry-alert-remove' ).hidden = ! schedule.alerts;
	}

	async function changeAlerts( method ) {
		const go = $( 'siteferry-alert-test' );
		const result = $( 'siteferry-alert-result' );
		const say = ( text, state ) => {
			result.textContent = text;
			result.className = state;
		};
		go.disabled = true;
		say( '', '' );
		try {
			const answer = await api( method, 'schedule/alerts', method === 'POST' ? { json: { url: $( 'siteferry-alert-url' ).value } } : {} );
			schedule.alerts = answer.alerts;
			renderAlerts();
			say( method === 'POST' ? __( 'Sent. Check the channel.', 'siteferry' ) : __( 'Removed.', 'siteferry' ), 'is-good' );
		} catch ( error ) {
			say( error.message, 'is-bad' );
		} finally {
			go.disabled = false;
		}
	}

	/** Puts the saved schedule into the form. */
	function fillScheduleForm() {
		const form = $( 'siteferry-schedule-form' );
		const s = schedule.settings;
		renderPasswordState();
		renderAlerts();
		Array.from( form.elements ).forEach( ( input ) => {
			if ( ! input.name || ! ( input.name in s ) ) {
				return;
			}
			if ( input.type === 'checkbox' ) {
				input.checked = !! s[ input.name ];
			} else if ( input.type === 'radio' ) {
				input.checked = input.value === String( s[ input.name ] );
			} else {
				input.value = String( s[ input.name ] );
			}
		} );
		form.elements.email.placeholder = schedule.admin_email
			? sprintf(
					/* translators: %s: the site's admin email address */
					__( '%s (the site\'s admin email)', 'siteferry' ),
					schedule.admin_email
			  )
			: '';
		if ( form.elements.password ) {
			form.elements.password.value = '';
			form.elements.password.placeholder = schedule.has_password ? __( 'Saved; leave empty to keep it', 'siteferry' ) : '';
		}
		// WordPress names a plain offset "+05:00"; show it as UTC+05:00 (and "+00:00" as UTC).
		const zone = /^[+-]\d{2}:\d{2}$/.test( schedule.timezone ) ? 'UTC' + ( schedule.timezone === '+00:00' ? '' : schedule.timezone ) : schedule.timezone;
		$( 'siteferry-schedule-zone' ).textContent = sprintf(
			/* translators: %s: the site's time zone, such as Europe/Berlin or UTC+05:00 */
			__( 'In the site\'s time zone (%s, set under Settings, General). WordPress starts scheduled tasks when the site gets a visit, so on a quiet site a backup can start a little late.', 'siteferry' ),
			zone
		);
		$( 'siteferry-schedule-cron-off' ).hidden = ! schedule.cron_disabled;
		renderScheduleWhere( true );
		syncScheduleForm();
		renderScheduleStatus();
		savedSchedule = JSON.stringify( collectSchedule() );
		syncSaveBar();
		if ( currentTab === 'schedule' ) {
			loadKeepPreview();
		}
	}

	let savedSchedule = ''; // The form as it was filled in, to tell whether something changed.

	/** The bar at the end of the Automatic page: whether there is something to save. */
	function syncSaveBar() {
		const dirty = !! schedule && JSON.stringify( collectSchedule() ) !== savedSchedule;
		$( 'siteferry-savebar' ).classList.toggle( 'is-dirty', dirty );
		$( 'siteferry-savebar-text' ).textContent = dirty ? __( 'You have changes that are not saved yet.', 'siteferry' ) : __( 'All changes are saved.', 'siteferry' );
		$( 'siteferry-schedule-revert' ).hidden = ! dirty;
		$( 'siteferry-savebar' ).querySelector( 'button[type=submit]' ).disabled = ! dirty;
	}

	let keepTimer = null;
	let keepSeq = 0;

	/** The keep preview, a moment after the keep values stop changing. */
	function keepPreviewSoon() {
		window.clearTimeout( keepTimer );
		keepTimer = window.setTimeout( loadKeepPreview, 400 );
	}

	/**
	 * What keeping would do after the next scheduled backup, for the values in the form (saved or
	 * not): each scheduled backup with "kept" and why, or "deleted".
	 */
	async function loadKeepPreview() {
		if ( ! can( 'settings' ) ) {
			return;
		}
		const form = $( 'siteferry-schedule-form' );
		const box = $( 'siteferry-keep-preview' );
		const mode = form.querySelector( 'input[name=retain_mode]:checked' );
		const query = { retain_mode: mode ? mode.value : 'newest' };
		[ 'retain', 'frequency', 'keep_hourly', 'keep_daily', 'keep_weekly', 'keep_monthly' ].forEach( ( key ) => {
			query[ key ] = form.elements[ key ].value;
		} );
		const seq = ++keepSeq;
		let data;
		try {
			data = await api( 'GET', 'schedule/retention', { query } );
		} catch ( error ) {
			if ( seq === keepSeq ) {
				box.replaceChildren( el( 'p', { class: 'sf-keep-error', text: error.message } ) );
				box.hidden = false;
			}
			return;
		}
		if ( seq !== keepSeq ) {
			return;
		}
		const reasons = {
			newest: __( 'newest', 'siteferry' ),
			hour: __( 'newest of its hour', 'siteferry' ),
			day: __( 'newest of its day', 'siteferry' ),
			week: __( 'newest of its week', 'siteferry' ),
			month: __( 'newest of its month', 'siteferry' ),
			base: __( 'changes-only backups need it', 'siteferry' ),
		};
		const old = data.items.filter( ( item ) => ! item.next );
		if ( ! old.length ) {
			box.replaceChildren( el( 'p', { text: __( 'No scheduled backups yet, so nothing would be deleted.', 'siteferry' ) } ) );
			box.hidden = false;
			return;
		}
		const shown = data.items.slice( 0, 40 );
		box.replaceChildren(
			el( 'p', {
				class: 'sf-keep-head',
				text: data.deleted
					? sprintf(
							/* translators: 1: when the next scheduled backup runs, 2: number of backups that would be deleted */
							_n( 'After the next scheduled backup (%1$s), %2$d scheduled backup would be deleted:', 'After the next scheduled backup (%1$s), %2$d scheduled backups would be deleted:', data.deleted, 'siteferry' ),
							upcoming( data.next ),
							data.deleted
					  )
					: sprintf(
							/* translators: %s: when the next scheduled backup runs */
							__( 'After the next scheduled backup (%s), all are kept:', 'siteferry' ),
							upcoming( data.next )
					  ),
			} ),
			el(
				'ul',
				{ class: 'sf-keep-list' },
				shown.map( ( item ) =>
					el( 'li', { class: item.keep ? 'is-kept' : 'is-gone' }, [
						el( 'span', { class: 'sf-keep-when', text: item.next ? __( 'Next backup', 'siteferry' ) : when( item.time, true ) } ),
						el( 'span', {
							class: 'sf-keep-what',
							text: item.keep ? __( 'Kept', 'siteferry' ) + ( item.reasons.length ? ' · ' + item.reasons.map( ( r ) => reasons[ r ] || r ).join( ', ' ) : '' ) : __( 'Deleted', 'siteferry' ),
						} ),
					] )
				)
			),
			...( data.items.length > shown.length ? [ el( 'p', { class: 'description', text: sprintf( /* translators: %d: a number of backups */ __( 'and %d older ones.', 'siteferry' ), data.items.length - shown.length ) } ) ] : [] )
		);
		box.hidden = false;
	}

	/** The storages a schedule sends to, in order (send_to, then send_also). */
	function scheduleTargets( s ) {
		return [ s.send_to, ...( Array.isArray( s.send_also ) ? s.send_also : [] ) ].filter( ( id, i, all ) => id && all.indexOf( id ) === i );
	}

	/** "Where it goes": this server and any of the storages that are ready, ticked. */
	function renderScheduleWhere( fromSaved ) {
		const box = $( 'siteferry-schedule-where' );
		const here = box.querySelector( 'input[name=keep_local]' );
		const wanted = fromSaved ? scheduleTargets( schedule.settings ) : Array.from( box.querySelectorAll( 'input[name=send_to]:checked' ) ).map( ( input ) => input.value );
		const keepHere = fromSaved ? !! schedule.settings.keep_local || ! wanted.length : here.checked;
		const ready = destinations.filter( ( d ) => d.ready );
		box.replaceChildren(
			here.closest( '.sf-choice' ),
			...ready.map( ( d ) =>
				el( 'label', { class: 'sf-choice' }, [
					el( 'input', { type: 'checkbox', name: 'send_to', value: d.id } ),
					el( 'span', { class: 'sf-choice-name', text: d.label } ),
					el( 'span', { class: 'sf-choice-note', text: d.description } ),
				] )
			)
		);
		box.querySelectorAll( 'input[name=send_to]' ).forEach( ( input ) => {
			input.checked = wanted.indexOf( input.value ) !== -1;
		} );
		here.checked = keepHere;
		$( 'siteferry-schedule-no-storage' ).hidden = ready.length > 0;
		syncScheduleForm();
	}

	/** The kind of a place for the 3-2-1 rule: this server, cloud storage or an FTP server. */
	function placeKind( place ) {
		if ( place === 'local' ) {
			return 'server';
		}
		return place === 'ftp' ? 'ftp' : 'cloud';
	}

	/** The 3-2-1 meter for a backup in these places (the same rules as Schedule\Copies::meter). */
	function copiesMeter( places ) {
		const unique = places.filter( ( place, i ) => place && places.indexOf( place ) === i );
		const kinds = unique.map( placeKind ).filter( ( kind, i, all ) => all.indexOf( kind ) === i );
		const offsite = unique.filter( ( place ) => place !== 'local' ).length;
		const meter = { copies: unique.length, kinds: kinds.length, offsite, three: unique.length >= 3, two: kinds.length >= 2, one: offsite >= 1, missing: [] };
		if ( ! meter.one ) {
			meter.missing.push( 'offsite' );
		}
		if ( ! meter.two ) {
			meter.missing.push( 'kind' );
		}
		if ( ! meter.three ) {
			meter.missing.push( 'copies' );
		}
		meter.ok = ! meter.missing.length;
		return meter;
	}

	/** What a meter counts, in words: "2 copies", "1 kind of storage", "1 away from this server". */
	function meterCounts( meter ) {
		return [
			sprintf( /* translators: %d: number of copies */ _n( '%d copy', '%d copies', meter.copies, 'siteferry' ), meter.copies ),
			sprintf( /* translators: %d: number of kinds of storage */ _n( '%d kind of storage', '%d kinds of storage', meter.kinds, 'siteferry' ), meter.kinds ),
			sprintf( /* translators: %d: number of copies away from this server */ _n( '%d away from this server', '%d away from this server', meter.offsite, 'siteferry' ), meter.offsite ),
		];
	}

	/** Three ticks (3 copies, 2 kinds, 1 away), one plain line, and what would complete it. */
	function meterView( meter, heading ) {
		const now = meterCounts( meter );
		const ticks = [
			[ meter.three, now[ 0 ], __( '3 copies', 'siteferry' ) ],
			[ meter.two, now[ 1 ], __( '2 kinds of storage', 'siteferry' ) ],
			[ meter.one, now[ 2 ], __( '1 away from this server', 'siteferry' ) ],
		];
		const hints = {
			offsite: __( 'Add a storage away from this server, such as Google Drive, Dropbox, S3, WebDAV or an FTP server.', 'siteferry' ),
			kind: __( 'Add a different kind of place: this server, a cloud storage or an FTP server.', 'siteferry' ),
			copies: __( 'Add one more place, so there are three copies.', 'siteferry' ),
		};
		return el( 'div', { class: 'sf-meter-box' + ( meter.ok ? ' is-good' : '' ) }, [
			el( 'p', { class: 'sf-meter-head', text: heading } ),
			el(
				'ul',
				{ class: 'sf-meter-ticks' },
				ticks.map( ( [ ok, now, goal ] ) =>
					el( 'li', { class: ok ? 'is-ok' : 'is-missing' }, [ el( 'span', { class: 'sf-meter-mark', 'aria-hidden': 'true', text: ok ? '✓' : '○' } ), el( 'strong', { text: goal } ), el( 'span', { class: 'sf-meter-now', text: now } ) ] )
				)
			),
			el( 'p', {
				class: 'sf-meter-note',
				text: meter.ok
					? __( 'Well protected: if one copy is lost, two others are left, and one of them is away from this server (the 3-2-1 rule).', 'siteferry' )
					: meter.missing.map( ( key ) => hints[ key ] )[ 0 ],
			} ),
		] );
	}

	/** The protection meter in Automatic backups: for the ticked places, and the newest scheduled backup. */
	function renderScheduleMeter() {
		const box = $( 'siteferry-schedule-meter' );
		const form = $( 'siteferry-schedule-form' );
		const places = [ ...( form.elements.keep_local.checked ? [ 'local' ] : [] ), ...Array.from( form.querySelectorAll( 'input[name=send_to]:checked' ) ).map( ( input ) => input.value ) ];
		const parts = [ meterView( copiesMeter( places ), __( 'How safe this is', 'siteferry' ) ) ];
		const newest = schedule && schedule.copies ? schedule.copies.newest : null;
		if ( newest ) {
			parts.push(
				el( 'p', {
					class: 'description',
					text: newest.ok
						? __( 'The newest scheduled backup is well protected.', 'siteferry' )
						: sprintf(
								/* translators: %s: such as 1 copy, 1 kind of storage and 0 away from this server */
								__( 'The newest scheduled backup: %s.', 'siteferry' ),
								listOf( meterCounts( newest ) )
						  ),
				} )
			);
		}
		box.replaceChildren( ...parts );
		box.hidden = false;
	}

	/** Shows the fields that apply: the day for weekly or monthly, keeping a copy, compression. */
	function syncScheduleForm() {
		const form = $( 'siteferry-schedule-form' );
		const frequency = form.elements.frequency.value;
		form.querySelectorAll( '[data-when]' ).forEach( ( field ) => {
			field.hidden = field.dataset.when === '!hourly' ? frequency === 'hourly' : field.dataset.when !== frequency;
		} );
		$( 'siteferry-schedule-time-label' ).textContent = frequency === 'hourly' ? __( 'Counted from', 'siteferry' ) : __( 'At', 'siteferry' );
		// At least one place: with no storage ticked, the backups stay on this server.
		const anyStorage = !! form.querySelector( 'input[name=send_to]:checked' );
		if ( ! anyStorage ) {
			form.elements.keep_local.checked = true;
		}
		form.elements.keep_local.disabled = ! anyStorage;
		renderScheduleMeter();
		const format = form.querySelector( 'input[name=format]:checked' );
		const compress = form.querySelector( '[data-role=compress]' );
		const encrypt = form.querySelector( '[data-role=encrypt]' );
		if ( encrypt ) {
			encrypt.hidden = !! format && format.value === 'wpress';
			// A schedule set up for the first time: sending to a storage ticks the password too.
			if ( anyStorage && passwordState.newSetup && ! passwordState.touched && ! passwordState.autoTicked && ! encrypt.hidden ) {
				form.elements.encrypt.checked = true;
				passwordState.autoTicked = true;
			}
			form.querySelector( '[data-role=encrypt-password]' ).hidden = encrypt.hidden || ! form.elements.encrypt.checked;
			form.querySelector( '[data-role=encrypt-advice]' ).hidden = encrypt.hidden || ! anyStorage || form.elements.encrypt.checked || ! passwordState.advise;
			form.querySelector( '[data-role=password-test]' ).hidden = encrypt.hidden || ! form.elements.encrypt.checked || ! ( schedule && schedule.has_password );
		}
		if ( compress ) {
			compress.hidden = !! format && format.value === 'wpress';
		}
		form.classList.toggle( 'is-off', ! form.elements.enabled.checked );
		// The folded list of parts says in one line what it holds.
		const picked = {};
		form.querySelectorAll( '.sf-schedule-what input[type=checkbox]' ).forEach( ( input ) => {
			picked[ input.name ] = input.checked;
		} );
		const left = leftOutWords( picked, 0 );
		$( 'siteferry-schedule-what-summary' ).textContent = left.length
			? sprintf(
					/* translators: %s: list of parts left out, such as media and plugins */
					__( 'The site without %s', 'siteferry' ),
					listOf( left )
			  )
			: __( 'The whole site', 'siteferry' );
	}

	/** The form's values, as POST /schedule takes them. */
	function collectSchedule() {
		const form = $( 'siteferry-schedule-form' );
		const data = {};
		data.send_to = []; // The ticked storages, in order.
		Array.from( form.elements ).forEach( ( input ) => {
			if ( ! input.name ) {
				return;
			}
			if ( input.name === 'send_to' ) {
				if ( input.checked ) {
					data.send_to.push( input.value );
				}
			} else if ( input.type === 'checkbox' ) {
				data[ input.name ] = input.checked;
			} else if ( input.type === 'radio' ) {
				if ( input.checked ) {
					data[ input.name ] = input.value;
				}
			} else if ( input.type === 'password' ) {
				if ( input.value !== '' ) {
					data[ input.name ] = input.value; // Empty: the saved password stays.
				}
			} else {
				data[ input.name ] = input.value.trim();
			}
		} );
		[ 'every_hours', 'weekday', 'monthday', 'keep_hourly', 'retain', 'update_retain', 'full_every', 'keep_daily', 'keep_weekly', 'keep_monthly', 'recheck_cap_mb' ].forEach( ( key ) => {
			data[ key ] = data[ key ] === '' ? NaN : Number( data[ key ] );
		} );
		return data;
	}

	/** "every Monday at 03:00, to Dropbox, keeping the newest 7." */
	function describeSchedule( s ) {
		let when;
		if ( s.frequency === 'hourly' ) {
			/* translators: %d: a number of hours */
			when = sprintf( _n( 'every hour', 'every %d hours', Number( s.every_hours ), 'siteferry' ), Number( s.every_hours ) );
		} else if ( s.frequency === 'weekly' ) {
			/* translators: 1: day of the week, such as Monday, 2: time of day, such as 03:00 */
			when = sprintf( __( 'every %1$s at %2$s', 'siteferry' ), WEEKDAYS[ s.weekday ], s.time );
		} else if ( s.frequency === 'monthly' ) {
			/* translators: 1: day of the month, such as 15, 2: time of day, such as 03:00 */
			when = sprintf( __( 'on day %1$s of every month at %2$s', 'siteferry' ), s.monthday, s.time );
		} else {
			/* translators: %s: time of day, such as 03:00 */
			when = sprintf( __( 'every day at %s', 'siteferry' ), s.time );
		}
		const names = scheduleTargets( s ).map( ( id ) => {
			const target = destination( id );
			return target ? target.short : id;
		} );
		let where = __( 'on this server', 'siteferry' );
		if ( names.length ) {
			where = s.keep_local
				? /* translators: %s: names of storages, such as Dropbox and FTP server */
				  sprintf( __( 'to %s and this server', 'siteferry' ), listOf( names ) )
				: /* translators: %s: names of storages, such as Dropbox and FTP server */
				  sprintf( __( 'to %s', 'siteferry' ), listOf( names ) );
		}
		let keep =
			s.retain > 0
				? /* translators: %d: number of scheduled backups kept */
				  sprintf( _n( 'keeping the newest %d', 'keeping the newest %d', s.retain, 'siteferry' ), s.retain )
				: __( 'keeping them all', 'siteferry' );
		if ( s.retain_mode === 'periods' ) {
			keep = sprintf(
				/* translators: 1: number of days, 2: number of weeks, 3: number of months */
				__( 'keeping one a day for %1$d days, one a week for %2$d weeks and one a month for %3$d months', 'siteferry' ),
				Number( s.keep_daily ),
				Number( s.keep_weekly ),
				Number( s.keep_monthly )
			);
			if ( s.frequency === 'hourly' && Number( s.keep_hourly ) ) {
				keep = sprintf(
					/* translators: 1: number of hours, 2: number of days, 3: number of weeks, 4: number of months */
					__( 'keeping one an hour for %1$d hours, one a day for %2$d days, one a week for %3$d weeks and one a month for %4$d months', 'siteferry' ),
					Number( s.keep_hourly ),
					Number( s.keep_daily ),
					Number( s.keep_weekly ),
					Number( s.keep_monthly )
				);
			}
		}
		const text = sprintf(
			/* translators: 1: how often, such as every Monday at 03:00, 2: where, such as to Dropbox, 3: how many are kept, such as keeping the newest 7 */
			__( '%1$s, %2$s, %3$s.', 'siteferry' ),
			when,
			where,
			keep
		);
		if ( Number( s.full_every ) > 1 ) {
			return (
				text +
				' ' +
				sprintf(
					/* translators: %d: a number of runs */
					__( 'A full backup every %d runs, only the changes in between.', 'siteferry' ),
					Number( s.full_every )
				)
			);
		}
		return text;
	}

	/** The line under "Back up now": whether backups are made by themselves, and when the next is. */
	function renderScheduleLine() {
		const line = $( 'siteferry-schedule-line' );
		const s = schedule.settings;
		const state = $( 'siteferry-schedule-state' );
		if ( state ) {
			state.textContent = s.enabled ? _x( 'On', 'automatic backups', 'siteferry' ) : _x( 'Off', 'automatic backups', 'siteferry' );
			state.className = 'sf-tab-state' + ( s.enabled ? ' is-on' : '' );
			state.hidden = false;
		}
		const open = ( text ) => ( can( 'settings' ) ? [ ' ', button( text, () => showTab( 'schedule' ), 'sf-harbour-link' ) ] : [] );
		const parts = [];
		if ( s.enabled ) {
			parts.push( el( 'strong', { text: __( 'Automatic backups are on:', 'siteferry' ) } ), ' ' + describeSchedule( s ) );
			if ( schedule.next ) {
				/* translators: %s: when the next scheduled backup runs, such as tomorrow, 3:00 AM */
				parts.push( ' ' + sprintf( __( 'Next: %s.', 'siteferry' ), nextRun() ) );
			}
			if ( schedule.retry ) {
				parts.push(
					' ' +
						sprintf(
							/* translators: %s: when the next try is, such as today, 9:00 AM */
							__( 'Waiting for another job to finish; trying again %s.', 'siteferry' ),
							upcoming( schedule.retry )
						)
				);
			}
			if ( schedule.last && schedule.last.status === 'skipped' ) {
				/* translators: 1: when, such as today, 3:00 AM, 2: the reason */
				parts.push( ' ' + sprintf( __( 'Last scheduled backup %1$s: skipped. %2$s', 'siteferry' ), when( schedule.last.time, true ), schedule.last.message ) );
			}
			parts.push( ...open( __( 'Change', 'siteferry' ) ) );
		} else {
			parts.push( el( 'strong', { text: __( 'Automatic backups are off.', 'siteferry' ) } ), ' ' + __( 'This site is only backed up when you do it.', 'siteferry' ), ...open( __( 'Turn them on', 'siteferry' ) ) );
		}
		line.replaceChildren( el( 'span', { class: 'dashicons dashicons-clock', 'aria-hidden': 'true' } ), el( 'span', {}, parts ) );
		line.classList.toggle( 'is-on', !! s.enabled );
		line.hidden = false;
		renderSoon(); // A failed run also shows at the top.
	}

	/** Next and last run, under the switch of the Automatic page. */
	function renderScheduleStatus() {
		const box = $( 'siteferry-schedule-status' );
		const s = schedule.settings;
		const bits = [];
		if ( s.enabled && schedule.next ) {
			/* translators: %s: when the next scheduled backup runs, such as tomorrow, 3:00 AM */
			bits.push( sprintf( __( 'Next backup: %s.', 'siteferry' ), nextRun() ) );
		}
		if ( schedule.kept ) {
			/* translators: %d: number of scheduled backups kept */
			bits.push( sprintf( _n( '%d scheduled backup kept so far.', '%d scheduled backups kept so far.', schedule.kept, 'siteferry' ), schedule.kept ) );
		}
		const last = schedule.last;
		if ( last ) {
			const at = when( last.time, true );
			if ( last.status === 'skipped' ) {
				/* translators: 1: when, such as today, 3:00 AM, 2: the reason */
				bits.push( sprintf( __( 'Last scheduled backup %1$s: skipped. %2$s', 'siteferry' ), at, last.message ) );
			} else if ( last.status !== 'done' ) {
				/* translators: 1: when, such as today, 3:00 AM, 2: error message */
				bits.push( sprintf( __( 'Last scheduled backup %1$s: failed. %2$s', 'siteferry' ), at, last.message ) );
			} else if ( last.where ) {
				/* translators: 1: when, such as today, 3:00 AM, 2: where it is stored, such as Dropbox */
				bits.push( sprintf( __( 'Last scheduled backup %1$s: done, stored on %2$s.', 'siteferry' ), at, last.where ) );
			} else {
				/* translators: %s: when, such as today, 3:00 AM */
				bits.push( sprintf( __( 'Last scheduled backup %s: done.', 'siteferry' ), at ) );
			}
		}
		box.textContent = bits.join( ' ' ) || __( 'This site is backed up by itself, at a set time. Nobody needs to be logged in.', 'siteferry' );
		renderRecheckLine();

		const update = schedule.last_update;
		const line = $( 'siteferry-update-last' );
		line.hidden = ! update;
		if ( update && update.change && update.change !== 'update' ) {
			// A backup before a risky change: its title says what changed.
			const at = when( update.time, true );
			let text;
			if ( update.status === 'done' ) {
				/* translators: 1: what the backup was made before, such as Before deleting the plugin Akismet 5.3, 2: when, such as today, 3:00 AM, 3: size such as 12 MB */
				text = sprintf( __( 'Last quick backup: %1$s, %2$s, made (%3$s).', 'siteferry' ), update.title, at, bytes( update.size ) );
			} else if ( update.status === 'skipped' ) {
				/* translators: 1: what the backup was made before, such as Before deleting the plugin Akismet 5.3, 2: when, such as today, 3:00 AM, 3: the reason */
				text = sprintf( __( 'Last quick backup: %1$s, %2$s, skipped: %3$s', 'siteferry' ), update.title, at, update.message );
			} else {
				/* translators: 1: what the backup was made before, such as Before deleting the plugin Akismet 5.3, 2: when, such as today, 3:00 AM, 3: error message */
				text = sprintf( __( 'Last quick backup: %1$s, %2$s, failed: %3$s', 'siteferry' ), update.title, at, update.message );
			}
			if ( schedule.update_kept ) {
				text +=
					' ' +
					sprintf(
						/* translators: %d: number of quick backups made before updates and changes that are kept */
						_n( '%d quick backup is kept.', '%d quick backups are kept.', schedule.update_kept, 'siteferry' ),
						schedule.update_kept
					);
			}
			line.textContent = text;
		} else if ( update ) {
			const at = when( update.time, true );
			let text;
			if ( update.status === 'done' ) {
				/* translators: 1: what was updated, such as the plugin Akismet, 2: when, such as today, 3:00 AM, 3: size such as 12 MB */
				text = sprintf( __( 'Last backup before an update: %1$s, %2$s, made (%3$s).', 'siteferry' ), update.what, at, bytes( update.size ) );
			} else if ( update.status === 'skipped' ) {
				/* translators: 1: what was updated, such as the plugin Akismet, 2: when, such as today, 3:00 AM, 3: the reason */
				text = sprintf( __( 'Last backup before an update: %1$s, %2$s, skipped: %3$s.', 'siteferry' ), update.what, at, update.message );
			} else {
				/* translators: 1: what was updated, such as the plugin Akismet, 2: when, such as today, 3:00 AM, 3: error message */
				text = sprintf( __( 'Last backup before an update: %1$s, %2$s, failed: %3$s.', 'siteferry' ), update.what, at, update.message );
			}
			if ( schedule.update_kept ) {
				text +=
					' ' +
					sprintf(
						/* translators: %d: number of backups made before updates that are kept */
						_n( '%d backup made before updates is kept.', '%d backups made before updates are kept.', schedule.update_kept, 'siteferry' ),
						schedule.update_kept
					);
			}
			line.textContent = text;
		}
	}

	/** The weekly re-check in the Schedule panel: off without a storage, running, next, last round. */
	function renderRecheckLine() {
		const line = $( 'siteferry-recheck-last' );
		const r = schedule.recheck;
		if ( ! r ) {
			line.hidden = true;
			return;
		}
		const bits = [];
		if ( ! r.storages ) {
			bits.push( __( 'No storage is set up, so there is nothing to check yet.', 'siteferry' ) );
		} else if ( r.running ) {
			bits.push( __( 'A check of stored copies is running in the background now.', 'siteferry' ) );
		} else if ( r.enabled && r.next ) {
			/* translators: %s: when the next weekly check runs, such as Monday, 3:00 AM */
			bits.push( sprintf( __( 'Next check: %s.', 'siteferry' ), upcoming( r.next ) ) );
		}
		const last = r.last;
		if ( last ) {
			bits.push(
				sprintf(
					/* translators: 1: when, such as yesterday, 2: number of copies checked, 3: number found intact */
					__( 'Last check %1$s: %2$d checked, %3$d intact.', 'siteferry' ),
					when( last.time, true ),
					last.checked,
					last.ok
				)
			);
			( last.bad || [] ).forEach( ( problem ) => bits.push( problem ) );
			if ( last.skipped && last.skipped.length ) {
				/* translators: %s: backup names */
				bits.push( sprintf( __( 'Skipped for their size: %s.', 'siteferry' ), last.skipped.join( ', ' ) ) );
			}
		}
		line.textContent = bits.join( ' ' );
		line.classList.toggle( 'is-bad', !! ( last && last.bad && last.bad.length ) );
		line.hidden = ! bits.length;
	}

	/** "checked today", "checked 3 days ago". */
	function checkedAgo( time ) {
		const days = Math.max( 0, Math.floor( ( Date.now() / 1000 - time ) / 86400 ) );
		if ( days === 0 ) {
			return __( 'checked today', 'siteferry' );
		}
		/* translators: %d: number of days */
		return sprintf( _n( 'checked %d day ago', 'checked %d days ago', days, 'siteferry' ), days );
	}

	function scheduleResult( ok, text ) {
		const box = $( 'siteferry-schedule-result' );
		box.className = 'sf-result' + ( ok === true ? ' is-done' : ok === false ? ' is-failed' : '' );
		box.replaceChildren( el( 'p', { text } ) );
		box.hidden = false;
	}

	async function saveSchedule( event ) {
		if ( event ) {
			event.preventDefault();
		}
		const form = $( 'siteferry-schedule-form' );
		const submit = form.querySelector( 'button[type=submit]' );
		submit.disabled = true;
		try {
			schedule = await api( 'POST', 'schedule', { json: collectSchedule() } );
			fillScheduleForm();
			renderScheduleLine();
			scheduleResult(
				true,
				schedule.settings.enabled
					? sprintf(
							/* translators: %s: when the next scheduled backup runs, such as tomorrow, 3:00 AM */
							__( 'Saved. Next backup: %s.', 'siteferry' ),
							nextRun()
					  )
					: __( 'Saved. Automatic backups are off.', 'siteferry' )
			);
			return true;
		} catch ( error ) {
			/* translators: %s: error message */
			scheduleResult( false, sprintf( __( 'Not saved: %s', 'siteferry' ), error.message ) );
			return false;
		} finally {
			syncSaveBar();
		}
	}

	/** Saves the form, then starts the scheduled backup now; it runs by itself, the page watches. */
	async function runScheduleNow() {
		const run = $( 'siteferry-schedule-run' );
		run.disabled = true;
		try {
			if ( ! ( await saveSchedule() ) ) {
				return;
			}
			const result = await api( 'POST', 'schedule/run' );
			schedule = result;
			watchScheduled( result.job );
		} catch ( error ) {
			/* translators: %s: error message */
			scheduleResult( false, sprintf( __( 'Not started: %s', 'siteferry' ), error.message ) );
		} finally {
			run.disabled = false;
		}
	}

	/**
	 * Shows a scheduled backup that runs by itself on the server: its route, live, and a way to stop
	 * it. The page only reads its state; leaving the page does not stop it.
	 */
	async function watchScheduled( job ) {
		if ( watching === job.id ) {
			return;
		}
		watching = job.id;
		const s = schedule ? schedule.settings : { send_to: '' };
		const targets = scheduleTargets( s );
		const target = targets.length === 1 ? destination( targets[ 0 ] ) : null;
		let far = target ? target.short : __( 'This server', 'siteferry' );
		if ( targets.length > 1 ) {
			/* translators: %d: number of storages */
			far = sprintf( __( '%d storages', 'siteferry' ), targets.length );
		}
		const view = progressView( 'siteferry-job-progress', [ __( 'This site', 'siteferry' ), far ] );
		view.start( __( 'Scheduled backup running...', 'siteferry' ) );
		const banner = $( 'siteferry-active' );
		$( 'siteferry-active-resume' ).hidden = true;
		$( 'siteferry-active-cancel' ).textContent = __( 'Stop it', 'siteferry' );
		$( 'siteferry-active-cancel' ).onclick = async () => {
			// eslint-disable-next-line no-alert
			if ( window.confirm( __( 'Stop the scheduled backup? What it has done so far is removed; earlier backups stay.', 'siteferry' ) ) && ( await cancelJob( job.id, null ) ) ) {
				notice( __( 'The scheduled backup was stopped.', 'siteferry' ), 'success' );
			}
		};
		let failures = 0;
		while ( watching === job.id ) {
			const message = job.progress && job.progress.message;
			$( 'siteferry-active-text' ).textContent = message
				? sprintf(
						/* translators: %s: what the backup is doing, such as Packing files */
						__( 'A scheduled backup is running (%s). It runs by itself on the server; you can leave this page.', 'siteferry' ),
						message
				  )
				: __( 'A scheduled backup is running (starting). It runs by itself on the server; you can leave this page.', 'siteferry' );
			banner.hidden = false;
			view.job( job );
			if ( job.status === 'done' || job.status === 'failed' ) {
				break;
			}
			await sleep( 3000 );
			try {
				job = await api( 'GET', 'jobs/' + job.id );
				failures = 0;
			} catch ( error ) {
				if ( ++failures > 5 ) {
					view.finish( false, __( 'Lost track of the scheduled backup', 'siteferry' ), [
						el( 'p', {
							text: sprintf(
								/* translators: %s: error message */
								__( '%s It may still be running; reload the page to check.', 'siteferry' ),
								error.message
							),
						} ),
					] );
					watching = '';
					banner.hidden = true;
					return;
				}
			}
		}
		watching = '';
		banner.hidden = true;
		$( 'siteferry-active-cancel' ).textContent = __( 'Cancel it', 'siteferry' );
		if ( job.status === 'done' ) {
			const r = job.result;
			let stored;
			if ( ! r.sent ) {
				/* translators: %s: size such as 12 MB */
				stored = sprintf( __( '%s · stored on this server.', 'siteferry' ), bytes( r.size ) );
			} else if ( r.deleted_local ) {
				/* translators: 1: size such as 12 MB, 2: name of the storage, such as Dropbox */
				stored = sprintf( __( '%1$s · stored on %2$s.', 'siteferry' ), bytes( r.size ), r.sent.where );
			} else {
				/* translators: 1: size such as 12 MB, 2: name of the storage, such as Dropbox */
				stored = sprintf( __( '%1$s · stored on this server and on %2$s.', 'siteferry' ), bytes( r.size ), r.sent.where );
			}
			const deleted = r.schedule && r.schedule.deleted ? r.schedule.deleted.length : 0;
			if ( deleted ) {
				stored +=
					' ' +
					sprintf(
						/* translators: %d: number of older scheduled backups deleted */
						_n( '%d older scheduled backup was deleted.', '%d older scheduled backups were deleted.', deleted, 'siteferry' ),
						deleted
					);
			}
			view.finish( true, __( 'Scheduled backup ready', 'siteferry' ), [
				el( 'p', { text: stored } ),
				el( 'p', {}, [ el( 'span', { class: 'sf-result-name', text: r.name } ) ] ),
				...warningList( job ),
			] );
		} else {
			view.finish( false, /^cancel/i.test( job.error || '' ) ? __( 'The scheduled backup was stopped', 'siteferry' ) : __( 'The scheduled backup failed', 'siteferry' ), [ el( 'p', { text: job.error } ), ...warningList( job ) ] );
		}
		loadBackups();
		loadSchedule();
	}

	// ------------------------------------------------------------ activity

	async function loadJobs() {
		const list = $( 'siteferry-jobs' );
		let jobs;
		try {
			jobs = await api( 'GET', 'jobs' );
		} catch ( error ) {
			list.replaceChildren( el( 'li', { class: 'sf-empty', text: error.message } ) );
			return;
		}
		if ( ! jobs.length ) {
			list.replaceChildren( el( 'li', { class: 'sf-empty', text: __( 'Nothing has run yet. Backups, restores and transfers show up here, each with its log.', 'siteferry' ) } ) );
			return;
		}
		const origins = {
			schedule: __( 'Scheduled backup', 'siteferry' ),
			safety: __( 'Safety backup', 'siteferry' ),
			update: __( 'Backup before update', 'siteferry' ),
		};
		list.replaceChildren(
			...jobs.map( ( job ) => {
				const cancelled = job.status === 'failed' && /^cancel/i.test( job.error || '' );
				const [ label, tone ] = cancelled ? [ __( 'Cancelled', 'siteferry' ), '' ] : JOB_STATES[ job.status ] || [ job.status, '' ];
				const row = el( 'li', { class: 'sf-row sf-job' } );
				const view = button( __( 'View log', 'siteferry' ), () => toggleLog( row, job.id, view ), 'button sf-quiet' );
				// A backup made to move this site is a move, not a backup.
				const moving = job.type === 'export' && job.step && ( job.step.names || [] ).indexOf( 'move.send' ) !== -1;
				// A restore whose rollback could not put everything back: what is not back, and Try again.
				const unfinished =
					( job.type === 'import' || job.type === 'reset' || job.type === 'staging-push' ) && job.status === 'failed' && job.result && job.result.rollback_errors
						? el(
								'div',
								{ class: 'sf-job-left' },
								rollbackLeft( job, ( updated ) => {
									notice(
										updated.result && updated.result.rollback_errors ? __( 'Still not everything is back. See what is left in History.', 'siteferry' ) : __( 'Everything is back: this site is as it was before the restore.', 'siteferry' ),
										updated.result && updated.result.rollback_errors ? 'error' : 'success'
									);
									loadJobs();
								} )
						  )
						: null;
				row.append(
					el( 'span', { class: 'sf-job-when', text: date( job.created ) } ),
					el( 'div', { class: 'sf-job-what' }, [
						el( 'span', { class: 'sf-job-type', text: moving ? __( 'Move to another site', 'siteferry' ) : origins[ job.origin ] || JOB_TYPES[ job.type ] || job.type } ),
						el( 'span', { class: 'sf-chip ' + tone, text: label } ),
						el( 'span', { class: 'sf-job-detail', text: job.error || ( job.progress && job.progress.message ) || '' } ),
						...( job.backup ? [ el( 'span', { class: 'sf-job-backup', text: job.backup } ) ] : [] ),
						...( unfinished ? [ unfinished ] : [] ),
					] ),
					el( 'div', { class: 'sf-row-actions' }, [ view ] )
				);
				return row;
			} )
		);
	}

	async function toggleLog( row, id, toggle ) {
		const open = row.querySelector( '.sf-log' );
		if ( open ) {
			open.remove();
			toggle.textContent = __( 'View log', 'siteferry' );
			return;
		}
		const view = el( 'pre', { class: 'sf-log', text: __( 'Loading...', 'siteferry' ) } );
		row.appendChild( view );
		toggle.textContent = __( 'Hide log', 'siteferry' );
		try {
			const result = await api( 'GET', 'jobs/' + id + '/log' );
			view.textContent = ( result.truncated ? __( '[earlier lines omitted]', 'siteferry' ) + '\n' : '' ) + result.log;
		} catch ( error ) {
			view.textContent = error.message;
		}
	}

	// ------------------------------------------------------------ page

	/** Shows a part of the page. What it needs is asked for when it is first looked at. */
	function showTab( name ) {
		const tabs = Array.from( document.querySelectorAll( '.siteferry .nav-tab' ) );
		if ( ! tabs.some( ( tab ) => tab.dataset.tab === name ) ) {
			name = 'backups';
		}
		closePanels( '' );
		if ( restore ) {
			parked = true; // Still running: it goes on, and a bar leads back to it.
		}
		syncTask();
		const changed = currentTab !== name;
		currentTab = name;
		tabs.forEach( ( tab ) => {
			const active = tab.dataset.tab === name;
			tab.classList.toggle( 'nav-tab-active', active );
			if ( active ) {
				tab.setAttribute( 'aria-current', 'page' );
				const nav = tab.parentElement;
				if ( nav.scrollWidth > nav.clientWidth ) {
					nav.scrollLeft = tab.offsetLeft - ( nav.clientWidth - tab.offsetWidth ) / 2; // In view on a phone.
				}
			} else {
				tab.removeAttribute( 'aria-current' );
			}
		} );
		document.querySelectorAll( '.siteferry-panel' ).forEach( ( panel ) => {
			panel.hidden = panel.dataset.panel !== name;
		} );
		if ( name === 'backups' && listedAt && Date.now() - listedAt > FRESH_FOR * 1000 ) {
			loadBackups();
		} else if ( name === 'backups' ) {
			renderSoon(); // (The timeline can only be measured while it is visible.)
		} else if ( name === 'schedule' && schedule && ! $( 'siteferry-keep-preview' ).children.length ) {
			loadKeepPreview();
		} else if ( name === 'restore' ) {
			loadReceive();
			loadDriveFound();
		} else if ( name === 'activity' ) {
			loadJobs();
		}
		if ( tabFor( window.location.hash.replace( '#', '' ) ) !== name ) {
			window.history.pushState( null, '', '#' + name ); // The browser's Back goes to the part before.
		}
		if ( changed && window.pageYOffset > 0 ) {
			window.scrollTo( 0, 0 );
		}
		markMenu( name );
	}

	/** The tab a link's hash asks for: a tab, or an older name of one; '' for none. */
	function tabFor( hash ) {
		const tab = OLD_TABS[ hash ] || hash;
		return document.querySelector( '.siteferry .nav-tab[data-tab="' + CSS.escape( tab ) + '"]' ) ? tab : '';
	}

	/** Shows what a hash asks for: a part of the page, and the section of it (#move, #staging, ...). */
	function followHash( hash ) {
		const tab = tabFor( hash );
		if ( ! tab ) {
			return;
		}
		if ( tab !== currentTab ) {
			showTab( tab );
		}
		if ( hash !== tab ) {
			toggleDrawer( hash, true );
		}
	}

	/** Marks the WordPress menu item of this part of the page as the current one. */
	function markMenu( hash ) {
		const links = Array.from( document.querySelectorAll( '#toplevel_page_siteferry .wp-submenu a' ) );
		if ( ! links.length ) {
			return;
		}
		const part = hash === 'activity' ? 'history' : hash;
		const match = links.find( ( link ) => ( link.getAttribute( 'href' ) || '' ).split( '#' )[ 1 ] === part ) || links.find( ( link ) => ( link.getAttribute( 'href' ) || '' ).indexOf( '#' ) === -1 );
		links.forEach( ( link ) => {
			const on = link === match;
			link.classList.toggle( 'current', on );
			link.parentElement.classList.toggle( 'current', on );
			if ( on ) {
				link.setAttribute( 'aria-current', 'page' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		} );
	}

	const TASKS = [ 'siteferry-contents', 'siteferry-compare', 'siteferry-restore' ];

	/**
	 * Browsing a backup, comparing two and restoring are tasks: one at a time, in place of the tab
	 * they were started from, with a way back to it.
	 */
	function openTask( id ) {
		if ( $( 'siteferry-task' ).hidden ) {
			taskScroll = window.pageYOffset;
		}
		if ( id === 'siteferry-restore' ) {
			parked = false;
		} else if ( restore ) {
			parked = true;
		}
		$( id ).hidden = false;
		syncTask();
		window.scrollTo( 0, 0 );
		$( id ).focus( { preventScroll: true } );
	}

	/** Shows the open task instead of the tabs' contents, or the tab again (where it was scrolled to). */
	function syncTask() {
		const box = $( 'siteferry-task' );
		const running = ! $( 'siteferry-restore' ).hidden;
		if ( ! running ) {
			parked = false;
		}
		$( 'siteferry-restore' ).classList.toggle( 'is-parked', parked );
		$( 'siteferry-parked' ).hidden = ! ( running && parked );
		if ( restore ) {
			const over = restore.phase === 'done' || restore.phase === 'failed';
			$( 'siteferry-parked' ).children[ 1 ].textContent = over ? __( 'The restore has ended', 'siteferry' ) : __( 'A restore is in progress', 'siteferry' );
			$( 'siteferry-parked' ).classList.toggle( 'is-over', over );
		}
		const open = TASKS.some( ( id ) => ! $( id ).hidden && ! ( id === 'siteferry-restore' && parked ) );
		const was = ! box.hidden;
		box.hidden = ! open;
		$( 'siteferry' ).classList.toggle( 'is-task', open );
		if ( was && ! open ) {
			window.scrollTo( 0, taskScroll );
			taskScroll = 0;
		}
	}

	/** Back from a task. A restore that is running goes on; one that was only checked is cancelled. */
	function leaveTask() {
		closePanels( '' );
		if ( restore ) {
			parked = true;
			syncTask();
		}
	}

	/** Back to the restore that was put aside. */
	function showRestore() {
		closePanels( 'restore' );
		openTask( 'siteferry-restore' );
	}

	/** Closes the open tasks but one ('contents', 'compare' or 'restore'), and Backup options. */
	function closePanels( keep ) {
		[ 'siteferry-job-progress', 'siteferry-upload-progress' ].forEach( ( id ) => {
			const box = $( id );
			if ( box && ( box.classList.contains( 'is-done' ) || box.classList.contains( 'is-failed' ) ) ) {
				box.hidden = true; // A finished backup or upload makes room.
			}
		} );
		toggleDrawer( 'options', false );
		if ( keep !== 'contents' && ! $( 'siteferry-contents' ).hidden ) {
			closeContents();
		}
		if ( keep !== 'compare' && ! $( 'siteferry-compare' ).hidden ) {
			closeCompare();
		}
		if ( keep !== 'restore' && restore && restore.phase !== 'running' && restore.phase !== 'fetch' ) {
			closeRestore();
		}
	}

	/** Opens (or closes) Backup options, or shows one section of a part of the page. */
	function toggleDrawer( which, open ) {
		if ( which === 'options' ) {
			const sheet = $( 'siteferry-options' );
			if ( open === sheet.open || ! can( 'backup' ) ) {
				return;
			}
			if ( ! open ) {
				sheet.close();
				return;
			}
			$( 'siteferry-options-message' ).hidden = true;
			sheet.showModal();
			if ( ! tablesLoaded ) {
				loadTables(); // Listed and measured once the options are opened, not on every page load.
			}
			if ( ! space ) {
				loadSpace( false );
			}
			return;
		}
		const tab = tabFor( which );
		if ( ! open || ! tab ) {
			return;
		}
		if ( tab !== currentTab ) {
			showTab( tab );
		}
		const section = $( 'siteferry-' + which );
		if ( ! section ) {
			return; // Not on this site (a network has no roles to give access to).
		}
		if ( section.tagName === 'DETAILS' ) {
			section.open = true; // Opening it loads it.
		}
		section.scrollIntoView( { block: which === 'upload' ? 'nearest' : 'start' } );
		if ( which === 'drive' ) {
			$( 'siteferry-drive-pick' ).focus( { preventScroll: true } );
		}
	}

	/** A tool loads what it shows when it is opened. */
	function toolOpened( event ) {
		if ( ! event.target.open ) {
			return;
		}
		if ( event.target.id === 'siteferry-staging' && ! stagingBusy ) {
			loadStaging();
		} else if ( event.target.id === 'siteferry-checklist' && ! checklistBusy ) {
			loadChecklist();
		} else if ( event.target.id === 'siteferry-reset' && ! resetBusy ) {
			loadReset();
		} else if ( event.target.id === 'siteferry-domain' && ! domainBusy ) {
			loadDomain();
		} else if ( event.target.id === 'siteferry-access' ) {
			loadAccess();
		}
	}

	/** Shows the test of the backup password, inside its folded section. */
	function showPasswordTest() {
		showTab( 'schedule' );
		syncScheduleForm();
		const input = $( 'siteferry-password-test' );
		input.closest( '.sf-fold' ).open = true;
		input.scrollIntoView( { block: 'center' } );
		input.focus();
	}

	// ------------------------------------------------------------ Who can use SiteFerry

	const ACCESS_CAPS = [ 'view', 'backup', 'restore', 'settings' ];

	/** Roles and what each may do in SiteFerry. */
	async function loadAccess() {
		try {
			renderAccess( await api( 'GET', 'access' ) );
		} catch ( error ) {
			accessResult( false, error.message );
		}
	}

	function accessResult( ok, text ) {
		const box = $( 'siteferry-access-result' );
		box.className = 'sf-result' + ( ok === true ? ' is-done' : ok === false ? ' is-failed' : '' );
		box.replaceChildren( el( 'p', { text } ) );
		box.hidden = false;
	}

	function renderAccess( data ) {
		const rows = ( data.roles || [] ).map( ( role ) =>
			el( 'tr', { 'data-role': role.role }, [
				el( 'th', { scope: 'row', text: role.name } ),
				...ACCESS_CAPS.map( ( cap ) =>
					el( 'td', {}, [
						tickBox( !! role.caps[ cap ], {
							type: 'checkbox',
							name: role.role + '[' + cap + ']',
							'data-cap': cap,
							'aria-label': sprintf(
								/* translators: 1: a user role, such as Editor, 2: what they may do, such as Restore */
								_x( '%1$s: %2$s', 'a role and what it may do', 'siteferry' ),
								role.name,
								{ view: __( 'See backups and history', 'siteferry' ), backup: __( 'Make backups', 'siteferry' ), restore: __( 'Restore', 'siteferry' ), settings: __( 'Settings', 'siteferry' ) }[ cap ]
							),
						} ),
					] )
				),
			] )
		);
		$( 'siteferry-access-rows' ).replaceChildren( ...rows );
		syncAccess();
	}

	/** A checkbox, ticked or not (el() sets attributes, and any "checked" attribute ticks it). */
	function tickBox( on, attrs ) {
		const box = el( 'input', attrs );
		box.checked = on;
		return box;
	}

	/** Anything but "See" includes seeing: its box is ticked and locked. */
	function syncAccess() {
		document.querySelectorAll( '#siteferry-access-rows tr' ).forEach( ( row ) => {
			const more = [ 'backup', 'restore', 'settings' ].some( ( cap ) => row.querySelector( '[data-cap=' + cap + ']' ).checked );
			const view = row.querySelector( '[data-cap=view]' );
			if ( more ) {
				view.checked = true;
			}
			view.disabled = more;
		} );
	}

	async function saveAccess( event ) {
		event.preventDefault();
		const roles = {};
		document.querySelectorAll( '#siteferry-access-rows tr' ).forEach( ( row ) => {
			roles[ row.dataset.role ] = {};
			ACCESS_CAPS.forEach( ( cap ) => {
				roles[ row.dataset.role ][ cap ] = row.querySelector( '[data-cap=' + cap + ']' ).checked;
			} );
		} );
		const button = $( 'siteferry-access-save' );
		button.disabled = true;
		try {
			renderAccess( await api( 'POST', 'access', { json: { roles } } ) );
			accessResult( true, __( 'Saved. People with these roles see the change the next time they open SiteFerry.', 'siteferry' ) );
		} catch ( error ) {
			accessResult( false, error.message );
		} finally {
			button.disabled = false;
		}
	}

	// ------------------------------------------------------------ Staging copy

	let stagingBusy = false;

	/** The staging copy (or the form to make one, or why one cannot be made here). */
	async function loadStaging() {
		try {
			renderStaging( await api( 'GET', 'staging' ) );
		} catch ( error ) {
			stagingResult( false, [ el( 'p', { text: error.message } ) ] );
		}
	}

	function stagingResult( ok, nodes ) {
		const box = $( 'siteferry-staging-result' );
		box.className = 'sf-result' + ( ok === true ? ' is-done' : ok === false ? ' is-failed' : '' );
		box.replaceChildren( ...nodes );
		box.hidden = ! nodes.length;
	}

	function renderStaging( info ) {
		const record = info.record;
		const current = $( 'siteferry-staging-current' );
		const form = $( 'siteferry-staging-form' );
		const blocked = $( 'siteferry-staging-blocked' );
		$( 'siteferry-staging-base' ).textContent = info.home + '/';
		blocked.hidden = true;
		$( 'siteferry-staging-changes' ).hidden = true;
		if ( record ) {
			form.hidden = true;
			const states = {
				ready: __( 'Ready', 'siteferry' ),
				building: __( 'Being made', 'siteferry' ),
				failed: __( 'Not finished', 'siteferry' ),
				deleting: __( 'Being deleted', 'siteferry' ),
			};
			const rows = [
				[ __( 'Address', 'siteferry' ), el( 'a', { href: record.url + '/', target: '_blank', rel: 'noopener', text: record.url } ) ],
				[ __( 'Made', 'siteferry' ), date( record.created ) ],
				[ __( 'Size', 'siteferry' ), record.bytes ? bytes( record.bytes ) : '—' ],
				[ __( 'Where', 'siteferry' ), sprintf( /* translators: 1: a folder, 2: a database table prefix */ __( 'folder %1$s, tables %2$s…', 'siteferry' ), record.folder, record.prefix ) ],
				[ __( 'Media', 'siteferry' ), record.media ? __( 'copied', 'siteferry' ) : __( 'left out', 'siteferry' ) ],
			];
			const parts = [
				el( 'p', { class: 'sf-staging-state' }, [ el( 'strong', { text: __( 'Staging copy', 'siteferry' ) } ), ' ', el( 'span', { class: 'sf-pill is-' + record.status, text: states[ record.status ] || record.status } ) ] ),
				el( 'table', { class: 'sf-facts-table' }, [ el( 'tbody', {}, rows.map( ( [ k, v ] ) => el( 'tr', {}, [ el( 'th', { scope: 'row', text: k } ), el( 'td', {}, [ v ] ) ] ) ) ) ] ),
			];
			if ( record.status === 'ready' ) {
				parts.push(
					el( 'p', { class: 'sf-actions' }, [
						el( 'a', { class: 'button button-primary', href: record.url + '/', target: '_blank', rel: 'noopener', text: __( 'Open the copy', 'siteferry' ) } ),
						el( 'a', { class: 'button', href: record.url + '/wp-admin/', target: '_blank', rel: 'noopener', text: __( 'Open its dashboard', 'siteferry' ) } ),
					] )
				);
				parts.push( el( 'p', { class: 'description', text: __( 'Sign in there with the same user name and password as here. Outgoing email is held back; the STAGING badge in its admin bar can turn it on.', 'siteferry' ) } ) );
				parts.push( el( 'h3', { class: 'sf-sub', text: __( 'Bring changes to the live site', 'siteferry' ) } ) );
				parts.push(
					info.push
						? el( 'p', { class: 'description', text: info.push } )
						: el( 'div', {}, [
								el( 'p', { text: __( 'SiteFerry finds what you changed in the copy and shows it first. Orders, comments and form entries on this site always stay.', 'siteferry' ) } ),
								el( 'p', { class: 'sf-actions' }, [ button( __( 'See what changed', 'siteferry' ), compareStaging, 'button' ) ] ),
						  ] )
				);
			} else if ( record.status === 'failed' ) {
				parts.push( el( 'p', { text: __( 'Making this copy did not finish. Delete it, then make a new one.', 'siteferry' ) } ) );
			}
			if ( record.nginx ) {
				parts.push(
					el( 'details', { class: 'sf-more' }, [
						el( 'summary', { text: __( 'Links inside the copy show the live site, or "not found"?', 'siteferry' ) } ),
						el( 'p', { text: __( 'This server runs nginx, which does not read .htaccess files. For pretty permalinks in the copy, add this rule to the site\'s nginx configuration (or ask your host), before the rule for "/":', 'siteferry' ) } ),
						el( 'pre', { class: 'sf-code', text: record.nginx } ),
					] )
				);
			}
			parts.push( el( 'p', { class: 'sf-actions' }, [ el( 'button', { type: 'button', class: 'button-link button-link-delete', text: __( 'Delete the staging copy', 'siteferry' ), onclick: () => deleteStaging( record ) } ) ] ) );
			current.replaceChildren( ...parts );
			current.hidden = false;
			return;
		}
		current.hidden = true;
		if ( info.blockers.length ) {
			form.hidden = true;
			blocked.replaceChildren( el( 'p', {}, [ el( 'strong', { text: __( 'A staging copy cannot be made on this site:', 'siteferry' ) } ) ] ), el( 'ul', {}, info.blockers.map( ( reason ) => el( 'li', { text: reason } ) ) ) );
			blocked.hidden = false;
			return;
		}
		form.hidden = false;
		$( 'siteferry-staging-estimate' ).textContent = sprintf(
			/* translators: %s: a size, such as 12 MB */
			__( 'The database tables come to about %s; the files are measured when the copy starts, and it stops before copying if the disk is too full.', 'siteferry' ),
			bytes( info.db_bytes )
		);
	}

	async function createStaging( event ) {
		event.preventDefault();
		const folder = $( 'siteferry-staging-folder' ).value.trim().toLowerCase();
		if ( ! /^[a-z0-9][a-z0-9-]{0,29}$/.test( folder ) ) {
			stagingResult( false, [ el( 'p', { text: __( 'Use 1 to 30 lower-case letters, digits or hyphens for the folder name.', 'siteferry' ) } ) ] );
			return;
		}
		stagingResult( null, [] );
		$( 'siteferry-staging-create' ).disabled = true;
		try {
			const started = await api( 'POST', 'staging', { json: { folder, no_media: $( 'siteferry-staging-no-media' ).checked } } );
			store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
			$( 'siteferry-staging-form' ).hidden = true;
			await runStaging( started.job.id, started.token, false );
		} catch ( error ) {
			stagingResult( false, [ el( 'p', { text: error.message } ) ] );
		} finally {
			$( 'siteferry-staging-create' ).disabled = false;
		}
	}

	async function deleteStaging( record ) {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( /* translators: 1: address of the staging copy, 2: a folder, 3: a database table prefix */ __( 'Delete the staging copy at %1$s? Its folder %2$s and its database tables %3$s… are removed. The live site is not touched. This cannot be undone.', 'siteferry' ), record.url, record.folder, record.prefix ) ) ) {
			return;
		}
		stagingResult( null, [] );
		try {
			const started = await api( 'POST', 'staging/delete' );
			store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
			$( 'siteferry-staging-current' ).hidden = true;
			await runStaging( started.job.id, started.token, true );
		} catch ( error ) {
			stagingResult( false, [ el( 'p', { text: error.message } ) ] );
		}
	}

	/** Drives a staging job (making or deleting the copy) with the ferry, then shows the outcome. */
	async function runStaging( id, token, deleting ) {
		stagingBusy = true;
		const view = progressView( 'siteferry-staging-progress', deleting ? [ __( 'Staging copy', 'siteferry' ), __( 'Gone', 'siteferry' ) ] : [ __( 'This site', 'siteferry' ), __( 'Staging copy', 'siteferry' ) ] );
		view.start( deleting ? __( 'Deleting the staging copy...', 'siteferry' ) : __( 'Making the staging copy...', 'siteferry' ) );
		try {
			const job = await driveJob( id, token, progressHandler( view ) );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				view.finish( true, deleting ? __( 'Staging copy deleted', 'siteferry' ) : __( 'Staging copy ready', 'siteferry' ), [] );
				notice( deleting ? __( 'The staging copy was deleted.', 'siteferry' ) : __( 'The staging copy is ready.', 'siteferry' ), 'success' );
			} else {
				view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: job.error || job.status } ) ] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			stagingBusy = false;
			await loadStaging();
		}
	}

	/** Looks for what changed in the copy (nothing on this site changes), then shows it. */
	async function compareStaging( event ) {
		const trigger = event.currentTarget;
		trigger.disabled = true;
		stagingResult( null, [] );
		try {
			const started = await api( 'POST', 'staging/compare' );
			store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
			await runCompare( started.job.id, started.token );
		} catch ( error ) {
			trigger.disabled = false;
			stagingResult( false, [ el( 'p', { text: error.message } ) ] );
		}
	}

	async function runCompare( id, token ) {
		stagingBusy = true;
		$( 'siteferry-staging-current' ).hidden = true;
		const view = progressView( 'siteferry-staging-progress', [ __( 'Staging copy', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
		view.start( __( 'Looking for changes...', 'siteferry' ) );
		let found = null;
		try {
			const job = await driveJob( id, token, progressHandler( view ), view );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				found = job.result.push;
				$( 'siteferry-staging-progress' ).hidden = true;
			} else {
				view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: job.error || job.status } ) ] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			stagingBusy = false;
			await loadStaging();
			if ( found ) {
				renderChanges( found );
			}
		}
	}

	/** What a push would do, by name, with the choices. */
	function renderChanges( found ) {
		const box = $( 'siteferry-staging-changes' );
		const sum = ( list ) => list.reduce( ( a, b ) => a + b, 0 );
		const kinds = { 1: __( 'new', 'siteferry' ), 2: __( 'changed', 'siteferry' ), 3: __( 'deleted', 'siteferry' ), added: __( 'new', 'siteferry' ), changed: __( 'changed', 'siteferry' ), deleted: __( 'deleted', 'siteferry' ) };
		const tables = {
			posts: __( 'Pages, posts and media', 'siteferry' ),
			postmeta: __( 'Details of pages and posts', 'siteferry' ),
			options: __( 'Settings', 'siteferry' ),
			terms: __( 'Categories, tags and menus', 'siteferry' ),
			users: __( 'Users', 'siteferry' ),
		};
		const counts = ( [ added, changed, deleted ] ) =>
			[
				added && sprintf( /* translators: %s: a number */ __( '%s new', 'siteferry' ), added.toLocaleString() ),
				changed && sprintf( /* translators: %s: a number */ __( '%s changed', 'siteferry' ), changed.toLocaleString() ),
				deleted && sprintf( /* translators: %s: a number */ __( '%s deleted', 'siteferry' ), deleted.toLocaleString() ),
			]
				.filter( Boolean )
				.join( ', ' );
		const types = { post: __( 'post', 'siteferry' ), page: __( 'page', 'siteferry' ), attachment: __( 'media', 'siteferry' ), nav_menu_item: __( 'menu item', 'siteferry' ) };
		const named = ( entry ) => el( 'li', {}, [ el( 'span', { class: 'sf-change-name', text: entry.name || __( '(no title)', 'siteferry' ) } ), ' ', el( 'span', { class: 'sf-change-kind', text: entry.type ? ( types[ entry.type ] || entry.type ) + ', ' + kinds[ entry.kind ] : kinds[ entry.kind ] } ) ] );
		const file = ( f ) => named( { name: f.item, type: '', kind: f.kind } );
		const LIST = 25;
		const more = ( total, shown ) => ( total > shown ? [ el( 'li', { class: 'sf-change-kind', text: sprintf( /* translators: %s: a number */ __( 'and %s more', 'siteferry' ), ( total - shown ).toLocaleString() ) } ) ] : [] );

		const rows = found.tables.filter( ( t ) => sum( t.apply ) );
		const plain = found.files.filter( ( f ) => ! f.conflict );
		const bothRows = found.tables.filter( ( t ) => sum( t.conflict ) );
		const bothFiles = found.files.filter( ( f ) => f.conflict );
		const both = bothRows.length + bothFiles.length > 0;
		const hasRows = rows.length + bothRows.length > 0 && ! found.stop.length;
		const hasFiles = found.files.length > 0;

		if ( ! hasRows && ! hasFiles ) {
			box.replaceChildren(
				...[ ...found.stop, ...found.notes ].map( ( text ) => el( 'p', { text } ) ),
				...( found.stop.length ? [] : [ el( 'p', { text: __( 'The copy has no changes to bring over.', 'siteferry' ) } ) ] )
			);
			box.hidden = false;
			return;
		}

		const part = ( name, label, on, total, body ) => {
			const tick = el( 'input', { type: 'checkbox', name } );
			tick.checked = on;
			tick.disabled = ! on;
			return el( 'div', { class: 'sf-change-part' }, [ el( 'label', { class: 'sf-change-head' }, [ tick, el( 'span', { class: 'sf-reset-name', text: label } ), el( 'span', { class: 'sf-reset-count', text: total } ) ] ), ...body ] );
		};
		const tableBody = rows.map( ( t ) =>
			t.names.length
				? el( 'details', { class: 'sf-more' }, [ el( 'summary', { text: ( tables[ t.table ] || t.table ) + ': ' + counts( t.apply ) } ), el( 'ul', { class: 'sf-change-list' }, [ ...t.names.map( named ), ...more( sum( t.apply ), t.names.length ) ] ) ] )
				: el( 'p', { class: 'sf-change-line', text: ( tables[ t.table ] || sprintf( /* translators: %s: name of a database table */ __( 'Table %s', 'siteferry' ), t.table ) ) + ': ' + counts( t.apply ) } )
		);
		const tally = ( kind ) => plain.filter( ( f ) => f.kind === kind ).length;
		const side = ( value, label, note, on ) => {
			const radio = el( 'input', { type: 'radio', name: 'conflicts', value } );
			radio.checked = on;
			return el( 'label', { class: 'sf-choice' }, [ radio, el( 'span', { class: 'sf-choice-name', text: label } ), el( 'span', { class: 'sf-choice-note', text: note } ) ] );
		};
		const go = el( 'button', { type: 'submit', class: 'button button-primary', text: __( 'Back up, then bring them live', 'siteferry' ) } );
		const why = el( 'span', { class: 'sf-reset-why', 'aria-live': 'polite' } );
		const form = el( 'form', { class: 'sf-reset', novalidate: '' }, [
			el( 'h3', { class: 'sf-sub', text: __( 'What you changed in the copy', 'siteferry' ) } ),
			...[ ...found.stop, ...found.notes ].map( ( text ) => el( 'p', { text } ) ),
			el( 'div', { class: 'sf-reset-parts' }, [
				part( 'database', __( 'Pages, settings and other content', 'siteferry' ), hasRows, hasRows ? '' : __( 'none', 'siteferry' ), hasRows ? tableBody : [] ),
				part(
					'files',
					__( 'Plugins, themes and uploads', 'siteferry' ),
					hasFiles,
					hasFiles ? counts( [ tally( 'added' ), tally( 'changed' ), tally( 'deleted' ) ] ) : __( 'none', 'siteferry' ),
					plain.length ? [ el( 'ul', { class: 'sf-change-list' }, [ ...plain.slice( 0, LIST ).map( file ), ...more( plain.length, LIST ) ] ) ] : []
				),
			] ),
			...( both
				? [
						el( 'h3', { class: 'sf-sub', text: __( 'Changed on this site too', 'siteferry' ) } ),
						el( 'ul', { class: 'sf-change-list' }, [
							...bothRows.flatMap( ( t ) => ( t.conflicts.length ? [ ...t.conflicts.map( named ), ...more( sum( t.conflict ), t.conflicts.length ) ] : [ el( 'li', { text: ( tables[ t.table ] || t.table ) + ': ' + counts( t.conflict ) } ) ] ) ),
							...bothFiles.slice( 0, LIST ).map( file ),
							...more( bothFiles.length, LIST ),
						] ),
						el( 'div', { class: 'sf-choices', role: 'radiogroup', 'aria-label': __( 'Changed on this site too', 'siteferry' ) }, [
							side( 'live', __( 'Keep this site\'s version', 'siteferry' ), __( 'These stay as they are here.', 'siteferry' ), true ),
							side( 'copy', __( 'Take the copy\'s version', 'siteferry' ), __( 'What was changed here since the copy was made is replaced.', 'siteferry' ), false ),
						] ),
				  ]
				: [] ),
			el( 'p', { class: 'sf-reset-safe', text: __( 'SiteFerry makes a full backup first. Visitors see a short maintenance notice while the changes go live. You can undo it with one click for 7 days.', 'siteferry' ) } ),
			el( 'p', { class: 'sf-actions' }, [ go, why ] ),
		] );
		const picks = () => ( {
			database: form.querySelector( '[name="database"]' ).checked,
			files: form.querySelector( '[name="files"]' ).checked,
			conflicts: ( form.querySelector( '[name="conflicts"]:checked' ) || { value: 'live' } ).value,
		} );
		const sync = () => {
			const p = picks();
			const wins = p.conflicts === 'copy';
			const some = ( p.database && ( rows.length || ( wins && bothRows.length ) ) ) || ( p.files && ( plain.length || ( wins && bothFiles.length ) ) );
			go.disabled = ! some;
			why.textContent = some ? '' : p.database || p.files ? __( 'With these choices nothing changes on this site.', 'siteferry' ) : __( 'Tick what to bring over.', 'siteferry' );
		};
		form.addEventListener( 'change', sync );
		form.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			// eslint-disable-next-line no-alert
			if ( go.disabled || ! window.confirm( sprintf( /* translators: %s: the site's address */ __( 'Bring these changes to the live site %s?', 'siteferry' ), cfg.home ) ) ) {
				return;
			}
			go.disabled = true;
			try {
				const started = await api( 'POST', 'staging/push', { json: picks() } );
				store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
				await runPush( started.job.id, started.token );
			} catch ( error ) {
				sync();
				stagingResult( false, [ el( 'p', { text: error.message } ) ] );
			}
		} );
		sync();
		box.replaceChildren( form );
		box.hidden = false;
	}

	/** Runs a push to its end: compare again, backup (which can be cancelled), then the changes. */
	async function runPush( id, token ) {
		stagingBusy = true;
		$( 'siteferry-staging-changes' ).hidden = true;
		$( 'siteferry-staging-current' ).hidden = true;
		const view = progressView( 'siteferry-staging-progress', [ __( 'Staging copy', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
		view.start( __( 'Bringing the changes live...', 'siteferry' ) );
		try {
			const job = await driveJob( id, token, progressHandler( view ), view );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				view.finish( true, __( 'The changes are live', 'siteferry' ), [
					el( 'p', { text: __( 'Not what you wanted? "Undo" is at the top of the Backups tab for 7 days.', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions' }, [
						el( 'a', { class: 'button button-primary', href: cfg.home, target: '_blank', rel: 'noopener', text: __( 'View the site', 'siteferry' ) } ),
						button( __( 'Reload this page', 'siteferry' ), () => window.location.reload(), 'button' ),
					] ),
				] );
				renderUndo( ( await api( 'GET', 'status' ) ).undo );
			} else {
				const left = job.result && job.result.rollback_errors;
				view.finish( false, __( 'Stopped', 'siteferry' ), [
					el( 'p', { text: job.error || job.status } ),
					el( 'p', { text: left ? __( 'Not everything could be put back. See History for what is left and "Try again".', 'siteferry' ) : __( 'This site is as it was.', 'siteferry' ) } ),
				] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			stagingBusy = false;
			await loadStaging();
		}
	}

	// ------------------------------------------------------------ Change address

	let domainBusy = false;
	let domainCheck = null; // What the server said about the typed address.

	async function loadDomain() {
		const form = $( 'siteferry-domain-form' );
		const blocked = $( 'siteferry-domain-blocked' );
		let info;
		try {
			info = await api( 'GET', 'domain' );
		} catch ( error ) {
			info = { blockers: [ error.message ] };
		}
		blocked.hidden = ! info.blockers.length;
		blocked.replaceChildren( ...info.blockers.map( ( text ) => el( 'p', { text } ) ) );
		form.hidden = ! blocked.hidden;
		if ( info.home ) {
			$( 'siteferry-domain-label' ).textContent = sprintf( /* translators: %s: the site's present address */ __( 'The address is %s now. New address:', 'siteferry' ), info.home );
		}
		showDomainCheck( null );
	}

	/** Shows what a change would do (null: not checked yet), and sets the button to the next step. */
	function showDomainCheck( found ) {
		domainCheck = found;
		const box = $( 'siteferry-domain-found' );
		const go = $( 'siteferry-domain-go' );
		box.hidden = ! found;
		go.classList.toggle( 'sf-danger', !! found && ! found.reaches );
		go.disabled = false;
		if ( ! found ) {
			go.textContent = __( 'Check the new address', 'siteferry' );
			return;
		}
		const number = ( n ) => n.toLocaleString();
		const rows = sprintf( /* translators: 1: number of places, 2: number of database tables */ _n( 'The present address is used in %1$s place in %2$s of this site\'s tables.', 'The present address is used in %1$s places in %2$s of this site\'s tables.', found.rows, 'siteferry' ), ( found.whole ? '' : '≥ ' ) + number( found.rows ), number( found.tables ) );
		const nodes = [
			el( 'p', {}, [ el( 'strong', { text: found.reaches ? sprintf( /* translators: %s: an address */ __( '%s leads to this site.', 'siteferry' ), found.to ) : found.why } ) ] ),
			el( 'p', { text: rows } ),
			el( 'p', { text: __( 'You will need to log in again at the new address. You can undo the change for 7 days.', 'siteferry' ) } ),
		];
		if ( ! found.reaches ) {
			const sure = el( 'input', { type: 'checkbox', id: 'siteferry-domain-force' } );
			sure.addEventListener( 'change', () => ( go.disabled = ! sure.checked ) );
			nodes.push(
				el( 'p', { text: __( 'If you change it now, nobody can open the site or log in until the new address works. Without a login, only "wp siteferry undo" on the server brings the old address back.', 'siteferry' ) } ),
				el( 'p', {}, [ el( 'label', {}, [ sure, ' ' + __( 'Change it anyway', 'siteferry' ) ] ) ] )
			);
			go.disabled = true;
		}
		box.className = 'sf-result ' + ( found.reaches ? 'is-done' : 'is-failed' );
		box.replaceChildren( ...nodes );
		go.textContent = __( 'Change the address', 'siteferry' );
	}

	/** First checks the address, then changes it. */
	async function submitDomain( event ) {
		event.preventDefault();
		const go = $( 'siteferry-domain-go' );
		if ( domainBusy || go.disabled ) {
			return;
		}
		const checked = domainCheck;
		domainBusy = true;
		go.disabled = true;
		try {
			if ( ! checked ) {
				go.textContent = __( 'Checking...', 'siteferry' );
				showDomainCheck( await api( 'POST', 'domain/check', { json: { url: $( 'siteferry-domain-new' ).value } } ) );
				return;
			}
			const started = await api( 'POST', 'domain', { json: { url: checked.to, force: ! checked.reaches } } );
			remember( started.job, started.token );
			await runDomain( started.job.id, started.token );
		} catch ( error ) {
			showDomainCheck( null );
			notice( error.message, 'error' );
		} finally {
			domainBusy = false;
		}
	}

	async function runDomain( id, token ) {
		domainBusy = true;
		$( 'siteferry-domain-form' ).hidden = true;
		const view = progressView( 'siteferry-domain-progress' );
		view.start( __( 'Copying tables...', 'siteferry' ) );
		const again = () => el( 'p', { class: 'sf-actions' }, [ button( __( 'Back to the form', 'siteferry' ), () => {
			$( 'siteferry-domain-progress' ).hidden = true;
			loadDomain();
		}, 'button' ) ] );
		try {
			const job = await driveJob( id, token, progressHandler( view ), view );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				const done = job.result.domain;
				view.finish( true, sprintf( /* translators: %s: the site's new address */ __( 'The address is now %s', 'siteferry' ), done.to ), [
					el( 'p', { text: sprintf( /* translators: %s: a number */ _n( '%s place updated.', '%s places updated.', done.rows, 'siteferry' ), done.rows.toLocaleString() ) + ' ' + __( 'Clear caches and CDNs, and tell services that know the old address (Google Search Console, payment providers).', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions' }, [ el( 'a', { class: 'button button-primary', href: done.admin, text: __( 'Log in at the new address', 'siteferry' ) } ) ] ),
					...warningList( job ),
				] );
			} else {
				view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: job.error || job.status } ), el( 'p', { text: __( 'The site keeps its old address.', 'siteferry' ) } ), again() ] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ), again() ] );
		} finally {
			domainBusy = false;
		}
	}

	// ------------------------------------------------------------ Reset site

	let resetBusy = false;
	let resetInfo = null;

	/** What a reset would remove here. */
	async function loadReset() {
		const form = $( 'siteferry-reset-form' );
		const blocked = $( 'siteferry-reset-blocked' );
		try {
			resetInfo = await api( 'GET', 'reset' );
		} catch ( error ) {
			resetInfo = { blockers: [ error.message ] };
		}
		blocked.hidden = ! resetInfo.blockers.length;
		blocked.replaceChildren( ...resetInfo.blockers.map( ( text ) => el( 'p', { text } ) ) );
		form.hidden = blocked.hidden === false;
		if ( ! form.hidden ) {
			renderReset( resetInfo );
		}
	}

	/** One tick box of "Clean up parts": its name, how much there is, and what exactly goes. */
	function resetChoice( group, value, name, count, note, open ) {
		const box = el( 'input', { type: 'checkbox', name: group, value } );
		box.disabled = ! open;
		return el( 'label', { class: 'sf-reset-part' + ( open ? '' : ' is-empty' ) }, [
			box,
			el( 'span', { class: 'sf-reset-name', text: name } ),
			el( 'span', { class: 'sf-reset-count', text: count } ),
			...( note ? [ el( 'span', { class: 'sf-reset-note', text: note } ) ] : [] ),
		] );
	}

	/** What goes and what stays with "Start fresh", or with "Full wipe". */
	function renderResetLists( info, wipe ) {
		const c = info.counts;
		const gone = [
			c.posts && sprintf( /* translators: %s: a number */ _n( '%s post', '%s posts', c.posts, 'siteferry' ), c.posts.toLocaleString() ),
			c.pages && sprintf( /* translators: %s: a number */ _n( '%s page', '%s pages', c.pages, 'siteferry' ), c.pages.toLocaleString() ),
			c.comments && sprintf( /* translators: %s: a number */ _n( '%s comment', '%s comments', c.comments, 'siteferry' ), c.comments.toLocaleString() ),
			c.media && ! wipe && sprintf( /* translators: %s: a number */ _n( '%s item in the media library (its files stay in the uploads folder)', '%s items in the media library (their files stay in the uploads folder)', c.media, 'siteferry' ), c.media.toLocaleString() ),
			__( 'Menus, widgets, categories and all settings', 'siteferry' ),
		].filter( Boolean );
		if ( info.tables.length ) {
			gone.push( sprintf( /* translators: %s: a number */ _n( '%s table of plugins, with its data', '%s tables of plugins, with their data', info.tables.length, 'siteferry' ), info.tables.length.toLocaleString() ) );
		}
		if ( wipe ) {
			const n = info.wipe;
			if ( n.plugins.length ) {
				gone.push( sprintf( /* translators: 1: a number, 2: names of plugin folders */ _n( '%1$s plugin: %2$s', '%1$s plugins: %2$s', n.plugins.length, 'siteferry' ), n.plugins.length.toLocaleString(), n.plugins.join( ', ' ) ) );
			}
			if ( n.themes.length ) {
				gone.push( sprintf( /* translators: 1: a number, 2: names of theme folders */ _n( '%1$s theme: %2$s', '%1$s themes: %2$s', n.themes.length, 'siteferry' ), n.themes.length.toLocaleString(), n.themes.join( ', ' ) ) );
			}
			gone.push( __( 'The media library and everything else in the uploads folder', 'siteferry' ) );
		}
		if ( c.users ) {
			gone.push( sprintf( /* translators: %s: a number */ _n( '%s other user', '%s other users', c.users, 'siteferry' ), c.users.toLocaleString() ) );
		}
		const kept = [
			sprintf( /* translators: %s: the user's login name */ __( 'Your account (%s), as administrator', 'siteferry' ), info.user ),
			__( 'The site\'s name, address, language and time zone', 'siteferry' ),
			wipe
				? ''
				: c.active
				? sprintf( /* translators: %s: a number */ _n( 'All plugins and themes; %s plugin is switched off', 'All plugins and themes; %s plugins are switched off', c.active, 'siteferry' ), c.active.toLocaleString() )
				: __( 'All plugins and themes', 'siteferry' ),
			wipe ? sprintf( /* translators: %s: name of a theme */ __( 'The theme %s, which the site will use', 'siteferry' ), info.theme.name ) : sprintf( /* translators: %s: name of a theme */ __( 'The theme will be %s', 'siteferry' ), info.theme.name ),
			wipe ? __( 'Must-use plugins and other files your host put in wp-content', 'siteferry' ) : '',
			__( 'SiteFerry, its settings and all backups', 'siteferry' ),
		].filter( Boolean );
		$( 'siteferry-reset-gone' ).replaceChildren( ...gone.map( ( text ) => el( 'li', { text } ) ) );
		$( 'siteferry-reset-kept' ).replaceChildren( ...kept.map( ( text ) => el( 'li', { text } ) ) );
	}

	function renderReset( info ) {
		const c = info.counts;
		const nothing = __( 'none', 'siteferry' );
		const number = ( n ) => ( n ? n.toLocaleString() : nothing );
		$( 'siteferry-reset-form' ).querySelector( 'input[value="wipe"]' ).disabled = ! info.files; // Not where plugins may not be deleted.
		const list = ( names ) => names.join( ', ' );
		const locked = __( 'This site does not allow deleting plugins and themes.', 'siteferry' );
		$( 'siteferry-reset-parts' ).replaceChildren(
			resetChoice( 'part', 'comments', __( 'Comments', 'siteferry' ), number( c.comments ), __( 'Comments, pingbacks and trackbacks. Shop order notes and reviews stay.', 'siteferry' ), c.comments > 0 ),
			resetChoice( 'part', 'media', __( 'Media library', 'siteferry' ), number( c.media ), __( 'All images and files, and everything in the year folders of the uploads folder. Posts that use them will show gaps.', 'siteferry' ), true ),
			resetChoice( 'part', 'plugins', __( 'Unused plugins', 'siteferry' ), number( info.plugins.length ), info.files ? list( info.plugins ) : locked, info.files && info.plugins.length > 0 ),
			resetChoice( 'part', 'themes', __( 'Unused themes', 'siteferry' ), number( info.themes.length ), info.files ? list( info.themes ) : locked, info.files && info.themes.length > 0 ),
			resetChoice( 'part', 'temporary', __( 'Temporary data', 'siteferry' ), number( info.temporary ), __( 'Saved results (transients) that WordPress and plugins make again when they need them.', 'siteferry' ), info.temporary > 0 )
		);
		$( 'siteferry-reset-tables-box' ).hidden = ! info.tables.length;
		$( 'siteferry-reset-tables' ).replaceChildren(
			...info.tables.map( ( table ) =>
				resetChoice(
					'table',
					table.name,
					table.name,
					sprintf( /* translators: 1: number of rows, 2: a size, such as 3 MB */ _n( '%1$s row, %2$s', '%1$s rows, %2$s', table.rows, 'siteferry' ), table.rows.toLocaleString(), bytes( table.bytes ) ),
					'',
					true
				)
			)
		);
		$( 'siteferry-reset-confirm-label' ).textContent = sprintf( /* translators: %s: the site's name */ __( 'Type the site\'s name to confirm: %s', 'siteferry' ), info.name );
		$( 'siteferry-reset-confirm' ).value = '';
		syncReset();
	}

	/** What is chosen in the form. */
	function resetPicks() {
		const form = $( 'siteferry-reset-form' );
		const ticked = ( name ) => [ ...form.querySelectorAll( 'input[name="' + name + '"]:checked' ) ].map( ( box ) => box.value );
		const mode = form.querySelector( 'input[name="mode"]:checked' ).value;
		return { mode, parts: mode === 'clean' ? ticked( 'part' ) : [], tables: mode === 'clean' ? ticked( 'table' ) : [] };
	}

	/** The button works once something is chosen and the name is typed. */
	function syncReset() {
		if ( ! resetInfo || ! resetInfo.name ) {
			return;
		}
		const picks = resetPicks();
		const fresh = picks.mode !== 'clean';
		if ( fresh ) {
			renderResetLists( resetInfo, picks.mode === 'wipe' );
		}
		const plain = ( text ) => text.replace( /\s+/g, ' ' ).trim().toLowerCase();
		const chosen = fresh || picks.parts.length + picks.tables.length > 0;
		const named = plain( $( 'siteferry-reset-confirm' ).value ) === plain( resetInfo.name );
		$( 'siteferry-reset-fresh' ).hidden = ! fresh;
		$( 'siteferry-reset-clean' ).hidden = fresh;
		$( 'siteferry-reset-start' ).textContent = fresh ? ( picks.mode === 'wipe' ? __( 'Back up, then wipe the site', 'siteferry' ) : __( 'Back up, then reset the site', 'siteferry' ) ) : __( 'Back up, then clear these', 'siteferry' );
		$( 'siteferry-reset-start' ).disabled = resetBusy || ! chosen || ! named;
		$( 'siteferry-reset-why' ).textContent = ! chosen ? __( 'Tick what to clear.', 'siteferry' ) : named ? '' : __( 'Type the site\'s name first.', 'siteferry' );
		const count = $( 'siteferry-reset-tables-count' );
		count.hidden = ! picks.tables.length;
		count.textContent = picks.tables.length;
	}

	async function startReset( event ) {
		event.preventDefault();
		if ( resetBusy || $( 'siteferry-reset-start' ).disabled ) {
			return;
		}
		resetBusy = true;
		$( 'siteferry-reset-start' ).disabled = true;
		try {
			const started = await api( 'POST', 'reset', { json: { ...resetPicks(), confirm: $( 'siteferry-reset-confirm' ).value } } );
			store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
			await runReset( started.job.id, started.token );
		} catch ( error ) {
			resetBusy = false;
			syncReset();
			notice( error.message, 'error' );
		}
	}

	/** Runs a reset to its end: the backup (which can be cancelled), then the reset itself. */
	async function runReset( id, token ) {
		resetBusy = true;
		$( 'siteferry-reset-form' ).hidden = true;
		const view = progressView( 'siteferry-reset-progress', [ __( 'This site', 'siteferry' ), __( 'After the reset', 'siteferry' ) ] );
		view.start( __( 'Making a backup first...', 'siteferry' ) );
		const again = () => el( 'p', { class: 'sf-actions' }, [ button( __( 'Back to the form', 'siteferry' ), () => {
			$( 'siteferry-reset-progress' ).hidden = true;
			loadReset();
		}, 'button' ) ] );
		try {
			const job = await driveJob( id, token, progressHandler( view ), view );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				const fresh = job.result.reset.mode !== 'clean';
				view.finish( true, fresh ? __( 'The site starts fresh', 'siteferry' ) : __( 'Cleaned up', 'siteferry' ), [
					el( 'p', { text: __( 'Not what you wanted? "Undo" is at the top of the Backups tab for 7 days.', 'siteferry' ) } ),
					el( 'p', { class: 'sf-actions' }, [
						el( 'a', { class: 'button button-primary', href: cfg.home, target: '_blank', rel: 'noopener', text: __( 'View the site', 'siteferry' ) } ),
						button( __( 'Reload this page', 'siteferry' ), () => window.location.reload(), 'button' ),
					] ),
				] );
				const status = await api( 'GET', 'status' );
				renderUndo( status.undo );
			} else {
				const left = job.result && job.result.rollback_errors;
				view.finish( false, __( 'Stopped', 'siteferry' ), [
					el( 'p', { text: job.error || job.status } ),
					el( 'p', { text: left ? __( 'Not everything could be put back. See History for what is left and "Try again".', 'siteferry' ) : __( 'This site is as it was.', 'siteferry' ) } ),
					again(),
				] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ), again() ] );
		} finally {
			resetBusy = false;
		}
	}

	// ------------------------------------------------------------ After-move checklist

	let checklistBusy = false;

	const CHECK_TAGS = {
		ok: [ __( 'OK', 'siteferry' ), 'is-good' ],
		info: [ __( 'Info', 'siteferry' ), 'is-info' ],
		warn: [ __( 'Check', 'siteferry' ), 'is-warn' ],
		fail: [ __( 'Problem', 'siteferry' ), 'is-bad' ],
	};

	/** Runs the checks and shows them. */
	async function loadChecklist() {
		if ( checklistBusy ) {
			return;
		}
		const list = $( 'siteferry-checklist-list' );
		list.setAttribute( 'aria-busy', 'true' );
		$( 'siteferry-checklist-run' ).disabled = true;
		$( 'siteferry-checklist-summary' ).textContent = __( 'Checking...', 'siteferry' );
		try {
			const report = await api( 'GET', 'checklist' );
			renderChecklist( report );
			renderChecklistCard( report.card );
		} catch ( error ) {
			$( 'siteferry-checklist-summary' ).textContent = error.message;
		} finally {
			list.removeAttribute( 'aria-busy' );
			$( 'siteferry-checklist-run' ).disabled = false;
		}
	}

	function renderChecklist( report ) {
		const items = report.items || [];
		const open = items.filter( ( item ) => item.state === 'warn' || item.state === 'fail' ).length;
		const context = report.context;
		$( 'siteferry-checklist-summary' ).textContent =
			( context
				? sprintf(
						/* translators: 1: address the site was moved from, 2: when, such as today, 7:21 PM */
						__( 'Last move: from %1$s, %2$s.', 'siteferry' ),
						hostOf( context.from ),
						when( context.time, true )
				  ) + ' '
				: '' ) +
			( open
				? sprintf(
						/* translators: %d: number of checks that need a look */
						_n( '%d thing needs a look.', '%d things need a look.', open, 'siteferry' ),
						open
				  )
				: __( 'Everything checked looks fine.', 'siteferry' ) );
		$( 'siteferry-checklist-list' ).replaceChildren(
			...items.map( ( item ) => {
				const [ label, cls ] = CHECK_TAGS[ item.state ] || CHECK_TAGS.info;
				return el( 'li', { class: 'sf-check is-' + item.state }, [
					el( 'span', { class: 'sf-check-title', text: item.title } ),
					el( 'span', { class: 'sf-pv-tag ' + cls, text: label } ),
					el( 'p', { class: 'sf-check-detail', text: item.detail } ),
					...( item.fix ? [ el( 'p', { class: 'sf-check-fix' }, [ button( item.fix.label, () => runChecklistFix( item ), 'button button-small' ) ] ) ] : [] ),
				] );
			} )
		);
	}

	/** One fix: a quick change, or a search-and-replace job with progress. */
	async function runChecklistFix( item ) {
		if ( checklistBusy || ( item.fix.confirm && ! window.confirm( item.fix.confirm ) ) ) {
			return;
		}
		checklistBusy = true;
		$( 'siteferry-checklist-run' ).disabled = true;
		let started;
		try {
			started = await api( 'POST', 'checklist/fix/' + encodeURIComponent( item.id ) );
		} catch ( error ) {
			checklistBusy = false;
			$( 'siteferry-checklist-run' ).disabled = false;
			notice( error.message, 'error' );
			return;
		}
		if ( started.job ) {
			store.set( JOB_KEY, { id: started.job.id, type: started.job.type, token: started.token } );
			await runChecklistJob( started.job.id, started.token );
			return;
		}
		checklistBusy = false;
		notice( started.done, 'success' );
		await loadChecklist();
	}

	async function runChecklistJob( id, token ) {
		checklistBusy = true;
		const view = progressView( 'siteferry-checklist-progress', [ __( 'Old addresses', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
		view.start( __( 'Updating addresses...', 'siteferry' ) );
		try {
			const job = await driveJob( id, token, progressHandler( view ) );
			store.remove( JOB_KEY );
			if ( job.status === 'done' ) {
				const rows = job.result && job.result.checklist ? job.result.checklist.rows : 0;
				view.finish( true, __( 'Addresses updated', 'siteferry' ), [
					el( 'p', {
						text: sprintf(
							/* translators: %d: number of database rows changed */
							_n( '%d row changed.', '%d rows changed.', rows, 'siteferry' ),
							rows
						),
					} ),
					...warningList( job ),
				] );
			} else {
				view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: job.error || job.status } ) ] );
			}
		} catch ( error ) {
			view.finish( false, __( 'Stopped', 'siteferry' ), [ el( 'p', { text: error.message } ) ] );
		} finally {
			checklistBusy = false;
			$( 'siteferry-checklist-run' ).disabled = false;
			await loadChecklist();
		}
	}

	/** "Check the moved site" on the Backups tab, for two weeks after a move to a new address. */
	function renderChecklistCard( card ) {
		const box = $( 'siteferry-checklist-card' );
		if ( ! card || ! card.show || ! card.move ) {
			box.hidden = true;
			return;
		}
		box.replaceChildren(
			el( 'p', {}, [
				el( 'strong', { text: __( 'Check the moved site', 'siteferry' ) } ),
				' ' +
					sprintf(
						/* translators: 1: address the site was moved from, 2: when, such as today, 7:21 PM */
						__( 'This site came from %1$s %2$s. A short checklist finds old links, permalink, email and cache problems.', 'siteferry' ),
						hostOf( card.move.from ),
						when( card.move.time, true )
					),
			] ),
			el( 'p', { class: 'sf-actions' }, [
				button(
					__( 'Run the checklist', 'siteferry' ),
					() => toggleDrawer( 'checklist', true ),
					'button button-primary'
				),
				button( __( 'Dismiss', 'siteferry' ), dismissChecklistCard, 'button sf-quiet' ),
			] )
		);
		box.hidden = false;
	}

	async function dismissChecklistCard() {
		$( 'siteferry-checklist-card' ).hidden = true;
		try {
			await api( 'POST', 'checklist/dismiss' );
		} catch ( error ) {
			notice( error.message, 'error' );
		}
	}

	/**
	 * After a restore: offers to undo it, from the site as it was before (kept on this server for
	 * a few days), or else by restoring the safety backup made before it.
	 */
	function renderUndo( undo ) {
		const box = $( 'siteferry-undo' );
		if ( ! undo ) {
			box.hidden = true;
			return;
		}
		const moved = siteKey( undo.from ) !== siteKey( undo.to );
		const kinds = {
			/* translators: %s: when, such as today, 7:21 PM */
			fresh: [ __( 'Site reset %s.', 'siteferry' ), __( 'Undo this reset', 'siteferry' ) ],
			/* translators: %s: when, such as today, 7:21 PM */
			wipe: [ __( 'Site wiped %s.', 'siteferry' ), __( 'Undo this wipe', 'siteferry' ) ],
			/* translators: %s: when, such as today, 7:21 PM */
			clean: [ __( 'Site cleaned up %s.', 'siteferry' ), __( 'Undo this clean-up', 'siteferry' ) ],
			/* translators: %s: when, such as today, 7:21 PM */
			push: [ __( 'Staging copy brought live %s.', 'siteferry' ), __( 'Undo it', 'siteferry' ) ],
		};
		/* translators: %s: when, such as today, 7:21 PM */
		const [ happened, undoText ] = undo.kind === 'domain' ? [ '', __( 'Undo the change of address', 'siteferry' ) ] : kinds[ undo.kind ] || [ __( 'Restored %s.', 'siteferry' ), __( 'Undo this restore', 'siteferry' ) ];
		box.replaceChildren(
			el( 'p', {}, [
				el( 'strong', {
					text: undo.kind === 'domain'
						? sprintf(
								/* translators: 1: old address, 2: new address, 3: when, such as today, 7:21 PM */
								__( 'Address changed from %1$s to %2$s %3$s.', 'siteferry' ),
								undo.from,
								undo.to,
								when( undo.time, true )
						  )
						: moved
						? sprintf(
								/* translators: 1: address of the other site, 2: when, such as today, 7:21 PM */
								__( 'Moved %1$s here %2$s.', 'siteferry' ),
								hostOf( undo.from ),
								when( undo.time, true )
						  )
						: sprintf( happened, when( undo.time, true ) ),
				} ),
				' ' +
					( undo.kept
						? sprintf(
								/* translators: %s: a date, such as Dec 14 */
								__( 'The site as it was just before is kept on this server until %s. Changed your mind?', 'siteferry' ),
								new Date( undo.expires * 1000 ).toLocaleDateString( undefined, { month: 'short', day: 'numeric' } )
						  )
						: __( 'A safety backup of the site as it was just before is kept. Changed your mind?', 'siteferry' ) ),
			] ),
			el( 'p', { class: 'sf-actions' }, [
				button( undoText, ( event ) => ( undo.kept ? undoKept( undo, event.currentTarget ) : undoRestore( undo ) ), 'button button-primary' ),
				button( __( 'Keep it as it is', 'siteferry' ), () => dismissUndo( undo ), 'button sf-quiet' ),
			] )
		);
		box.hidden = false;
	}

	/** Puts back the site as it was before the last restore, from the copy kept on this server. */
	async function undoKept( undo, trigger ) {
		const address = undo.kind === 'domain';
		if ( ! window.confirm( address ? sprintf( /* translators: %s: the site's old address */ __( 'Undo the change of address? This site goes back to %s, and its content to how it was just before the change. Changes made since then are lost.', 'siteferry' ), undo.from ) : undo.kind === 'push' ? __( 'Undo bringing the staging copy live? The changed parts of this site go back to how they were just before it. Orders, comments and edits that came into them since then are lost.', 'siteferry' ) : undo.kind ? __( 'Undo the reset? This site goes back to how it was just before it. Changes made since then are lost.', 'siteferry' ) : __( 'Undo the last restore? This site goes back to how it was just before it, files and database. Changes made since then are lost.', 'siteferry' ) ) ) {
			return;
		}
		const box = $( 'siteferry-undo' );
		box.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = true ) );
		if ( trigger ) {
			trigger.textContent = __( 'Undoing…', 'siteferry' );
		}
		try {
			const done = await api( 'POST', 'undo/restore' );
			const left = done.left || [];
			box.replaceChildren(
				el( 'p', {}, [
					el( 'strong', { text: address ? __( 'The old address is back.', 'siteferry' ) : undo.kind === 'push' ? __( 'The changes from the staging copy are undone.', 'siteferry' ) : undo.kind ? __( 'Reset undone.', 'siteferry' ) : __( 'Restore undone.', 'siteferry' ) } ),
					' ' + __( 'This site is as it was just before it. You may need to log in again.', 'siteferry' ),
				] ),
				...( left.length
					? [
							el( 'p', { text: __( 'These did not come back:', 'siteferry' ) } ),
							el(
								'ul',
								{ class: 'sf-job-left' },
								left.map( ( item ) => el( 'li', { text: item } ) ).concat( done.more ? [ el( 'li', { text: sprintf( /* translators: %d: number of items */ __( 'And %d more (see the log in History).', 'siteferry' ), done.more ) } ) ] : [] )
							),
					  ]
					: [] ),
				el( 'p', { class: 'sf-actions' }, [ el( 'a', { class: 'button button-primary', href: address ? undo.from + '/wp-login.php' : cfg.loginUrl, text: __( 'Log in', 'siteferry' ) } ) ] )
			);
		} catch ( error ) {
			box.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = false ) );
			if ( trigger ) {
				trigger.textContent = undo.kind ? __( 'Undo', 'siteferry' ) : __( 'Undo this restore', 'siteferry' );
			}
			notice( error.message, 'error' );
		}
	}

	/** Opens the restore panel for the safety backup made before the last restore. */
	function undoRestore( undo ) {
		showTab( 'backups' );
		openRestore( {
			name: undo.safety,
			local: true,
			places: [],
			source: cfg.home,
			time: undo.time,
			/* translators: name of the safety backup; used inside sentences such as Restore this site to “the site before the last restore” */
			title: undo.kind === 'push' ? __( 'the site before the staging copy went live', 'siteferry' ) : undo.kind ? __( 'the site before the reset', 'siteferry' ) : __( 'the site before the last restore', 'siteferry' ),
			size: 0,
		} );
	}

	async function dismissUndo( undo ) {
		try {
			await api( 'POST', 'undo/dismiss' );
			$( 'siteferry-undo' ).hidden = true;
			notice(
				undo && undo.safety
					? __( 'Kept as it is. The safety backup stays in the list until you delete it.', 'siteferry' )
					: __( 'Kept as it is. The copy of the site as it was before is being removed.', 'siteferry' ),
				'success'
			);
		} catch ( error ) {
			notice( error.message, 'error' );
		}
	}

	/** Offers to resume (or cancel) a job that was running when the page was left. */
	async function checkActiveJob( given ) {
		let status;
		try {
			status = given || ( await api( 'GET', 'status' ) );
		} catch ( error ) {
			/* translators: %s: error message */
			notice( sprintf( __( 'SiteFerry cannot reach its REST API: %s', 'siteferry' ), error.message ), 'error' );
			return;
		}
		renderUndo( status.undo );
		renderChecklistCard( status.checklist );
		$( 'siteferry-review' ).hidden = ! status.review;
		renderUnfinished( status.uploads );
		const active = status.active;
		if ( ! active ) {
			const ended = store.get( JOB_KEY );
			store.remove( JOB_KEY );
			if ( ended && ALONE.includes( ended.type ) ) {
				showEndedFetch( ended );
			}
			return;
		}
		if ( active.origin === 'schedule' ) {
			watchScheduled( active ); // It runs by itself; the page only shows it.
			return;
		}
		const saved = store.get( JOB_KEY );
		const token = saved && saved.id === active.id ? saved.token : null;
		if ( active.type === 'fetch' ) {
			followFetch( active, token ); // Goes on by itself: nothing to resume.
			return;
		}
		if ( ALONE.includes( active.type ) ) {
			followBackup( active, token );
			return;
		}
		const what = JOB_NAMES[ active.type ] || __( 'A job', 'siteferry' );
		$( 'siteferry-active-text' ).textContent =
			sprintf(
				/* translators: 1: the kind of job, such as A backup, 2: date and time it started, 3: what it was doing */
				__( '%1$s started %2$s is not finished (%3$s).', 'siteferry' ),
				what,
				date( active.created ),
				active.progress.message || active.status
			) + ( token ? '' : ' ' + __( 'This browser did not start it, so it can only be cancelled here.', 'siteferry' ) );
		$( 'siteferry-active' ).hidden = false;
		$( 'siteferry-active-resume' ).hidden = ! token;
		$( 'siteferry-active-resume' ).onclick = async () => {
			$( 'siteferry-active' ).hidden = true;
			showTab( 'backups' );
			if ( active.type === 'check' ) {
				await runTransfer( active.id, token, __( 'Resuming...', 'siteferry' ) );
			} else if ( active.type === 'staging' || active.type === 'staging-delete' ) {
				toggleDrawer( 'staging', true );
				await runStaging( active.id, token, active.type === 'staging-delete' );
			} else if ( active.type === 'staging-compare' || active.type === 'staging-push' ) {
				stagingBusy = true; // Opening the tool shows this job.
				toggleDrawer( 'staging', true );
				await ( active.type === 'staging-push' ? runPush : runCompare )( active.id, token );
			} else if ( active.type === 'reset' ) {
				resetBusy = true; // Opening the tool shows this job, not the form.
				toggleDrawer( 'reset', true );
				await runReset( active.id, token );
			} else if ( active.type === 'domain' ) {
				domainBusy = true;
				toggleDrawer( 'domain', true );
				await runDomain( active.id, token );
			} else if ( active.type === 'checklist' ) {
				toggleDrawer( 'checklist', true );
				await runChecklistJob( active.id, token );
			} else {
				importJob = { id: active.id, token };
				restore = { item: null, mine: true, name: null, job: importJob, phase: active.status === 'waiting' ? 'check' : 'running', seq: 0 };
				setWording( true, '' );
				$( 'siteferry-restore-title' ).textContent = active.status === 'waiting' ? __( 'Restore a backup', 'siteferry' ) : __( 'Finishing the restore', 'siteferry' );
				$( 'siteferry-restore-advanced' ).hidden = true;
				$( 'siteferry-import-cancel' ).hidden = active.status !== 'waiting';
				setConfirm( false );
				openTask( 'siteferry-restore' );
				const view = progressView( 'siteferry-import-progress', [ __( 'Backup', 'siteferry' ), __( 'This site', 'siteferry' ) ] );
				view.start( __( 'Resuming...', 'siteferry' ) );
				await continueImport( view, 0 );
			}
		};
		$( 'siteferry-active-cancel' ).onclick = async () => {
			if ( await cancelJob( active.id, token ) ) {
				// (A restore stopped here also stops its safety backup and removes it.)
				$( 'siteferry-active' ).hidden = true;
				/* translators: %s: the kind of job, such as A backup */
				notice( sprintf( __( '%s was cancelled and its work undone.', 'siteferry' ), what ), 'success' );
			}
		};
	}

	function init() {
		if ( ! $( 'siteferry' ) ) {
			return;
		}
		document.querySelectorAll( '.siteferry .nav-tab, .siteferry [data-goto]' ).forEach( ( link ) =>
			link.addEventListener( 'click', ( event ) => {
				event.preventDefault();
				showTab( link.dataset.tab || link.dataset.goto );
			} )
		);
		$( 'siteferry-export-form' ).addEventListener( 'submit', startExport );
		$( 'siteferry-export-form' ).addEventListener( 'change', () => space && renderSpace() );
		$( 'siteferry-export-form' ).addEventListener( 'change', choicesChanged );
		$( 'siteferry-options-defaults' ).addEventListener( 'click', useDefaultChoices );
		$( 'siteferry-options-save' ).addEventListener( 'click', saveChoices );
		$( 'siteferry-options-toggle' ).addEventListener( 'click', () => toggleDrawer( 'options', true ) );
		$( 'siteferry-options-close' ).addEventListener( 'click', () => toggleDrawer( 'options', false ) );
		$( 'siteferry-options' ).addEventListener( 'click', ( event ) => {
			if ( event.target === event.currentTarget ) {
				toggleDrawer( 'options', false ); // A click beside the sheet.
			}
		} );
		if ( $( 'siteferry-domain-form' ) ) {
			$( 'siteferry-domain-form' ).addEventListener( 'submit', submitDomain );
			$( 'siteferry-domain-new' ).addEventListener( 'input', () => showDomainCheck( null ) );
		}
		if ( $( 'siteferry-reset-form' ) ) {
			$( 'siteferry-reset-form' ).addEventListener( 'submit', startReset );
			$( 'siteferry-reset-form' ).addEventListener( 'input', syncReset );
		}
		document.querySelectorAll( '.sf-tool' ).forEach( ( tool ) => tool.addEventListener( 'toggle', toolOpened ) );
		$( 'siteferry-task-back' ).addEventListener( 'click', leaveTask );
		$( 'siteferry-parked' ).addEventListener( 'click', showRestore );
		$( 'siteferry-show-all' ).addEventListener( 'click', () => {
			showAllRows = true;
			renderList();
		} );
		$( 'siteferry-checklist-run' ).addEventListener( 'click', () => loadChecklist() );
		if ( $( 'siteferry-access' ) ) {
			$( 'siteferry-access-form' ).addEventListener( 'submit', saveAccess );
			$( 'siteferry-access-rows' ).addEventListener( 'change', syncAccess );
		}
		$( 'siteferry-staging-form' ).addEventListener( 'submit', createStaging );
		if ( cfg.stagingOf ) {
			notice(
				sprintf(
					/* translators: %s: address of the live site */
					__( 'This is a staging copy of %s. SiteFerry\'s storage, schedule and backups before updates stay with the live site.', 'siteferry' ),
					cfg.stagingOf
				)
			);
		}
		$( 'siteferry-move-check' ).addEventListener( 'click', checkMoveKey );
		document.querySelectorAll( 'input[name=siteferry_move_mode]' ).forEach( ( input ) =>
			input.addEventListener( 'change', () => {
				moveModeChosen = true;
				setMoveMode( input.value );
			} )
		);
		$( 'siteferry-schedule-revert' ).addEventListener( 'click', fillScheduleForm );
		$( 'siteferry-schedule-form' ).addEventListener( 'submit', saveSchedule );
		$( 'siteferry-alert-test' ).addEventListener( 'click', () => changeAlerts( 'POST' ) );
		$( 'siteferry-alert-remove' ).addEventListener( 'click', () => changeAlerts( 'DELETE' ) );
		$( 'siteferry-schedule-form' ).addEventListener( 'change', syncScheduleForm );
		$( 'siteferry-schedule-form' ).addEventListener( 'change', ( event ) => {
			if ( event.target && event.target.name === 'encrypt' ) {
				passwordState.touched = true; // The user decided; the first-time default no longer applies.
			}
		} );
		const scheduleForm = $( 'siteferry-schedule-form' );
		scheduleForm.addEventListener( 'input', syncSaveBar );
		scheduleForm.addEventListener( 'change', syncSaveBar );
		if ( scheduleForm.querySelector( '[data-role=encrypt-advice]' ) ) {
			scheduleForm.querySelector( '[data-role=encrypt-advice-yes]' ).addEventListener( 'click', () => {
				scheduleForm.elements.encrypt.checked = true;
				passwordState.touched = true;
				syncScheduleForm();
				syncSaveBar();
				scheduleForm.elements.password.focus();
			} );
			scheduleForm.querySelector( '[data-role=encrypt-advice-no]' ).addEventListener( 'click', () => {
				passwordState.advise = false;
				syncScheduleForm();
				api( 'DELETE', 'schedule/password-advice' ).catch( () => {} );
			} );
			scheduleForm.querySelector( '[data-role=password-test-go]' ).addEventListener( 'click', testPassword );
			$( 'siteferry-password-test' ).addEventListener( 'keydown', ( event ) => {
				if ( event.key === 'Enter' ) {
					event.preventDefault(); // Not a schedule save.
					testPassword();
				}
			} );
		}
		// "Rate SiteFerry": the link opens the review form; any answer hides the question.
		const answerReview = ( answer ) => {
			$( 'siteferry-review' ).hidden = true;
			api( 'POST', 'review', { json: { answer } } ).catch( () => {} );
		};
		$( 'siteferry-review-rate' ).addEventListener( 'click', () => answerReview( 'rated' ) );
		$( 'siteferry-review-later' ).addEventListener( 'click', () => answerReview( 'later' ) );
		$( 'siteferry-review-never' ).addEventListener( 'click', () => answerReview( 'never' ) );
		if ( $( 'siteferry-password-reminder' ) ) {
			$( 'siteferry-password-reminder-test' ).addEventListener( 'click', showPasswordTest );
			$( 'siteferry-password-reminder-later' ).addEventListener( 'click', () => {
				$( 'siteferry-password-reminder' ).hidden = true;
				api( 'DELETE', 'schedule/password-reminder' ).catch( () => {} );
			} );
		}
		$( 'siteferry-schedule-keep' ).addEventListener( 'input', keepPreviewSoon );
		$( 'siteferry-schedule-keep' ).addEventListener( 'change', keepPreviewSoon );
		$( 'siteferry-schedule-run' ).addEventListener( 'click', runScheduleNow );
		$( 'siteferry-send-options' ).addEventListener( 'change', syncDeleteAfter );
		$( 'siteferry-export-form' ).querySelectorAll( 'input[name=format]' ).forEach( ( input ) => input.addEventListener( 'change', syncFormat ) );
		$( 'siteferry-tables' ).addEventListener( 'change', countLeftOutTables );
		if ( $( 'siteferry-encrypt' ) ) {
			$( 'siteferry-encrypt' ).addEventListener( 'change', syncFormat );
			// The storage choices are drawn once the storages are known: listen on the form.
			$( 'siteferry-export-form' ).addEventListener( 'change', ( event ) => {
				if ( event.target && event.target.name === 'send_to' ) {
					syncFormat();
				}
			} );
		}
		$( 'siteferry-file' ).addEventListener( 'change', onFileChosen );
		setUpDropZone();
		$( 'siteferry-link-form' ).addEventListener( 'submit', onLinkSubmitted );
		$( 'siteferry-drive-pick' ).addEventListener( 'click', importFromDrive );
		$( 'siteferry-backups-refresh' ).addEventListener( 'click', loadBackups );
		$( 'siteferry-search' ).addEventListener( 'input', ( event ) => {
			filter.text = event.target.value.trim();
			renderList();
		} );

		$( 'siteferry-confirm-check' ).addEventListener( 'change', ( event ) => {
			$( 'siteferry-confirm' ).disabled = ! event.target.checked;
		} );
		$( 'siteferry-confirm' ).addEventListener( 'click', confirmImport );
		$( 'siteferry-import-cancel' ).addEventListener( 'click', closeRestore );
		$( 'siteferry-restore-close' ).addEventListener( 'click', closeRestore );
		[ 'siteferry-replace-url', 'siteferry-include-mu', 'siteferry-include-dropins', 'siteferry-new-site' ].forEach( ( id ) => {
			$( id ).addEventListener( 'change', recheckSoon );
		} );
		$( 'siteferry-restore-what' ).addEventListener( 'change', () => {
			if ( restore ) {
				syncRestoreChoices();
				setWording( restore.mine, restore.host );
				recheckSoon();
			}
		} );
		$( 'siteferry-contents-close' ).addEventListener( 'click', closeContents );
		$( 'siteferry-compare-close' ).addEventListener( 'click', closeCompare );
		$( 'siteferry-timeline-toggle' ).addEventListener( 'click', () => setTimeline( ! timelineOn() ) );
		$( 'siteferry-contents-clear' ).addEventListener( 'click', clearPicks );
		$( 'siteferry-contents-restore' ).addEventListener( 'click', restorePicked );
		$( 'siteferry-jobs-refresh' ).addEventListener( 'click', loadJobs );

		// A restore check nobody confirmed would block the next backup: leaving the page cancels it.
		window.addEventListener( 'pagehide', () => {
			if ( restore && restore.job && ( restore.phase === 'check' || restore.phase === 'ready' ) ) {
				try {
					fetch( url( 'jobs/' + restore.job.id + '/cancel' ), {
						method: 'POST',
						keepalive: true,
						credentials: 'same-origin',
						headers: { 'X-WP-Nonce': cfg.nonce, 'X-SiteFerry-Job': restore.job.token },
					} );
				} catch ( error ) {}
				store.remove( JOB_KEY );
			}
		} );

		// One open "..." menu at a time; a click elsewhere closes it.
		document.addEventListener( 'toggle', ( event ) => {
			if ( event.target.classList && event.target.classList.contains( 'sf-menu' ) && event.target.open ) {
				closeMenus( event.target );
			}
		}, true );
		document.addEventListener( 'click', ( event ) => {
			if ( ! event.target.closest( '.sf-menu' ) ) {
				closeMenus();
			}
		} );
		document.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' ) {
				closeMenus();
			}
		} );

		document.querySelectorAll( '.siteferry-storage-form' ).forEach( ( form ) => {
			form.addEventListener( 'submit', saveStorage );
			if ( form.elements.preset ) {
				form.elements.preset.addEventListener( 'change', () => applyPreset( form, null ) );
				form.elements.region.addEventListener( 'input', () => applyPreset( form, form.elements.path_style.checked ) );
				form.querySelector( '[data-role=advanced]' ).addEventListener( 'click', () => {
					form.dataset.advanced = '1';
					applyPreset( form, form.elements.path_style.checked );
					form.elements.endpoint.focus();
				} );
			}
			form.querySelector( '[data-role=test]' ).addEventListener( 'click', () => testStorage( form ) );
			form.querySelector( '[data-role=remove]' ).addEventListener( 'click', () => removeStorage( form ) );
			const connect = form.querySelector( '[data-role=connect]' );
			if ( connect ) {
				connect.addEventListener( 'click', () => connectStorage( form ) );
				form.querySelector( '[data-role=disconnect]' ).addEventListener( 'click', () => disconnectStorage( form ) );
			}
			if ( form.elements.mode ) {
				form.elements.mode.addEventListener( 'change', () => {
					applyMode( form );
					const d = destination( form.dataset.destination );
					if ( d && d.oauth && d.oauth.connected && d.settings && d.settings.mode !== form.elements.mode.value ) {
						storageResult( form, null, [ el( 'p', { text: __( 'Saving or signing in this way replaces the current connection.', 'siteferry' ) } ) ] );
					}
				} );
			}
			if ( form.querySelector( '[data-role=pick]' ) ) {
				form.querySelector( '[data-role=pick]' ).addEventListener( 'click', () => pickDriveFolder( form ) );
				form.querySelector( '[data-role=unpick]' ).addEventListener( 'click', () => unpickDriveFolder( form ) );
				form.elements.folder.addEventListener( 'input', () => renderPlace( form ) );
				form.elements.split_mb.addEventListener( 'change', () => applyMode( form ) );
			}
			const copy = form.querySelector( '[data-role=copy]' );
			if ( copy ) {
				copy.addEventListener( 'click', () => {
					if ( navigator.clipboard ) {
						navigator.clipboard.writeText( copy.dataset.copy ).then( () => {
							copy.textContent = __( 'Copied', 'siteferry' );
						} );
					}
				} );
			}
		} );

		// The choices of "Back up now" this user made before (or the defaults).
		if ( choices ) {
			applyChoices( choices );
		}

		start();
	}

	/** The first look at the page: drawn at once from what came with it, or asked for if it did not. */
	async function start() {
		const hash = window.location.hash.replace( '#', '' );
		const back = !! new URLSearchParams( window.location.search ).get( 'oauth' );
		const loading = loadDestinations( Array.isArray( first.storage ) ? first.storage : null );
		if ( ! Array.isArray( first.storage ) ) {
			showTab( tabFor( hash ) || 'backups' );
			await loading;
		}
		const ready = useFirstBackups();
		const scheduled = loadSchedule( first.schedule || null );
		if ( ready ) {
			renderNowLine();
			renderList();
		} else {
			loadBackups();
		}
		if ( ! back && ! currentTab ) {
			showTab( tabFor( hash ) || 'backups' );
		}
		checkActiveJob( first.status || null );
		await scheduled;
		if ( back ) {
			await finishOauth();
		} else if ( hash && tabFor( hash ) !== hash ) {
			followHash( hash );
		}
		// Links to another part of the page (the WordPress menu, #history) and Back work without a reload.
		window.addEventListener( 'hashchange', () => followHash( window.location.hash.replace( '#', '' ) || 'backups' ) );
		// Back from another page, the browser may show this one as it was left.
		window.addEventListener( 'pageshow', ( event ) => {
			if ( event.persisted ) {
				loadBackups();
				checkActiveJob();
			}
		} );
	}

	// For tests and other scripts: the upload and hashing functions.
	window.SiteFerry = { uploadFile, sha256, sha256Fallback, openRestore };

	// The script comes after the page's markup, so there is nothing to wait for.
	if ( document.readyState === 'loading' && ! $( 'siteferry' ) ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
