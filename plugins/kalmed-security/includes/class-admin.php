<?php
/**
 * The plugin's screen in the panel (state, accounts, the requirement) and its notices.
 *
 * @package KalmedSecurity
 */

declare(strict_types=1);

namespace Kalmed\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	private const PAGE       = 'kalmed-security';
	private const CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ], 20 );
		add_action( 'admin_post_kalmed_security_save', [ self::class, 'handle_save' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
		add_filter( 'kalmed_admin_modules', [ self::class, 'overview_row' ] );
	}

	/**
	 * Under the site's own menu when the site's plugin names it (the constant, as for KAL-Med
	 * Mail and KAL-Med Cache, or the filter); otherwise under "Narzędzia".
	 */
	private static function parent_slug(): string {
		$default = defined( 'KALMED_CF_MENU_SLUG' ) ? (string) KALMED_CF_MENU_SLUG : 'tools.php';

		return (string) apply_filters( 'kalmed_security_admin_parent', $default );
	}

	public static function menu(): void {
		$parent = self::parent_slug();
		add_submenu_page(
			$parent,
			'KAL-Med Security',
			'tools.php' === $parent ? 'KAL-Med Security' : 'Ochrona panelu',
			self::CAPABILITY,
			self::PAGE,
			[ self::class, 'render' ]
		);
	}

	/**
	 * A label of the "Two Factor" plugin as that plugin shows it on this site: in English until its
	 * language pack is installed, translated afterwards.
	 */
	private static function label( string $english ): string {
		return translate( $english, 'two-factor' ); // phpcs:ignore WordPress.WP.I18n
	}

	public static function page_url(): string {
		$parent = self::parent_slug();

		return add_query_arg( 'page', self::PAGE, admin_url( str_ends_with( $parent, '.php' ) ? $parent : 'admin.php' ) );
	}

	/**
	 * A row on the overview screen of a site that has one (kalmed.co.uk: KAL-Med → Przegląd).
	 *
	 * @param mixed $modules Rows so far.
	 * @return mixed
	 */
	public static function overview_row( $modules ) {
		if ( ! is_array( $modules ) ) {
			return $modules;
		}
		$modules[] = [
			'title'       => 'Ochrona panelu: logowanie dwuetapowe, lista loginów, nagłówki',
			'kind'        => 'Stałe',
			'description' => 'Wtyczka KAL-Med Security ' . VERSION . '. Drugi etap logowania (kod z aplikacji w telefonie, kody zapasowe) daje wtyczka „Two Factor”; ustawia się go w profilu: Użytkownicy → Profil → „' . self::label( 'Two-Factor Options' ) . '”. Wtyczka zamyka publiczną listę loginów (REST API, oEmbed, archiwum autora, komunikat formularza logowania) i dodaje nagłówki bezpieczeństwa. Wymóg i pauza awaryjna: ekran „Ochrona panelu”.',
			'status'      => Two_Factor::status_text(),
		];

		return $modules;
	}

	public static function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		check_admin_referer( 'kalmed_security_save_action', 'kalmed_security_save_nonce' );

		$require = ! empty( $_POST['kalmed_security_require'] );
		$roles   = isset( $_POST['kalmed_security_roles'] ) && is_array( $_POST['kalmed_security_roles'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['kalmed_security_roles'] ) )
			: [];
		$before  = Settings::get();

		// Switching the requirement on is refused unless the person doing it can still get in
		// afterwards without any e-mail: the code for an account without a method goes out by
		// wp_mail(), and the site's mail may be the thing that is broken.
		if ( $require && ! $before['require'] ) {
			if ( ! Two_Factor::active() ) {
				self::redirect( 'noplugin' );
			}
			if ( [] === Two_Factor::own_methods( wp_get_current_user() ) ) {
				self::redirect( 'nomethod' );
			}
		}

		Settings::save( $require, $roles );
		self::redirect( 'saved' );
	}

	private static function redirect( string $code ): void {
		wp_safe_redirect( add_query_arg( 'kalmed_security_result', $code, self::page_url() ) );
		exit;
	}

	/**
	 * The pause (to every administrator) and the missing second step (to the covered account that
	 * has none).
	 */
	public static function notices(): void {
		if ( ! Two_Factor::active() ) {
			return;
		}
		$user    = wp_get_current_user();
		$covered = Two_Factor::covers( (int) $user->ID );
		$pause   = Two_Factor::pause_text();
		if ( '' !== $pause && ( $covered || current_user_can( self::CAPABILITY ) ) ) {
			echo '<div class="notice notice-error"><p><strong>KAL-Med:</strong> ' . esc_html( $pause ) . 'W tym czasie każde konto loguje się samym hasłem. Pauzę kończy plik z datą z przeszłości.</p></div>';
		}
		if ( ! $covered || Two_Factor::is_local() || [] !== Two_Factor::own_methods( $user ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->id, [ 'profile', 'user-edit' ], true ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>KAL-Med:</strong> to konto nie ma logowania dwuetapowego. '
			. '<a href="' . esc_url( admin_url( 'profile.php#two-factor-options' ) ) . '">Włącz je w profilu</a> – aplikacja w telefonie („' . esc_html( self::label( 'Authenticator App' ) ) . '”) i kody zapasowe („' . esc_html( self::label( 'Recovery Codes' ) ) . '”).</p></div>';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Brak uprawnień.' );
		}
		$status   = Two_Factor::status();
		$settings = Settings::get();
		$choices  = Settings::extra_role_choices();
		$headers  = Headers::headers();
		$result   = isset( $_GET['kalmed_security_result'] ) ? sanitize_key( (string) wp_unslash( $_GET['kalmed_security_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notices  = [
			'saved'    => [ 'success', 'Ustawienia zapisane.' ],
			'noplugin' => [ 'error', 'Wymóg nie został włączony: wtyczka „Two Factor” nie jest włączona na tej stronie.' ],
			'nomethod' => [ 'error', 'Wymóg nie został włączony: Twoje konto nie ma jeszcze własnego drugiego etapu. Najpierw ustaw go w profilu (Użytkownicy → Profil → „' . self::label( 'Two-Factor Options' ) . '”: „' . self::label( 'Authenticator App' ) . '” i „' . self::label( 'Recovery Codes' ) . '”) i sprawdź logowanie w oknie prywatnym.' ],
		];

		if ( ! $status['active'] ) {
			$requirement = 'NIE DZIAŁA – wtyczka „Two Factor” nie jest włączona';
		} elseif ( $status['required'] ) {
			$requirement = 'wymagany: konto objęte wymogiem, które nie ma własnego drugiego etapu, dostaje po haśle kod e-mailem na adres konta';
		} elseif ( $status['local'] && $status['setting'] ) {
			$requirement = 'włączony w ustawieniach, ale to jest kopia lokalna – tutaj nie działa, konto bez drugiego etapu loguje się samym hasłem';
		} else {
			$requirement = 'niewymagany: konto bez drugiego etapu loguje się samym hasłem';
		}
		// On a local copy the plugin folder is a link to another place on the disk; the path shown is
		// the one on the server.
		$root       = wp_normalize_path( ABSPATH );
		$pause_file = wp_normalize_path( Two_Factor::pause_file() );
		$pause_path = str_starts_with( $pause_file, $root )
			? substr( $pause_file, strlen( $root ) )
			: 'wp-content/plugins/' . basename( dirname( FILE ) ) . '/' . Two_Factor::PAUSE_FILE;
		?>
		<div class="wrap">
			<h1>KAL-Med Security <span style="font-size:13px; color:#646970; font-weight:400;">wersja <?php echo esc_html( VERSION ); ?></span></h1>
			<?php if ( isset( $notices[ $result ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $result ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notices[ $result ][1] ); ?></p></div>
			<?php endif; ?>

			<p style="max-width:850px;">
				Drugi etap logowania (kod z aplikacji w telefonie, kody zapasowe) daje wtyczka „Two Factor”. Każde konto ustawia go samo:
				Użytkownicy → Profil → „<?php echo esc_html( self::label( 'Two-Factor Options' ) ); ?>”. Ta wtyczka pilnuje, żeby konta z dostępem do panelu nie dało się otworzyć samym hasłem,
				zamyka publiczną listę loginów i dodaje nagłówki bezpieczeństwa.
			</p>

			<table class="widefat striped" style="max-width:850px; margin:16px 0;">
				<tbody>
					<tr>
						<th scope="row" style="width:220px;">Drugi etap logowania</th>
						<td<?php echo ( ! $status['active'] || ( ! $status['required'] && ! $status['local'] ) ) ? ' style="color:#d63638; font-weight:600;"' : ''; ?>><?php echo esc_html( $requirement ); ?></td>
					</tr>
					<tr>
						<th scope="row">Konta objęte wymogiem</th>
						<td><?php echo esc_html( sprintf( '%d z %d ma własny drugi etap', $status['protected'], $status['total'] ) ); ?></td>
					</tr>
					<?php if ( $status['pause_until'] > 0 ) : ?>
						<tr>
							<th scope="row">Pauza awaryjna</th>
							<td style="color:#d63638; font-weight:600;"><?php echo esc_html( 'TRWA do ' . gmdate( 'Y-m-d H:i', $status['pause_until'] ) . ' UTC – każde konto loguje się samym hasłem' ); ?></td>
						</tr>
					<?php endif; ?>
					<tr>
						<th scope="row">Loginy</th>
						<td>lista użytkowników w REST API i archiwum autora odpowiadają 404 każdemu, kto nie pracuje w panelu; odpowiedź oEmbed nie podaje autora; formularz logowania odpowiada jednym zdaniem na zły login i na złe hasło</td>
					</tr>
					<tr>
						<th scope="row">Nagłówki bezpieczeństwa</th>
						<td>
							<?php if ( ! $headers ) : ?>
								żaden nie jest wysyłany
							<?php endif; ?>
							<?php foreach ( $headers as $name => $value ) : ?>
								<code style="font-size:12px;"><?php echo esc_html( $name . ': ' . $value ); ?></code><br>
							<?php endforeach; ?>
							<?php if ( ! isset( $headers['Strict-Transport-Security'] ) ) : ?>
								<span class="description">„Tylko HTTPS” (Strict-Transport-Security) jest wysyłany tylko wtedy, gdy adres strony zaczyna się od https.</span>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>

			<h2>Konta objęte wymogiem</h2>
			<table class="widefat striped" style="max-width:850px;">
				<thead>
					<tr>
						<th>Konto</th>
						<th>Rola</th>
						<th>Własny drugi etap</th>
						<th>Hasła aplikacji</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $status['accounts'] ) : ?>
						<tr><td colspan="4">Brak kont.</td></tr>
					<?php endif; ?>
					<?php foreach ( $status['accounts'] as $account ) : ?>
						<?php
						$role_names = [];
						foreach ( (array) $account['roles'] as $role ) {
							$role_names[] = translate_user_role( (string) ( wp_roles()->roles[ $role ]['name'] ?? $role ) );
						}
						?>
						<tr>
							<td><?php echo esc_html( (string) $account['name'] ); ?></td>
							<td><?php echo esc_html( implode( ', ', $role_names ) ); ?></td>
							<td<?php echo [] === $account['methods'] ? ' style="color:#d63638; font-weight:600;"' : ''; ?>>
								<?php echo esc_html( [] !== $account['methods'] ? implode( ', ', (array) $account['methods'] ) : 'BRAK' ); ?>
							</td>
							<td><?php echo esc_html( (int) $account['app_passwords'] > 0 ? (int) $account['app_passwords'] . ' – logują bez drugiego etapu' : '0' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description" style="max-width:850px;">
				Hasło aplikacji (Użytkownicy → Profil → „Hasła aplikacji”) służy programom, na przykład aplikacji WooCommerce w telefonie, i loguje bez drugiego etapu – tak działa WordPress.
				Hasła, których nikt już nie używa, warto unieważnić w profilu.
			</p>

			<h2>Wymóg drugiego etapu</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:850px;">
				<input type="hidden" name="action" value="kalmed_security_save">
				<?php wp_nonce_field( 'kalmed_security_save_action', 'kalmed_security_save_nonce' ); ?>
				<p>
					<label>
						<input type="checkbox" name="kalmed_security_require" value="1" <?php checked( $settings['require'] ); ?>>
						<strong>Wymagaj drugiego etapu od administratorów</strong>
					</label><br>
					<span class="description">
						Administrator, który nie ustawił własnego drugiego etapu, dostaje po haśle kod e-mailem na adres swojego konta – adres każdego administratora musi działać.
						Włączyć może to tylko konto, które ma już własny drugi etap. Na kopii lokalnej wymóg nie działa.
					</span>
				</p>
				<?php if ( $choices ) : ?>
					<p>Wymóg obejmuje także role:</p>
					<p>
						<?php foreach ( $choices as $key => $name ) : ?>
							<label style="display:inline-block; margin-right:16px;">
								<input type="checkbox" name="kalmed_security_roles[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $settings['roles'], true ) ); ?>>
								<?php echo esc_html( $name ); ?>
							</label>
						<?php endforeach; ?>
					</p>
				<?php endif; ?>
				<p><button type="submit" class="button button-primary">Zapisz ustawienia</button></p>
			</form>

			<h2>Zgubiony telefon i kody zapasowe</h2>
			<p style="max-width:850px;">
				Drugi etap można wstrzymać na najwyżej 24 godziny plikiem wysłanym na serwer przez FTP:
				<code><?php echo esc_html( $pause_path ); ?></code> z jedną linią
				<code>&lt;?php return '<?php echo esc_html( gmdate( 'Y-m-d H:i', time() + 2 * HOUR_IN_SECONDS ) ); ?>';</code>
				(koniec pauzy, czas UTC). W czasie pauzy każde konto loguje się samym hasłem, a każdy ekran panelu o tym ostrzega.
				Pauzę kończy ta godzina, 24 godziny od zapisania pliku albo plik z datą z przeszłości.
			</p>
		</div>
		<?php
	}
}
