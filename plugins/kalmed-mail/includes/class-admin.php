<?php
/**
 * The settings screen: connection data, a test message, the retry queue and the self-check, the
 * token of the status address, and the journal of the last messages.
 *
 * It sits under the site's "KAL-Med" menu when the site has one (kalmed.co.uk), otherwise under
 * "Ustawienia". A site can point it elsewhere with the "kalmed_mail_admin_parent" filter.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	private const PAGE       = 'kalmed-mail';
	private const CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_post_kalmed_mail_save', [ self::class, 'handle_save' ] );
		add_action( 'admin_post_kalmed_mail_test', [ self::class, 'handle_test' ] );
		add_action( 'admin_post_kalmed_mail_clear_log', [ self::class, 'handle_clear_log' ] );
		add_action( 'admin_post_kalmed_mail_run_queue', [ self::class, 'handle_run_queue' ] );
		add_action( 'admin_post_kalmed_mail_check', [ self::class, 'handle_check' ] );
		add_action( 'admin_post_kalmed_mail_status_token', [ self::class, 'handle_status_token' ] );
		add_action( 'admin_notices', [ self::class, 'notices' ] );
		add_filter( 'kalmed_admin_modules', [ self::class, 'overview_row' ] );
	}

	private static function parent_slug(): string {
		$default = defined( 'KALMED_CF_MENU_SLUG' ) ? (string) KALMED_CF_MENU_SLUG : 'options-general.php';

		return (string) apply_filters( 'kalmed_mail_admin_parent', $default );
	}

	public static function menu(): void {
		$parent = self::parent_slug();
		add_submenu_page(
			$parent,
			'KAL-Med Mail',
			'options-general.php' === $parent ? 'KAL-Med Mail' : 'Poczta',
			self::CAPABILITY,
			self::PAGE,
			[ self::class, 'render' ]
		);
	}

	private static function page_url(): string {
		$parent = self::parent_slug();

		return add_query_arg( 'page', self::PAGE, admin_url( str_ends_with( $parent, '.php' ) ? $parent : 'admin.php' ) );
	}

	/** One sentence about the current state, for the screen, the notices and the KAL-Med overview. */
	private static function state(): string {
		$settings = Settings::all();
		$problem  = Settings::problem();

		if ( empty( $settings['enabled'] ) ) {
			return 'Wyłączona. Poczta idzie dotychczasową drogą.';
		}
		if ( null !== $problem ) {
			return 'Włączona, ale nie działa: ' . $problem . ' Poczta idzie dotychczasową drogą.';
		}

		return 'Włączona. Nadawca: ' . $settings['from_email'] . '.';
	}

	/**
	 * @param array<int, array<string, string>> $modules
	 * @return array<int, array<string, string>>
	 */
	public static function overview_row( array $modules ): array {
		$counts    = Log::counts();
		$modules[] = [
			'title'       => 'KAL-Med Mail ' . VERSION,
			'kind'        => 'Stałe (wspólna wtyczka)',
			'description' => 'Wysyła pocztę strony (formularze, powiadomienia) przez Microsoft 365 z jednej skrzynki.',
			'status'      => self::state()
				. ( $counts['sent'] + $counts['failed'] > 0 ? ' Ostatnie wiadomości: ' . $counts['sent'] . ' przyjętych, ' . $counts['failed'] . ' nieudanych.' : '' )
				. ( Queue::waiting()['count'] > 0 ? ' W kolejce ponowień: ' . Queue::waiting()['count'] . '.' : '' ),
			'url'         => self::page_url(),
		];

		return $modules;
	}

	public static function notices(): void {
		if ( ! current_user_can( self::CAPABILITY ) || empty( Settings::all()['enabled'] ) ) {
			return;
		}

		$link     = ' <a href="' . esc_url( self::page_url() ) . '">KAL-Med Mail</a>';
		$messages = [];

		$problem = Settings::problem();
		if ( null !== $problem ) {
			$messages[] = [ 'error', 'KAL-Med Mail: wysyłka przez Microsoft 365 jest włączona, ale nie działa. ' . $problem ];
		} else {
			$last    = Log::last();
			$waiting = Queue::waiting();
			$lost    = Queue::lost();
			if ( null !== $last && empty( $last['ok'] ) && empty( $last['queued'] ) ) {
				$messages[] = [ 'error', 'KAL-Med Mail: ostatnia wiadomość (' . wp_date( 'Y-m-d H:i', (int) $last['time'] ) . ') nie została wysłana. ' . (string) $last['error'] ];
			} elseif ( $lost['last_24h'] > 0 ) {
				$messages[] = [ 'error', 'KAL-Med Mail: w ostatnich 24 godzinach przepadło wiadomości: ' . $lost['last_24h'] . ' (ostatnia ' . wp_date( 'Y-m-d H:i', (int) $lost['last'] ) . '). Szczegóły w dzienniku.' ];
			}
			if ( $waiting['count'] > 0 ) {
				$messages[] = [ 'warning', 'KAL-Med Mail: Microsoft 365 nie przyjął wiadomości i czekają one na ponowienie: ' . $waiting['count'] . ' (najstarsza od ' . wp_date( 'Y-m-d H:i', (int) $waiting['oldest'] ) . '). Wtyczka ponawia sama, najdłużej przez 24 godziny.' ];
			}
			$check = Health::last_check();
			if ( null !== $check && false === $check['ok'] ) {
				$messages[] = [ 'error', 'KAL-Med Mail: kontrola połączenia z Microsoft 365 (' . wp_date( 'Y-m-d H:i', $check['time'] ) . ') nie powiodła się. ' . $check['error'] ];
			}
		}

		$days = Settings::secret_days_left();
		if ( null !== $days && $days < 0 ) {
			$messages[] = [ 'error', 'KAL-Med Mail: hasło aplikacji w Microsoft Entra wygasło. Utwórz nowe i wpisz je w ustawieniach.' ];
		} elseif ( null !== $days && $days <= 30 ) {
			$messages[] = [ 'warning', 'KAL-Med Mail: hasło aplikacji w Microsoft Entra wygasa za ' . $days . ' dni. Utwórz nowe i wpisz je w ustawieniach, zanim poczta przestanie wychodzić.' ];
		}

		foreach ( $messages as [ $type, $text ] ) {
			echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . $link . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.' ), 403 );
		}
		check_admin_referer( $action );
	}

	/** @param array{0:string, 1:string} $flash [type, text] shown once after the redirect. */
	private static function back( array $flash ): void {
		set_transient( 'kalmed_mail_flash_' . get_current_user_id(), $flash, 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_save(): void {
		self::guard( 'kalmed_mail_save' );

		$input  = wp_unslash( $_POST['kalmed_mail'] ?? [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is validated in Settings::save().
		$errors = Settings::save( is_array( $input ) ? $input : [] );

		self::back( $errors ? [ 'error', 'Zapisano z uwagami: ' . implode( ' ', $errors ) ] : [ 'success', 'Ustawienia zapisane.' ] );
	}

	public static function handle_test(): void {
		self::guard( 'kalmed_mail_test' );

		$to = sanitize_email( wp_unslash( (string) ( $_POST['kalmed_mail_test_to'] ?? '' ) ) );
		if ( ! is_email( $to ) ) {
			self::back( [ 'error', 'Podaj poprawny adres odbiorcy wiadomości próbnej.' ] );
		}

		$problem = Settings::problem();
		if ( null !== $problem ) {
			self::back( [ 'error', 'Wiadomość próbna nie została wysłana. ' . $problem ] );
		}

		$failure = '';
		$catch   = static function ( $error ) use ( &$failure ): void {
			$failure = $error instanceof \WP_Error ? $error->get_error_message() : 'nieznany błąd';
		};

		// The test goes through Microsoft 365 also while sending is still switched off,
		// so the connection can be checked before any real message depends on it.
		Transport::$force = true;
		add_action( 'wp_mail_failed', $catch );
		$sent = wp_mail(
			$to,
			'KAL-Med Mail: wiadomość próbna',
			"To jest wiadomość próbna ze strony " . home_url() . ", wysłana przez Microsoft 365 (wtyczka KAL-Med Mail " . VERSION . ").\n\nJeśli ją czytasz, wysyłka działa."
		);
		remove_action( 'wp_mail_failed', $catch );
		Transport::$force = false;

		self::back(
			$sent
				? [ 'success', 'Microsoft 365 przyjął wiadomość próbną do ' . $to . '. Sprawdź skrzynkę, także folder ze spamem.' ]
				: [ 'error', 'Wiadomość próbna nie została wysłana. ' . $failure ]
		);
	}

	public static function handle_clear_log(): void {
		self::guard( 'kalmed_mail_clear_log' );
		Log::clear();
		self::back( [ 'success', 'Dziennik wyczyszczony.' ] );
	}

	public static function handle_run_queue(): void {
		self::guard( 'kalmed_mail_run_queue' );

		$result = Queue::run();
		if ( ! $result['ran'] ) {
			self::back( $result['waiting'] > 0 ? [ 'warning', 'Kolejka jest właśnie wysyłana przez inne zadanie. Odśwież stronę za minutę.' ] : [ 'success', 'Kolejka jest pusta.' ] );
		}

		self::back(
			[
				$result['failed'] + $result['lost'] > 0 ? 'warning' : 'success',
				'Kolejka: wysłane ' . $result['sent'] . ', nadal nieprzyjęte ' . $result['failed'] . ', utracone ' . $result['lost'] . ', czeka ' . $result['waiting'] . '.',
			]
		);
	}

	public static function handle_check(): void {
		self::guard( 'kalmed_mail_check' );

		$check = Health::check();
		if ( null === $check['ok'] ) {
			self::back( [ 'warning', 'Kontrola nie została wykonana: wysyłka przez Microsoft 365 jest wyłączona albo niepełna.' ] );
		}

		self::back(
			$check['ok']
				? [ 'success', 'Microsoft przyjął aplikację i wydał nowy token (' . number_format_i18n( $check['ms'] ) . ' ms). Żadna wiadomość nie została wysłana.' ]
				: [ 'error', 'Kontrola nie powiodła się. ' . $check['error'] ]
		);
	}

	public static function handle_status_token(): void {
		self::guard( 'kalmed_mail_status_token' );

		if ( ! empty( $_POST['kalmed_mail_remove_token'] ) ) {
			Health::remove_token();
			self::back( [ 'success', 'Token odczytu stanu usunięty. Monitor używający tego tokenu dostanie odmowę.' ] );
		}

		self::back( [ 'success', 'Nowy token odczytu stanu (pokazywany tylko teraz, skopiuj go do monitora): ' . Health::create_token() ] );
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.' ), 403 );
		}

		$settings = Settings::all();
		$flash    = get_transient( 'kalmed_mail_flash_' . get_current_user_id() );
		delete_transient( 'kalmed_mail_flash_' . get_current_user_id() );
		$days     = Settings::secret_days_left();
		$locked   = [
			'tenant_id'  => defined( 'KALMED_MAIL_TENANT_ID' ),
			'client_id'  => defined( 'KALMED_MAIL_CLIENT_ID' ),
			'from_email' => defined( 'KALMED_MAIL_FROM_EMAIL' ),
		];
		?>
		<div class="wrap">
			<h1>KAL-Med Mail <span style="font-size:13px;color:#646970;"><?php echo esc_html( VERSION ); ?></span></h1>

			<?php if ( is_array( $flash ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( (string) $flash[0] ); ?> is-dismissible"><p><?php echo esc_html( (string) $flash[1] ); ?></p></div>
			<?php endif; ?>

			<p>Wysyła całą pocztę tej strony (formularze, powiadomienia WordPressa) przez Microsoft 365, z jednej skrzynki. Gdy wysyłka jest wyłączona albo niepełna, wtyczka niczego nie zmienia.</p>
			<p><strong>Stan:</strong> <?php echo esc_html( self::state() ); ?></p>

			<h2>Połączenie z Microsoft 365</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
				<input type="hidden" name="action" value="kalmed_mail_save">
				<?php wp_nonce_field( 'kalmed_mail_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kalmed-mail-tenant">Identyfikator katalogu (tenant ID)</label></th>
						<td>
							<input type="text" class="regular-text code" id="kalmed-mail-tenant" name="kalmed_mail[tenant_id]" value="<?php echo esc_attr( (string) $settings['tenant_id'] ); ?>" <?php disabled( $locked['tenant_id'] ); ?>>
							<p class="description">„Directory (tenant) ID” ze strony aplikacji w Microsoft Entra.<?php echo $locked['tenant_id'] ? ' Ustawiony w wp-config.php.' : ''; ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kalmed-mail-client">Identyfikator aplikacji (client ID)</label></th>
						<td>
							<input type="text" class="regular-text code" id="kalmed-mail-client" name="kalmed_mail[client_id]" value="<?php echo esc_attr( (string) $settings['client_id'] ); ?>" <?php disabled( $locked['client_id'] ); ?>>
							<p class="description">„Application (client) ID”.<?php echo $locked['client_id'] ? ' Ustawiony w wp-config.php.' : ''; ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kalmed-mail-secret">Hasło aplikacji (client secret)</label></th>
						<td>
							<?php if ( Settings::secret_from_constant() ) : ?>
								<p>Ustawione w wp-config.php.</p>
							<?php else : ?>
								<input type="password" class="regular-text code" id="kalmed-mail-secret" name="kalmed_mail[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( Settings::has_stored_secret() ? 'zapisane – wpisz nowe, aby zmienić' : '' ); ?>">
								<p class="description">Pole „Value” nowego hasła z „Certificates &amp; secrets”. Zapisywane zaszyfrowane; po zapisaniu nie jest już pokazywane. Puste pole zostawia dotychczasowe hasło.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kalmed-mail-expires">Hasło aplikacji ważne do</label></th>
						<td>
							<input type="date" id="kalmed-mail-expires" name="kalmed_mail[secret_expires]" value="<?php echo esc_attr( (string) $settings['secret_expires'] ); ?>">
							<p class="description">
								Data z kolumny „Expires”. Wtyczka przypomni w panelu 30 dni wcześniej.
								<?php
								if ( null !== $days ) {
									echo esc_html( $days < 0 ? ' Hasło wygasło.' : ' Zostało dni: ' . $days . '.' );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kalmed-mail-from">Skrzynka nadawcza</label></th>
						<td>
							<input type="email" class="regular-text" id="kalmed-mail-from" name="kalmed_mail[from_email]" value="<?php echo esc_attr( (string) $settings['from_email'] ); ?>" <?php disabled( $locked['from_email'] ); ?>>
							<p class="description">Jedyna skrzynka, z której aplikacja ma prawo wysyłać. Każda wiadomość strony wychodzi z tego adresu; adres „odpowiedz do” ustawiony przez formularz zostaje.<?php echo $locked['from_email'] ? ' Ustawiona w wp-config.php.' : ''; ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">Kopia w „Wysłanych”</th>
						<td>
							<label><input type="checkbox" name="kalmed_mail[save_to_sent]" value="1" <?php checked( ! empty( $settings['save_to_sent'] ) ); ?>> Zapisuj kopię każdej wiadomości w folderze „Elementy wysłane” skrzynki nadawczej</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Ponawianie</th>
						<td>
							<label><input type="checkbox" name="kalmed_mail[retry_queue]" value="1" <?php checked( ! empty( $settings['retry_queue'] ) ); ?>> Wiadomość, której Microsoft 365 nie przyjął, zachowaj i ponawiaj przez 24 godziny</label>
							<p class="description">Wiadomość czeka w bazie danych tej strony, zaszyfrowana tym samym kluczem co hasło aplikacji. Pierwsze ponowienie po 2 minutach, kolejne coraz rzadziej, potem co godzinę. Dla nadawcy (sklepu, formularza) taka wiadomość liczy się jako wysłana. Bez tej opcji nieprzyjęta wiadomość przepada od razu, a formularz pokazuje błąd.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Wysyłka</th>
						<td>
							<label><input type="checkbox" name="kalmed_mail[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>> Wysyłaj pocztę przez Microsoft 365</label>
							<p class="description">Najpierw zapisz dane i wyślij wiadomość próbną; wiadomość próbna działa także przy wyłączonej wysyłce.</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Zapisz ustawienia' ); ?>
			</form>

			<h2>Wiadomość próbna</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kalmed_mail_test">
				<?php wp_nonce_field( 'kalmed_mail_test' ); ?>
				<p>
					<label for="kalmed-mail-test-to">Odbiorca:</label>
					<input type="email" class="regular-text" id="kalmed-mail-test-to" name="kalmed_mail_test_to" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" required>
					<?php submit_button( 'Wyślij wiadomość próbną', 'secondary', 'submit', false ); ?>
				</p>
			</form>

			<?php
			$waiting = Queue::waiting();
			$lost    = Queue::lost();
			$check   = Health::last_check();
			$run_at  = wp_next_scheduled( Queue::HOOK );
			$when    = static fn( ?int $time ): string => $time ? wp_date( 'Y-m-d H:i', $time ) : '–';
			?>
			<h2>Kolejka ponowień i kontrola połączenia</h2>
			<table class="widefat striped" style="max-width:1100px;">
				<tbody>
					<tr>
						<th scope="row" style="width:260px;">Ponawianie</th>
						<td><?php echo esc_html( Queue::enabled() ? 'włączone' : 'wyłączone' ); ?></td>
					</tr>
					<tr>
						<th scope="row">Wiadomości czekające</th>
						<td><?php echo esc_html( $waiting['count'] > 0 ? $waiting['count'] . ' (najstarsza od ' . $when( $waiting['oldest'] ) . '; następna próba ' . $when( false === $run_at ? null : (int) $run_at ) . ')' : '0' ); ?></td>
					</tr>
					<tr>
						<th scope="row">Wiadomości utracone</th>
						<td><?php echo esc_html( $lost['last_24h'] . ' w ostatnich 24 godzinach, ' . $lost['kept'] . ' w ostatnich 7 dniach' . ( $lost['last'] ? ' (ostatnia ' . $when( $lost['last'] ) . ')' : '' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row">Kontrola połączenia (co godzinę)</th>
						<td>
							<?php
							if ( null === $check ) {
								echo 'jeszcze nie wykonana';
							} elseif ( null === $check['ok'] ) {
								echo esc_html( $when( $check['time'] ) . ': pominięta, wysyłka jest wyłączona albo niepełna' );
							} elseif ( $check['ok'] ) {
								echo esc_html( $when( $check['time'] ) . ': Microsoft wydał token (' . number_format_i18n( $check['ms'] ) . ' ms)' );
							} else {
								echo '<strong style="color:#b32d2e;">' . esc_html( $when( $check['time'] ) . ': nieudana. ' . $check['error'] ) . '</strong>';
							}
							?>
							<p class="description">Kontrola prosi Microsoft o nowy token aplikacji i nie wysyła żadnej wiadomości. Nie sprawdza prawa wysyłania ze skrzynki: to pokazuje dopiero prawdziwa wiadomość.</p>
						</td>
					</tr>
				</tbody>
			</table>
			<div style="margin:10px 0;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px;">
					<input type="hidden" name="action" value="kalmed_mail_check">
					<?php wp_nonce_field( 'kalmed_mail_check' ); ?>
					<?php submit_button( 'Sprawdź połączenie teraz', 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
					<input type="hidden" name="action" value="kalmed_mail_run_queue">
					<?php wp_nonce_field( 'kalmed_mail_run_queue' ); ?>
					<?php submit_button( 'Wyślij kolejkę teraz', 'secondary', 'submit', false, $waiting['count'] > 0 ? [] : [ 'disabled' => 'disabled' ] ); ?>
				</form>
			</div>

			<h2>Odczyt stanu przez monitor</h2>
			<p>Zewnętrzny monitor może odczytać stan poczty (same liczby i godziny, bez adresów, tematów i treści) pod adresem <code><?php echo esc_html( Health::status_url() ); ?></code>, podając token w nagłówku <code>X-Kalmed-Mail-Token</code>.</p>
			<p>
				<strong>Token:</strong>
				<?php
				$token_created = Health::token_created();
				$other_tokens  = count( Health::token_hashes() ) - ( null === $token_created ? 0 : 1 );
				echo esc_html( null === $token_created ? 'nie utworzono na tym ekranie.' : 'utworzony ' . $when( $token_created ) . '. Strona przechowuje tylko jego skrót, więc nie da się go pokazać ponownie.' );
				echo esc_html( $other_tokens > 0 ? ' Tokeny ustawione w kodzie strony albo w wp-config.php: ' . $other_tokens . '.' : '' );
				echo esc_html( 0 === count( Health::token_hashes() ) ? ' Bez tokenu adres odpowiada „404”.' : '' );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kalmed_mail_status_token">
				<?php wp_nonce_field( 'kalmed_mail_status_token' ); ?>
				<?php submit_button( null === $token_created ? 'Utwórz token' : 'Utwórz nowy token (dotychczasowy przestanie działać)', 'secondary', 'submit', false ); ?>
				<?php
				if ( null !== $token_created ) {
					submit_button( 'Usuń token', 'delete', 'kalmed_mail_remove_token', false );
				}
				?>
			</form>

			<h2>Dziennik (ostatnie <?php echo esc_html( (string) count( Log::entries() ) ); ?>)</h2>
			<p class="description">Bez tematów, treści i pełnych adresów: tylko to, co potrzebne do sprawdzenia, czy poczta wychodzi.</p>
			<?php if ( ! Log::entries() ) : ?>
				<p><em>Żadna wiadomość nie przeszła jeszcze przez wtyczkę.</em></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:1100px;">
					<thead>
						<tr>
							<th scope="col">Kiedy</th>
							<th scope="col">Wynik</th>
							<th scope="col">Odbiorcy</th>
							<th scope="col">Rozmiar</th>
							<th scope="col">Czas</th>
							<th scope="col">Odpowiedź Microsoft 365</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( Log::entries() as $entry ) : ?>
							<tr>
								<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ) ); ?></td>
								<td>
									<?php
									if ( ! empty( $entry['ok'] ) ) {
										echo ! empty( $entry['from_queue'] ) ? 'przyjęta po ponowieniu' : 'przyjęta';
									} elseif ( ! empty( $entry['queued'] ) ) {
										echo '<strong style="color:#996800;">w kolejce ponowień</strong>';
									} else {
										echo '<strong style="color:#b32d2e;">' . ( ! empty( $entry['from_queue'] ) ? 'utracona po ponawianiu' : 'nieudana' ) . '</strong>';
									}
									?>
								</td>
								<td><?php echo esc_html( (int) $entry['recipients'] . ' (' . implode( ', ', (array) $entry['domains'] ) . ')' ); ?></td>
								<td><?php echo esc_html( size_format( (int) $entry['bytes'], 1 ) ?: '–' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( (int) $entry['ms'] ) . ' ms' ); ?></td>
								<td><?php echo esc_html( ! empty( $entry['ok'] ) ? 'HTTP 202' : (string) $entry['error'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px;">
					<input type="hidden" name="action" value="kalmed_mail_clear_log">
					<?php wp_nonce_field( 'kalmed_mail_clear_log' ); ?>
					<?php submit_button( 'Wyczyść dziennik', 'delete', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
