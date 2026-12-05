<?php
/**
 * Core of KAL-Med Cache: tells the SiteGround server which cached pages are stale.
 *
 * Finished pages are kept by the SiteGround server (Dynamic Cache, up to 12 hours) and served
 * before WordPress starts, so the server never learns by itself that something changed. This
 * class collects, during one request, everything that changed in a way visitors can see and
 * sends it once, at the end of the request ("shutdown"):
 *
 * - TARGETED: single addresses (a post in every language, or one URL);
 * - FULL: the whole site.
 *
 * The request goes the way the SiteGround Speed Optimizer plugin 7.8.6 does it
 * (Supercacher::flush_dynamic_cache): one line of JSON to the Site Tools socket of the server.
 * Away from SiteGround (a local copy) the socket does not exist and nothing is sent.
 *
 * The plugin sends no headers and does not change any response for visitors.
 *
 * For a site's own code that changes visible data behind WordPress's back (direct meta or SQL):
 *   \Kalmed\Cache\Cache::purge_post( $post_id, 'reason' );  // the post's pages, every language
 *   \Kalmed\Cache\Cache::purge_url( $url, 'reason' );       // one address with everything below it
 *   \Kalmed\Cache\Cache::flush_all( 'reason' );             // the whole site
 *
 * Reasons are shown in the journal in the panel, so they are written in Polish.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cache {

	/** Site Tools socket on a SiteGround server. */
	private const SOCKET = '/chroot/tmp/site-tools.sock';

	/** Fingerprint of the watched code files at the last "deploy" flush. */
	private const CODE_OPTION = 'kalmed_cache_code';

	/** Journal of the latest flushes and the counters of the day (not autoloaded). */
	private const LOG_OPTION = 'kalmed_cache_log';
	public const LOG_LIMIT   = 40;

	/** After a failed connection to Site Tools the plugin does not try again for a while. */
	private const PAUSE_TRANSIENT = 'kalmed_cache_pause';
	private const PAUSE_SECONDS   = 120;

	/** More addresses than this in one request = one full flush instead of many targeted ones. */
	private const MAX_PATHS = 40;

	/** Post types without a page of their own whose content is part of other pages. */
	private const EMBEDDED_POST_TYPES = [ 'nav_menu_item', 'wpcf7_contact_form', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ];

	/** Reasons for a full flush collected in this request. @var string[] */
	private static array $full_reasons = [];

	/** Posts for a targeted flush: ID => reason. @var array<int,string> */
	private static array $posts = [];

	/** Addresses for a targeted flush: URL => [ 'reason' => string, 'children' => bool ]. @var array<string,array{reason:string,children:bool}> */
	private static array $urls = [];

	private static bool $scheduled = false;
	private static bool $ran       = false;

	public static function register(): void {
		// A deploy over FTP: WordPress does not know about it, so it is recognised by the files.
		add_action( 'init', [ self::class, 'maybe_flush_after_deploy' ], 100 );

		// Posts and pages: editor and wp_update_post(), publishing, trash, deletion.
		add_action( 'post_updated', [ self::class, 'on_post_updated' ], 10, 3 );
		add_action( 'transition_post_status', [ self::class, 'on_post_status' ], 10, 3 );
		add_action( 'before_delete_post', [ self::class, 'on_post_deleted' ], 10, 1 );

		// Categories, tags and menus: their names and addresses are on many pages.
		add_action( 'created_term', [ self::class, 'on_term_changed' ], 10, 3 );
		add_action( 'edited_term', [ self::class, 'on_term_changed' ], 10, 3 );
		add_action( 'delete_term', [ self::class, 'on_term_changed' ], 10, 3 );

		// Comments and reviews shown on a page.
		add_action( 'comment_post', [ self::class, 'on_comment_posted' ], 10, 2 );
		add_action( 'transition_comment_status', [ self::class, 'on_comment_status' ], 10, 3 );
		add_action( 'edit_comment', [ self::class, 'on_comment_edited' ], 10, 1 );

		// Changes that touch every page.
		add_action( 'wp_update_nav_menu', static fn() => self::flush_all( 'zmiana menu' ) );
		add_action( 'customize_save_after', static fn() => self::flush_all( 'zapis w Customizerze' ) );
		add_action( 'permalink_structure_changed', static fn() => self::flush_all( 'zmiana struktury adresów' ) );
		add_action( 'switch_theme', static fn() => self::flush_all( 'zmiana motywu' ) );
		add_action( 'activated_plugin', static fn( $plugin ) => self::flush_all( 'włączenie wtyczki ' . self::plugin_label( $plugin ) ) );
		add_action( 'deactivated_plugin', static fn( $plugin ) => self::flush_all( 'wyłączenie wtyczki ' . self::plugin_label( $plugin ) ) );
		add_action( 'upgrader_process_complete', static fn() => self::flush_all( 'aktualizacja WordPressa, wtyczki lub motywu' ) );
		add_action( 'updated_option', [ self::class, 'on_option_updated' ], 10, 1 );
	}

	// ---------------------------------------------------------------------------------------------
	// For other code
	// ---------------------------------------------------------------------------------------------

	/** Flushes the whole site (once, at the end of the request). */
	public static function flush_all( string $reason ): void {
		self::$full_reasons[] = $reason;
		self::schedule();
	}

	/**
	 * Flushes the page of a post in every language (at the end of the request). An integration
	 * may point to another post (a product variation is shown on its parent product's page).
	 * A post that is not published has no page in the cache, so nothing happens.
	 */
	public static function purge_post( int $post_id, string $reason ): void {
		$post = get_post( (int) apply_filters( 'kalmed_cache_purge_post_id', $post_id ) );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! isset( self::$posts[ $post->ID ] ) ) {
			self::$posts[ $post->ID ] = $reason;
		}
		self::schedule();
	}

	/**
	 * Flushes one address of this site (at the end of the request); with $with_children also
	 * everything below it (pagination, variants of the address with parameters). The address of
	 * the whole site or of a whole language version cannot be flushed with its children this
	 * way: that is what flush_all() is for.
	 */
	public static function purge_url( string $url, string $reason, bool $with_children = true ): void {
		if ( null === self::purge_path( $url, $with_children ) ) {
			return;
		}
		self::$urls[ $url ] = [ 'reason' => $reason, 'children' => $with_children ];
		self::schedule();
	}

	/** Whether purge_url() would accept this address. */
	public static function is_purgeable_url( string $url, bool $with_children = true ): bool {
		return null !== self::purge_path( $url, $with_children );
	}

	/**
	 * State for a dashboard tile: is this a SiteGround server, the counters of the day and the
	 * latest flush.
	 *
	 * @return array{version:string,on_siteground:bool,today_full:int,today_targeted:int,last:?array,last_text:string,problem:bool}
	 */
	public static function status(): array {
		$log   = self::read_log();
		$today = wp_date( 'Y-m-d' ) === $log['day'];
		$last  = $log['entries'][0] ?? null;

		return [
			'version'        => VERSION,
			'on_siteground'  => self::socket_exists(),
			'today_full'     => $today ? (int) $log['full'] : 0,
			'today_targeted' => $today ? (int) $log['targeted'] : 0,
			'last'           => $last,
			'last_text'      => is_array( $last )
				? self::format_time( (int) $last['time'] ) . ' – ' . $last['reason'] . ' – ' . self::result_label( $last )
				: 'jeszcze nie czyszczono',
			'problem'        => is_array( $last ) && self::entry_failed( $last ),
		];
	}

	/** Capability needed for the screen and the manual flush. */
	public static function capability(): string {
		return (string) apply_filters( 'kalmed_cache_capability', 'manage_options' );
	}

	/** Whether a post of this type is a page or a part of pages (and no integration has its own rules for it). */
	public static function is_site_content( string $post_type ): bool {
		if ( in_array( $post_type, self::claimed_post_types(), true ) ) {
			return false;
		}
		$embedded = (array) apply_filters( 'kalmed_cache_embedded_post_types', self::EMBEDDED_POST_TYPES );
		return is_post_type_viewable( $post_type ) || in_array( $post_type, $embedded, true );
	}

	/**
	 * Post types with rules of their own in an integration (products in a shop). The core
	 * leaves their posts alone.
	 *
	 * @return string[]
	 */
	private static function claimed_post_types(): array {
		return array_map( 'strval', (array) apply_filters( 'kalmed_cache_claimed_post_types', [] ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Deploy
	// ---------------------------------------------------------------------------------------------

	/**
	 * After files are uploaded over FTP the cached pages would keep the old HTML. The first
	 * request that reaches WordPress after a watched file changed flushes the whole site. The
	 * version number of a plugin does not have to change: file date and size are what counts.
	 */
	public static function maybe_flush_after_deploy(): void {
		if ( wp_installing() ) {
			return;
		}
		$saved = get_option( self::CODE_OPTION );
		$print = self::code_fingerprint();
		if ( is_array( $saved ) && $print === ( $saved['print'] ?? '' ) ) {
			return;
		}
		// Saved before flushing, so that requests arriving right after do not flush again.
		update_option( self::CODE_OPTION, [ 'print' => $print, 'time' => time() ], true );
		self::flush_all( is_array( $saved ) ? 'wdrożenie: zmienione pliki wtyczki lub motywu potomnego' : 'pierwsze uruchomienie wtyczki' );
	}

	/** Time of the latest detected deploy (0 = none yet). */
	public static function last_deploy_time(): int {
		$saved = get_option( self::CODE_OPTION );
		return is_array( $saved ) ? (int) ( $saved['time'] ?? 0 ) : 0;
	}

	/**
	 * Directories of the plugins whose PHP files produce HTML: this plugin and every active
	 * plugin of the site's own family (directory name starting with "kalmed-").
	 *
	 * @return string[] Directory names inside the plugins directory.
	 */
	private static function watched_plugins(): array {
		$slugs = [ dirname( plugin_basename( FILE ) ) ];
		foreach ( (array) get_option( 'active_plugins', [] ) as $plugin ) {
			$slug = dirname( (string) $plugin );
			if ( str_starts_with( $slug, 'kalmed-' ) ) {
				$slugs[] = $slug;
			}
		}
		$slugs = (array) apply_filters( 'kalmed_cache_code_plugins', array_values( array_unique( $slugs ) ) );
		return array_values( array_filter( array_map( 'strval', $slugs ), static fn( string $slug ): bool => '' !== $slug && '.' !== $slug && ! str_contains( $slug, '..' ) ) );
	}

	/** Fingerprint (name, date, size) of the watched files: PHP of the plugins above, PHP and style sheet of the active theme. */
	private static function code_fingerprint(): string {
		$plugins  = wp_normalize_path( WP_PLUGIN_DIR );
		$theme    = wp_normalize_path( get_stylesheet_directory() );
		$patterns = [
			$theme . '/*.php',
			$theme . '/*/*.php',
			$theme . '/*/*/*.php',
			$theme . '/style.css',
			$theme . '/theme.json',
		];
		foreach ( self::watched_plugins() as $slug ) {
			$patterns[] = $plugins . '/' . $slug . '/*.php';
			$patterns[] = $plugins . '/' . $slug . '/includes/*.php';
			$patterns[] = $plugins . '/' . $slug . '/includes/*/*.php';
			$patterns[] = $plugins . '/' . $slug . '/templates/*.php';
		}
		$files = [];
		foreach ( $patterns as $pattern ) {
			foreach ( glob( $pattern ) ?: [] as $file ) {
				$files[ wp_normalize_path( $file ) ] = true;
			}
		}
		$files = array_map( 'strval', (array) apply_filters( 'kalmed_cache_code_files', array_keys( $files ) ) );

		// Relative names: the full path can differ between WP-CLI and a browser request.
		$lines = [];
		foreach ( $files as $file ) {
			$file = wp_normalize_path( $file );
			$name = match ( true ) {
				str_starts_with( $file, $plugins . '/' ) => 'plugins' . substr( $file, strlen( $plugins ) ),
				str_starts_with( $file, $theme . '/' )   => 'theme' . substr( $file, strlen( $theme ) ),
				default                                  => basename( $file ),
			};
			$lines[] = $name . ':' . (int) @filemtime( $file ) . ':' . (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		sort( $lines );
		return md5( implode( "\n", $lines ) );
	}

	// ---------------------------------------------------------------------------------------------
	// Posts, terms, comments, settings
	// ---------------------------------------------------------------------------------------------

	/**
	 * @param mixed $post_id
	 * @param mixed $after
	 * @param mixed $before
	 */
	public static function on_post_updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		if ( 'publish' !== $after->post_status && 'publish' !== $before->post_status ) {
			return;
		}
		if ( self::is_site_content( $after->post_type ) ) {
			self::flush_all( sprintf( 'zmiana treści: %s nr %d', $after->post_type, (int) $after->ID ) );
		}
	}

	/**
	 * A post starts or stops being published (also a new post, for which "post_updated" does
	 * not fire).
	 *
	 * @param mixed $new_status
	 * @param mixed $old_status
	 * @param mixed $post
	 */
	public static function on_post_status( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || ( 'publish' === $new_status ) === ( 'publish' === $old_status ) ) {
			return;
		}
		if ( self::is_site_content( $post->post_type ) ) {
			self::flush_all( sprintf( '%s nr %d: %s', $post->post_type, (int) $post->ID, 'publish' === $new_status ? 'publikacja' : 'zdjęcie z publikacji' ) );
		}
	}

	/** @param mixed $post_id */
	public static function on_post_deleted( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && self::is_site_content( $post->post_type ) ) {
			self::flush_all( sprintf( 'usunięcie: %s nr %d', $post->post_type, (int) $post->ID ) );
		}
	}

	/**
	 * A category, a tag or a menu: new, changed or deleted (its name and address are in menus,
	 * on lists and in breadcrumbs).
	 *
	 * @param mixed $term
	 * @param mixed $tt_id
	 * @param mixed $taxonomy
	 */
	public static function on_term_changed( $term, $tt_id = 0, $taxonomy = '' ): void {
		$taxonomy = (string) $taxonomy;
		$listed   = (array) apply_filters( 'kalmed_cache_site_taxonomies', [ 'nav_menu' ] );
		if ( in_array( $taxonomy, $listed, true ) || is_taxonomy_viewable( $taxonomy ) ) {
			self::flush_all( 'zmiana w taksonomii ' . $taxonomy );
		}
	}

	/**
	 * @param mixed $comment_id
	 * @param mixed $approved
	 */
	public static function on_comment_posted( $comment_id, $approved = 0 ): void {
		if ( 1 === $approved || '1' === $approved ) {
			self::purge_commented_post( get_comment( (int) $comment_id ) );
		}
	}

	/**
	 * @param mixed $new_status
	 * @param mixed $old_status
	 * @param mixed $comment
	 */
	public static function on_comment_status( $new_status, $old_status, $comment ): void {
		if ( $new_status !== $old_status && in_array( 'approved', [ $new_status, $old_status ], true ) ) {
			self::purge_commented_post( $comment );
		}
	}

	/** @param mixed $comment_id */
	public static function on_comment_edited( $comment_id ): void {
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved ) {
			self::purge_commented_post( $comment );
		}
	}

	/** @param mixed $comment */
	private static function purge_commented_post( $comment ): void {
		if ( ! $comment instanceof \WP_Comment || (int) $comment->comment_post_ID <= 0 ) {
			return;
		}
		$post_id = (int) $comment->comment_post_ID;
		if ( is_post_type_viewable( (string) get_post_type( $post_id ) ) ) {
			self::purge_post( $post_id, sprintf( 'opinia lub komentarz do wpisu nr %d', $post_id ) );
		}
	}

	/** Widgets and theme settings saved in the panel. @param mixed $option */
	public static function on_option_updated( $option ): void {
		if ( ! is_string( $option ) ) {
			return;
		}
		$is_widget = 'sidebars_widgets' === $option || str_starts_with( $option, 'widget_' );
		if ( ! $is_widget && ! str_starts_with( $option, 'theme_mods_' ) ) {
			return;
		}
		if ( is_admin() && current_user_can( 'edit_theme_options' ) ) {
			self::flush_all( $is_widget ? 'zmiana widżetu' : 'zmiana ustawień motywu' );
		}
	}

	/** @param mixed $plugin */
	private static function plugin_label( $plugin ): string {
		$folder = dirname( (string) $plugin );
		return sanitize_text_field( '.' === $folder ? basename( (string) $plugin ) : $folder );
	}

	// ---------------------------------------------------------------------------------------------
	// Execution: once, at the end of the request
	// ---------------------------------------------------------------------------------------------

	private static function schedule(): void {
		if ( self::$ran ) {
			// Something changed data after our flush (a late "shutdown" handler): flush right away.
			self::run_queue();
			return;
		}
		if ( ! self::$scheduled ) {
			self::$scheduled = true;
			// Late: WooCommerce syncs parent products with their variations in "shutdown".
			add_action( 'shutdown', [ self::class, 'on_shutdown' ], 9999 );
		}
	}

	public static function on_shutdown(): void {
		/**
		 * When switched on, the response is handed to the browser before the cache is flushed
		 * (PHP-FPM). Off by default; the "Czas" column in the panel shows how long a flush takes.
		 */
		if ( apply_filters( 'kalmed_cache_finish_request', false ) && function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::run_queue();
		self::$ran = true;
	}

	/**
	 * Sends everything collected so far and writes the result to the journal. Returns the
	 * journal entry, or null when there was nothing to flush.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function run_queue(): ?array {
		$full_reasons = self::$full_reasons;
		$posts        = self::$posts;
		$urls         = self::$urls;

		self::$full_reasons = [];
		self::$posts        = [];
		self::$urls         = [];

		if ( ! $full_reasons && ! $posts && ! $urls ) {
			return null;
		}
		$started = microtime( true );

		$paths      = []; // path for Site Tools => true
		$post_ids   = []; // post ID => true (every language version that has a page)
		$plain_urls = []; // URL => with children?
		$reasons    = $full_reasons;

		if ( ! $full_reasons ) {
			$front_reason = '';
			foreach ( $posts as $post_id => $reason ) {
				$reasons[] = $reason;
				foreach ( self::post_urls( (int) $post_id ) as $id => $url ) {
					$path = self::purge_path( $url, true );
					if ( null !== $path ) {
						$paths[ $path ]  = true;
						$post_ids[ $id ] = true;
					} elseif ( '' === $front_reason && null !== self::purge_path( $url, false ) ) {
						// The post is the front page of the site or of a language version.
						$front_reason = $reason;
					}
				}
			}
			foreach ( $urls as $url => $item ) {
				$path = self::purge_path( (string) $url, $item['children'] );
				if ( null !== $path ) {
					$reasons[]          = $item['reason'];
					$paths[ $path ]     = true;
					$plain_urls[ $url ] = $item['children'];
				}
			}
			if ( '' !== $front_reason ) {
				// Its address with everything below it is the whole site, so only a full flush clears it.
				$full_reasons = [ $front_reason . ' (strona główna)' ];
				$reasons      = $full_reasons;
			} elseif ( ! $paths ) {
				return null;
			} elseif ( count( $paths ) > self::MAX_PATHS ) {
				$full_reasons = [ sprintf( 'ponad %d adresów w jednym żądaniu (pierwszy powód: %s)', self::MAX_PATHS, $reasons[0] ) ];
				$reasons      = $full_reasons;
			} elseif ( ! apply_filters( 'kalmed_cache_targeted', true ) ) {
				// Emergency switch: in case the server does not accept flushing single paths.
				$full_reasons = [ $reasons[0] . ' (czyszczenie celowane wyłączone filtrem)' ];
				$reasons      = $full_reasons;
			}
		}

		$scope  = $full_reasons ? 'full' : 'targeted';
		$reason = $reasons[0] . ( count( $reasons ) > 1 ? sprintf( ' (i %d innych)', count( $reasons ) - 1 ) : '' );
		$entry  = [
			'time'    => time(),
			'scope'   => $scope,
			'reason'  => $reason,
			'request' => self::request_label(),
			'paths'   => [],
			'count'   => 0,
		];

		/**
		 * Other page caches on the site (an integration, e.g. WP-Optimize while it is still
		 * there) are flushed first: otherwise the server could store, right now, a stale page
		 * still served by that other cache. Each integration appends
		 * [ 'name' => string, 'result' => 'flushed' | 'failed: reason' ].
		 */
		$other = apply_filters( 'kalmed_cache_other_caches', [], $scope, 'full' === $scope ? [] : array_keys( $post_ids ), 'full' === $scope ? [] : $plain_urls );
		if ( is_array( $other ) && $other ) {
			$entry['other'] = array_values( array_filter( $other, 'is_array' ) );
		}

		if ( 'full' === $scope ) {
			$entry['siteground'] = self::send( self::site_path() . '(.*)' );
		} else {
			$entry['paths'] = array_slice( array_keys( $paths ), 0, 8 );
			$entry['count'] = count( $paths );

			$result = 'flushed';
			foreach ( array_keys( $paths ) as $path ) {
				$result = self::send( (string) $path );
				if ( 'flushed' !== $result ) {
					break;
				}
			}
			$entry['siteground'] = $result;

			// The targeted flush failed: one attempt to flush everything.
			if ( str_starts_with( $result, 'failed' ) ) {
				$entry['fallback'] = self::send( self::site_path() . '(.*)' );
			}
		}

		$entry['ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		self::write_log( $entry );

		return $entry;
	}

	/**
	 * Addresses of a post: post ID => URL, published only. A multilingual integration replaces
	 * the list with the addresses of every language version.
	 *
	 * @return array<int,string>
	 */
	private static function post_urls( int $post_id ): array {
		$urls = [];
		if ( 'publish' === get_post_status( $post_id ) ) {
			$url = get_permalink( $post_id );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[ $post_id ] = $url;
			}
		}
		$urls = apply_filters( 'kalmed_cache_post_urls', $urls, $post_id );
		return is_array( $urls ) ? array_filter( $urls, static fn( $url ): bool => is_string( $url ) && '' !== $url ) : [];
	}

	/**
	 * The path to flush in the form Site Tools takes: the path of the address, with "(.*)"
	 * appended for $with_children. Null when the address does not belong to this site, has
	 * parameters (the address of an unpublished post, "?p=123", has the path of the front page)
	 * or would mean the whole site or a whole language version.
	 */
	private static function purge_path( string $url, bool $with_children ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) || isset( $parts['query'] ) ) {
			return null;
		}
		$host = strtolower( (string) preg_replace( '/^www\./i', '', (string) ( $parts['host'] ?? '' ) ) );
		if ( '' !== $host && $host !== self::host() ) {
			return null;
		}
		$path = (string) $parts['path'];
		if ( ! str_starts_with( $path, self::site_path() ) || 1 === preg_match( '/[\s()*]/', $path ) ) {
			return null;
		}
		if ( $with_children && in_array( trailingslashit( $path ), self::root_paths(), true ) ) {
			return null;
		}
		return $path . ( $with_children ? '(.*)' : '' );
	}

	/** Host name of the site without "www.", the way Site Tools knows it. */
	private static function host(): string {
		return strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) ) );
	}

	/**
	 * Path of the site's directory, usually "/". Taken from the "home" setting, not from
	 * home_url(): in a request in another language a multilingual plugin returns "/en/" there
	 * and a full flush would cover one language version only.
	 */
	public static function site_path(): string {
		$path = trim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		return '' === $path ? '/' : '/' . $path . '/';
	}

	/**
	 * Paths under which the whole site or a whole language version lives ("/", "/en/"). A
	 * multilingual integration adds the language roots.
	 *
	 * @return string[]
	 */
	private static function root_paths(): array {
		$root  = self::site_path();
		$paths = apply_filters( 'kalmed_cache_root_paths', [ $root ], $root );
		return is_array( $paths ) ? array_map( 'strval', $paths ) : [ $root ];
	}

	// ---------------------------------------------------------------------------------------------
	// The SiteGround server
	// ---------------------------------------------------------------------------------------------

	private static function socket_address(): string {
		/** Address of the Site Tools socket; the filter is for tests on a local copy (a stand-in on TCP). */
		return (string) apply_filters( 'kalmed_cache_socket', 'unix://' . self::SOCKET );
	}

	public static function socket_exists(): bool {
		$address = self::socket_address();
		return ! str_starts_with( $address, 'unix://' ) || @file_exists( substr( $address, 7 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Asks Site Tools to remove from the Dynamic Cache the pages of this site that match the
	 * path. Returns "flushed", "unavailable" (not a SiteGround server) or "failed: reason".
	 */
	private static function send( string $path ): string {
		if ( ! self::socket_exists() ) {
			return 'unavailable';
		}
		$host = self::host();
		if ( '' === $host ) {
			return 'failed: adres witryny nie ma nazwy hosta';
		}
		if ( get_transient( self::PAUSE_TRANSIENT ) ) {
			return 'failed: pominięto, Site Tools nie odpowiadało chwilę wcześniej';
		}

		$socket = @stream_socket_client( self::socket_address(), $error_code, $error_message, 3 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $socket ) {
			set_transient( self::PAUSE_TRANSIENT, 1, self::PAUSE_SECONDS );
			return 'failed: brak połączenia z Site Tools (' . sanitize_text_field( (string) $error_message ) . ')';
		}
		stream_set_timeout( $socket, 5 );

		// The same fields, in the same order and form, as the SiteGround plugin sends them.
		$request = [
			'api'      => 'domain-all',
			'cmd'      => 'update',
			'params'   => [
				'flush_cache' => '1',
				'id'          => $host,
				'path'        => $path,
			],
			'settings' => [ 'json' => 1 ],
		];
		fwrite( $socket, wp_json_encode( $request, JSON_FORCE_OBJECT ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$response = fgets( $socket, 32 * 1024 );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$result = is_string( $response ) ? json_decode( $response, true ) : null;
		if ( ! is_array( $result ) ) {
			set_transient( self::PAUSE_TRANSIENT, 1, self::PAUSE_SECONDS );
			return 'failed: brak odpowiedzi Site Tools';
		}
		if ( isset( $result['err_code'] ) ) {
			return 'failed: ' . sanitize_text_field( $result['err_code'] . ' ' . ( $result['message'] ?? '' ) );
		}
		return 'flushed';
	}

	// ---------------------------------------------------------------------------------------------
	// Journal
	// ---------------------------------------------------------------------------------------------

	/** @return array{entries:array<int,array<string,mixed>>,day:string,full:int,targeted:int} */
	public static function read_log(): array {
		$log = get_option( self::LOG_OPTION );
		return [
			'entries'  => is_array( $log ) && is_array( $log['entries'] ?? null ) ? array_values( array_filter( $log['entries'], 'is_array' ) ) : [],
			'day'      => is_array( $log ) ? (string) ( $log['day'] ?? '' ) : '',
			'full'     => is_array( $log ) ? (int) ( $log['full'] ?? 0 ) : 0,
			'targeted' => is_array( $log ) ? (int) ( $log['targeted'] ?? 0 ) : 0,
		];
	}

	/** @param array<string,mixed> $entry */
	private static function write_log( array $entry ): void {
		$log   = self::read_log();
		$today = (string) wp_date( 'Y-m-d' );
		if ( $today !== $log['day'] ) {
			$log['day']      = $today;
			$log['full']     = 0;
			$log['targeted'] = 0;
		}
		++$log[ 'full' === $entry['scope'] ? 'full' : 'targeted' ];
		array_unshift( $log['entries'], $entry );
		$log['entries'] = array_slice( $log['entries'], 0, self::LOG_LIMIT );
		update_option( self::LOG_OPTION, $log, false );
	}

	private static function request_label(): string {
		$kind = match ( true ) {
			defined( 'WP_CLI' ) && WP_CLI             => 'WP-CLI',
			wp_doing_cron()                           => 'cron',
			defined( 'REST_REQUEST' ) && REST_REQUEST => 'REST',
			wp_doing_ajax()                           => 'AJAX',
			is_admin()                                => 'panel',
			default                                   => 'strona',
		};
		$user = is_user_logged_in() ? wp_get_current_user()->user_login : '';
		return '' !== $user ? $kind . ', ' . $user : $kind;
	}

	/** @param array<string,mixed> $entry */
	public static function entry_failed( array $entry ): bool {
		$siteground = (string) ( $entry['siteground'] ?? '' );
		// A failed targeted flush after which everything was flushed is not a problem.
		if ( str_starts_with( $siteground, 'failed' ) && 'flushed' !== ( $entry['fallback'] ?? '' ) ) {
			return true;
		}
		foreach ( (array) ( $entry['other'] ?? [] ) as $other ) {
			if ( is_array( $other ) && str_starts_with( (string) ( $other['result'] ?? '' ), 'failed' ) ) {
				return true;
			}
		}
		return false;
	}

	/** The result of a journal entry in one sentence. @param array<string,mixed> $entry */
	public static function result_label( array $entry ): string {
		$siteground = (string) ( $entry['siteground'] ?? '' );
		$label      = match ( true ) {
			'flushed' === $siteground                => 'Dynamic Cache: wyczyszczony',
			'unavailable' === $siteground            => 'Dynamic Cache: brak na tym serwerze (nic nie wysłano)',
			str_starts_with( $siteground, 'failed' ) => 'Dynamic Cache: NIE wyczyszczony (' . substr( $siteground, 8 ) . ')',
			default                                  => 'Dynamic Cache: ?',
		};
		if ( isset( $entry['fallback'] ) ) {
			$label .= 'flushed' === $entry['fallback']
				? '; zamiast tego wyczyszczono całą witrynę'
				: '; próba wyczyszczenia całej witryny też nieudana – wyczyść ręcznie w Site Tools';
		} elseif ( str_starts_with( $siteground, 'failed' ) ) {
			$label .= ' – wyczyść ręcznie w Site Tools';
		}
		foreach ( (array) ( $entry['other'] ?? [] ) as $other ) {
			if ( ! is_array( $other ) ) {
				continue;
			}
			$name   = (string) ( $other['name'] ?? '' );
			$result = (string) ( $other['result'] ?? '' );
			if ( 'flushed' === $result ) {
				$label .= '; ' . $name . ': wyczyszczony';
			} elseif ( str_starts_with( $result, 'failed' ) ) {
				$label .= '; ' . $name . ': błąd (' . substr( $result, 8 ) . ')';
			}
		}
		return $label;
	}

	public static function format_time( int $timestamp ): string {
		return (string) wp_date( 'j.m.Y H:i:s', $timestamp );
	}
}
