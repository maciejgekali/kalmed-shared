<?php
/**
 * The retry queue: a message that Microsoft 365 did not accept waits here and is offered again,
 * for at most a day.
 *
 * Why: without it a message that meets a ten-minute fault at Microsoft is gone, and for a shop
 * that message is an order confirmation. With it wp_mail() answers true for such a message and
 * this class delivers it later, or reports it as lost.
 *
 * How it is kept:
 *  - one row of the options table per waiting message, named kalmed_mail_q_<time>_<random>, so
 *    two page requests that fail at the same moment cannot overwrite each other's entry and the
 *    number and age of waiting messages can be read without opening any of them;
 *  - the message itself (recipients, subject, body, attachments) is encrypted with the same key
 *    as the application secret; next to it only what the journal keeps anyway: when, how many
 *    recipients, at which domains, how large;
 *  - one row per message given up on, named kalmed_mail_lost_<time>_<random>, with the time and
 *    the last HTTP status only. They are what the status address reports and are kept for a week.
 *
 * When it works: a WP-Cron event two minutes after a message is queued, then after 5, 15, 30 and
 * 60 minutes and every hour, for as long as attempts keep failing. One run at a time (a lock in
 * the options table). The hourly self-check of Health is the safety net if an event gets lost.
 *
 * The queue is a setting of the site and is off unless the site switches it on.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Queue {

	public const HOOK        = 'kalmed_mail_queue_run';
	public const PREFIX      = 'kalmed_mail_q_';
	public const LOST_PREFIX = 'kalmed_mail_lost_';
	public const STATE       = 'kalmed_mail_queue_state';
	public const LOCK        = 'kalmed_mail_queue_lock';
	public const PAUSE       = 'kalmed_mail_pause';

	/** A message that could not be delivered for this long is given up on. */
	public const MAX_AGE = DAY_IN_SECONDS;

	/** Larger messages (big attachments) are not queued: they would not fit a row comfortably. */
	private const MAX_BYTES = 3 * 1024 * 1024;

	/** More waiting messages than this means something else is wrong; further ones are not queued. */
	private const MAX_WAITING = 500;

	/** Per run: Exchange Online accepts 30 messages a minute from one mailbox, and the site keeps sending meanwhile. */
	private const BATCH       = 20;
	private const TIME_BUDGET = 40;

	/** Seconds until the next run after 0, 1, 2… failed runs in a row; the last value repeats. */
	private const BACKOFF = [ 120, 300, 900, 1800, 3600 ];

	/** After a failure of the service itself, new messages go straight to the queue for this long. */
	private const PAUSE_FOR = 120;
	private const LOCK_FOR  = 300;
	private const LOST_KEEP = 7 * DAY_IN_SECONDS;

	public static function register(): void {
		add_action( self::HOOK, [ self::class, 'run' ] );
	}

	public static function enabled(): bool {
		return ! empty( Settings::get( 'retry_queue' ) ) && function_exists( 'sodium_crypto_secretbox' );
	}

	/**
	 * False for failures that belong to the one message and will repeat for ever: it could not be
	 * prepared on this server, or Microsoft Graph refused its content or its size.
	 */
	public static function worth_retrying( Graph_Error $error ): bool {
		if ( 'local' === $error->stage ) {
			return false;
		}
		if ( 'send' === $error->stage && ( in_array( $error->status, [ 400, 413 ], true ) || 'ErrorMessageSizeExceeded' === $error->service_code ) ) {
			return false;
		}

		return true;
	}

	/** True when the service did not answer or asked to be left alone: the next message would wait for the same time-out. */
	public static function service_wide( Graph_Error $error ): bool {
		if ( 'local' === $error->stage ) {
			return false;
		}

		return 0 === $error->status || 429 === $error->status || $error->status >= 500;
	}

	/**
	 * Called after a message went through while others wait for a late run: the service is back,
	 * so the waiting ones go in a minute.
	 */
	public static function hurry(): void {
		$state = self::state();
		if ( $state['next'] <= time() + MINUTE_IN_SECONDS ) {
			return;
		}

		delete_transient( self::PAUSE );
		$state['failures'] = 0;
		$state['next']     = time() + MINUTE_IN_SECONDS;
		update_option( self::STATE, $state, false );
		self::schedule( $state['next'] );
	}

	public static function pause(): void {
		set_transient( self::PAUSE, time() + self::PAUSE_FOR, self::PAUSE_FOR );
	}

	public static function paused(): bool {
		return (int) get_transient( self::PAUSE ) > time();
	}

	/**
	 * Puts a message in the queue.
	 *
	 * @param array<string, mixed> $message A Microsoft Graph "message" resource, complete with attachments.
	 * @param array<string, mixed> $about   The journal entry of the failed attempt: recipients, domains, status.
	 * @return int Size of the stored message in bytes; 0 when it was not queued.
	 */
	public static function add( array $message, bool $save_to_sent, array $about ): int {
		$json = wp_json_encode(
			[ 'message' => $message, 'save' => $save_to_sent ],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);
		if ( false === $json || strlen( $json ) > (int) apply_filters( 'kalmed_mail_queue_max_bytes', self::MAX_BYTES ) ) {
			return 0;
		}
		if ( self::waiting()['count'] >= self::MAX_WAITING ) {
			return 0;
		}

		$box = Settings::encrypt( $json );
		if ( '' === $box ) {
			return 0;
		}

		$now   = time();
		$added = add_option(
			self::PREFIX . $now . '_' . bin2hex( random_bytes( 6 ) ),
			[
				'created'    => $now,
				'tries'      => 0,
				'status'     => (int) ( $about['status'] ?? 0 ),
				'recipients' => (int) ( $about['recipients'] ?? 0 ),
				'domains'    => array_slice( array_values( array_unique( array_map( 'strval', (array) ( $about['domains'] ?? [] ) ) ) ), 0, 5 ),
				'bytes'      => strlen( $json ),
				'box'        => $box,
			],
			'',
			false
		);
		if ( ! $added ) {
			return 0;
		}

		// Not sooner than the run that is already planned: while attempts keep failing they get rarer.
		self::schedule( max( $now + self::BACKOFF[0], (int) self::state()['next'] ) );

		return strlen( $json );
	}

	/** Records that a message was given up on: wp_mail() answered false, or the queue ran out of time. */
	public static function note_lost( int $status ): void {
		add_option( self::LOST_PREFIX . time() . '_' . bin2hex( random_bytes( 4 ) ), [ 'time' => time(), 'status' => $status ], '', false );
	}

	/** @return array{count:int, oldest:?int} */
	public static function waiting(): array {
		$names = self::names( self::PREFIX );

		return [
			'count'  => count( $names ),
			'oldest' => $names ? self::stamp( $names[0], self::PREFIX ) : null,
		];
	}

	/** @return array{last_24h:int, last:?int, kept:int} Messages given up on; markers are kept for a week. */
	public static function lost(): array {
		$names  = self::names( self::LOST_PREFIX );
		$recent = 0;
		foreach ( $names as $name ) {
			if ( self::stamp( $name, self::LOST_PREFIX ) > time() - DAY_IN_SECONDS ) {
				++$recent;
			}
		}

		return [
			'last_24h' => $recent,
			'last'     => $names ? self::stamp( $names[ count( $names ) - 1 ], self::LOST_PREFIX ) : null,
			'kept'     => count( $names ),
		];
	}

	/** @return array{failures:int, next:int, last_run:int, last_sent:int} */
	public static function state(): array {
		$state = get_option( self::STATE, [] );
		$state = is_array( $state ) ? $state : [];

		return [
			'failures'  => (int) ( $state['failures'] ?? 0 ),
			'next'      => (int) ( $state['next'] ?? 0 ),
			'last_run'  => (int) ( $state['last_run'] ?? 0 ),
			'last_sent' => (int) ( $state['last_sent'] ?? 0 ),
		];
	}

	/** Removes markers of lost messages older than a week. */
	public static function prune(): void {
		foreach ( self::names( self::LOST_PREFIX ) as $name ) {
			if ( self::stamp( $name, self::LOST_PREFIX ) < time() - self::LOST_KEEP ) {
				delete_option( $name );
			}
		}
	}

	/**
	 * Offers the waiting messages to Microsoft 365 again, oldest first.
	 *
	 * @return array{ran:bool, sent:int, failed:int, lost:int, waiting:int}
	 */
	public static function run(): array {
		$result = [ 'ran' => false, 'sent' => 0, 'failed' => 0, 'lost' => 0, 'waiting' => 0 ];
		$names  = self::names( self::PREFIX );
		if ( ! $names ) {
			return $result;
		}
		if ( ! self::lock() ) {
			$result['waiting'] = count( $names );

			return $result;
		}

		try {
			$result = self::work( $names, $result );
		} finally {
			self::unlock();
		}

		return $result;
	}

	/**
	 * @param string[]                                                            $names
	 * @param array{ran:bool, sent:int, failed:int, lost:int, waiting:int} $result
	 * @return array{ran:bool, sent:int, failed:int, lost:int, waiting:int}
	 */
	private static function work( array $names, array $result ): array {
		$result['ran'] = true;
		$active        = Settings::active();
		$started       = time();
		$tried         = 0;
		$streak        = 0; // Failed attempts in a row. Two mean the service is down, not one odd message.

		foreach ( $names as $name ) {
			// The age comes from the row's name, so rows that only wait are not read at all.
			$expired = time() - self::stamp( $name, self::PREFIX ) > self::MAX_AGE;

			if ( ( ! $active || $streak >= 2 ) && ! $expired ) {
				continue; // No attempt now, and none would succeed.
			}
			if ( $active && $streak < 2 && ( $tried >= self::BATCH || time() - $started > self::TIME_BUDGET ) ) {
				break; // The rest goes with the next run, a minute from now.
			}

			$row = get_option( $name );
			if ( ! is_array( $row ) || empty( $row['box'] ) ) {
				delete_option( $name );
				continue;
			}
			if ( ! $active || $streak >= 2 ) {
				// Expired, and no attempt would succeed now: it must not wait for ever.
				self::give_up( $name, $row, (int) ( $row['status'] ?? 0 ), $active ? 'Microsoft 365 nadal nie przyjmuje wiadomości.' : 'Wysyłka przez Microsoft 365 jest wyłączona albo niepełna.' );
				++$result['lost'];
				continue;
			}

			$payload = json_decode( Settings::decrypt( (string) $row['box'] ), true );
			if ( ! is_array( $payload ) || ! is_array( $payload['message'] ?? null ) ) {
				self::give_up( $name, $row, 0, 'Zapisanej wiadomości nie da się odczytać (zmieniły się klucze w wp-config.php).' );
				++$result['lost'];
				continue;
			}

			++$tried;
			$begun = microtime( true );

			try {
				$bytes = Graph::send_mail( $payload['message'], ! empty( $payload['save'] ), false );
				delete_option( $name );
				Log::add(
					[
						'ok'         => true,
						'from_queue' => true,
						'recipients' => (int) ( $row['recipients'] ?? 0 ),
						'domains'    => (array) ( $row['domains'] ?? [] ),
						'bytes'      => $bytes,
						'ms'         => (int) round( ( microtime( true ) - $begun ) * 1000 ),
						'status'     => 202,
						'error'      => '',
					]
				);
				++$result['sent'];
				$streak = 0;
			} catch ( Graph_Error $error ) {
				$retry = self::worth_retrying( $error );
				if ( $retry ) {
					++$streak;
				}
				if ( ! $retry || $expired ) {
					self::give_up( $name, $row, $error->status, $error->getMessage() );
					++$result['lost'];
					continue;
				}

				$row['tries']  = (int) ( $row['tries'] ?? 0 ) + 1;
				$row['status'] = $error->status;
				update_option( $name, $row, false );
				++$result['failed'];
			}
		}

		$left  = self::waiting();
		$state = self::state();

		if ( $result['sent'] > 0 ) {
			delete_transient( self::PAUSE );
			$state['failures']  = 0;
			$state['last_sent'] = time();
		} elseif ( $result['failed'] > 0 ) {
			++$state['failures'];
		}
		$state['last_run'] = time();
		$state['next']     = 0;

		if ( $left['count'] > 0 ) {
			if ( ! $active ) {
				$delay = HOUR_IN_SECONDS;
			} elseif ( $result['failed'] > 0 ) {
				$delay = self::BACKOFF[ min( $state['failures'], count( self::BACKOFF ) - 1 ) ];
			} else {
				$delay = MINUTE_IN_SECONDS;
			}
			$state['next'] = time() + $delay;
			// Exactly then: a run started by hand or by the self-check must not leave an earlier plan in place.
			wp_clear_scheduled_hook( self::HOOK );
			wp_schedule_single_event( $state['next'], self::HOOK );
		} else {
			wp_clear_scheduled_hook( self::HOOK );
		}

		update_option( self::STATE, $state, false );
		$result['waiting'] = $left['count'];

		return $result;
	}

	/** @param array<string, mixed> $row */
	private static function give_up( string $name, array $row, int $status, string $reason ): void {
		delete_option( $name );
		self::note_lost( $status );

		$hours = max( 0, (int) round( ( time() - self::stamp( $name, self::PREFIX ) ) / HOUR_IN_SECONDS ) );
		Log::add(
			[
				'ok'         => false,
				'from_queue' => true,
				'recipients' => (int) ( $row['recipients'] ?? 0 ),
				'domains'    => (array) ( $row['domains'] ?? [] ),
				'bytes'      => (int) ( $row['bytes'] ?? 0 ),
				'ms'         => 0,
				'status'     => $status,
				'error'      => 'Wiadomość przepadła: czekała w kolejce ' . $hours . ' godz., prób ponowienia: ' . (int) ( $row['tries'] ?? 0 ) . '. ' . $reason,
			]
		);
	}

	/** Makes sure a run is planned for $when at the latest. */
	public static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next && $next <= $when ) {
			return;
		}
		if ( false !== $next ) {
			// WordPress refuses a second event of the same kind within ten minutes of the first.
			wp_clear_scheduled_hook( self::HOOK );
		}
		wp_schedule_single_event( $when, self::HOOK );
	}

	/**
	 * @return string[] Names of the option rows with this prefix, oldest first (the time is part of the name).
	 */
	private static function names( string $prefix ): array {
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		return array_map( 'strval', (array) $names );
	}

	private static function stamp( string $name, string $prefix ): int {
		return (int) substr( $name, strlen( $prefix ), 10 );
	}

	/**
	 * One run at a time. Straight SQL, because WordPress's own add_option() checks and writes in two
	 * steps and two cron requests could both pass the check. A lock older than five minutes belongs
	 * to a run that died and is taken over.
	 */
	private static function lock(): bool {
		global $wpdb;

		$now = time();
		$got = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK,
				(string) $now
			)
		);
		if ( $got ) {
			return true;
		}

		$held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		if ( $held > $now - self::LOCK_FOR ) {
			return false;
		}

		return (bool) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				(string) $now,
				self::LOCK,
				(string) $held
			)
		);
	}

	private static function unlock(): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK ] );
	}
}
