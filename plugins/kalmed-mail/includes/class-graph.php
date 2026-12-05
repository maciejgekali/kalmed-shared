<?php
/**
 * The two conversations with Microsoft: getting an access token for the application
 * (OAuth 2.0 client credentials) and handing a message to Microsoft Graph (user: sendMail).
 *
 * https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-client-creds-grant-flow
 * https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A refusal or failure, with the HTTP status (0 = no answer at all) and a hint in Polish.
 *
 * The stage says where it happened: 'token' (signing the application in), 'send' (handing the
 * message over) or 'local' (the message could not even be prepared on this server). The retry
 * queue needs it: a 400 from the sign-in service is a configuration problem that the owner can
 * fix, a 400 for one message will be a 400 for ever.
 */
final class Graph_Error extends \RuntimeException {

	public function __construct( string $message, public readonly int $status = 0, public readonly string $service_code = '', public readonly string $stage = 'send' ) {
		parent::__construct( $message );
	}
}

final class Graph {

	public const TOKEN_TRANSIENT = 'kalmed_mail_token';

	/** @return array{login:string, graph:string} Base addresses; the filter exists for tests against a local stand-in. */
	public static function endpoints(): array {
		$endpoints = (array) apply_filters(
			'kalmed_mail_endpoints',
			[
				'login' => 'https://login.microsoftonline.com',
				'graph' => 'https://graph.microsoft.com/v1.0',
			]
		);

		return [
			'login' => rtrim( (string) ( $endpoints['login'] ?? '' ), '/' ),
			'graph' => rtrim( (string) ( $endpoints['graph'] ?? '' ), '/' ),
		];
	}

