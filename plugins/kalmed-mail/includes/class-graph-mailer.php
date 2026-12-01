<?php
/**
 * WordPress's PHPMailer with one more way of sending: Microsoft Graph.
 *
 * Loaded by Transport::load_mailer_class(), which first aliases the right parent class to
 * Base_Mailer. With any other "Mailer" value the object behaves exactly like its parent.
 */

declare(strict_types=1);

namespace Kalmed\Mail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Graph_Mailer extends Base_Mailer {

	/**
	 * Raw size of all attachments of one message that we are willing to send. Exchange Online
	 * accepts messages up to 35 MB by default and base64 adds a third, which leaves about 25 MB.
	 */
	private const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024;

	/**
	 * Called by PHPMailer::send() after the message passed its own checks.
	 *
	 * @throws \PHPMailer\PHPMailer\Exception When the message was not accepted and exceptions are on (WordPress turns them on).
	 */
	public function postSend() {
		if ( Transport::MAILER !== $this->Mailer ) {
			return parent::postSend();
		}

		$started    = microtime( true );
		$recipients = array_merge( $this->getToAddresses(), $this->getCcAddresses(), $this->getBccAddresses() );
		$entry      = [
			'ok'         => false,
			'recipients' => count( $recipients ),
			'domains'    => array_map(
				static fn( array $recipient ): string => strtolower( (string) substr( (string) strrchr( (string) $recipient[0], '@' ), 1 ) ),
				$recipients
			),
			'bytes'      => 0,
			'ms'         => 0,
			'status'     => 0,
			'error'      => '',
		];

		try {
			$entry['bytes']  = Graph::send_mail( $this->graph_message(), (bool) Settings::get( 'save_to_sent' ) );
			$entry['ok']     = true;
			$entry['status'] = 202;
		} catch ( Graph_Error $error ) {
			$entry['status'] = $error->status;
			$entry['error']  = $error->getMessage();
		}

		$entry['ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		Log::add( $entry );

		if ( $entry['ok'] ) {
			return true;
		}

		$this->setError( $entry['error'] );
		if ( $this->exceptions ) {
			throw new \PHPMailer\PHPMailer\Exception( $entry['error'] );
		}

		return false;
	}

	/**
	 * The prepared message as a Microsoft Graph "message" resource.
	 *
	 * @return array<string, mixed>
	 * @throws Graph_Error
	 */
	private function graph_message(): array {
		$message = [
			'subject'      => $this->utf8( (string) $this->Subject ),
			'body'         => [
				// An HTML message with a plain-text alternative goes out as HTML; Exchange adds the text part itself.
				'contentType' => 'text/plain' === strtolower( (string) $this->ContentType ) ? 'Text' : 'HTML',
				'content'     => $this->utf8( (string) $this->Body ),
			],
			'toRecipients' => $this->graph_recipients( $this->getToAddresses() ),
		];

		if ( $this->getCcAddresses() ) {
			$message['ccRecipients'] = $this->graph_recipients( $this->getCcAddresses() );
		}
		if ( $this->getBccAddresses() ) {
			$message['bccRecipients'] = $this->graph_recipients( $this->getBccAddresses() );
		}
		if ( $this->getReplyToAddresses() ) {
			$message['replyTo'] = $this->graph_recipients( array_values( $this->getReplyToAddresses() ) );
		}
		if ( '' !== trim( (string) $this->FromName ) ) {
			$message['from'] = $this->graph_recipients( [ [ $this->From, $this->FromName ] ] )[0];
		}

		$attachments = $this->graph_attachments();
		if ( $attachments ) {
			$message['attachments'] = $attachments;
		}

		return $message;
	}

	/**
	 * @param array<int, array{0:string, 1?:string}> $addresses PHPMailer's [address, name] pairs.
	 * @return array<int, array{emailAddress: array{address:string, name?:string}}>
	 */
	private function graph_recipients( array $addresses ): array {
		$recipients = [];
		foreach ( $addresses as $pair ) {
			$email = [ 'address' => (string) $pair[0] ];
			$name  = trim( $this->utf8( (string) ( $pair[1] ?? '' ) ) );
			if ( '' !== $name ) {
				$email['name'] = $name;
			}
			$recipients[] = [ 'emailAddress' => $email ];
		}

		return $recipients;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 * @throws Graph_Error
	 */
	private function graph_attachments(): array {
		$items = [];
		$total = 0;

		// PHPMailer keeps each attachment as: 0 path or content, 1 file name, 2 display name,
		// 3 encoding, 4 MIME type, 5 "content is a string", 6 disposition, 7 content ID.
		foreach ( $this->getAttachments() as $attachment ) {
			if ( ! empty( $attachment[5] ) ) {
				$content = (string) $attachment[0];
			} else {
				$content = is_readable( (string) $attachment[0] ) ? file_get_contents( (string) $attachment[0] ) : false;
				if ( false === $content ) {
					throw new Graph_Error( 'Nie udało się odczytać pliku załącznika.' );
				}
			}

			$total += strlen( $content );
			if ( $total > self::MAX_ATTACHMENT_BYTES ) {
				throw new Graph_Error( 'Załączniki są za duże: razem ponad 25 MB.' );
			}

			$item = [
				'@odata.type'  => '#microsoft.graph.fileAttachment',
				'name'         => $this->utf8( (string) ( $attachment[2] ?: $attachment[1] ?: 'attachment' ) ),
				'contentType'  => (string) ( $attachment[4] ?: 'application/octet-stream' ),
				'contentBytes' => base64_encode( $content ),
			];
			if ( 'inline' === ( $attachment[6] ?? '' ) && ! empty( $attachment[7] ) ) {
				$item['isInline']  = true;
				$item['contentId'] = (string) $attachment[7];
			}
			$items[] = $item;
			unset( $content );
		}

		return $items;
	}

	/** Text in the message's own character set, converted to UTF-8 for JSON. */
	private function utf8( string $text ): string {
		$charset = strtolower( (string) $this->CharSet );
		if ( '' === $text || in_array( $charset, [ '', 'utf-8', 'utf8' ], true ) || ! function_exists( 'mb_convert_encoding' ) ) {
			return $text;
		}
		try {
			$converted = mb_convert_encoding( $text, 'UTF-8', $charset );
		} catch ( \ValueError ) {
			return $text;
		}

		return is_string( $converted ) ? $converted : $text;
	}
}
