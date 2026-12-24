<?php
/**
 * The SiteFerry admin page.
 *
 * @package SiteFerry
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace SiteFerry\Admin;

use SiteFerry\Requirements;
use SiteFerry\Rest\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * One menu page with the parts Backups, Automatic, Restore or move, Storage, Tools and History.
 *
 * The page is static markup; assets/admin.js drives it through the REST API (siteferry/v1).
 * Only administrators (manage_options) see it.
 */
final class Admin {

	const SLUG = 'siteferry';

	/** The maker's website (a plain link; nothing is loaded from it). */
	const MAKER_URL = 'https://xsofty.com/';

	/**
	 * Hooks the menu.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_init', array( self::class, 'pass_sign_in' ) );
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
	}

	/**
	 * A "Rate SiteFerry" link in SiteFerry's row on the Plugins screen.
	 *
	 * @param string[] $links Links under the plugin's description.
	 * @param string   $file  Plugin file.
	 * @return string[]
	 */
	public static function row_meta( $links, $file ): array {
		$links = (array) $links;
		if ( \SiteFerry\Plugin::basename() === $file ) {
			$links[] = self::rate_link( 'sf-rate-row' );
		}
		return $links;
	}

	/**
	 * A link to SiteFerry's review form, with five stars.
	 *
	 * @param string $class CSS class.
	 */
	public static function rate_link( string $class ): string {
		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( \SiteFerry\Review::URL ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html__( 'Rate SiteFerry', 'siteferry' )
			. ' <span aria-hidden="true" style="color:#f0b849">&#9733;&#9733;&#9733;&#9733;&#9733;</span>'
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'siteferry' ) . '</span></a>';
	}

	/**
	 * Adds the menu page and loads assets only there.
	 */
	public static function menu(): void {
		if ( is_multisite() && ! is_main_site() ) {
			return; // A network is backed up whole, from its main site.
		}
		$view     = is_multisite() ? 'manage_network_options' : \SiteFerry\Security\Caps::VIEW;
		$settings = is_multisite() ? 'manage_network_options' : \SiteFerry\Security\Caps::SETTINGS;
		// Bringing a site in: uploading needs one permission, importing or moving another.
		$restore = $settings;
		foreach ( is_multisite() ? array() : array( \SiteFerry\Security\Caps::BACKUP, \SiteFerry\Security\Caps::RESTORE ) as $cap ) {
			if ( current_user_can( $cap ) ) {
				$restore = $cap;
			}
		}
		$hook = add_menu_page(
			__( 'SiteFerry', 'siteferry' ),
			__( 'SiteFerry', 'siteferry' ),
			$view,
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-migrate',
			80
		);
		add_action( 'load-' . $hook, array( self::class, 'load' ) );
		// The first item is the page itself; the others open a part of it (the script follows the #).
		add_submenu_page( self::SLUG, __( 'Backups', 'siteferry' ), __( 'Backups', 'siteferry' ), $view, self::SLUG, array( self::class, 'render' ) );
		$parts = array(
			'schedule' => array( __( 'Automatic', 'siteferry' ), $settings ),
			'restore'  => array( __( 'Restore or move', 'siteferry' ), $restore ),
			'storage'  => array( __( 'Storage', 'siteferry' ), $view ),
			'tools'    => array( __( 'Tools', 'siteferry' ), $view ),
			'history'  => array( __( 'History', 'siteferry' ), $view ),
		);
		foreach ( $parts as $part => $item ) {
			add_submenu_page( self::SLUG, $item[0], $item[0], $item[1], 'admin.php?page=' . self::SLUG . '#' . $part );
		}
	}