	/**
	 * An access token for the application, cached (encrypted) until shortly before it expires.
	 *
	 * @throws Graph_Error
	 */
	public static function token( bool $fresh = false ): string {
		$settings    = Settings::all();
		$secret      = Settings::secret();
		$fingerprint = hash( 'sha256', $settings['tenant_id'] . '|' . $settings['client_id'] . '|' . $secret . '|' . self::endpoints()['login'] );

		if ( ! $fresh ) {
			$cached = get_transient( self::TOKEN_TRANSIENT );
			if ( is_array( $cached ) && ( $cached['for'] ?? '' ) === $fingerprint && (int) ( $cached['expires'] ?? 0 ) > time() + 60 ) {
				$token = Settings::decrypt( (string) ( $cached['box'] ?? '' ) );
				if ( '' !== $token ) {
					return $token;
				}
			}
		}

		$response = wp_remote_post(
			self::endpoints()['login'] . '/' . rawurlencode( (string) $settings['tenant_id'] ) . '/oauth2/v2.0/token',
			[
				'timeout' => 15,
				'body'    => [
					'client_id'     => (string) $settings['client_id'],
					'client_secret' => $secret,
					'scope'         => 'https://graph.microsoft.com/.default',
					'grant_type'    => 'client_credentials',
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			throw new Graph_Error( 'Brak połączenia z logowaniem Microsoft: ' . $response->get_error_message(), 0, '', 'token' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$code        = is_array( $data ) ? (string) ( $data['error'] ?? '' ) : '';
			$description = is_array( $data ) ? (string) ( $data['error_description'] ?? '' ) : '';
			// The description continues with trace identifiers on further lines; the first line says what happened.
			$first_line = trim( (string) strtok( $description, "\r\n" ) );

			throw new Graph_Error( self::token_hint( $first_line ) . ( '' !== $first_line ? ' [' . $first_line . ']' : " [HTTP $status]" ), $status, $code, 'token' );
		}

		$token   = (string) $data['access_token'];
		$expires = time() + max( 60, (int) ( $data['expires_in'] ?? 3600 ) );

		set_transient(
			self::TOKEN_TRANSIENT,
			[ 'box' => Settings::encrypt( $token ), 'expires' => $expires, 'for' => $fingerprint ],
			max( 60, $expires - time() - 120 )
		);

		return $token;
	}

	/**
	 * Hands one message to Microsoft Graph. Returns when the service accepted it (HTTP 202).
	 *
	 * One more attempt is made after: no answer, an expired token (401) and "try later" answers
	 * (429, 503, 504). Anything else is final.
	 *
	 * With $patient false only the refused token gets a second attempt. The caller has the retry
	 * queue behind it then, and a page request (a checkout) should not wait for a second time-out.
	 *
	 * @param array<string, mixed> $message A Microsoft Graph "message" resource.
	 * @return int Size of the request in bytes.
	 * @throws Graph_Error
	 */
	public static function send_mail( array $message, bool $save_to_sent, bool $patient = true ): int {
		$body = wp_json_encode(
			[ 'message' => $message, 'saveToSentItems' => $save_to_sent ],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);
		if ( false === $body ) {
			throw new Graph_Error( 'Nie udało się zapisać wiadomości w formacie JSON.', 0, '', 'local' );
		}

		$bytes = strlen( $body );
		$url   = self::endpoints()['graph'] . '/users/' . rawurlencode( (string) Settings::get( 'from_email' ) ) . '/sendMail';
		$fresh = false;
		$error = null;

		for ( $attempt = 1; $attempt <= 2; $attempt++ ) {
			$response = wp_remote_post(
				$url,
				[
					// Larger messages (attachments) get more time: 20 s plus 4 s for every megabyte, at most 90 s.
					'timeout' => (int) min( 90, 20 + 4 * ceil( $bytes / 1048576 ) ),
					'headers' => [
						'Authorization' => 'Bearer ' . self::token( $fresh ),
						'Content-Type'  => 'application/json',
					],
					'body'    => $body,
				]
			);

			if ( is_wp_error( $response ) ) {
				$error = new Graph_Error( 'Brak odpowiedzi Microsoft Graph: ' . $response->get_error_message() );
				if ( ! $patient ) {
					break;
				}
				sleep( 1 );
				continue;
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 202 === $status ) {
				return $bytes;
			}

			$data    = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$code    = is_array( $data ) ? (string) ( $data['error']['code'] ?? '' ) : '';
			$details = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : '';
			$error   = new Graph_Error(
				self::send_hint( $status, $code ) . ' [HTTP ' . $status . ( '' !== $code ? ', ' . $code : '' ) . ( '' !== $details ? ': ' . $details : '' ) . ']',
				$status,
				$code
			);

			if ( 401 === $status ) {
				$fresh = true; // The cached token was refused: ask for a new one and try once more.
				continue;
			}
			if ( $patient && in_array( $status, [ 429, 503, 504 ], true ) ) {
				sleep( (int) max( 1, min( 5, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) ) );
				continue;
			}

			break;
		}

		throw $error ?? new Graph_Error( 'Wysyłka nie powiodła się z nieznanego powodu.' );
	}

	private static function token_hint( string $description ): string {
		$hints = [
			'AADSTS7000215' => 'Hasło aplikacji jest niepoprawne (wklej pole „Value”, nie „Secret ID”).',
			'AADSTS7000222' => 'Hasło aplikacji wygasło: utwórz nowe w Microsoft Entra i wpisz je w ustawieniach.',
			'AADSTS700016'  => 'Microsoft nie zna aplikacji o tym identyfikatorze (client ID) w tym katalogu.',
			'AADSTS90002'   => 'Microsoft nie zna katalogu o tym identyfikatorze (tenant ID).',
			'AADSTS900023'  => 'Identyfikator katalogu (tenant ID) jest niepoprawny.',
		];
		foreach ( $hints as $needle => $hint ) {
			if ( str_contains( $description, $needle ) ) {
				return $hint;
			}
		}

		return 'Microsoft odmówił zalogowania aplikacji.';
	}

	private static function send_hint( int $status, string $code ): string {
		if ( 403 === $status ) {
			return 'Aplikacja nie ma prawa wysyłać z tej skrzynki. Sprawdź część B instrukcji; nowe uprawnienie zaczyna działać po 30 minutach do 2 godzin.';
		}
		if ( 404 === $status || in_array( $code, [ 'ErrorInvalidUser', 'MailboxNotEnabledForRESTAPI', 'ResourceNotFound' ], true ) ) {
			return 'Microsoft 365 nie znalazł skrzynki nadawczej o tym adresie.';
		}
		if ( 401 === $status ) {
			return 'Microsoft Graph nie przyjął tokenu aplikacji.';
		}
		if ( 413 === $status || 'ErrorMessageSizeExceeded' === $code ) {
			return 'Wiadomość jest za duża (załączniki).';
		}
		if ( 429 === $status ) {
			return 'Microsoft 365 chwilowo ogranicza wysyłkę z tej skrzynki.';
		}
		if ( $status >= 500 ) {
			return 'Microsoft Graph zgłosił błąd po swojej stronie.';
		}

		return 'Microsoft Graph odrzucił wiadomość.';
	}
}
