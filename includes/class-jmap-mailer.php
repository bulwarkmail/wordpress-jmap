<?php
/**
 * JMAP Mailer - Hooks into wp_mail to send via JMAP.
 *
 * @package Bulwark_JMAP_Mail
 * @license AGPL-3.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Bulwark_JMAP_Mailer {

	const MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024;

	private $options;

	public function __construct( $options ) {
		$this->options = $options;
		add_filter( 'pre_wp_mail', array( $this, 'send_via_jmap' ), 10, 2 );
	}

	/**
	 * Intercept wp_mail and send via JMAP instead.
	 *
	 * @param null|bool $return Short-circuit return value.
	 * @param array     $atts   wp_mail arguments.
	 * @return bool|null
	 */
	public function send_via_jmap( $return, $atts ) {
		$to      = $atts['to'];
		$subject = $atts['subject'];
		$message = $atts['message'];
		$headers = isset( $atts['headers'] ) ? $atts['headers'] : '';
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		if ( ! is_array( $attachments ) ) {
			$attachments = array_filter( explode( "\n", str_replace( "\r\n", "\n", $attachments ) ) );
		}

		// Parse headers.
		$parsed = $this->parse_headers( $headers );

		$from_name  = ! empty( $parsed['from_name'] )  ? $parsed['from_name']  : $this->options['from_name'];
		$from_email = ! empty( $parsed['from_email'] ) ? $parsed['from_email'] : $this->options['from_email'];
		$cc         = $parsed['cc'];
		$bcc        = $parsed['bcc'];
		$reply_to   = $parsed['reply_to'];
		$content_type = $parsed['content_type'];

		// Normalize recipients.
		$to_addresses  = $this->normalize_addresses( $to );
		$cc_addresses  = $this->normalize_addresses( $cc );
		$bcc_addresses = $this->normalize_addresses( $bcc );
		$reply_to_addresses = $this->normalize_addresses( $reply_to );
		$log_entry = $this->build_log_entry( $from_email, $to_addresses, $subject, $attachments );

		if ( empty( $to_addresses ) ) {
			return $this->fail_send( $log_entry, __( 'No recipient email address provided.', 'bulwark-jmap-mail' ), false );
		}

		// Build the JMAP client.
		$client = new Bulwark_JMAP_Client(
			$this->options['server_url'],
			$this->options['username'],
			$this->options['password']
		);

		$session_result = $client->discover_session();
		if ( is_wp_error( $session_result ) ) {
			return $this->fail_send( $log_entry, $session_result->get_error_message() );
		}

		// Get identity.
		$identity_id = $client->get_identity_id( $from_email );
		if ( is_wp_error( $identity_id ) ) {
			return $this->fail_send( $log_entry, $identity_id->get_error_message() );
		}
		$log_entry['identity_id'] = $identity_id;

		$account_id = $client->get_account_id();
		$log_entry['account_id'] = $account_id;

		// Resolve the Sent mailbox to store the outgoing email.
		$sent_mailbox_id = $client->get_mailbox_id_by_role( 'sent' );
		if ( is_wp_error( $sent_mailbox_id ) ) {
			return $this->fail_send( $log_entry, $sent_mailbox_id->get_error_message() );
		}

		// Upload attachments if any.
		$jmap_attachments = array();
		$skipped = 0;
		foreach ( $attachments as $filename => $attachment ) {
			$file_data = $this->read_attachment( $attachment );
			if ( null === $file_data ) {
				++$skipped;
				continue;
			}
			$name      = is_string( $filename ) && '' !== $filename ? $filename : basename( $attachment );
			$mime_type = wp_check_filetype( $name );
			$type = ! empty( $mime_type['type'] ) ? $mime_type['type'] : 'application/octet-stream';

			$blob_id = $client->upload_blob( $file_data, $type );
			if ( is_wp_error( $blob_id ) ) {
				return $this->fail_send( $log_entry, $blob_id->get_error_message() );
			}

			$jmap_attachments[] = array(
				'blobId'      => $blob_id,
				'type'        => $type,
				'name'        => $name,
				'disposition' => 'attachment',
			);
		}

		if ( $skipped ) {
			$log_entry['note'] = sprintf(
				/* translators: %d: number of attachments */
				__( 'Attachments left out because they are not readable files of at most 25 MB: %d', 'bulwark-jmap-mail' ),
				$skipped
			);
		}

		// Build the email object.
		$email_create_id = 'wp-' . wp_generate_password( 12, false );
		$is_html = ( 'text/html' === $content_type );

		$email_object = array(
			'from'       => array( array( 'name' => $from_name, 'email' => $from_email ) ),
			'to'         => $this->format_jmap_addresses( $to_addresses ),
			'subject'    => $subject,
			'keywords'   => array( '$seen' => true ),
			'mailboxIds' => array( $sent_mailbox_id => true ),
		);

		if ( ! empty( $cc_addresses ) ) {
			$email_object['cc'] = $this->format_jmap_addresses( $cc_addresses );
		}
		if ( ! empty( $bcc_addresses ) ) {
			$email_object['bcc'] = $this->format_jmap_addresses( $bcc_addresses );
		}
		if ( ! empty( $reply_to_addresses ) ) {
			$email_object['replyTo'] = $this->format_jmap_addresses( $reply_to_addresses );
		}

		if ( $is_html ) {
			// Send as multipart with plain text fallback.
			$plain_text = wp_strip_all_tags( $message );
			$email_object['bodyValues'] = array(
				'text' => array( 'value' => $plain_text ),
				'html' => array( 'value' => $message ),
			);
			$email_object['textBody'] = array( array( 'partId' => 'text', 'type' => 'text/plain' ) );
			$email_object['htmlBody'] = array( array( 'partId' => 'html', 'type' => 'text/html' ) );
		} else {
			$email_object['bodyValues'] = array(
				'text' => array( 'value' => $message ),
			);
			$email_object['textBody'] = array( array( 'partId' => 'text', 'type' => 'text/plain' ) );
		}

		if ( ! empty( $jmap_attachments ) ) {
			$email_object['attachments'] = $jmap_attachments;
		}
		$log_entry['attachment_count'] = count( $jmap_attachments );

		$email_create_responses = $client->request( array(
			array(
				'Email/set',
				array(
					'accountId' => $account_id,
					'create'    => array(
						$email_create_id => $email_object,
					),
				),
				'0',
			),
		) );

		if ( is_wp_error( $email_create_responses ) ) {
			return $this->fail_send( $log_entry, $email_create_responses->get_error_message() );
		}

		// Check for errors in Email/set response.
		if ( isset( $email_create_responses[0][1]['notCreated'] ) && ! empty( $email_create_responses[0][1]['notCreated'] ) ) {
			$errors = $email_create_responses[0][1]['notCreated'];
			$first_error = reset( $errors );
			$error_msg = isset( $first_error['description'] ) ? $first_error['description'] : __( 'Failed to create email', 'bulwark-jmap-mail' );
			return $this->fail_send( $log_entry, $error_msg );
		}

		if ( empty( $email_create_responses[0][1]['created'][ $email_create_id ]['id'] ) ) {
			return $this->fail_send( $log_entry, __( 'JMAP email creation did not return an email id', 'bulwark-jmap-mail' ) );
		}

		$email_id = $email_create_responses[0][1]['created'][ $email_create_id ]['id'];
		$log_entry['email_id'] = $email_id;

		$submission_responses = $client->request( array(
			array(
				'EmailSubmission/set',
				array(
					'accountId' => $account_id,
					'create'    => array(
						'sub-1' => array(
							'emailId'    => $email_id,
							'identityId' => $identity_id,
						),
					),
				),
				'0',
			),
		) );

		if ( is_wp_error( $submission_responses ) ) {
			return $this->fail_send( $log_entry, $submission_responses->get_error_message() );
		}

		// Check for errors in EmailSubmission/set response.
		if ( isset( $submission_responses[0][1]['notCreated'] ) && ! empty( $submission_responses[0][1]['notCreated'] ) ) {
			$errors = $submission_responses[0][1]['notCreated'];
			$first_error = reset( $errors );
			$error_msg = isset( $first_error['description'] ) ? $first_error['description'] : __( 'Failed to submit email', 'bulwark-jmap-mail' );
			return $this->fail_send( $log_entry, $error_msg );
		}

		// Check for JMAP-level errors (e.g. method-level error responses).
		foreach ( $email_create_responses as $resp ) {
			if ( isset( $resp[0] ) && $resp[0] === 'error' ) {
				$error_msg = isset( $resp[1]['description'] ) ? $resp[1]['description'] : __( 'JMAP error', 'bulwark-jmap-mail' );
				return $this->fail_send( $log_entry, $error_msg );
			}
		}

		foreach ( $submission_responses as $resp ) {
			if ( isset( $resp[0] ) && $resp[0] === 'error' ) {
				$error_msg = isset( $resp[1]['description'] ) ? $resp[1]['description'] : __( 'JMAP error', 'bulwark-jmap-mail' );
				return $this->fail_send( $log_entry, $error_msg );
			}
		}

		Bulwark_JMAP_Mail_Log::add( array_merge( $log_entry, array( 'status' => 'sent' ) ) );
		Bulwark_JMAP_Connection::set( $this->options['server_url'], 'error', '' );

		return true;
	}

	/**
	 * The content of an attachment, or null if it may not be sent: only a
	 * regular file on this server, never a stream wrapper or a URL.
	 *
	 * @param mixed $path Attachment path.
	 * @return string|null
	 */
	private function read_attachment( $path ) {
		if ( ! is_string( $path ) || false !== strpos( $path, '://' ) || false !== strpos( $path, "\0" ) ) {
			return null;
		}

		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return null;
		}

		$data = file_get_contents( $real, false, null, 0, self::MAX_ATTACHMENT_BYTES + 1 );

		return false === $data || strlen( $data ) > self::MAX_ATTACHMENT_BYTES ? null : $data;
	}

	/**
	 * Build a log entry for the current send attempt.
	 *
	 * @param string $from_email   Sender email address.
	 * @param array  $to_addresses Recipient addresses.
	 * @param string $subject      Email subject.
	 * @param array  $attachments  Attachment paths.
	 * @return array
	 */
	private function build_log_entry( $from_email, $to_addresses, $subject, $attachments ) {
		return array(
			'from'             => $from_email,
			'to'               => implode( ', ', $to_addresses ),
			'subject'          => $subject,
			'attachment_count' => is_array( $attachments ) ? count( $attachments ) : 0,
		);
	}

	/**
	 * Record a failed send attempt and dispatch wp_mail_failed.
	 *
	 * @param array  $log_entry Log entry context.
	 * @param string $message   Failure message.
	 * @param bool   $notify    Whether to tell the administrator: false for a
	 *                          fault of this one mail.
	 * @return bool
	 */
	private function fail_send( $log_entry, $message, $notify = true ) {
		if ( $notify ) {
			Bulwark_JMAP_Connection::set( $this->options['server_url'], 'error', $message );
		}

		Bulwark_JMAP_Mail_Log::add( array_merge( $log_entry, array(
			'status' => 'failed',
			'error'  => $message,
		) ) );

		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $message ) );

		return false;
	}

	/**
	 * Parse wp_mail headers into structured data.
	 */
	private function parse_headers( $headers ) {
		$result = array(
			'from_name'    => '',
			'from_email'   => '',
			'cc'           => array(),
			'bcc'          => array(),
			'reply_to'     => array(),
			'content_type' => 'text/plain',
		);

		if ( empty( $headers ) ) {
			return $result;
		}

		if ( ! is_array( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", $headers ) );
		}

		foreach ( $headers as $header ) {
			if ( false === strpos( $header, ':' ) ) {
				continue;
			}

			list( $name, $value ) = explode( ':', trim( $header ), 2 );
			$name  = strtolower( trim( $name ) );
			$value = trim( $value );

			switch ( $name ) {
				case 'from':
					if ( preg_match( '/(.*)<(.+)>/', $value, $matches ) ) {
						$result['from_name']  = trim( $matches[1], ' "' );
						$result['from_email'] = trim( $matches[2] );
					} else {
						$result['from_email'] = trim( $value );
					}
					break;
				case 'cc':
					$result['cc'][] = $value;
					break;
				case 'bcc':
					$result['bcc'][] = $value;
					break;
				case 'reply-to':
					$result['reply_to'][] = $value;
					break;
				case 'content-type':
					if ( false !== strpos( strtolower( $value ), 'text/html' ) ) {
						$result['content_type'] = 'text/html';
					}
					break;
			}
		}

		return $result;
	}

	/**
	 * Normalize an address field into an array of email strings.
	 */
	private function normalize_addresses( $addresses ) {
		if ( empty( $addresses ) ) {
			return array();
		}
		if ( is_string( $addresses ) ) {
			$addresses = array_map( 'trim', explode( ',', $addresses ) );
		}
		$result = array();
		foreach ( $addresses as $addr ) {
			$addr = trim( $addr );
			if ( ! empty( $addr ) ) {
				$result[] = $addr;
			}
		}
		return $result;
	}

	/**
	 * Convert address strings to JMAP EmailAddress objects.
	 */
	private function format_jmap_addresses( $addresses ) {
		$result = array();
		foreach ( $addresses as $addr ) {
			if ( preg_match( '/(.*)<(.+)>/', $addr, $matches ) ) {
				$result[] = array(
					'name'  => trim( $matches[1], ' "' ),
					'email' => trim( $matches[2] ),
				);
			} else {
				$result[] = array( 'email' => trim( $addr ) );
			}
		}
		return $result;
	}
}
