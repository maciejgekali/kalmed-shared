<?php
/**
 * Is mail working? An hourly self-check and an address where a monitor can read the answer.
 *
 * The self-check (WP-Cron, every hour) asks Microsoft for a fresh access token. No message is
 * sent. It proves that Microsoft is reachable from this server and still accepts the application
 * and its secret; it does not prove the right to send from the mailbox, which only a real message
 * shows. That is why the status also says when the last message was accepted and how many were lost.
 * After a failed check the next one comes in ten minutes instead of an hour.
 *
 * The status address, GET /wp-json/kalmed-mail/v1/status, answers with numbers and times only:
 * no address, no subject, no error text. It needs a token in the "X-Kalmed-Mail-Token" header
 * (or "Authorization: Bearer"). The site keeps only the SHA-256 of the token, so a copy of the
 * database does not give the token away. Without a configured token the address answers 404.
 *
 * Where the accepted token comes from, any of:
 *  - created on the settings screen (shown once, to be copied to the monitor);
 *  - the constant KALMED_MAIL_STATUS_TOKEN in wp-config.php (the token itself);
 *  - the filter "kalmed_mail_status_token_hashes" (SHA-256 of tokens created elsewhere, for
 *    example on the monitor's machine, so the token itself never leaves that machine).
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Health {

	public const HOOK         = 'kalmed_mail_health_check';
	public const OPTION       = 'kalmed_mail_health';
	public const TOKEN_OPTION = 'kalmed_mail_status_token';
	public const ROUTE        = '/kalmed-mail/v1/status';

	private const RECHECK_AFTER_FAILURE = 10 * MINUTE_IN_SECONDS;

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'check' ] );
		add_action( 'rest_api_init', [ self::class, 'routes' ] );
	}

	/** Plans the hourly check if it is not planned. Cheap: WordPress keeps its schedule in memory. */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( Queue::HOOK );
	}

	/**
	 * The self-check. Also the safety net of the retry queue: whatever waits is offered again.
	 *
	 * @return array{time:int, ok:?bool, status:int, error:string, ms:int, failures:int}
	 */
	public static function check(): array {
		$before = self::last_check();
		$result = [ 'time' => time(), 'ok' => null, 'status' => 0, 'error' => '', 'ms' => 0, 'failures' => 0 ];

		if ( Settings::active() ) {
			$started = microtime( true );
			try {
				try {
					Graph::token( true );
				} catch ( Graph_Error $error ) {
					if ( 0 !== $error->status ) {
						throw $error;
					}
					sleep( 3 ); // No answer at all: one blip should not raise an alarm.
					Graph::token( true );
				}
				$result['ok']     = true;
				$result['status'] = 200;
			} catch ( Graph_Error $error ) {
				$result['ok']       = false;
				$result['status']   = $error->status;
				$result['error']    = mb_substr( $error->getMessage(), 0, 300 );
				$result['failures'] = (int) ( $before['failures'] ?? 0 ) + 1;
			}
			$result['ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		}

		update_option( self::OPTION, $result, false );

		if ( false === $result['ok'] ) {
			// WordPress drops this by itself when the hourly check is due within ten minutes anyway.
			wp_schedule_single_event( time() + self::RECHECK_AFTER_FAILURE, self::HOOK );
		}

		// The safety net of the retry queue: messages wait, but no run is planned or the planned one is long overdue.
		Queue::prune();
		$planned = wp_next_scheduled( Queue::HOOK );
		if ( Queue::waiting()['count'] > 0 && ( false === $planned || $planned < time() - 5 * MINUTE_IN_SECONDS ) ) {
			Queue::run();
		}

		return $result;
	}

	/** @return array{time:int, ok:?bool, status:int, error:string, ms:int, failures:int}|null */
	public static function last_check(): ?array {
		$check = get_option( self::OPTION );
		if ( ! is_array( $check ) || empty( $check['time'] ) ) {
			return null;
		}

		return [
			'time'     => (int) $check['time'],
			'ok'       => isset( $check['ok'] ) ? (bool) $check['ok'] : null,
			'status'   => (int) ( $check['status'] ?? 0 ),
			'error'    => (string) ( $check['error'] ?? '' ),
			'ms'       => (int) ( $check['ms'] ?? 0 ),
			'failures' => (int) ( $check['failures'] ?? 0 ),
		];
	}

	/**
	 * Everything a monitor needs, in numbers and Unix times. Nothing personal and no text that
	 * could carry something personal.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$waiting = Queue::waiting();
		$state   = Queue::state();
		$counts  = Log::counts();
		$check   = self::last_check();
		$next    = wp_next_scheduled( Queue::HOOK );
		$planned = wp_next_scheduled( self::HOOK );

		return [
			'plugin'           => VERSION,
			'time'             => time(),
			'switched_on'      => ! empty( Settings::all()['enabled'] ),
			'sending'          => Settings::active(),
			'queue'            => [
				'enabled'     => Queue::enabled(),
				'waiting'     => $waiting['count'],
				'oldest'      => $waiting['oldest'],
				'failed_runs' => $state['failures'],
				'last_run'    => $state['last_run'] ?: null,
				'next_run'    => false === $next ? null : (int) $next,
			],
			'lost'             => Queue::lost(),
			'check'            => [
				'time'     => $check['time'] ?? null,
				'ok'       => $check['ok'] ?? null,
				'status'   => $check['status'] ?? null,
				'failures' => $check['failures'] ?? 0,
				'next'     => false === $planned ? null : (int) $planned,
			],
			'journal'          => [
				'entries'       => $counts['sent'] + $counts['failed'] + $counts['queued'],
				'accepted'      => $counts['sent'],
				'lost'          => $counts['failed'],
				'last_accepted' => $counts['last_sent'],
				'last_lost'     => $counts['last_failed'],
			],
			'secret_days_left' => Settings::secret_days_left(),
		];
	}

	public static function routes(): void {
		register_rest_route(
			'kalmed-mail/v1',
			'/status',
			[
				'methods'             => 'GET',
				'permission_callback' => [ self::class, 'allowed' ],
				'callback'            => static function (): \WP_REST_Response {
					$response = new \WP_REST_Response( self::status() );
					// The answer is different every minute and must never come from a page cache.
					$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );

					return $response;
				},
			]
		);
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function allowed( \WP_REST_Request $request ) {
		$hashes = self::token_hashes();
		if ( ! $hashes ) {
			return new \WP_Error( 'rest_no_route', 'Odczyt stanu poczty nie jest włączony na tej stronie.', [ 'status' => 404 ] );
		}

		$given = trim( (string) $request->get_header( 'X-Kalmed-Mail-Token' ) );
		if ( '' === $given && preg_match( '/^Bearer\s+(\S+)$/i', (string) $request->get_header( 'Authorization' ), $match ) ) {
			$given = $match[1];
		}
		if ( '' !== $given ) {
			$hash = hash( 'sha256', $given );
			foreach ( $hashes as $known ) {
				if ( hash_equals( $known, $hash ) ) {
					return true;
				}
			}
		}

		return new \WP_Error( 'rest_forbidden', 'Brak albo niepoprawny token odczytu stanu poczty.', [ 'status' => 403 ] );
	}

	/** @return string[] SHA-256 (64 hex characters) of every token this site accepts. */
	public static function token_hashes(): array {
		$hashes = [];

		$stored = get_option( self::TOKEN_OPTION );
		if ( is_array( $stored ) && ! empty( $stored['hash'] ) ) {
			$hashes[] = (string) $stored['hash'];
		}
		if ( defined( 'KALMED_MAIL_STATUS_TOKEN' ) && is_string( KALMED_MAIL_STATUS_TOKEN ) && strlen( KALMED_MAIL_STATUS_TOKEN ) >= 32 ) {
			$hashes[] = hash( 'sha256', KALMED_MAIL_STATUS_TOKEN );
		}
		$hashes = (array) apply_filters( 'kalmed_mail_status_token_hashes', $hashes );

		return array_values( array_filter( array_map( static fn( $hash ): string => strtolower( (string) $hash ), $hashes ), static fn( string $hash ): bool => 1 === preg_match( '/^[0-9a-f]{64}$/', $hash ) ) );
	}

	/** Creates a new token for the settings screen and returns it; only its SHA-256 is stored. */
	public static function create_token(): string {
		$token = bin2hex( random_bytes( 32 ) );
		update_option( self::TOKEN_OPTION, [ 'hash' => hash( 'sha256', $token ), 'created' => time() ], false );

		return $token;
	}

	public static function remove_token(): void {
		delete_option( self::TOKEN_OPTION );
	}

	/** When the token of the settings screen was created; null when there is none. */
	public static function token_created(): ?int {
		$stored = get_option( self::TOKEN_OPTION );

		return is_array( $stored ) && ! empty( $stored['hash'] ) ? (int) ( $stored['created'] ?? 0 ) : null;
	}

	public static function status_url(): string {
		return rest_url( ltrim( self::ROUTE, '/' ) );
	}
}
