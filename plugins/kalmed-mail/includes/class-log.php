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
	 * @param array{ok:bool, recipients:int, domains:string[], bytes:int, ms:int, status:int, error:string} $entry
	 */
	public static function add( array $entry ): void {
		$entries = self::entries();
		array_unshift(
			$entries,
			[
				'time'       => time(),
				'ok'         => (bool) $entry['ok'],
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

	/** @return array{sent:int, failed:int} Counts over the kept entries. */
	public static function counts(): array {
		$failed = 0;
		$all    = self::entries();
		foreach ( $all as $entry ) {
			if ( empty( $entry['ok'] ) ) {
				++$failed;
			}
		}

		return [ 'sent' => count( $all ) - $failed, 'failed' => $failed ];
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}
}
