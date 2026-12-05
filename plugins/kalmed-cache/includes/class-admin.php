<?php
/**
 * The plugin's screen in the panel: state, manual flush, journal.
 *
 * @package KalmedCache
 */

declare(strict_types=1);

namespace Kalmed\Cache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	private const PAGE = 'kalmed-cache';

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ], 20 );
		add_action( 'admin_post_kalmed_cache_flush', [ self::class, 'handle_flush' ] );
		add_action( 'admin_post_kalmed_cache_url', [ self::class, 'handle_url' ] );
	}

	/**
	 * Under the site's own menu when the site's plugin names it (the constant, as for KAL-Med
	 * Mail, or the filter); otherwise under "Narzędzia".
	 */
	private static function parent_slug(): string {
		$default = defined( 'KALMED_CF_MENU_SLUG' ) ? (string) KALMED_CF_MENU_SLUG : 'tools.php';

		return (string) apply_filters( 'kalmed_cache_admin_parent', $default );
	}

	public static function menu(): void {
		$parent = self::parent_slug();
		add_submenu_page(
			$parent,
			'KAL-Med Cache',
			'tools.php' === $parent ? 'KAL-Med Cache' : 'Cache stron',
			Cache::capability(),
			self::PAGE,
			[ self::class, 'render' ]
		);
	}

	public static function page_url(): string {
		$parent = self::parent_slug();

		return add_query_arg( 'page', self::PAGE, admin_url( str_ends_with( $parent, '.php' ) ? $parent : 'admin.php' ) );
	}

	public static function handle_flush(): void {
		if ( ! current_user_can( Cache::capability() ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		check_admin_referer( 'kalmed_cache_flush_action', 'kalmed_cache_flush_nonce' );

		Cache::flush_all( 'ręcznie z panelu' );
		self::redirect_with_result( Cache::run_queue() );
	}

	public static function handle_url(): void {
		if ( ! current_user_can( Cache::capability() ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		check_admin_referer( 'kalmed_cache_url_action', 'kalmed_cache_url_nonce' );

		$url           = isset( $_POST['kalmed_cache_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['kalmed_cache_url'] ) ) ) : '';
		$with_children = ! empty( $_POST['kalmed_cache_children'] );
		if ( '' === $url || ! Cache::is_purgeable_url( $url, $with_children ) ) {
			self::redirect_with_result( null, 'badurl' );
		}
		Cache::purge_url( $url, 'ręcznie z panelu: ' . $url, $with_children );
		self::redirect_with_result( Cache::run_queue() );
	}

	/** @param array<string,mixed>|null $entry */
	private static function redirect_with_result( ?array $entry, string $code = '' ): void {
		if ( '' === $code ) {
			$code = match ( true ) {
				null === $entry                                  => 'nothing',
				Cache::entry_failed( $entry )                    => 'failed',
				'unavailable' === ( $entry['siteground'] ?? '' ) => 'local',
				default                                          => 'done',
			};
		}
		wp_safe_redirect( add_query_arg( 'kalmed_cache_result', $code, self::page_url() ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( Cache::capability() ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		$status  = Cache::status();
		$log     = Cache::read_log();
		$deploy  = Cache::last_deploy_time();
		$result  = isset( $_GET['kalmed_cache_result'] ) ? sanitize_key( (string) wp_unslash( $_GET['kalmed_cache_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices = [
			'done'    => [ 'success', 'Gotowe. Wynik jest w pierwszym wierszu dziennika.' ],
			'local'   => [ 'info', 'To nie jest serwer SiteGround, więc do Dynamic Cache nic nie zostało wysłane. Wynik jest w dzienniku.' ],
			'failed'  => [ 'error', 'Czyszczenie się nie udało – szczegóły w pierwszym wierszu dziennika. Wyczyść cache ręcznie: Site Tools → Speed → Caching → Flush Cache.' ],
			'badurl'  => [ 'error', 'Tego adresu nie da się wyczyścić: musi należeć do tej witryny i nie może mieć parametrów. Adres całej witryny albo całej wersji językowej razem z podstronami czyści przycisk „Wyczyść cały cache”.' ],
			'nothing' => [ 'info', 'Nie było czego czyścić.' ],
		];
		$rows    = [
			[ 'Serwer', $status['on_siteground'] ? 'SiteGround – gniazdo Site Tools jest dostępne' : 'To nie jest serwer SiteGround (kopia lokalna) – nic nie jest wysyłane' ],
		];
		foreach ( (array) apply_filters( 'kalmed_cache_status_rows', [] ) as $row ) {
			if ( is_array( $row ) && isset( $row[0], $row[1] ) ) {
				$rows[] = [ (string) $row[0], (string) $row[1] ];
			}
		}
		$rows[] = [ 'Dzisiaj', sprintf( 'cała witryna: %d, celowane: %d', $status['today_full'], $status['today_targeted'] ) ];
		?>
		<div class="wrap">
			<h1>KAL-Med Cache <span style="font-size:13px; color:#646970; font-weight:400;">wersja <?php echo esc_html( VERSION ); ?></span></h1>
			<?php if ( isset( $notices[ $result ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $result ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $result ][1] ); ?></p></div>
			<?php endif; ?>

			<p style="max-width:850px;">
				Gotowe strony trzyma serwer SiteGround (Dynamic Cache, do 12 godzin). Witryna czyści je sama: całość po edycji stron, wpisów i menu, po zmianie ustawień
				i po wdrożeniu nowych plików. W sklepie dodatkowo stronę produktu po każdej zmianie stanu magazynowego, a całą witrynę po zmianie ceny, nazwy, dostępności lub kategorii produktu.
			</p>

			<table class="widefat striped" style="max-width:850px; margin:16px 0;">
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<th scope="row" style="width:220px;"><?php echo esc_html( $row[0] ); ?></th>
							<td><?php echo esc_html( $row[1] ); ?></td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row">Ostatnie czyszczenie</th>
						<td<?php echo $status['problem'] ? ' style="color:#d63638; font-weight:600;"' : ''; ?>><?php echo esc_html( $status['last_text'] ); ?></td>
					</tr>
					<tr>
						<th scope="row">Ostatnie wdrożenie plików</th>
						<td><?php echo esc_html( $deploy > 0 ? Cache::format_time( $deploy ) : '–' ); ?></td>
					</tr>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:16px 0;">
				<input type="hidden" name="action" value="kalmed_cache_flush">
				<?php wp_nonce_field( 'kalmed_cache_flush_action', 'kalmed_cache_flush_nonce' ); ?>
				<button type="submit" class="button button-primary">Wyczyść cały cache</button>
				<span class="description" style="margin-left:8px;">Pierwsze wejście na każdą stronę będzie potem wolniejsze, kolejne znowu szybkie.</span>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:16px 0;">
				<input type="hidden" name="action" value="kalmed_cache_url">
				<?php wp_nonce_field( 'kalmed_cache_url_action', 'kalmed_cache_url_nonce' ); ?>
				<label for="kalmed_cache_url" class="screen-reader-text">Adres strony do wyczyszczenia</label>
				<input type="url" id="kalmed_cache_url" name="kalmed_cache_url" class="regular-text" placeholder="<?php echo esc_attr( (string) get_option( 'home' ) . '/…' ); ?>" required>
				<label style="margin:0 8px;"><input type="checkbox" name="kalmed_cache_children" value="1" checked> razem z podstronami</label>
				<button type="submit" class="button">Wyczyść ten adres</button>
			</form>

			<h2>Dziennik (ostatnie <?php echo esc_html( (string) Cache::LOG_LIMIT ); ?>)</h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th style="width:140px;">Kiedy</th>
						<th style="width:110px;">Zakres</th>
						<th>Powód</th>
						<th style="width:130px;">Żądanie</th>
						<th>Wynik</th>
						<th style="width:70px;">Czas</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $log['entries'] ) : ?>
						<tr><td colspan="6">Jeszcze nic nie czyszczono.</td></tr>
					<?php endif; ?>
					<?php foreach ( $log['entries'] as $entry ) : ?>
						<tr>
							<td><?php echo esc_html( Cache::format_time( (int) ( $entry['time'] ?? 0 ) ) ); ?></td>
							<td>
								<?php echo esc_html( 'full' === ( $entry['scope'] ?? '' ) ? 'cała witryna' : sprintf( 'celowane (%d)', (int) ( $entry['count'] ?? 0 ) ) ); ?>
							</td>
							<td>
								<?php echo esc_html( (string) ( $entry['reason'] ?? '' ) ); ?>
								<?php if ( ! empty( $entry['paths'] ) && is_array( $entry['paths'] ) ) : ?>
									<br><code style="font-size:11px;"><?php echo esc_html( implode( '  ', array_map( 'strval', $entry['paths'] ) ) ); ?></code>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) ( $entry['request'] ?? '' ) ); ?></td>
							<td<?php echo Cache::entry_failed( $entry ) ? ' style="color:#d63638; font-weight:600;"' : ''; ?>><?php echo esc_html( Cache::result_label( $entry ) ); ?></td>
							<td><?php echo esc_html( (int) ( $entry['ms'] ?? 0 ) . ' ms' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