	/**
	 * Enqueues the page's script and styles.
	 */
	public static function load(): void {
		$url = plugins_url( 'assets/', SITEFERRY_FILE );
		// The file time in the version makes browsers fetch changed files even within one release.
		$version = static function ( string $file ): string {
			$time = @filemtime( SITEFERRY_DIR . '/assets/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return SITEFERRY_VERSION . ( false === $time ? '' : '.' . $time );
		};
		// This page only (load-{page} hook): credit the maker in the admin footer.
		add_filter( 'admin_footer_text', array( self::class, 'footer_text' ) );
		wp_enqueue_style( 'siteferry-admin', $url . 'admin.css', array(), $version( 'admin.css' ) );
		wp_enqueue_script( 'siteferry-admin', $url . 'admin.js', array( 'wp-i18n' ), $version( 'admin.js' ), true );
		wp_set_script_translations( 'siteferry-admin', 'siteferry' ); // The page's texts, in the site's language.
		// WordPress removes "error" from the address bar before the script runs, so a refusal from
		// the OAuth provider is passed along here. Display only: nothing is saved from a GET.
		$oauth_error = isset( $_GET['oauth'], $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_add_inline_script(
			'siteferry-admin',
			'window.SiteFerryConfig = ' . wp_json_encode(
				array(
					'root'       => esc_url_raw( rest_url( Rest::NS . '/' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'home'       => home_url(),
					'compress'   => Requirements::can_compress(),
					'chunk'      => Rest::chunk_size(),
					'loginUrl'   => wp_login_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
					'oauthError' => $oauth_error,
					'network'    => is_multisite(), // A network is restored whole: no partial restore, no new address.
					'siteName'   => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ), // Default name of a backup folder in Google Drive.
					'choices'    => Choices::get( get_current_user_id() ),
					'stagingOf'  => self::staging_of(), // In a staging copy: the live site it copies.
					'caps'       => \SiteFerry\Security\Caps::mine(), // What this user may do (the server checks again).
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Footer text on the SiteFerry page.
	 */
	public static function footer_text(): string {
		// The logo ships with the plugin; nothing is loaded from elsewhere.
		return '<a class="sf-credit" href="' . esc_url( self::MAKER_URL ) . '" target="_blank" rel="noopener noreferrer">'
			. '<span class="sf-credit-by">' . esc_html__( 'Plugin by', 'siteferry' ) . '</span>'
			. '<img src="' . esc_url( plugins_url( 'assets/images/xsofty-logo.svg', SITEFERRY_FILE ) ) . '" alt="Xsofty" width="80" height="26" decoding="async">'
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'siteferry' ) . '</span>'
			. '</a>'
			. '<span class="sf-rate-footer">' . esc_html__( 'Enjoying SiteFerry?', 'siteferry' ) . ' ' . self::rate_link( 'sf-rate-link' ) . '</span>';
	}

	/**
	 * Prints the page.
	 */
	public static function render(): void {
		if ( ! \SiteFerry\Security\Caps::can( \SiteFerry\Security\Caps::VIEW ) ) {
			wp_die( esc_html__( 'You do not have permission to use SiteFerry.', 'siteferry' ) );
		}
		$tabs = array(
			'backups'  => array( __( 'Backups', 'siteferry' ), 'backup' ),
			'schedule' => array( __( 'Automatic', 'siteferry' ), 'clock' ),
			'restore'  => array( __( 'Restore or move', 'siteferry' ), 'migrate' ),
			'storage'  => array( __( 'Storage', 'siteferry' ), 'cloud' ),
			'tools'    => array( __( 'Tools', 'siteferry' ), 'admin-tools' ),
			'activity' => array( __( 'History', 'siteferry' ), 'list-view' ),
		);
		$mine        = \SiteFerry\Security\Caps::mine();
		if ( empty( $mine['settings'] ) ) {
			unset( $tabs['schedule'] );
			if ( empty( $mine['backup'] ) && empty( $mine['restore'] ) ) {
				unset( $tabs['restore'] );
			}
		}
		$whole_parts = array(
			'exclude_media'   => __( 'Media library (uploads)', 'siteferry' ),
			'exclude_plugins' => __( 'Plugins', 'siteferry' ),
			'exclude_themes'  => __( 'Themes', 'siteferry' ),
		);
		$clutter     = array(
			'exclude_inactive_plugins' => array( __( 'Inactive plugins', 'siteferry' ), false ),
			'exclude_inactive_themes'  => array( __( 'Inactive themes', 'siteferry' ), false ),
			'exclude_cache'            => array( __( 'Cache folders', 'siteferry' ), true ),
			'exclude_spam_comments'    => array( __( 'Spam comments', 'siteferry' ), false ),
			'exclude_revisions'        => array( __( 'Post revisions', 'siteferry' ), false ),
		);
		$host        = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$port        = wp_parse_url( home_url(), PHP_URL_PORT );
		$host       .= $port ? ':' . $port : '';
		?>
		<?php
		// What this user may not do is hidden (the server refuses it anyway).
		$siteferry_hide = array();
		foreach ( \SiteFerry\Security\Caps::mine() as $siteferry_cap => $siteferry_can ) {
			if ( ! $siteferry_can ) {
				$siteferry_hide[] = 'sf-no-' . $siteferry_cap;
			}
		}
		?>
		<div class="wrap siteferry <?php echo esc_attr( implode( ' ', $siteferry_hide ) ); ?>" id="siteferry">
			<header class="sf-head">
				<h1 class="sf-mark">
					<svg class="sf-mark-icon" viewBox="0 0 32 20" aria-hidden="true" focusable="false"><path d="M9 3h9l3 5H6z"/><path d="M1 9h30l-4 8H5z"/></svg>
					<?php esc_html_e( 'SiteFerry', 'siteferry' ); ?>
				</h1>
				<a class="sf-by" href="<?php echo esc_url( self::MAKER_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'by xsofty', 'siteferry' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteferry' ); ?></span></a>
				<span class="sf-fact-host"><?php echo esc_html( $host ); ?></span>
			</header>

			<nav class="nav-tab-wrapper sf-tabs" aria-label="<?php esc_attr_e( 'SiteFerry sections', 'siteferry' ); ?>">
				<?php foreach ( $tabs as $id => list( $label, $icon ) ) : ?>
					<a href="#<?php echo esc_attr( $id ); ?>" class="nav-tab" data-tab="<?php echo esc_attr( $id ); ?>"><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?><?php if ( 'schedule' === $id ) : ?><span class="sf-tab-state" id="siteferry-schedule-state" hidden></span><?php endif; ?></a>
				<?php endforeach; ?>
			</nav>
			<hr class="wp-header-end">

			<div id="siteferry-notice" class="sf-notice" role="status" hidden></div>
			<div id="siteferry-active" class="sf-active" hidden>
				<p class="sf-active-text" id="siteferry-active-text"></p>
				<p class="sf-active-actions">
					<button type="button" class="button button-primary" id="siteferry-active-resume" hidden><?php esc_html_e( 'Resume', 'siteferry' ); ?></button>
					<button type="button" class="button" id="siteferry-active-cancel"><?php esc_html_e( 'Cancel it', 'siteferry' ); ?></button>
				</p>
			</div>
			<button type="button" class="sf-parked" id="siteferry-parked" hidden><span class="sf-parked-dot" aria-hidden="true"></span><span><?php esc_html_e( 'A restore is in progress', 'siteferry' ); ?></span><strong><?php esc_html_e( 'Show it', 'siteferry' ); ?></strong></button>
			<div class="sf-progress" id="siteferry-job-progress" hidden></div>

			<div class="sf-task" id="siteferry-task" hidden>
				<button type="button" class="sf-back" id="siteferry-task-back"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span id="siteferry-task-back-label"><?php esc_html_e( 'Back', 'siteferry' ); ?></span></button>

				<div class="sf-card sf-contents" id="siteferry-contents" hidden tabindex="-1" aria-labelledby="siteferry-contents-title">
					<div class="sf-restore-head">
						<h2 class="sf-card-title" id="siteferry-contents-title"></h2>
						<button type="button" class="sf-notice-close" id="siteferry-contents-close" aria-label="<?php esc_attr_e( 'Close', 'siteferry' ); ?>">&times;</button>
					</div>
					<?php if ( is_multisite() ) : ?>
						<p class="sf-lead"><?php esc_html_e( 'Browse the backup, download single files, or restore one file or one post or page of the main site on its own. Larger parts cannot be restored on their own here: a network is restored whole.', 'siteferry' ); ?></p>
					<?php else : ?>
						<p class="sf-lead"><?php esc_html_e( 'Browse the backup and download single files from it, restore one file or one post or page straight away (with an undo), or tick parts of it to restore only those: the database or single tables, all files or single folders.', 'siteferry' ); ?></p>
					<?php endif; ?>
					<nav class="sf-crumbs" id="siteferry-contents-crumbs" aria-label="<?php esc_attr_e( 'Folder in the backup', 'siteferry' ); ?>"></nav>
					<div class="sf-result" id="siteferry-contents-result" role="status" hidden></div>
					<div class="sf-contents-body" id="siteferry-contents-body" aria-live="polite"></div>
					<div class="sf-contents-foot" id="siteferry-contents-foot" hidden>
						<p class="sf-contents-picked" id="siteferry-contents-picked"></p>
						<p class="sf-actions">
							<button type="button" class="button sf-quiet" id="siteferry-contents-clear"><?php esc_html_e( 'Clear', 'siteferry' ); ?></button>
							<button type="button" class="button button-primary" id="siteferry-contents-restore"><?php esc_html_e( 'Restore only these', 'siteferry' ); ?></button>
						</p>
					</div>
				</div>

				<div class="sf-card sf-compare" id="siteferry-compare" hidden tabindex="-1" aria-labelledby="siteferry-compare-title">
					<div class="sf-restore-head">
						<h2 class="sf-card-title" id="siteferry-compare-title"><?php esc_html_e( 'Compare two backups', 'siteferry' ); ?></h2>
						<button type="button" class="sf-notice-close" id="siteferry-compare-close" aria-label="<?php esc_attr_e( 'Close', 'siteferry' ); ?>">&times;</button>
					</div>
					<div class="sf-compare-body" id="siteferry-compare-body" aria-live="polite"></div>
				</div>

				<div class="sf-card sf-restore" id="siteferry-restore" hidden tabindex="-1" aria-labelledby="siteferry-restore-title">
					<div class="sf-restore-head">
						<h2 class="sf-card-title" id="siteferry-restore-title"></h2>
						<button type="button" class="sf-notice-close" id="siteferry-restore-close" aria-label="<?php esc_attr_e( 'Close', 'siteferry' ); ?>">&times;</button>
					</div>
					<p class="sf-lead" id="siteferry-restore-lead"></p>
					<div class="sf-crossing" id="siteferry-crossing" hidden></div>
					<div class="sf-progress" id="siteferry-import-progress" hidden></div>
					<table class="sf-facts-table" id="siteferry-inspection" hidden><tbody id="siteferry-inspection-rows"></tbody></table>
					<ul id="siteferry-inspection-warnings" class="sf-warnings"></ul>
					<section class="sf-preview" id="siteferry-preview" aria-labelledby="siteferry-preview-title" hidden></section>
					<details class="sf-more" id="siteferry-restore-advanced">
						<summary><?php esc_html_e( 'Advanced', 'siteferry' ); ?></summary>
						<fieldset class="sf-checks sf-restore-what" id="siteferry-restore-what">
							<legend><?php esc_html_e( 'What to restore', 'siteferry' ); ?></legend>
							<label><input type="radio" name="siteferry_restore_what" value="all" checked> <?php esc_html_e( 'Everything', 'siteferry' ); ?></label>
							<label><input type="radio" name="siteferry_restore_what" value="database"> <?php esc_html_e( 'Only the database (posts, pages, settings, users)', 'siteferry' ); ?></label>
							<label><input type="radio" name="siteferry_restore_what" value="files"> <?php esc_html_e( 'Only the files (plugins, themes, media and the rest of wp-content)', 'siteferry' ); ?></label>
							<label id="siteferry-restore-what-chosen" hidden><input type="radio" name="siteferry_restore_what" value="chosen"> <span id="siteferry-restore-what-label"></span></label>
							<span class="description"><?php esc_html_e( 'To restore single plugins, themes, folders or tables, use "Browse files" in the backup\'s menu.', 'siteferry' ); ?></span>
						</fieldset>
						<p class="sf-field" id="siteferry-replace-url-row">
							<label for="siteferry-replace-url"><?php esc_html_e( 'Site address after restoring', 'siteferry' ); ?></label>
							<input type="url" class="regular-text" id="siteferry-replace-url" placeholder="<?php echo esc_attr( home_url() ); ?>">
							<span class="description"><?php esc_html_e( 'Leave empty to keep this site\'s address. Links inside the content are changed to match.', 'siteferry' ); ?></span>
						</p>
						<p id="siteferry-include-mu-row"><label><input type="checkbox" id="siteferry-include-mu"> <?php esc_html_e( 'Also copy must-use plugins', 'siteferry' ); ?></label></p>
						<p id="siteferry-include-dropins-row"><label><input type="checkbox" id="siteferry-include-dropins"> <?php esc_html_e( 'Also copy server-specific drop-ins (object-cache.php, advanced-cache.php, db.php)', 'siteferry' ); ?></label></p>
						<p class="description" id="siteferry-restore-whole-note" hidden><?php esc_html_e( 'A network is restored whole, and it keeps the address set in wp-config.php.', 'siteferry' ); ?></p>
					</details>
					<p class="sf-field" id="siteferry-new-site-row" hidden>
						<label for="siteferry-new-site"><?php esc_html_e( 'Add as a new site of this network, named', 'siteferry' ); ?></label>
						<input type="text" class="regular-text" id="siteferry-new-site" spellcheck="false" autocomplete="off" maxlength="63">
						<span class="description"><?php esc_html_e( 'This single-site backup becomes a new site of the network: its folder name, or its subdomain on a subdomain network. Nothing of the network is replaced. Users whose e-mail address the network already has are matched to those users (their passwords and rights stay); the others are added with their own passwords.', 'siteferry' ); ?></span>
					</p>
					<p class="sf-safety" id="siteferry-safety-row" hidden>
						<label><input type="checkbox" id="siteferry-safety"> <strong><?php esc_html_e( 'Also save this site as a backup file first', 'siteferry' ); ?></strong></label>
						<span class="description"><?php esc_html_e( 'Not needed to undo: what the restore replaces is kept on this server for 7 days, and "Undo this restore" puts it back in seconds. A backup file can also be restored elsewhere, but it takes about as long as a normal backup.', 'siteferry' ); ?></span>
					</p>
					<p class="sf-caution" id="siteferry-confirm-row" hidden><label><input type="checkbox" id="siteferry-confirm-check"> <span id="siteferry-confirm-text"></span></label></p>
					<p class="sf-actions sf-restore-actions">
						<button type="button" class="button button-large" id="siteferry-import-cancel"><?php esc_html_e( 'Cancel', 'siteferry' ); ?></button>
						<button type="button" class="button button-primary button-large sf-danger" id="siteferry-confirm" disabled><?php esc_html_e( 'Restore now', 'siteferry' ); ?></button>
					</p>
				</div>
			</div>

			<section class="siteferry-panel" data-panel="backups" hidden>
				<div class="sf-reminder" id="siteferry-password-reminder" role="status" hidden>
					<p><strong><?php esc_html_e( 'Do you still know your backup password?', 'siteferry' ); ?></strong> <?php esc_html_e( 'Your automatic backups are protected with it, and they cannot be restored without it. Test it now and then.', 'siteferry' ); ?></p>
					<p class="sf-actions">
						<button type="button" class="button" id="siteferry-password-reminder-test"><?php esc_html_e( 'Test it', 'siteferry' ); ?></button>
						<button type="button" class="button-link" id="siteferry-password-reminder-later"><?php esc_html_e( 'Remind me next month', 'siteferry' ); ?></button>
					</p>
				</div>
				<div class="sf-undo" id="siteferry-undo" role="status" hidden></div>
				<div class="sf-undo sf-checklist-card" id="siteferry-checklist-card" role="status" hidden></div>

				<div class="sf-harbour" id="siteferry-harbour">
					<svg class="sf-chart" viewBox="0 0 600 260" preserveAspectRatio="xMaxYMid slice" aria-hidden="true" focusable="false"><path d="M600 24C520 10 470 60 400 52S300 96 250 150s-120 60-180 110"/><path d="M600 62C530 48 486 92 420 88s-96 40-136 82-90 60-130 90"/><path d="M600 104c-60-12-100 22-156 22s-86 34-116 64-60 46-84 70"/><path d="M600 150c-50-8-84 14-126 18s-70 26-92 48-36 32-50 44"/><path d="M600 198c-38-4-64 8-94 14s-46 20-60 48"/></svg>
					<div class="sf-harbour-main">
						<h2 class="sf-harbour-title" id="siteferry-headline"><?php esc_html_e( 'Backups', 'siteferry' ); ?></h2>
						<p class="sf-harbour-lead" id="siteferry-summary"></p>
						<div class="sf-now">
							<button type="submit" form="siteferry-export-form" class="button sf-btn sf-btn-now" id="siteferry-backup-now"><span class="dashicons dashicons-backup" aria-hidden="true"></span><span class="sf-btn-label"><?php esc_html_e( 'Back up now', 'siteferry' ); ?></span></button>
							<button type="button" class="button sf-btn sf-btn-ghost" id="siteferry-options-toggle" aria-haspopup="dialog" aria-controls="siteferry-options"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e( 'Options', 'siteferry' ); ?></button>
						</div>
						<p class="sf-now-line" id="siteferry-now-line" aria-live="polite"></p>
					</div>
					<div class="sf-lights" id="siteferry-lights" role="group" aria-label="<?php esc_attr_e( 'Where your backups are', 'siteferry' ); ?>"></div>
					<p class="sf-schedule-line" id="siteferry-schedule-line" hidden></p>
				</div>

				<div class="sf-card sf-card-flush sf-list-card">
					<div class="sf-list-head">
						<h2 class="sf-card-title"><?php esc_html_e( 'Your backups', 'siteferry' ); ?></h2>
						<span class="sf-list-tools">
							<span class="sf-list-summary" id="siteferry-backups-summary" role="status"></span>
							<button type="button" class="button sf-quiet sf-quiet-small" id="siteferry-timeline-toggle" aria-expanded="false" aria-controls="siteferry-timeline" hidden><span class="dashicons dashicons-chart-line" aria-hidden="true"></span> <?php esc_html_e( 'Timeline', 'siteferry' ); ?></button>
							<button type="button" class="button sf-quiet sf-quiet-small" id="siteferry-backups-refresh"><?php esc_html_e( 'Refresh', 'siteferry' ); ?></button>
						</span>
					</div>
					<div class="sf-timeline" id="siteferry-timeline" hidden>
						<div class="sf-timeline-scroll" id="siteferry-timeline-scroll"></div>
						<p class="sf-timeline-legend" id="siteferry-timeline-legend"></p>
					</div>
				<div class="sf-filter" id="siteferry-filter" hidden>
					<label class="screen-reader-text" for="siteferry-search"><?php esc_html_e( 'Search backups', 'siteferry' ); ?></label>
					<input type="search" id="siteferry-search" placeholder="<?php esc_attr_e( 'Search names, notes, tags and file names', 'siteferry' ); ?>">
					<div class="sf-tag-filter" id="siteferry-tag-filter" role="group" aria-label="<?php esc_attr_e( 'Show only backups with this tag', 'siteferry' ); ?>"></div>
				</div>
					<ul class="sf-list" id="siteferry-backups"></ul>
					<p class="sf-more-rows" id="siteferry-more-rows" hidden><button type="button" class="button sf-quiet" id="siteferry-show-all"></button></p>
				</div>
				<div class="sf-reminder sf-review" id="siteferry-review" role="status" hidden>
					<p><strong><?php esc_html_e( 'Is SiteFerry working well for you?', 'siteferry' ); ?></strong> <?php esc_html_e( 'A short review on WordPress.org helps other people find it. It takes a minute.', 'siteferry' ); ?></p>
					<p class="sf-actions">
						<a class="button button-primary" id="siteferry-review-rate" href="<?php echo esc_url( \SiteFerry\Review::URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Rate SiteFerry', 'siteferry' ); ?> <span aria-hidden="true">&#9733;&#9733;&#9733;&#9733;&#9733;</span><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siteferry' ); ?></span></a>
						<button type="button" class="button" id="siteferry-review-later"><?php esc_html_e( 'Maybe later', 'siteferry' ); ?></button>
						<button type="button" class="button-link" id="siteferry-review-never"><?php esc_html_e( "Don't ask again", 'siteferry' ); ?></button>
					</p>
				</div>
			</section>

			<section class="siteferry-panel" data-panel="schedule" hidden>
				<?php self::render_schedule( $whole_parts, $clutter ); ?>
			</section>

			<section class="siteferry-panel" data-panel="restore" hidden>
				<div class="sf-page-head">
					<h2 class="sf-page-title"><?php esc_html_e( 'Restore this site, or move another one here', 'siteferry' ); ?></h2>
					<p class="sf-lead"><?php esc_html_e( 'Bring in a backup from anywhere. SiteFerry checks it and shows what would change; nothing on this site changes until you confirm.', 'siteferry' ); ?> <a href="#backups" data-goto="backups"><?php esc_html_e( 'Backups already in your list', 'siteferry' ); ?></a></p>
				</div>

				<div class="sf-progress" id="siteferry-upload-progress" hidden></div>

				<div class="sf-sources" id="siteferry-from-link">
					<section class="sf-card sf-source sf-source-file" id="siteferry-upload" aria-labelledby="siteferry-source-file">
						<h3 class="sf-card-title" id="siteferry-source-file"><?php esc_html_e( 'Restore from a file', 'siteferry' ); ?></h3>
						<input type="file" id="siteferry-file" class="sf-file-input" multiple>
						<label for="siteferry-file" class="sf-drop" id="siteferry-drop">
							<span class="dashicons dashicons-upload" aria-hidden="true"></span>
							<span class="sf-drop-main"><?php esc_html_e( 'Drop a backup file here, or choose one', 'siteferry' ); ?></span>
							<span class="sf-drop-note"><?php esc_html_e( 'SiteFerry .tar and .tar.gz, or All-in-One WP Migration .wpress (without a password). Large files upload in pieces.', 'siteferry' ); ?></span>
						</label>
						<p id="siteferry-unfinished-uploads" class="description" hidden></p>
					</section>

					<section class="sf-card sf-source sf-source-drive" id="siteferry-drive" data-needs="restore" aria-labelledby="siteferry-source-drive">
						<h3 class="sf-card-title" id="siteferry-source-drive"><span class="dashicons dashicons-google" aria-hidden="true"></span><?php esc_html_e( 'Import from Google Drive', 'siteferry' ); ?></h3>
						<p class="sf-source-note" id="siteferry-drive-note"><?php esc_html_e( 'Sign in with Google, pick the backup, and it comes straight to this server. Nothing passes through your computer.', 'siteferry' ); ?></p>
						<ul class="sf-found" id="siteferry-drive-found" aria-live="polite" hidden></ul>
						<p class="sf-actions">
							<button type="button" class="button button-primary sf-btn" id="siteferry-drive-pick"><?php esc_html_e( 'Import from Google Drive', 'siteferry' ); ?></button>
						</p>
						<p class="sf-row-error" id="siteferry-drive-error" role="alert" hidden></p>
					</section>

					<section class="sf-card sf-source sf-source-link" data-needs="restore" aria-labelledby="siteferry-source-link">
						<h3 class="sf-card-title" id="siteferry-source-link"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><?php esc_html_e( 'Import from a link', 'siteferry' ); ?></h3>
						<form id="siteferry-link-form" class="sf-link-form" novalidate>
							<p class="sf-source-note" id="siteferry-link-note"><?php esc_html_e( 'A Google Drive or Dropbox link shared with "Anyone with the link", or a direct link to the file. The link is not kept.', 'siteferry' ); ?></p>
							<label for="siteferry-link" class="screen-reader-text"><?php esc_html_e( 'Link to the backup file', 'siteferry' ); ?></label>
							<div class="sf-link-row">
								<input type="url" id="siteferry-link" class="sf-link-input" inputmode="url" autocomplete="off" spellcheck="false" placeholder="https://drive.google.com/file/d/…" aria-describedby="siteferry-link-note">
								<button type="submit" class="button sf-btn" id="siteferry-link-go"><?php esc_html_e( 'Download and check', 'siteferry' ); ?></button>
							</div>
						</form>
					</section>
				</div>

				<section class="sf-card sf-move" id="siteferry-move" data-needs="settings" aria-labelledby="siteferry-move-title">
					<h3 class="sf-card-title" id="siteferry-move-title"><?php esc_html_e( 'Move a site straight from server to server', 'siteferry' ); ?></h3>
					<p class="sf-lead"><?php esc_html_e( 'With SiteFerry on both sites. Start on the new site: it makes a key for the old one.', 'siteferry' ); ?></p>
					<div class="sf-choices" role="radiogroup" aria-label="<?php esc_attr_e( 'Which site is this?', 'siteferry' ); ?>">
						<label class="sf-choice">
							<input type="radio" name="siteferry_move_mode" value="receive" checked>
							<span class="sf-choice-name"><?php esc_html_e( 'Receive a site here', 'siteferry' ); ?></span>
							<span class="sf-choice-note"><?php esc_html_e( 'This is the new site: make a key for the old one.', 'siteferry' ); ?></span>
						</label>
						<label class="sf-choice">
							<input type="radio" name="siteferry_move_mode" value="send">
							<span class="sf-choice-name"><?php esc_html_e( 'Send this site to another server', 'siteferry' ); ?></span>
							<span class="sf-choice-note"><?php esc_html_e( 'This is the old site: paste the key from the new one.', 'siteferry' ); ?></span>
						</label>
					</div>
					<div class="sf-move-half" id="siteferry-move-send" hidden>
						<ol class="sf-steps">
							<li><?php esc_html_e( 'On the new site, install SiteFerry, open "Restore or move", choose "Receive a site here" and click "Make a key".', 'siteferry' ); ?></li>
							<li><?php esc_html_e( 'Paste that key below and click "Check the key".', 'siteferry' ); ?></li>
							<li><?php esc_html_e( 'Click "Move this site there". This site is backed up, encrypted with the key and sent straight to the new site; nothing passes through your computer, and nothing changes here.', 'siteferry' ); ?></li>
							<li><?php esc_html_e( 'On the new site, click "Move it here" to finish.', 'siteferry' ); ?></li>
						</ol>
						<p class="sf-field">
							<label for="siteferry-move-key"><?php esc_html_e( 'Key from the new site', 'siteferry' ); ?></label>
							<textarea id="siteferry-move-key" rows="3" spellcheck="false" autocomplete="off"></textarea>
						</p>
						<p class="sf-actions"><button type="button" class="button" id="siteferry-move-check"><?php esc_html_e( 'Check the key', 'siteferry' ); ?></button></p>
						<div id="siteferry-move-target" class="sf-move-target" hidden></div>
					</div>
					<div class="sf-move-half" id="siteferry-move-receive">
						<ol class="sf-steps">
							<li><?php esc_html_e( 'Click "Make a key" below and copy it. It works once, for 24 hours.', 'siteferry' ); ?></li>
							<li><?php esc_html_e( 'On the old site, open SiteFerry, "Restore or move", choose "Send this site to another server" and paste the key there.', 'siteferry' ); ?></li>
							<li><?php esc_html_e( 'When the site has arrived, click "Move it here". Until then nothing on this site changes.', 'siteferry' ); ?></li>
						</ol>
						<div id="siteferry-receive" class="sf-receive"></div>
						<p class="description"><?php esc_html_e( 'The old site has no SiteFerry, or cannot reach this server? Make a backup there, download it, and use "Restore from a file" above instead.', 'siteferry' ); ?></p>
					</div>
				</section>
			</section>

			<section class="siteferry-panel" data-panel="storage" hidden>
				<div class="sf-page-head">
					<h2 class="sf-page-title"><?php esc_html_e( 'Where backups can go', 'siteferry' ); ?></h2>
					<p class="sf-lead"><?php esc_html_e( 'Places SiteFerry can send backups to and fetch them back from. Keys are stored encrypted, are never shown again and are not part of any backup. SiteFerry connects only to the services set up here.', 'siteferry' ); ?></p>
				</div>
				<div class="sf-dests">
					<?php
					// The ones most people have, which only need a sign-in, come first.
					self::render_destination( 'gdrive', 'dashicons-google', __( 'Google Drive', 'siteferry' ), __( 'Sign in with your Google account', 'siteferry' ), array( self::class, 'render_gdrive' ) );
					self::render_destination( 'dropbox', 'dashicons-cloud-saved', __( 'Dropbox', 'siteferry' ), __( 'Sign in with your Dropbox account', 'siteferry' ), array( self::class, 'render_dropbox' ) );
					self::render_destination( 'onedrive', 'dashicons-cloud-upload', __( 'OneDrive', 'siteferry' ), \SiteFerry\Storage\Onedrive_Driver::one_click() ? __( 'Sign in with your Microsoft account', 'siteferry' ) : __( 'Microsoft\'s cloud storage, with an app of your own', 'siteferry' ), array( self::class, 'render_onedrive' ) );
					self::render_destination( 's3', 'dashicons-cloud', __( 'S3-compatible storage', 'siteferry' ), __( 'Amazon S3, Backblaze B2, Wasabi, Cloudflare R2, DigitalOcean Spaces, MinIO', 'siteferry' ), array( self::class, 'render_s3' ) );
					self::render_destination( 'webdav', 'dashicons-admin-site-alt', __( 'WebDAV', 'siteferry' ), __( 'Nextcloud, ownCloud, Synology and other servers', 'siteferry' ), array( self::class, 'render_webdav' ) );
					self::render_destination( 'ftp', 'dashicons-networking', __( 'FTP server', 'siteferry' ), __( 'FTPS (encrypted) or plain FTP', 'siteferry' ), array( self::class, 'render_ftp' ) );
					?>
				</div>
			</section>

			<section class="siteferry-panel" data-panel="tools" hidden>
				<div class="sf-page-head">
					<h2 class="sf-page-title"><?php esc_html_e( 'Tools', 'siteferry' ); ?></h2>
					<p class="sf-lead"><?php esc_html_e( 'Try changes on a copy, find problems after a move, start the site over, and choose who may use SiteFerry.', 'siteferry' ); ?></p>
				</div>
				<div class="sf-dests">
				<details class="sf-dest sf-tool" id="siteferry-checklist">
					<summary class="sf-dest-head">
						<span class="sf-dest-icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<span class="sf-dest-text">
							<span class="sf-dest-name"><?php esc_html_e( 'Health check', 'siteferry' ); ?></span>
							<span class="sf-dest-state"><?php esc_html_e( 'Finds old links, permalink, email and cache problems after a move or restore', 'siteferry' ); ?></span>
						</span>
					</summary>
					<div class="sf-dest-body">
						<p class="sf-drawer-note"><?php esc_html_e( 'Checks what often goes wrong after a site is moved or restored: its address, links to the old address, permalinks, scheduled tasks, email, caches, search engines and the uploads folder. Fixes run only when you click them.', 'siteferry' ); ?></p>
						<p class="sf-check-head"><span id="siteferry-checklist-summary" aria-live="polite"></span> <button type="button" class="button button-small" id="siteferry-checklist-run"><?php esc_html_e( 'Check again', 'siteferry' ); ?></button></p>
						<ul class="sf-pv-list sf-checks" id="siteferry-checklist-list"></ul>
						<div id="siteferry-checklist-progress" class="sf-progress" hidden></div>
					</div>
				</details>
				<details class="sf-dest sf-tool" id="siteferry-staging">
					<summary class="sf-dest-head">
						<span class="sf-dest-icon dashicons dashicons-admin-multisite" aria-hidden="true"></span>
						<span class="sf-dest-text">
							<span class="sf-dest-name"><?php esc_html_e( 'Staging (test copy)', 'siteferry' ); ?></span>
							<span class="sf-dest-state"><?php esc_html_e( 'A private copy of this site to try updates and changes on', 'siteferry' ); ?></span>
						</span>
					</summary>
					<div class="sf-dest-body">
						<p class="sf-drawer-note"><?php esc_html_e( 'A private copy of this site in a subfolder, to try updates, plugins or design changes without touching the live site. It has its own database tables, is hidden from search engines and holds back outgoing email.', 'siteferry' ); ?></p>
						<div id="siteferry-staging-current" class="sf-staging-current" hidden></div>
						<div id="siteferry-staging-changes" class="sf-staging-changes" hidden></div>
						<form id="siteferry-staging-form" class="sf-staging-form" novalidate hidden>
							<ol class="sf-steps">
								<li><?php esc_html_e( 'SiteFerry copies WordPress\'s files and this site\'s database tables into the subfolder below (the same things a backup leaves out stay out).', 'siteferry' ); ?></li>
								<li><?php esc_html_e( 'The copy gets its own address, a STAGING badge, and its own copy of your users: sign in there with the same name and password.', 'siteferry' ); ?></li>
								<li><?php esc_html_e( 'When you are happy with the copy, bring its changes to the live site from here. Delete the copy when you are done.', 'siteferry' ); ?></li>
							</ol>
							<p class="sf-field">
								<label for="siteferry-staging-folder"><?php esc_html_e( 'Subfolder', 'siteferry' ); ?></label>
								<span class="sf-staging-address"><span id="siteferry-staging-base"></span><input type="text" id="siteferry-staging-folder" name="folder" value="staging" maxlength="30" pattern="[a-z0-9][a-z0-9\-]{0,29}" spellcheck="false" autocomplete="off"></span>
							</p>
							<p><label><input type="checkbox" id="siteferry-staging-no-media" name="no_media"> <?php esc_html_e( 'Leave the media library out (faster and smaller; images will be missing in the copy)', 'siteferry' ); ?></label></p>
							<p class="description" id="siteferry-staging-estimate"></p>
							<p class="sf-actions"><button type="submit" class="button button-primary" id="siteferry-staging-create"><?php esc_html_e( 'Create the staging copy', 'siteferry' ); ?></button></p>
						</form>
						<div id="siteferry-staging-blocked" class="sf-result is-failed" hidden></div>
						<div id="siteferry-staging-progress" class="sf-progress" hidden></div>
						<div class="sf-result" id="siteferry-staging-result" role="status" hidden></div>
					</div>
				</details>
				<?php if ( ! is_multisite() && \SiteFerry\Security\Caps::can( \SiteFerry\Security\Caps::RESTORE ) ) : ?>
				<details class="sf-dest sf-tool" id="siteferry-domain">
					<summary class="sf-dest-head">
						<span class="sf-dest-icon dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
						<span class="sf-dest-text">
							<span class="sf-dest-name"><?php esc_html_e( 'Change address', 'siteferry' ); ?></span>
							<span class="sf-dest-state"><?php esc_html_e( 'Give this site another domain, or switch it to https', 'siteferry' ); ?></span>
						</span>
					</summary>
					<div class="sf-dest-body">
						<div id="siteferry-domain-blocked" class="sf-result is-failed" hidden></div>
						<form id="siteferry-domain-form" class="sf-reset" novalidate hidden>
							<p class="sf-drawer-note"><?php esc_html_e( 'SiteFerry changes the address in the settings and in every post, page, menu and plugin setting that uses it. Point the new domain at this server first.', 'siteferry' ); ?></p>
							<p class="sf-field">
								<label for="siteferry-domain-new" id="siteferry-domain-label"></label>
								<input type="url" id="siteferry-domain-new" autocomplete="off" spellcheck="false" placeholder="https://">
							</p>
							<div id="siteferry-domain-found" role="status" hidden></div>
							<p class="sf-actions"><button type="submit" class="button button-primary" id="siteferry-domain-go"></button></p>
						</form>
						<div id="siteferry-domain-progress" class="sf-progress" hidden></div>
					</div>
				</details>
				<details class="sf-dest sf-tool" id="siteferry-reset">
					<summary class="sf-dest-head">
						<span class="sf-dest-icon dashicons dashicons-image-rotate" aria-hidden="true"></span>
						<span class="sf-dest-text">
							<span class="sf-dest-name"><?php esc_html_e( 'Reset site', 'siteferry' ); ?></span>
							<span class="sf-dest-state"><?php esc_html_e( 'Start over with an empty WordPress, or clear only some parts', 'siteferry' ); ?></span>
						</span>
					</summary>
					<div class="sf-dest-body">
						<div id="siteferry-reset-blocked" class="sf-result is-failed" hidden></div>
						<form id="siteferry-reset-form" class="sf-reset" novalidate hidden>
							<div class="sf-choices" role="radiogroup" aria-label="<?php esc_attr_e( 'What to reset', 'siteferry' ); ?>">
								<label class="sf-choice">
									<input type="radio" name="mode" value="fresh" checked>
									<span class="sf-choice-name"><?php esc_html_e( 'Start fresh', 'siteferry' ); ?></span>
									<span class="sf-choice-note"><?php esc_html_e( 'Content, settings and plugin data go. Files stay.', 'siteferry' ); ?></span>
								</label>
								<label class="sf-choice">
									<input type="radio" name="mode" value="wipe">
									<span class="sf-choice-name"><?php esc_html_e( 'Full wipe', 'siteferry' ); ?></span>
									<span class="sf-choice-note"><?php esc_html_e( 'Plugins, themes and uploads go too. Backups always stay.', 'siteferry' ); ?></span>
								</label>
								<label class="sf-choice">
									<input type="radio" name="mode" value="clean">
									<span class="sf-choice-name"><?php esc_html_e( 'Clean up parts', 'siteferry' ); ?></span>
									<span class="sf-choice-note"><?php esc_html_e( 'Clear only what you tick. Everything else stays.', 'siteferry' ); ?></span>
								</label>
							</div>
							<div id="siteferry-reset-fresh" class="sf-reset-lists">
								<div class="sf-reset-list is-gone">
									<h3 class="sf-sub"><?php esc_html_e( 'Goes', 'siteferry' ); ?></h3>
									<ul id="siteferry-reset-gone"></ul>
								</div>
								<div class="sf-reset-list is-kept">
									<h3 class="sf-sub"><?php esc_html_e( 'Stays', 'siteferry' ); ?></h3>
									<ul id="siteferry-reset-kept"></ul>
								</div>
							</div>
							<div id="siteferry-reset-clean" hidden>
								<div id="siteferry-reset-parts" class="sf-reset-parts"></div>
								<details class="sf-more" id="siteferry-reset-tables-box">
									<summary><?php esc_html_e( 'Tables of plugins', 'siteferry' ); ?> <span class="sf-more-count" id="siteferry-reset-tables-count" hidden></span></summary>
									<p class="description"><?php esc_html_e( 'SiteFerry cannot tell which plugin made a table. Tick only tables of plugins you no longer use.', 'siteferry' ); ?></p>
									<div id="siteferry-reset-tables" class="sf-reset-parts"></div>
								</details>
							</div>
							<p class="sf-reset-safe"><?php esc_html_e( 'SiteFerry makes a full backup first. You can undo the reset with one click for 7 days, and restore the backup after that.', 'siteferry' ); ?></p>
							<p class="sf-field">
								<label for="siteferry-reset-confirm" id="siteferry-reset-confirm-label"></label>
								<input type="text" id="siteferry-reset-confirm" autocomplete="off" spellcheck="false">
							</p>
							<p class="sf-actions"><button type="submit" class="button button-primary sf-danger" id="siteferry-reset-start" disabled></button> <span class="sf-reset-why" id="siteferry-reset-why" aria-live="polite"></span></p>
						</form>
						<div id="siteferry-reset-progress" class="sf-progress" hidden></div>
					</div>
				</details>
				<?php endif; ?>
				<?php if ( ! is_multisite() ) : ?>
				<details class="sf-dest sf-tool" id="siteferry-access">
					<summary class="sf-dest-head">
						<span class="sf-dest-icon dashicons dashicons-groups" aria-hidden="true"></span>
						<span class="sf-dest-text">
							<span class="sf-dest-name"><?php esc_html_e( 'User access', 'siteferry' ); ?></span>
							<span class="sf-dest-state"><?php esc_html_e( 'Let other roles see, make or restore backups', 'siteferry' ); ?></span>
						</span>
					</summary>
					<div class="sf-dest-body">
						<p class="sf-drawer-note"><?php esc_html_e( 'Administrators can always do everything. Here you can let other roles use parts of SiteFerry. Give these only to people you trust with the whole site.', 'siteferry' ); ?></p>
						<ul class="sf-access-warnings">
							<li><strong><?php esc_html_e( 'Make backups', 'siteferry' ); ?>:</strong> <?php esc_html_e( 'a backup holds the whole database, including every user\'s email address and password hash, and everything in wp-content. Whoever can download backups can take all of it.', 'siteferry' ); ?></li>
							<li><strong><?php esc_html_e( 'Restore', 'siteferry' ); ?>:</strong> <?php esc_html_e( 'a restore can replace the whole site, including its users, and can delete backups.', 'siteferry' ); ?></li>
							<li><strong><?php esc_html_e( 'Settings', 'siteferry' ); ?>:</strong> <?php esc_html_e( 'storages and their logins, the schedule, staging copies and moving the site, and this list.', 'siteferry' ); ?></li>
						</ul>
						<form id="siteferry-access-form" novalidate>
							<table class="sf-access-table">
								<thead>
									<tr>
										<th scope="col"><?php esc_html_e( 'Role', 'siteferry' ); ?></th>
										<th scope="col"><?php esc_html_e( 'See backups and history', 'siteferry' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Make backups', 'siteferry' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Restore', 'siteferry' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Settings', 'siteferry' ); ?></th>
									</tr>
								</thead>
								<tbody id="siteferry-access-rows"></tbody>
							</table>
							<p class="description"><?php esc_html_e( 'Anything but "See" includes seeing. WP-CLI is not limited by these: it needs access to the server already.', 'siteferry' ); ?></p>
							<p class="sf-actions"><button type="submit" class="button button-primary" id="siteferry-access-save"><?php esc_html_e( 'Save who can use SiteFerry', 'siteferry' ); ?></button></p>
						</form>
						<div class="sf-result" id="siteferry-access-result" role="status" hidden></div>
					</div>
				</details>
				<?php endif; ?>
				</div>
			</section>

			<section class="siteferry-panel" data-panel="activity" hidden>
				<div class="sf-card sf-card-flush">
					<div class="sf-list-head">
						<h2 class="sf-card-title"><?php esc_html_e( 'History', 'siteferry' ); ?></h2>
						<span class="sf-list-tools">
							<a class="button sf-quiet sf-quiet-small" id="siteferry-activity-csv" href="<?php echo esc_url( add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'siteferry/v1/activity/csv' ) ) ); ?>" download><?php esc_html_e( 'Download CSV', 'siteferry' ); ?></a>
							<button type="button" class="button sf-quiet sf-quiet-small" id="siteferry-jobs-refresh"><?php esc_html_e( 'Refresh', 'siteferry' ); ?></button>
						</span>
					</div>
					<ul class="sf-list" id="siteferry-jobs"></ul>
				</div>
			</section>

			<dialog class="sf-dialog sf-sheet" id="siteferry-options" aria-labelledby="siteferry-options-title">
				<form id="siteferry-export-form" class="sf-sheet-form">
					<div class="sf-sheet-head">
						<div>
							<h2 class="sf-card-title" id="siteferry-options-title"><?php esc_html_e( 'Backup options', 'siteferry' ); ?></h2>
							<p class="sf-drawer-note"><?php esc_html_e( 'Changes here apply to your next backup. Click “Save as my settings” to keep them for every backup you make with “Back up now”.', 'siteferry' ); ?></p>
						</div>
						<button type="button" class="sf-notice-close" id="siteferry-options-close" aria-label="<?php esc_attr_e( 'Close', 'siteferry' ); ?>">&times;</button>
					</div>
					<div class="sf-sheet-body">
					<h3 class="sf-sub"><?php esc_html_e( 'What goes into the backup', 'siteferry' ); ?></h3>
					<p class="sf-lead"><?php esc_html_e( 'The database and everything in wp-content, as one file. Other backup plugins\' folders, upgrade folders, .git and node_modules are always left out.', 'siteferry' ); ?></p>
					<div class="sf-groups">
						<fieldset class="sf-checks">
							<legend><?php esc_html_e( 'Leave out whole parts', 'siteferry' ); ?></legend>
							<?php foreach ( $whole_parts as $name => $label ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>"> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</fieldset>
						<fieldset class="sf-checks">
							<legend><?php esc_html_e( 'Leave out clutter', 'siteferry' ); ?></legend>
							<?php foreach ( $clutter as $name => list( $label, $checked ) ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" <?php checked( $checked ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</fieldset>
					</div>
					<details class="sf-more">
						<summary><?php esc_html_e( 'Leave out single database tables', 'siteferry' ); ?> <span class="sf-more-count" id="siteferry-tables-count" hidden></span></summary>
						<div id="siteferry-tables" class="sf-tables"><?php esc_html_e( 'Loading...', 'siteferry' ); ?></div>
					</details>
					<div class="sf-space" id="siteferry-space" aria-live="polite">
						<p class="sf-space-line" id="siteferry-space-line"><?php esc_html_e( 'Measuring the site...', 'siteferry' ); ?></p>
						<p class="sf-forecast" id="siteferry-forecast" aria-live="polite" hidden></p>
						<details class="sf-more" id="siteferry-space-details" hidden>
							<summary><?php esc_html_e( 'What takes the room', 'siteferry' ); ?></summary>
							<div class="sf-space-body" id="siteferry-space-body"></div>
						</details>
					</div>
					<fieldset class="sf-format">
						<legend><?php esc_html_e( 'File', 'siteferry' ); ?></legend>
						<div class="sf-choices" role="radiogroup" aria-label="<?php esc_attr_e( 'Backup file format', 'siteferry' ); ?>">
							<label class="sf-choice">
								<input type="radio" name="format" value="tar" checked>
								<span class="sf-choice-name"><?php esc_html_e( 'SiteFerry backup (.tar)', 'siteferry' ); ?></span>
								<span class="sf-choice-note"><?php esc_html_e( 'Every file is checked when it is imported.', 'siteferry' ); ?></span>
							</label>
							<label class="sf-choice">
								<input type="radio" name="format" value="wpress">
								<span class="sf-choice-name"><?php esc_html_e( '.wpress file', 'siteferry' ); ?></span>
								<span class="sf-choice-note"><?php esc_html_e( 'For importing with the All-in-One WP Migration plugin.', 'siteferry' ); ?></span>
							</label>
						</div>
						<?php if ( Requirements::can_compress() ) : ?>
							<p class="sf-compress" id="siteferry-compress-row"><label><input type="checkbox" name="compress"> <?php esc_html_e( 'Compress the file (.tar.gz): smaller, but takes longer to make', 'siteferry' ); ?></label></p>
						<?php endif; ?>
						<div class="sf-changes-only" id="siteferry-changes-row">
							<p><label><input type="checkbox" name="changes_only" id="siteferry-changes-only"> <?php esc_html_e( 'Only changes since the last full backup', 'siteferry' ); ?></label></p>
							<p class="description" id="siteferry-changes-note"><?php esc_html_e( 'Much smaller and quicker: the whole database, and only the files added or changed since then. Restoring it needs that full backup too, so it stays on this server.', 'siteferry' ); ?></p>
						</div>
						<?php if ( \SiteFerry\Archive\Crypto::available() ) : ?>
							<div class="sf-encrypt" id="siteferry-encrypt-row">
								<p><label><input type="checkbox" id="siteferry-encrypt"> <?php esc_html_e( 'Protect the backup with a password', 'siteferry' ); ?></label></p>
								<p class="description sf-encrypt-hint" id="siteferry-encrypt-hint" hidden><?php esc_html_e( 'Recommended when the backup is sent to a storage: it then leaves this server.', 'siteferry' ); ?></p>
								<div class="sf-encrypt-fields" id="siteferry-encrypt-fields" hidden>
									<p class="sf-field">
										<label for="siteferry-password"><?php esc_html_e( 'Password', 'siteferry' ); ?></label>
										<input type="password" id="siteferry-password" autocomplete="new-password" minlength="8">
									</p>
									<p class="sf-field">
										<label for="siteferry-password-again"><?php esc_html_e( 'The same password again', 'siteferry' ); ?></label>
										<input type="password" id="siteferry-password-again" autocomplete="new-password" minlength="8">
									</p>
									<p class="description sf-field-wide"><?php esc_html_e( 'The backup is encrypted with AES-256 (the file name ends in .enc). SiteFerry does not keep this password: without it, nobody can restore the backup, not even you.', 'siteferry' ); ?></p>
								</div>
							</div>
						<?php endif; ?>
					</fieldset>

					<h3 class="sf-sub"><?php esc_html_e( 'Where it goes', 'siteferry' ); ?></h3>
					<div class="sf-choices" id="siteferry-send-options" role="radiogroup" aria-label="<?php esc_attr_e( 'Where the backup goes', 'siteferry' ); ?>">
						<label class="sf-choice">
							<input type="radio" name="send_to" value="" checked>
							<span class="sf-choice-name"><?php esc_html_e( 'This server', 'siteferry' ); ?></span>
							<span class="sf-choice-note"><?php esc_html_e( 'Kept in SiteFerry\'s protected folder; download it from the list whenever you like.', 'siteferry' ); ?></span>
						</label>
					</div>
					<p class="sf-delete-after" id="siteferry-delete-after" hidden><label><input type="checkbox" name="delete_after_send"> <?php esc_html_e( 'Then delete the copy on this server', 'siteferry' ); ?></label></p>
					<p class="description" id="siteferry-no-storage" hidden>
						<?php esc_html_e( 'To send backups to Google Drive, Dropbox, S3, WebDAV or an FTP server, set one up first.', 'siteferry' ); ?>
						<a href="#storage" data-goto="storage"><?php esc_html_e( 'Set up storage', 'siteferry' ); ?></a>
					</p>
					<p class="sf-download-ready"><label><input type="checkbox" id="siteferry-download-ready"> <?php esc_html_e( 'Also download it to my computer when it is ready', 'siteferry' ); ?></label></p>

					<h3 class="sf-sub"><?php esc_html_e( 'This backup only: name, note and tags', 'siteferry' ); ?></h3>
					<div class="sf-label-fields">
						<p class="sf-field">
							<label for="siteferry-title"><?php esc_html_e( 'Name (optional)', 'siteferry' ); ?></label>
							<input type="text" id="siteferry-title" name="title" maxlength="100" placeholder="<?php esc_attr_e( 'Before the theme update', 'siteferry' ); ?>">
						</p>
						<p class="sf-field">
							<label for="siteferry-tags"><?php esc_html_e( 'Tags (optional)', 'siteferry' ); ?></label>
							<input type="text" id="siteferry-tags" name="tags" maxlength="200" placeholder="<?php esc_attr_e( 'before-update, monthly', 'siteferry' ); ?>">
							<span class="description"><?php esc_html_e( 'Separate tags with commas. Click a tag in the list to show only backups with it.', 'siteferry' ); ?></span>
						</p>
						<p class="sf-field sf-field-wide">
							<label for="siteferry-note"><?php esc_html_e( 'Note (optional)', 'siteferry' ); ?></label>
							<textarea id="siteferry-note" name="note" rows="2" maxlength="1000" placeholder="<?php esc_attr_e( 'What changed, or why you made this backup', 'siteferry' ); ?>"></textarea>
						</p>
					</div>
					</div>
					<p class="sf-sheet-message" id="siteferry-options-message" role="alert" hidden></p>
					<div class="sf-drawer-actions">
						<button type="submit" class="button button-primary sf-btn"><span class="dashicons dashicons-backup" aria-hidden="true"></span><?php esc_html_e( 'Back up now', 'siteferry' ); ?></button>
						<button type="button" class="button sf-btn" id="siteferry-options-save" disabled><?php esc_html_e( 'Save as my settings', 'siteferry' ); ?></button>
						<button type="button" class="button sf-quiet" id="siteferry-options-defaults"><?php esc_html_e( 'Reset to defaults', 'siteferry' ); ?></button>
						<span class="description sf-drawer-foot" id="siteferry-options-state"><?php esc_html_e( 'The name, note, tags and password are only ever used for one backup.', 'siteferry' ); ?></span>
					</div>
				</form>
			</dialog>
			<dialog class="sf-dialog" id="siteferry-parts-dialog" aria-labelledby="siteferry-parts-dialog-title">
				<form method="dialog" class="sf-dialog-form">
					<h2 class="sf-card-title" id="siteferry-parts-dialog-title"><?php esc_html_e( 'Download in parts', 'siteferry' ); ?></h2>
					<p><?php esc_html_e( 'For disks and services with a size limit. Upload all parts together to put the backup back on a site; or join them in order (copy /b on Windows, cat elsewhere).', 'siteferry' ); ?></p>
					<p class="sf-field">
						<label for="siteferry-parts-size"><?php esc_html_e( 'Largest part', 'siteferry' ); ?></label>
						<select id="siteferry-parts-size">
							<option value="100">100 MB</option>
							<option value="500">500 MB</option>
							<option value="1024">1 GB</option>
							<option value="2048" selected>2 GB</option>
							<option value="4095">4 GB (FAT32)</option>
						</select>
					</p>
					<ol class="sf-parts-list" id="siteferry-parts-list"></ol>
					<p class="sf-actions"><button type="submit" class="button" value="close"><?php esc_html_e( 'Close', 'siteferry' ); ?></button></p>
				</form>
			</dialog>
			<dialog class="sf-dialog" id="siteferry-password-dialog" aria-labelledby="siteferry-password-dialog-title">
				<form method="dialog" class="sf-dialog-form">
					<h2 class="sf-card-title" id="siteferry-password-dialog-title"></h2>
					<p id="siteferry-password-dialog-text"></p>
					<p class="sf-field">
						<label for="siteferry-password-dialog-input"><?php esc_html_e( 'Password', 'siteferry' ); ?></label>
						<input type="password" id="siteferry-password-dialog-input" autocomplete="current-password">
					</p>
					<p class="sf-row-error" id="siteferry-password-dialog-error" role="alert" hidden></p>
					<p class="sf-actions">
						<button type="submit" class="button button-primary" value="ok"><?php esc_html_e( 'Continue', 'siteferry' ); ?></button>
						<button type="submit" class="button sf-quiet" value="cancel" formnovalidate><?php esc_html_e( 'Cancel', 'siteferry' ); ?></button>
					</p>
				</form>
			</dialog>
		</div>
		<?php
		// What the page shows first comes with it, so it appears without waiting for the REST API.
		$first = wp_json_encode( Rest::first_view(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
		if ( is_string( $first ) ) {
			wp_add_inline_script( 'siteferry-admin', 'window.SiteFerryConfig.first = ' . $first . ';', 'before' );
		}
	}

	/**
	 * Prints the Automatic page: when, where, how many to keep, what, and email. The script fills
	 * it from GET /schedule and saves it with POST /schedule.
	 *
	 * @param array $whole_parts Checkbox name => label: whole parts to leave out.
	 * @param array $clutter     Checkbox name => [label, checked]: clutter to leave out.
	 */
	private static function render_schedule( array $whole_parts, array $clutter ): void {
		$days = array(
			1 => __( 'Monday', 'siteferry' ),
			2 => __( 'Tuesday', 'siteferry' ),
			3 => __( 'Wednesday', 'siteferry' ),
			4 => __( 'Thursday', 'siteferry' ),
			5 => __( 'Friday', 'siteferry' ),
			6 => __( 'Saturday', 'siteferry' ),
			0 => __( 'Sunday', 'siteferry' ),
		);
		?>
		<form id="siteferry-schedule-form" class="sf-schedule" novalidate>
			<div class="sf-card sf-auto">
				<label class="sf-toggle"><input type="checkbox" name="enabled"><span class="sf-toggle-track" aria-hidden="true"></span><span class="sf-toggle-text"><strong><?php esc_html_e( 'Back up automatically', 'siteferry' ); ?></strong><span id="siteferry-schedule-status"><?php esc_html_e( 'This site is backed up by itself, at a set time. Nobody needs to be logged in.', 'siteferry' ); ?></span></span></label>
				<button type="button" class="button sf-quiet" id="siteferry-schedule-run"><?php esc_html_e( 'Run it now', 'siteferry' ); ?></button>
			</div>

			<div class="sf-schedule-body">
				<section class="sf-card">
					<h3 class="sf-card-title"><?php esc_html_e( 'When', 'siteferry' ); ?></h3>
					<div class="sf-when">
						<p class="sf-field">
							<label for="siteferry-schedule-frequency"><?php esc_html_e( 'How often', 'siteferry' ); ?></label>
							<select id="siteferry-schedule-frequency" name="frequency">
								<option value="hourly"><?php esc_html_e( 'Every few hours', 'siteferry' ); ?></option>
								<option value="daily"><?php esc_html_e( 'Every day', 'siteferry' ); ?></option>
								<option value="weekly"><?php esc_html_e( 'Every week', 'siteferry' ); ?></option>
								<option value="monthly"><?php esc_html_e( 'Every month', 'siteferry' ); ?></option>
							</select>
						</p>
						<p class="sf-field" data-when="hourly">
							<label for="siteferry-schedule-hours"><?php esc_html_e( 'Every', 'siteferry' ); ?></label>
							<select id="siteferry-schedule-hours" name="every_hours">
								<?php foreach ( \SiteFerry\Schedule\Schedule::EVERY_HOURS as $hours ) : ?>
									<option value="<?php echo esc_attr( (string) $hours ); ?>"><?php echo esc_html( sprintf( /* translators: %d: a number */ _n( '%d hour', '%d hours', $hours, 'siteferry' ), $hours ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</p>
						<p class="sf-field" data-when="weekly">
							<label for="siteferry-schedule-weekday"><?php echo esc_html_x( 'On', 'followed by a day of the week', 'siteferry' ); ?></label>
							<select id="siteferry-schedule-weekday" name="weekday">
								<?php foreach ( $days as $number => $day ) : ?>
									<option value="<?php echo esc_attr( (string) $number ); ?>"><?php echo esc_html( $day ); ?></option>
								<?php endforeach; ?>
							</select>
						</p>
						<p class="sf-field" data-when="monthly">
							<label for="siteferry-schedule-monthday"><?php esc_html_e( 'On day', 'siteferry' ); ?></label>
							<select id="siteferry-schedule-monthday" name="monthday">
								<?php for ( $day = 1; $day <= 28; $day++ ) : ?>
									<option value="<?php echo esc_attr( (string) $day ); ?>"><?php echo esc_html( (string) $day ); ?></option>
								<?php endfor; ?>
							</select>
						</p>
						<p class="sf-field">
							<label for="siteferry-schedule-time" id="siteferry-schedule-time-label"><?php esc_html_e( 'At', 'siteferry' ); ?></label>
							<input type="time" id="siteferry-schedule-time" name="time" step="60" value="03:00">
						</p>
					</div>
					<p class="description" id="siteferry-schedule-zone"></p>
					<p class="description" data-when="hourly"><?php esc_html_e( 'Good for shops and busy sites. On a big site, make a full backup only every 12 or 24 runs (under "Contents, password and messages"); the runs in between then hold only what changed.', 'siteferry' ); ?></p>
					<p class="sf-caution" id="siteferry-schedule-cron-off" hidden><?php esc_html_e( 'WP-Cron is turned off on this site (DISABLE_WP_CRON). Scheduled backups only start if a server cron job runs wp-cron.php, or "wp cron event run --due-now", every few minutes.', 'siteferry' ); ?></p>
				</section>

				<section class="sf-card">
					<h3 class="sf-card-title"><?php esc_html_e( 'Where it goes', 'siteferry' ); ?></h3>
					<p class="sf-lead"><?php esc_html_e( 'Tick every place that should get each scheduled backup; it is sent to them one after the other.', 'siteferry' ); ?></p>
					<div class="sf-choices" id="siteferry-schedule-where" role="group" aria-label="<?php esc_attr_e( 'Where scheduled backups go', 'siteferry' ); ?>">
						<label class="sf-choice">
							<input type="checkbox" name="keep_local" checked>
							<span class="sf-choice-name"><?php esc_html_e( 'This server', 'siteferry' ); ?></span>
							<span class="sf-choice-note"><?php esc_html_e( 'Kept in SiteFerry\'s protected folder.', 'siteferry' ); ?></span>
						</label>
					</div>
					<p class="description" id="siteferry-schedule-no-storage" hidden>
						<?php esc_html_e( 'To send scheduled backups to Google Drive, Dropbox, S3, WebDAV or an FTP server, set one up first.', 'siteferry' ); ?>
						<a href="#storage" data-goto="storage"><?php esc_html_e( 'Set up storage', 'siteferry' ); ?></a>
					</p>
					<div class="sf-meter" id="siteferry-schedule-meter" aria-live="polite" hidden></div>
				</section>

				<section class="sf-card">
					<h3 class="sf-card-title"><?php esc_html_e( 'How many to keep', 'siteferry' ); ?></h3>
					<div class="sf-keep" id="siteferry-schedule-keep" role="radiogroup" aria-label="<?php esc_attr_e( 'Which scheduled backups to keep', 'siteferry' ); ?>">
						<p class="sf-keep-row">
							<label><input type="radio" name="retain_mode" value="newest" checked> <?php esc_html_e( 'Keep the newest', 'siteferry' ); ?></label>
							<input type="number" class="small-text" id="siteferry-schedule-retain" name="retain" min="0" max="100" step="1" value="7" aria-label="<?php esc_attr_e( 'Number of scheduled backups to keep (0 keeps them all)', 'siteferry' ); ?>">
							<span><?php esc_html_e( 'scheduled backups', 'siteferry' ); ?></span>
						</p>
						<p class="sf-keep-row">
							<label><input type="radio" name="retain_mode" value="periods"> <span data-when="!hourly"><?php esc_html_e( 'Keep one a day for', 'siteferry' ); ?></span><span data-when="hourly"><?php esc_html_e( 'Keep one an hour for', 'siteferry' ); ?></span></label>
							<span data-when="hourly"><input type="number" class="small-text" name="keep_hourly" min="0" max="168" step="1" value="24" aria-label="<?php esc_attr_e( 'Hours', 'siteferry' ); ?>"> <?php esc_html_e( 'hours, one a day for', 'siteferry' ); ?></span>
							<input type="number" class="small-text" name="keep_daily" min="0" max="60" step="1" value="7" aria-label="<?php esc_attr_e( 'Days', 'siteferry' ); ?>">
							<span><?php esc_html_e( 'days, one a week for', 'siteferry' ); ?></span>
							<input type="number" class="small-text" name="keep_weekly" min="0" max="52" step="1" value="4" aria-label="<?php esc_attr_e( 'Weeks', 'siteferry' ); ?>">
							<span><?php esc_html_e( 'weeks and one a month for', 'siteferry' ); ?></span>
							<input type="number" class="small-text" name="keep_monthly" min="0" max="120" step="1" value="6" aria-label="<?php esc_attr_e( 'Months', 'siteferry' ); ?>">
							<span><?php esc_html_e( 'months', 'siteferry' ); ?></span>
						</p>
					</div>
					<div class="sf-keep-preview" id="siteferry-keep-preview" aria-live="polite" hidden></div>
					<details class="sf-more">
						<summary><?php esc_html_e( 'How keeping works', 'siteferry' ); ?></summary>
						<p class="description"><?php esc_html_e( 'After a new scheduled backup succeeds, the scheduled backups not kept are deleted wherever they are stored. "One a day, week and month" keeps the newest backup of each, counted back from today in the site\'s time zone. A full backup that kept changes-only backups need always stays. Backups you make yourself are never deleted.', 'siteferry' ); ?></p>
					</details>
				</section>
			</div>

			<details class="sf-card sf-fold">
				<summary><span class="sf-card-title"><?php esc_html_e( 'Contents, password and messages', 'siteferry' ); ?></span><span class="sf-fold-note"><?php esc_html_e( 'What is backed up, the file, full or changes only, and who hears about it', 'siteferry' ); ?></span></summary>
				<div class="sf-fold-body">
					<h4 class="sf-sub"><?php esc_html_e( 'What goes into the backup', 'siteferry' ); ?></h4>
					<details class="sf-more sf-schedule-what">
						<summary id="siteferry-schedule-what-summary"><?php esc_html_e( 'The whole site', 'siteferry' ); ?></summary>
						<div class="sf-groups">
							<fieldset class="sf-checks">
								<legend><?php esc_html_e( 'Leave out whole parts', 'siteferry' ); ?></legend>
								<?php foreach ( $whole_parts as $name => $label ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>"> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
							</fieldset>
							<fieldset class="sf-checks">
								<legend><?php esc_html_e( 'Leave out clutter', 'siteferry' ); ?></legend>
								<?php foreach ( $clutter as $name => list( $label, $checked ) ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" <?php checked( $checked ); ?>> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
							</fieldset>
						</div>
					</details>
					<fieldset class="sf-format">
						<legend><?php esc_html_e( 'File', 'siteferry' ); ?></legend>
						<div class="sf-choices" role="radiogroup" aria-label="<?php esc_attr_e( 'Backup file format', 'siteferry' ); ?>">
							<label class="sf-choice">
								<input type="radio" name="format" value="tar" checked>
								<span class="sf-choice-name"><?php esc_html_e( 'SiteFerry backup (.tar)', 'siteferry' ); ?></span>
								<span class="sf-choice-note"><?php esc_html_e( 'Every file is checked when it is imported.', 'siteferry' ); ?></span>
							</label>
							<label class="sf-choice">
								<input type="radio" name="format" value="wpress">
								<span class="sf-choice-name"><?php esc_html_e( '.wpress file', 'siteferry' ); ?></span>
								<span class="sf-choice-note"><?php esc_html_e( 'For importing with the All-in-One WP Migration plugin.', 'siteferry' ); ?></span>
							</label>
						</div>
						<?php if ( Requirements::can_compress() ) : ?>
							<p class="sf-compress" data-role="compress"><label><input type="checkbox" name="compress"> <?php esc_html_e( 'Compress the file (.tar.gz): smaller, but takes longer to make', 'siteferry' ); ?></label></p>
						<?php endif; ?>
						<?php if ( \SiteFerry\Archive\Crypto::available() ) : ?>
							<div class="sf-encrypt" data-role="encrypt">
								<p><label><input type="checkbox" name="encrypt"> <?php esc_html_e( 'Protect automatic backups with a password (also those made before updates)', 'siteferry' ); ?></label></p>
								<p class="sf-field" data-role="encrypt-password" hidden>
									<label for="siteferry-schedule-password"><?php esc_html_e( 'Password', 'siteferry' ); ?></label>
									<input type="password" id="siteferry-schedule-password" name="password" autocomplete="new-password" minlength="8">
									<span class="description"><?php esc_html_e( 'Kept on this site, encrypted, so backups can run by themselves. Write it down somewhere safe: a backup cannot be restored without it, for example on a new server.', 'siteferry' ); ?></span>
								</p>
								<div class="sf-encrypt-advice" data-role="encrypt-advice" hidden>
									<p><?php esc_html_e( 'These backups are sent to a storage, so they leave this server. A password keeps whoever reaches the storage from reading your database. Recommended.', 'siteferry' ); ?></p>
									<p class="sf-actions">
										<button type="button" class="button" data-role="encrypt-advice-yes"><?php esc_html_e( 'Protect them with a password', 'siteferry' ); ?></button>
										<button type="button" class="button-link" data-role="encrypt-advice-no"><?php esc_html_e( 'Not now', 'siteferry' ); ?></button>
									</p>
								</div>
								<div class="sf-password-test" data-role="password-test" hidden>
									<p class="sf-field">
										<label for="siteferry-password-test"><?php esc_html_e( 'Test my password', 'siteferry' ); ?></label>
										<span class="sf-inline-field">
											<input type="password" id="siteferry-password-test" autocomplete="off">
											<button type="button" class="button" data-role="password-test-go"><?php esc_html_e( 'Test', 'siteferry' ); ?></button>
										</span>
										<span class="description" data-role="password-test-result" aria-live="polite"><?php esc_html_e( 'Type the password to check you still know it. It is compared with the stored one and never shown.', 'siteferry' ); ?></span>
									</p>
								</div>
							</div>
						<?php endif; ?>
					</fieldset>
					<p class="sf-field sf-inline-field">
						<label for="siteferry-schedule-full-every"><?php esc_html_e( 'Make a full backup every', 'siteferry' ); ?></label>
						<input type="number" class="small-text" id="siteferry-schedule-full-every" name="full_every" min="1" max="30" step="1" value="1">
						<span><?php esc_html_e( 'runs, only the changes in between', 'siteferry' ); ?></span>
					</p>
					<p class="description"><?php esc_html_e( '1 makes a full backup every time. With a higher number the runs in between hold only the files changed since the last full backup (and the whole database), so they are much smaller. They need SiteFerry\'s format, no password, and a copy kept on this server; a full backup is kept as long as changes built on it are.', 'siteferry' ); ?></p>
					<h4 class="sf-sub"><?php esc_html_e( 'Email', 'siteferry' ); ?></h4>
					<div class="sf-when">
						<p class="sf-field">
							<label for="siteferry-schedule-notify"><?php esc_html_e( 'Send an email', 'siteferry' ); ?></label>
							<select id="siteferry-schedule-notify" name="notify">
								<option value="failure"><?php esc_html_e( 'When a backup fails', 'siteferry' ); ?></option>
								<option value="always"><?php esc_html_e( 'After every backup', 'siteferry' ); ?></option>
								<option value="never"><?php esc_html_e( 'Never', 'siteferry' ); ?></option>
							</select>
						</p>
						<p class="sf-field sf-field-grow">
							<label for="siteferry-schedule-email"><?php esc_html_e( 'To', 'siteferry' ); ?></label>
							<input type="email" id="siteferry-schedule-email" name="email" maxlength="200" autocomplete="email">
						</p>
					</div>
					<h4 class="sf-sub"><?php esc_html_e( 'Slack or Discord', 'siteferry' ); ?></h4>
					<div class="sf-when">
						<p class="sf-field">
							<label for="siteferry-alert-on"><?php esc_html_e( 'Send a message', 'siteferry' ); ?></label>
							<select id="siteferry-alert-on" name="alert_on">
								<option value="failure"><?php esc_html_e( 'When a backup fails', 'siteferry' ); ?></option>
								<option value="always"><?php esc_html_e( 'After every backup', 'siteferry' ); ?></option>
							</select>
						</p>
						<p class="sf-field sf-field-grow">
							<label for="siteferry-alert-url"><?php esc_html_e( 'Webhook address of the channel', 'siteferry' ); ?></label>
							<input type="text" id="siteferry-alert-url" maxlength="400" autocomplete="off" spellcheck="false">
						</p>
					</div>
					<p class="sf-actions sf-alert-actions">
						<button type="button" class="button" id="siteferry-alert-test"><?php esc_html_e( 'Save and send a test', 'siteferry' ); ?></button>
						<button type="button" class="button-link button-link-delete" id="siteferry-alert-remove" hidden><?php esc_html_e( 'Remove', 'siteferry' ); ?></button>
						<span id="siteferry-alert-result" role="status"></span>
					</p>
					<p class="description"><?php esc_html_e( 'In Slack: add the app "Incoming Webhooks" and choose a channel. In Discord: channel settings, Integrations, Webhooks. Copy the address it gives you. SiteFerry sends the text of its emails there, straight from this site, and keeps the address encrypted.', 'siteferry' ); ?></p>
				</div>
			</details>

			<section class="sf-card">
				<h3 class="sf-card-title"><?php esc_html_e( 'Safety backups before updates', 'siteferry' ); ?></h3>
				<p class="sf-switch"><label><input type="checkbox" name="before_updates"> <strong><?php esc_html_e( 'Back up before WordPress, a plugin or a theme updates', 'siteferry' ); ?></strong></label></p>
				<p class="description"><?php esc_html_e( 'Just before an update starts: the database and the plugin or theme being updated (the database only for WordPress itself), on this server, tagged "before-update". Restoring it puts those back as they were and leaves the rest of the site alone. If it cannot be made within about two minutes, the update goes ahead without it.', 'siteferry' ); ?></p>
				<p class="sf-field sf-inline-field">
					<label for="siteferry-update-retain"><?php esc_html_e( 'Keep the newest', 'siteferry' ); ?></label>
					<input type="number" class="small-text" id="siteferry-update-retain" name="update_retain" min="1" max="50" step="1" value="3">
					<span><?php esc_html_e( 'safety backups', 'siteferry' ); ?></span>
				</p>
				<fieldset class="sf-checks sf-before-risky">
					<legend><?php esc_html_e( 'Also before these changes', 'siteferry' ); ?></legend>
					<label><input type="checkbox" name="before_plugin_delete"> <?php esc_html_e( 'Deleting a plugin (the database and that plugin)', 'siteferry' ); ?></label>
					<label><input type="checkbox" name="before_theme_delete"> <?php esc_html_e( 'Deleting a theme (the database and that theme)', 'siteferry' ); ?></label>
					<label><input type="checkbox" name="before_theme_switch"> <?php esc_html_e( 'Switching the theme (the database; the theme files stay)', 'siteferry' ); ?></label>
				</fieldset>
				<p class="description"><?php esc_html_e( 'The same quick backup, on this server, made just before the change and tagged with what happened. If it takes more than about two minutes, the change goes ahead without it.', 'siteferry' ); ?></p>
				<p class="description" id="siteferry-update-last" hidden></p>
			</section>

			<details class="sf-card sf-fold">
				<summary><span class="sf-card-title"><?php esc_html_e( 'Weekly backup check', 'siteferry' ); ?></span><span class="sf-fold-note"><?php esc_html_e( 'Finds damaged or missing copies on your storages', 'siteferry' ); ?></span></summary>
				<div class="sf-fold-body">
					<p class="sf-switch"><label><input type="checkbox" name="recheck"> <strong><?php esc_html_e( 'Check a few stored copies for damage every week', 'siteferry' ); ?></strong></label></p>
					<p class="description"><?php esc_html_e( 'Once a week SiteFerry downloads up to two copies from each storage (the ones not checked yet first, newest first) and checks every file against the backup\'s own checksums, in the background. Scheduled backups that should be on a storage but are not are reported too. Damaged or missing copies are emailed (with the email setting above) and marked in red in the backups list.', 'siteferry' ); ?></p>
					<p class="sf-field sf-inline-field">
						<label for="siteferry-recheck-cap"><?php esc_html_e( 'Download at most', 'siteferry' ); ?></label>
						<input type="number" class="small-text" id="siteferry-recheck-cap" name="recheck_cap_mb" min="0" max="1048576" step="1" value="2048">
						<span><?php esc_html_e( 'MB a week (0: no limit; larger copies are skipped and named)', 'siteferry' ); ?></span>
					</p>
					<p class="description" id="siteferry-recheck-last" hidden></p>
				</div>
			</details>

			<div class="sf-result" id="siteferry-schedule-result" role="status" hidden></div>
			<div class="sf-savebar" id="siteferry-savebar">
				<span class="sf-savebar-text" id="siteferry-savebar-text"></span>
				<button type="button" class="button sf-quiet" id="siteferry-schedule-revert" hidden><?php esc_html_e( 'Discard', 'siteferry' ); ?></button>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'siteferry' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * In a staging copy: the address of the live site it copies; '' elsewhere.
	 */
	private static function staging_of(): string {
		$copy = get_option( \SiteFerry\Staging\Staging::COPY_OPTION );
		return is_array( $copy ) && isset( $copy['of'] ) ? esc_url_raw( (string) $copy['of'] ) : '';
	}

	/**
	 * The size limit of a storage: larger backups are stored there in numbered parts.
	 */
	private static function render_split(): void {
		$choices = array(
			0    => __( 'No limit: whole backups', 'siteferry' ),
			100  => '100 MB',
			500  => '500 MB',
			1024 => '1 GB',
			2048 => '2 GB',
			4095 => __( '4 GB (FAT32 and many FTP servers)', 'siteferry' ),
		);
		?>
		<p class="sf-field sf-split">
			<label><?php esc_html_e( 'Largest file on this storage', 'siteferry' ); ?>
				<select name="split_mb" data-default="0">
					<?php foreach ( $choices as $value => $label ) : ?>
						<option value="<?php echo esc_attr( (string) $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<span class="description"><?php esc_html_e( 'Larger backups are stored in numbered parts (.001, .002, ...). SiteFerry joins them again when it downloads, checks or restores one.', 'siteferry' ); ?></span>
		</p>
		<?php
	}
	/**
	 * Prints one storage as a card that opens its settings form.
	 *
	 * @param string   $id    Storage id.
	 * @param string   $icon  Dashicons class.
	 * @param string   $name  Name.
	 * @param string   $about What it covers, shown until it is set up.
	 * @param callable $form  Prints the form.
	 */
	private static function render_destination( string $id, string $icon, string $name, string $about, callable $form ): void {
		?>
		<details class="sf-dest" data-dest="<?php echo esc_attr( $id ); ?>">
			<summary class="sf-dest-head">
				<span class="sf-dest-icon dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<span class="sf-dest-text">
					<span class="sf-dest-name"><?php echo esc_html( $name ); ?></span>
					<span class="sf-dest-state" data-role="state" data-about="<?php echo esc_attr( $about ); ?>"><?php echo esc_html( $about ); ?></span>
				</span>
				<span class="sf-chip" data-role="chip"><?php esc_html_e( 'Not set up', 'siteferry' ); ?></span>
			</summary>
			<div class="sf-dest-body">
				<?php call_user_func( $form ); ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Prints the S3 settings form. It is submitted by script as JSON with the REST nonce; method
	 * "post" only keeps a browser without script from putting the key into a URL.
	 */
	private static function render_s3(): void {
		$fields = array(
			'endpoint'   => array( __( 'Endpoint', 'siteferry' ), __( 'Host name of the service. Leave empty to use the provider\'s endpoint for the region.', 'siteferry' ) ),
			'region'     => array( __( 'Region', 'siteferry' ), '' ),
			'bucket'     => array( __( 'Bucket', 'siteferry' ), __( 'Create the bucket at the provider first; keep it private.', 'siteferry' ) ),
			'folder'     => array( __( 'Folder in the bucket', 'siteferry' ), __( 'Backups are stored as folder/file name. Default: siteferry.', 'siteferry' ) ),
			'access_key' => array( __( 'Access key ID', 'siteferry' ), '' ),
		);
		?>
		<form id="siteferry-storage-s3" class="siteferry-storage-form" data-destination="s3" method="post" action="#" autocomplete="off">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="siteferry-s3-preset"><?php esc_html_e( 'Provider', 'siteferry' ); ?></label></th>
					<td>
						<select id="siteferry-s3-preset" name="preset">
							<?php foreach ( \SiteFerry\Storage\S3_Driver::PRESETS as $id => $preset ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" data-endpoint="<?php echo esc_attr( $preset['endpoint'] ); ?>" data-region="<?php echo esc_attr( $preset['region'] ); ?>" data-path-style="<?php echo $preset['path_style'] ? '1' : '0'; ?>" data-help="<?php echo esc_attr( $preset['help'] ); ?>"><?php echo esc_html( $preset['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description" data-role="help"></p>
					</td>
				</tr>
				<?php foreach ( $fields as $name => list( $label, $help ) ) : ?>
					<tr<?php echo 'endpoint' === $name ? ' data-advanced="endpoint"' : ''; ?>>
						<th scope="row"><label for="siteferry-s3-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="siteferry-s3-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" spellcheck="false" autocomplete="off">
							<?php if ( '' !== $help ) : ?>
								<p class="description"><?php echo esc_html( $help ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><label for="siteferry-s3-secret_key"><?php esc_html_e( 'Secret access key', 'siteferry' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="siteferry-s3-secret_key" name="secret_key" spellcheck="false" autocomplete="new-password">
						<p class="description" data-role="secret-note"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr data-advanced="addressing">
					<th scope="row"><?php esc_html_e( 'Addressing', 'siteferry' ); ?></th>
					<td><label><input type="checkbox" name="path_style"> <?php esc_html_e( 'Path-style requests (endpoint/bucket/file instead of bucket.endpoint/file)', 'siteferry' ); ?></label></td>
				</tr>
			</table>
			<p><button type="button" class="button-link" data-role="advanced"><?php esc_html_e( 'Advanced settings: endpoint and addressing', 'siteferry' ); ?></button></p>
			<?php self::render_split(); ?>
			<p class="sf-form-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}

	/**
	 * Prints the Google Drive settings form: one-click sign-in through SiteFerry's sign-in service,
	 * or (advanced) the administrator's own OAuth client with the redirect URI to register.
	 */
	private static function render_gdrive(): void {
		$redirect   = \SiteFerry\Storage\Destinations::redirect_uri( 'gdrive' );
		$relay_host = (string) wp_parse_url( \SiteFerry\Storage\Gdrive_Driver::relay_url(), PHP_URL_HOST );
		?>
		<form id="siteferry-storage-gdrive" class="siteferry-storage-form sf-gd" data-destination="gdrive" method="post" action="#" autocomplete="off">
			<section class="sf-gd-block sf-gd-account" aria-labelledby="siteferry-gdrive-who">
				<span class="sf-gd-avatar" data-role="avatar" aria-hidden="true">G</span>
				<div class="sf-gd-who">
					<strong id="siteferry-gdrive-who" data-role="who"><?php esc_html_e( 'Not connected yet', 'siteferry' ); ?></strong>
					<span data-role="who-note"><?php esc_html_e( 'Sign in with the Google account whose Drive should keep the backups.', 'siteferry' ); ?></span>
				</div>
				<div class="sf-gd-account-actions">
					<button type="button" class="button button-primary" data-role="connect" data-label-relay="<?php esc_attr_e( 'Sign in with Google', 'siteferry' ); ?>" data-label-own="<?php esc_attr_e( 'Connect to Google Drive', 'siteferry' ); ?>"><?php esc_html_e( 'Sign in with Google', 'siteferry' ); ?></button>
					<button type="button" class="button-link" data-role="disconnect" hidden><?php esc_html_e( 'Disconnect', 'siteferry' ); ?></button>
				</div>
				<p class="sf-gd-fine" data-mode="relay">
					<?php
					printf(
						/* translators: %s: host name of the sign-in service */
						esc_html__( 'Signing in goes through SiteFerry\'s sign-in service at %s, which stores nothing. SiteFerry sees only the files and folders it creates, and backups go straight between this site and your Drive.', 'siteferry' ),
						'<strong>' . esc_html( $relay_host ) . '</strong>'
					);
					?>
				</p>
			</section>

			<section class="sf-gd-block" aria-labelledby="siteferry-gdrive-where">
				<h4 class="sf-gd-title" id="siteferry-gdrive-where"><?php esc_html_e( 'Backups go to', 'siteferry' ); ?></h4>
				<input type="hidden" name="parent_id">
				<input type="hidden" name="parent_path">
				<div class="sf-gd-path-row">
					<p class="sf-gd-path" data-role="place" aria-live="polite"><?php esc_html_e( 'My Drive', 'siteferry' ); ?></p>
					<p class="sf-drive-actions">
						<button type="button" class="button" data-role="pick"><span class="dashicons dashicons-category" aria-hidden="true"></span> <?php esc_html_e( 'Choose a folder in Drive', 'siteferry' ); ?></button>
						<button type="button" class="button-link" data-role="unpick" hidden><?php esc_html_e( 'Use the top of My Drive', 'siteferry' ); ?></button>
					</p>
				</div>
				<p class="description" data-role="pick-note"><?php esc_html_e( 'You sign in with Google first, then Google’s folder picker opens. Choose any folder of yours; SiteFerry gets access to that folder only.', 'siteferry' ); ?></p>
				<p class="sf-gd-name">
					<label for="siteferry-gdrive-folder"><?php esc_html_e( 'Backup folder', 'siteferry' ); ?></label>
					<input type="text" id="siteferry-gdrive-folder" name="folder" placeholder="SiteFerry" spellcheck="false" autocomplete="off">
				</p>
				<p class="description"><?php esc_html_e( 'SiteFerry creates it when it is missing. Put / between names for folders inside each other, for example Backups/My site.', 'siteferry' ); ?></p>
			</section>

			<details class="sf-gd-advanced" data-role="gd-advanced">
				<summary><?php esc_html_e( 'Advanced', 'siteferry' ); ?> <span class="sf-gd-advanced-sum" data-role="advanced-sum"></span></summary>
				<p class="sf-field">
					<label for="siteferry-gdrive-mode"><?php esc_html_e( 'Sign-in method', 'siteferry' ); ?></label>
					<select id="siteferry-gdrive-mode" name="mode" data-default="relay">
						<option value="relay"><?php esc_html_e( 'Sign in with Google (recommended)', 'siteferry' ); ?></option>
						<option value="own"><?php esc_html_e( 'Use my own OAuth client', 'siteferry' ); ?></option>
					</select>
				</p>
				<details class="siteferry-howto" data-mode="own">
					<summary><?php esc_html_e( 'How to create your own OAuth client (once)', 'siteferry' ); ?></summary>
					<ol>
						<li><?php esc_html_e( 'In the Google Cloud console, create a project and enable the Google Drive API for it.', 'siteferry' ); ?></li>
						<li><?php esc_html_e( 'Set up the OAuth consent screen (External; add yourself as a test user). Apps left in "Testing" lose their authorization after 7 days; publish the app to keep it. SiteFerry asks only for the drive.file scope.', 'siteferry' ); ?></li>
						<li><?php esc_html_e( 'Create an OAuth client ID of type "Web application" and add the redirect URI below as an authorized redirect URI.', 'siteferry' ); ?></li>
						<li><?php esc_html_e( 'Enter the client ID and secret here, then click "Connect to Google Drive" (this also saves them).', 'siteferry' ); ?></li>
					</ol>
				</details>
				<table class="form-table" role="presentation">
					<tr data-mode="own">
						<th scope="row"><?php esc_html_e( 'Redirect URI', 'siteferry' ); ?></th>
						<td>
							<code class="siteferry-redirect" data-role="redirect"><?php echo esc_html( $redirect ); ?></code>
							<button type="button" class="button button-small" data-role="copy" data-copy="<?php echo esc_attr( $redirect ); ?>"><?php esc_html_e( 'Copy', 'siteferry' ); ?></button>
							<p class="description"><?php esc_html_e( 'Register exactly this address with your OAuth client.', 'siteferry' ); ?></p>
						</td>
					</tr>
					<tr data-mode="own">
						<th scope="row"><label for="siteferry-gdrive-client_id"><?php esc_html_e( 'Client ID', 'siteferry' ); ?></label></th>
						<td><input type="text" class="large-text" id="siteferry-gdrive-client_id" name="client_id" placeholder="1234-abc.apps.googleusercontent.com" spellcheck="false" autocomplete="off"></td><?php // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- an example client ID in a placeholder; nothing is loaded. ?>
					</tr>
					<tr data-mode="own">
						<th scope="row"><label for="siteferry-gdrive-client_secret"><?php esc_html_e( 'Client secret', 'siteferry' ); ?></label></th>
						<td>
							<input type="password" class="regular-text" id="siteferry-gdrive-client_secret" name="client_secret" spellcheck="false" autocomplete="new-password">
							<p class="description" data-role="secret-note"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'siteferry' ); ?></p>
						</td>
					</tr>
					<tr data-mode="own">
						<th scope="row"><label for="siteferry-gdrive-picker_key"><?php esc_html_e( 'Picker API key', 'siteferry' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" id="siteferry-gdrive-picker_key" name="picker_key" spellcheck="false" autocomplete="off">
							<p class="description"><?php esc_html_e( 'Optional, to choose a folder in Google Drive: an API key restricted to the Google Picker API (APIs & Services, Credentials).', 'siteferry' ); ?></p>
						</td>
					</tr>
					<tr data-mode="own">
						<th scope="row"><label for="siteferry-gdrive-app_id"><?php esc_html_e( 'Project number', 'siteferry' ); ?></label></th>
						<td><input type="text" class="regular-text" id="siteferry-gdrive-app_id" name="app_id" inputmode="numeric" spellcheck="false" autocomplete="off"></td>
					</tr>
				</table>
				<?php self::render_split(); ?>
			</details>

			<p class="sf-form-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}

	/**
	 * Prints the Dropbox settings form: one-click sign-in through SiteFerry's sign-in service, or
	 * (advanced) the administrator's own Dropbox app with the redirect URI to register. Neither
	 * needs a secret.
	 */
	private static function render_dropbox(): void {
		$redirect   = \SiteFerry\Storage\Destinations::redirect_uri( 'dropbox' );
		$relay_host = (string) wp_parse_url( \SiteFerry\Storage\Gdrive_Driver::relay_url(), PHP_URL_HOST );
		?>
		<form id="siteferry-storage-dropbox" class="siteferry-storage-form" data-destination="dropbox" method="post" action="#" autocomplete="off">
			<p>
				<label for="siteferry-dropbox-mode"><?php esc_html_e( 'Sign-in:', 'siteferry' ); ?></label>
				<select id="siteferry-dropbox-mode" name="mode" data-default="relay">
					<option value="relay"><?php esc_html_e( 'Sign in with Dropbox (recommended)', 'siteferry' ); ?></option>
					<option value="own"><?php esc_html_e( 'Use my own Dropbox app (advanced)', 'siteferry' ); ?></option>
				</select>
			</p>
			<p class="description" data-mode="relay">
				<?php
				printf(
					/* translators: %s: host name of the sign-in service */
					esc_html__( 'Sign in with your Dropbox account; no keys needed. The sign-in page opens through SiteFerry\'s sign-in service at %s, which only passes your browser on to Dropbox and back: the access itself goes straight to this site and never through the service. Backups go straight between this site and SiteFerry\'s own folder in your Dropbox (Apps, SiteFerry); SiteFerry cannot see anything else there.', 'siteferry' ),
					'<strong>' . esc_html( $relay_host ) . '</strong>'
				);
				?>
			</p>
			<details class="siteferry-howto" data-mode="own">
				<summary><?php esc_html_e( 'How to create your own Dropbox app (once)', 'siteferry' ); ?></summary>
				<ol>
					<li><?php esc_html_e( 'In the Dropbox App Console (dropbox.com/developers/apps), click "Create app": choose "Scoped access" and "App folder", and give it a name. Its folder appears in your Dropbox under Apps.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'On the Permissions tab, tick files.metadata.read, files.content.read and files.content.write, then click Submit.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'On the Settings tab, add the redirect URI below under OAuth 2, Redirect URIs (Dropbox accepts http only for localhost).', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'Enter the app key here (no app secret is needed), then click "Connect to Dropbox" (this also saves it).', 'siteferry' ); ?></li>
				</ol>
			</details>
			<table class="form-table" role="presentation">
				<tr data-mode="own">
					<th scope="row"><?php esc_html_e( 'Redirect URI', 'siteferry' ); ?></th>
					<td>
						<code class="siteferry-redirect" data-role="redirect"><?php echo esc_html( $redirect ); ?></code>
						<button type="button" class="button button-small" data-role="copy" data-copy="<?php echo esc_attr( $redirect ); ?>"><?php esc_html_e( 'Copy', 'siteferry' ); ?></button>
						<p class="description"><?php esc_html_e( 'Register exactly this address with your Dropbox app.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr data-mode="own">
					<th scope="row"><label for="siteferry-dropbox-app_key"><?php esc_html_e( 'App key', 'siteferry' ); ?></label></th>
					<td><input type="text" class="regular-text" id="siteferry-dropbox-app_key" name="app_key" placeholder="a1b2c3d4e5f6g7h" spellcheck="false" autocomplete="off"></td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-dropbox-folder"><?php esc_html_e( 'Folder in the app folder', 'siteferry' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="siteferry-dropbox-folder" name="folder" placeholder="<?php esc_attr_e( '(the app folder itself)', 'siteferry' ); ?>" spellcheck="false" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optional, for example the site\'s name when several sites share one Dropbox. Dropbox creates it with the first backup.', 'siteferry' ); ?></p>
					</td>
				</tr>
			</table>
			<?php self::render_split(); ?>
			<p class="sf-form-actions">
				<button type="button" class="button button-primary" data-role="connect" data-label-relay="<?php esc_attr_e( 'Sign in with Dropbox', 'siteferry' ); ?>" data-label-own="<?php esc_attr_e( 'Connect to Dropbox', 'siteferry' ); ?>"><?php esc_html_e( 'Sign in with Dropbox', 'siteferry' ); ?></button>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="disconnect" hidden><?php esc_html_e( 'Disconnect', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}

	/**
	 * Back from Microsoft's sign-in on the dashboard (see Destinations::redirect_uri()): goes on to
	 * the SiteFerry page, which finishes it. Only the answer to a sign-in this user started for
	 * OneDrive is passed on, and only to that page; nothing is saved here.
	 */
	public static function pass_sign_in(): void {
		global $pagenow;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The state is the check; the page sends it on with a nonce.
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( 'index.php' !== $pagenow || '' === $state || ! \SiteFerry\Storage\Oauth_State::waiting( 'onedrive', $state ) ) {
			return;
		}
		$answer = array( 'state' => $state );
		foreach ( array( 'code', 'error' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$answer[ $key ] = preg_replace( '/[^\x21-\x7e]/', '', wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- printable ASCII only, encoded below.
			}
		}
		// phpcs:enable
		wp_safe_redirect( admin_url( 'admin.php?page=siteferry&oauth=onedrive&' . http_build_query( $answer, '', '&', PHP_QUERY_RFC3986 ) ) );
		exit;
	}

	/**
	 * Prints the OneDrive settings form: the administrator's own Microsoft app and, once SiteFerry's
	 * is set up, one-click sign-in.
	 */
	private static function render_onedrive(): void {
		$one_click = \SiteFerry\Storage\Onedrive_Driver::one_click();
		$redirect  = admin_url( 'index.php' );
		$host      = (string) wp_parse_url( \SiteFerry\Storage\Gdrive_Driver::relay_url(), PHP_URL_HOST );
		?>
		<form id="siteferry-storage-onedrive" class="siteferry-storage-form" data-destination="onedrive" method="post" action="#" autocomplete="off">
			<p<?php echo $one_click ? '' : ' hidden'; ?>>
				<label for="siteferry-onedrive-mode"><?php esc_html_e( 'Sign-in:', 'siteferry' ); ?></label>
				<select id="siteferry-onedrive-mode" name="mode" data-default="<?php echo $one_click ? 'relay' : 'own'; ?>">
					<?php if ( $one_click ) : ?>
						<option value="relay"><?php esc_html_e( 'Sign in with Microsoft (recommended)', 'siteferry' ); ?></option>
					<?php endif; ?>
					<option value="own"><?php esc_html_e( 'Use my own Microsoft app (advanced)', 'siteferry' ); ?></option>
				</select>
			</p>
			<p class="description" data-mode="relay">
				<?php
				printf(
					/* translators: %s: host name of the sign-in service */
					esc_html__( 'Sign in with your Microsoft account; no keys needed. The sign-in goes through SiteFerry\'s sign-in service at %s, which adds SiteFerry\'s app secret and stores nothing. Backups go straight between this site and SiteFerry\'s own folder in your OneDrive (Apps, SiteFerry); SiteFerry cannot see anything else there.', 'siteferry' ),
					'<strong>' . esc_html( $host ) . '</strong>'
				);
				?>
			</p>
			<p class="description" data-mode="own"><?php esc_html_e( 'Microsoft asks for an app of your own, made once and free. SiteFerry then sees only that app\'s folder in your OneDrive (under Apps), nothing else.', 'siteferry' ); ?></p>
			<details class="siteferry-howto" data-mode="own">
				<summary><?php esc_html_e( 'How to make your Microsoft app (once)', 'siteferry' ); ?></summary>
				<ol>
					<li><?php esc_html_e( 'Sign in at entra.microsoft.com and open App registrations, New registration. Give it a name: the folder in your OneDrive is named after it.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'Under "Supported account types", choose the one with any organizational directory and personal Microsoft accounts.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'Under "Redirect URI", choose Web and enter the address below (Microsoft accepts http only for localhost). Click Register.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'Copy the Application (client) ID from the Overview to here.', 'siteferry' ); ?></li>
					<li><?php esc_html_e( 'Open Certificates & secrets, New client secret. Copy its Value (not its ID) to here. It expires after the time you choose, at most two years: make a new one before then.', 'siteferry' ); ?></li>
				</ol>
			</details>
			<table class="form-table" role="presentation">
				<tr data-mode="own">
					<th scope="row"><?php esc_html_e( 'Redirect URI', 'siteferry' ); ?></th>
					<td>
						<code class="siteferry-redirect" data-role="redirect"><?php echo esc_html( $redirect ); ?></code>
						<button type="button" class="button button-small" data-role="copy" data-copy="<?php echo esc_attr( $redirect ); ?>"><?php esc_html_e( 'Copy', 'siteferry' ); ?></button>
						<p class="description"><?php esc_html_e( 'Register exactly this address with your Microsoft app.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr data-mode="own">
					<th scope="row"><label for="siteferry-onedrive-client_id"><?php esc_html_e( 'Client ID', 'siteferry' ); ?></label></th>
					<td><input type="text" class="regular-text" id="siteferry-onedrive-client_id" name="client_id" placeholder="00000000-0000-0000-0000-000000000000" spellcheck="false" autocomplete="off"></td>
				</tr>
				<tr data-mode="own">
					<th scope="row"><label for="siteferry-onedrive-client_secret"><?php esc_html_e( 'Client secret', 'siteferry' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="siteferry-onedrive-client_secret" name="client_secret" spellcheck="false" autocomplete="new-password">
						<p class="description" data-role="secret-note"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-onedrive-folder"><?php esc_html_e( 'Folder in the app folder', 'siteferry' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="siteferry-onedrive-folder" name="folder" placeholder="<?php esc_attr_e( '(the app folder itself)', 'siteferry' ); ?>" spellcheck="false" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Optional, for example the site\'s name when several sites share one OneDrive. Created with the first backup.', 'siteferry' ); ?></p>
					</td>
				</tr>
			</table>
			<?php self::render_split(); ?>
			<p class="sf-form-actions">
				<button type="button" class="button button-primary" data-role="connect" data-label-relay="<?php esc_attr_e( 'Sign in with Microsoft', 'siteferry' ); ?>" data-label-own="<?php esc_attr_e( 'Connect to OneDrive', 'siteferry' ); ?>"><?php esc_html_e( 'Connect to OneDrive', 'siteferry' ); ?></button>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="disconnect" hidden><?php esc_html_e( 'Disconnect', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}

	/**
	 * Prints the WebDAV settings form (submitted by script, like the S3 form).
	 */
	private static function render_webdav(): void {
		$fields = array(
			'url'      => array( __( 'WebDAV address', 'siteferry' ), 'https://cloud.example.com/remote.php/dav/files/USERNAME', __( 'In Nextcloud: Files, then Files settings at the bottom left; copy the WebDAV address. Use https: over http the password and the backups travel unencrypted.', 'siteferry' ) ),
			'username' => array( __( 'User name', 'siteferry' ), '', '' ),
			'password' => array( __( 'Password', 'siteferry' ), '', __( 'Stored encrypted. It is never shown again.', 'siteferry' ) ),
			'folder'   => array( __( 'Folder', 'siteferry' ), 'siteferry', __( 'Created if missing.', 'siteferry' ) ),
		);
		?>
		<form id="siteferry-storage-webdav" class="siteferry-storage-form" data-destination="webdav" method="post" action="#" autocomplete="off">
			<table class="form-table" role="presentation">
				<?php foreach ( $fields as $name => list( $label, $example, $help ) ) : ?>
					<tr>
						<th scope="row"><label for="siteferry-webdav-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<input type="<?php echo 'password' === $name ? 'password' : 'text'; ?>" class="regular-text" id="siteferry-webdav-<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" placeholder="<?php echo esc_attr( $example ); ?>" spellcheck="false" autocomplete="<?php echo 'password' === $name ? 'new-password' : 'off'; ?>">
							<?php if ( '' !== $help ) : ?>
								<p class="description"<?php echo 'password' === $name ? ' data-role="secret-note"' : ''; ?>><?php echo esc_html( $help ); ?></p>
							<?php endif; ?>
							<?php if ( 'password' === $name ) : ?>
								<p class="description"><?php esc_html_e( 'Best make an app password for SiteFerry (in Nextcloud: Personal settings, Security). With two-step sign-in it is the only one that works.', 'siteferry' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php self::render_split(); ?>
			<p class="sf-form-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}

	/**
	 * Prints the FTP settings form (submitted by script, as the S3 form).
	 */
	private static function render_ftp(): void {
		$info = \SiteFerry\Storage\Ftp_Driver::info();
		?>
		<form id="siteferry-storage-ftp" class="siteferry-storage-form" data-destination="ftp" method="post" action="#" autocomplete="off">
			<?php if ( ! $info['available'] ) : ?>
				<p class="sf-caution"><?php esc_html_e( 'This server\'s PHP has no ftp extension, so FTP cannot be used here. Ask the host to enable it.', 'siteferry' ); ?></p>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="siteferry-ftp-host"><?php esc_html_e( 'Server', 'siteferry' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="siteferry-ftp-host" name="host" placeholder="ftp.example.com" spellcheck="false" autocomplete="off">
						<label for="siteferry-ftp-port"><?php esc_html_e( 'Port', 'siteferry' ); ?></label>
						<input type="number" class="small-text" id="siteferry-ftp-port" name="port" min="1" max="65535" placeholder="21">
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-ftp-encryption"><?php esc_html_e( 'Encryption', 'siteferry' ); ?></label></th>
					<td>
						<select id="siteferry-ftp-encryption" name="encryption" data-default="ftps">
							<option value="ftps"><?php esc_html_e( 'Explicit FTPS (TLS) - recommended', 'siteferry' ); ?></option>
							<option value="ftp"><?php esc_html_e( 'None: plain FTP (password and backups unencrypted)', 'siteferry' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'FTPS on port 990 ("implicit") and SFTP are not supported. PHP\'s FTP functions encrypt the connection but cannot check the server\'s certificate.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-ftp-username"><?php esc_html_e( 'User name', 'siteferry' ); ?></label></th>
					<td><input type="text" class="regular-text" id="siteferry-ftp-username" name="username" spellcheck="false" autocomplete="off"></td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-ftp-password"><?php esc_html_e( 'Password', 'siteferry' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="siteferry-ftp-password" name="password" spellcheck="false" autocomplete="new-password">
						<p class="description" data-role="secret-note"><?php esc_html_e( 'Stored encrypted. It is never shown again.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="siteferry-ftp-folder"><?php esc_html_e( 'Folder', 'siteferry' ); ?></label></th>
					<td>
						<input type="text" class="regular-text" id="siteferry-ftp-folder" name="folder" placeholder="siteferry" spellcheck="false" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Relative to the folder you land in after logging in, or starting with / from the server\'s top. Created if missing. Keep it outside the public web folder.', 'siteferry' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection', 'siteferry' ); ?></th>
					<td><label><input type="checkbox" name="passive" data-default="1" checked> <?php esc_html_e( 'Passive mode (works through most firewalls)', 'siteferry' ); ?></label></td>
				</tr>
			</table>
			<?php self::render_split(); ?>
			<p class="sf-form-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'siteferry' ); ?></button>
				<button type="button" class="button" data-role="test"><?php esc_html_e( 'Test connection', 'siteferry' ); ?></button>
				<button type="button" class="button-link button-link-delete" data-role="remove"><?php esc_html_e( 'Remove these settings', 'siteferry' ); ?></button>
			</p>
			<div class="sf-result" data-role="result" role="status" hidden></div>
		</form>
		<?php
	}
}
