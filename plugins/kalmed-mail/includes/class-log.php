<?php
/**
 * A short journal of the last messages handed to Microsoft 365.
 *
 * Messages carry personal data (patients, customers), so the journal keeps no subject, no body
 * and no full address: only when, to how many recipients, at which domains, how large, how long
 * it took and what the service answered.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Log {

	public const OPTION = 'kalmed_mail_log';
	private const KEEP  = 50;

	/**
	 * An entry is one of four things:
	 *  - accepted by Microsoft 365 (ok), at once or from the retry queue (from_queue);
	 *  - put in the retry queue after a failed attempt (queued): not delivered yet, not lost either;
	 *  - lost: neither accepted nor queued, or given up on by the queue (from_queue).
	 *
	 * @param array{ok:bool, queued?:bool, from_queue?:bool, recipients:int, domains:string[], bytes:int, ms:int, status:int, error:string} $entry
	 */
	public static function add( array $entry ): void {
		$entries = self::entries();
		array_unshift(
			$entries,
			[
				'time'       => time(),
				'ok'         => (bool) $entry['ok'],
				'queued'     => ! empty( $entry['queued'] ),
				'from_queue' => ! empty( $entry['from_queue'] ),
				'recipients' => (int) $entry['recipients'],
				'domains'    => array_slice( array_values( array_unique( array_map( 'strval', $entry['domains'] ) ) ), 0, 5 ),
				'bytes'      => (int) $entry['bytes'],
				'ms'         => (int) $entry['ms'],
				'status'     => (int) $entry['status'],
				'error'      => mb_substr( (string) $entry['error'], 0, 300 ),
			]
		);
		update_option( self::OPTION, array_slice( $entries, 0, self::KEEP ), false );
	}

	/** @return array<int, array<string, mixed>> Newest first. */
	public static function entries(): array {
		$entries = get_option( self::OPTION, [] );

		return is_array( $entries ) ? array_values( array_filter( $entries, 'is_array' ) ) : [];
	}

	/** The newest entry, or null when nothing was sent yet. */
	public static function last(): ?array {
		return self::entries()[0] ?? null;
	}

	/**
	 * Counts over the kept entries. "failed" are lost messages; a message waiting in the retry
	 * queue is counted as "queued" and appears again, as sent or failed, when its fate is known.
	 *
	 * @return array{sent:int, failed:int, queued:int, last_sent:?int, last_failed:?int}
	 */
	public static function counts(): array {
		$counts = [ 'sent' => 0, 'failed' => 0, 'queued' => 0, 'last_sent' => null, 'last_failed' => null ];
		foreach ( self::entries() as $entry ) { // Newest first.
			if ( ! empty( $entry['ok'] ) ) {
				++$counts['sent'];
				$counts['last_sent'] ??= (int) $entry['time'];
			} elseif ( ! empty( $entry['queued'] ) ) {
				++$counts['queued'];
			} else {
				++$counts['failed'];
				$counts['last_failed'] ??= (int) $entry['time'];
			}
		}

		return $counts;
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}
}
