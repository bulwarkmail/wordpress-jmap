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

	private static $active_instance = null;

	private $options;

	public function __construct( $options ) {
		$this->options         = $options;
		self::$active_instance = $this;
		add_filter( 'pre_wp_mail', array( $this, 'send_via_jmap' ), 10, 2 );
	}

	/**
	 * Check whether a Bulwark JMAP Mailer instance is currently hooked into pre_wp_mail.
	 *
	 * @return bool
	 */
	public static function is_registered() {
		return null !== self::$active_instance
			&& false !== has_filter( 'pre_wp_mail', array( self::$active_instance, 'send_via_jmap' ) );
	}

	/**
	 * Unhook this mailer instance from pre_wp_mail.
	 *
	 * @return void
	 */
	public function unregister() {
		remove_filter( 'pre_wp_mail', array( $this, 'send_via_jmap' ), 10 );
		if ( self::$active_instance === $this ) {
			self::$active_instance = null;
		}
	}

	/**
	 * Intercept wp_mail and send via JMAP instead.
	 *
	 * @param null|bool $return Short-circuit return value.
	 * @param array     $atts   wp_mail arguments.
	 * @return bool|null
	 */
	public function send_via_jmap( $return, $atts ) {
		// Another plugin already handled or stopped this mail.
		if ( null !== $return ) {
			return $return;
		}

		$to          = isset( $atts['to'] ) ? $atts['to'] : '';
		$subject     = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';
		$raw_message = isset( $atts['message'] ) ? (string) $atts['message'] : '';
		$headers     = isset( $atts['headers'] ) ? $atts['headers'] : '';
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		if ( ! is_array( $attachments ) ) {
			$attachments = array_filter( explode( "\n", str_replace( "\r\n", "\n", $attachments ) ) );
		}
		$embeds = isset( $atts['embeds'] ) ? $atts['embeds'] : array();
		if ( ! is_array( $embeds ) ) {
			$embeds = array_filter( explode( "\n", str_replace( "\r\n", "\n", $embeds ) ) );
		}

		// Parse headers.
		$parsed = $this->parse_headers( $headers );

		$content_type = apply_filters( 'wp_mail_content_type', $parsed['content_type'] );
		$charset      = '' !== $parsed['charset'] ? $parsed['charset'] : get_bloginfo( 'charset' );
		if ( '' === (string) $charset ) {
			$charset = 'UTF-8';
		}
		$charset = trim( (string) apply_filters( 'wp_mail_charset', $charset ) );

		$default_from_name  = isset( $this->options['from_name'] ) ? (string) $this->options['from_name'] : '';
		$default_from_email = isset( $this->options['from_email'] ) ? (string) $this->options['from_email'] : '';

		$header_from_name = ! empty( $parsed['from_name'] ) ? $this->convert_to_utf8( $parsed['from_name'], $charset ) : '';
		$from_name        = '' !== $header_from_name ? $header_from_name : $default_from_name;
		$from_email       = ! empty( $parsed['from_email'] ) ? $parsed['from_email'] : $default_from_email;
		$from_email       = trim( (string) apply_filters( 'wp_mail_from', $from_email ) );
		$from_name        = trim( (string) apply_filters( 'wp_mail_from_name', $from_name ) );
		if ( '' !== $from_name && ! preg_match( '//u', $from_name ) ) {
			$from_name = $this->convert_to_utf8( $from_name, $charset );
		}
		$cc       = $parsed['cc'];
		$bcc      = $parsed['bcc'];
		$reply_to = $parsed['reply_to'];

		// Normalize recipients.
		$invalid            = 0;
		$to_addresses       = $this->valid_addresses( $to, $invalid, $charset );
		$cc_addresses       = $this->valid_addresses( $cc, $invalid, $charset );
		$bcc_addresses      = $this->valid_addresses( $bcc, $invalid, $charset );
		$reply_to_addresses = $this->valid_addresses( $reply_to, $invalid, $charset );
		$subject            = $this->one_line( $this->convert_to_utf8( $subject, $charset ) );
		$message            = $this->convert_to_utf8( $raw_message, $charset );
		$from_name          = $this->one_line( $from_name );
		$from_email         = $this->one_line( $from_email );
		$log_entry  = $this->build_log_entry( $from_email, array_column( $to_addresses, 'email' ), $subject, $attachments );
		$mail_data  = array(
			'to'          => array_column( $to_addresses, 'email' ),
			'subject'     => $subject,
			'message'     => $message,
			'headers'     => is_array( $headers ) ? $headers : ( '' === (string) $headers ? array() : explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", (string) $headers ) ) ),
			'attachments' => $attachments,
			'embeds'      => $embeds,
		);
		$notes      = array();
		if ( $invalid ) {
			/* translators: %d: number of addresses */
			$notes[] = sprintf( __( 'Invalid addresses left out: %d.', 'bulwark-jmap-mail' ), $invalid );
		}

		if ( empty( $to_addresses ) && empty( $cc_addresses ) && empty( $bcc_addresses ) ) {
			return $this->fail_send( $log_entry, __( 'No valid recipient email address provided.', 'bulwark-jmap-mail' ), false, $mail_data );
		}

		// Build the JMAP client.
		$client = new Bulwark_JMAP_Client(
			$this->options['server_url'],
			$this->options['username'],
			$this->options['password']
		);

		$session_result = $client->discover_session();
		if ( is_wp_error( $session_result ) ) {
			return $this->fail_send( $log_entry, $session_result->get_error_message(), true, $mail_data );
		}

		$identities = $client->get_identities();
		if ( is_wp_error( $identities ) ) {
			return $this->fail_send( $log_entry, $identities->get_error_message(), true, $mail_data );
		}

		// A sender the account doesn't have is replaced and reported, never a
		// reason to lose the mail: password resets may carry any From.
		$configured = $this->one_line( $default_from_email );
		$valid      = (bool) is_email( $from_email );
		// An invalid address must not pass as part of a `*@domain` identity.
		$identity   = $valid ? Bulwark_JMAP_Client::find_identity( $identities, $from_email ) : null;
		if ( ! $identity && ( ! $valid || 0 !== strcasecmp( $from_email, $configured ) ) ) {
			$wanted     = $from_email;
			$from_email = is_email( $configured ) ? $configured : $identities[0]['email'];
			$identity   = Bulwark_JMAP_Client::find_identity( $identities, $from_email );
			/* translators: 1: requested sender, 2: sender used */
			$notes[] = sprintf( __( '%1$s is not an address of the account, so the mail was sent from %2$s.', 'bulwark-jmap-mail' ), $wanted, $from_email );

			// Answers still reach the wanted sender. WordPress's own default has no mailbox.
			if ( ! $reply_to_addresses && is_email( $wanted ) && 0 !== strcasecmp( $wanted, $this->default_sender() ) ) {
				$reply_to_addresses = array( array( 'email' => $wanted ) );
			}
		}
		if ( ! $identity ) {
			$identity = $identities[0];
			/* translators: %s: sender address */
			$notes[] = sprintf( __( 'The account has no identity for %s.', 'bulwark-jmap-mail' ), $from_email );
		}
		$identity_id              = (string) $identity['id'];
		$log_entry['from']        = $from_email;
		$log_entry['identity_id'] = $identity_id;

		$account_id = $client->get_account_id();
		$log_entry['account_id'] = $account_id;

		// Resolve the Sent mailbox to store the outgoing email.
		$sent_mailbox_id = $client->get_mailbox_id_by_role( 'sent' );
		if ( is_wp_error( $sent_mailbox_id ) ) {
			return $this->fail_send( $log_entry, $sent_mailbox_id->get_error_message(), true, $mail_data );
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
			$name      = $this->one_line( is_string( $filename ) && '' !== $filename ? $filename : basename( $attachment ) );
			$mime_type = wp_check_filetype( $name );
			$type = ! empty( $mime_type['type'] ) ? $mime_type['type'] : 'application/octet-stream';

			$blob_id = $client->upload_blob( $file_data, $type );
			if ( is_wp_error( $blob_id ) ) {
				return $this->fail_send( $log_entry, $blob_id->get_error_message(), true, $mail_data );
			}

			$jmap_attachments[] = array(
				'blobId'      => $blob_id,
				'type'        => $type,
				'name'        => $name,
				'disposition' => 'attachment',
			);
		}
		$attachment_count = count( $jmap_attachments );

		// Upload embedded files (WordPress 6.9+ $embeds) using the same file checks.
		foreach ( $embeds as $key => $embed_path ) {
			$embed_args = apply_filters(
				'wp_mail_embed_args',
				array(
					'path'        => $embed_path,
					'cid'         => (string) $key,
					'name'        => is_string( $embed_path ) ? basename( $embed_path ) : '',
					'encoding'    => 'base64',
					'type'        => '',
					'disposition' => 'inline',
				)
			);
			$path      = isset( $embed_args['path'] ) ? $embed_args['path'] : '';
			$file_data = $this->read_attachment( $path );
			if ( null === $file_data ) {
				++$skipped;
				continue;
			}
			$name = $this->one_line( ! empty( $embed_args['name'] ) ? (string) $embed_args['name'] : basename( $path ) );
			$type = ! empty( $embed_args['type'] ) ? $this->one_line( (string) $embed_args['type'] ) : '';
			if ( '' === $type ) {
				$mime_type = wp_check_filetype( $name );
				if ( empty( $mime_type['type'] ) ) {
					$mime_type = wp_check_filetype( basename( $path ) );
				}
				$type = ! empty( $mime_type['type'] ) ? $mime_type['type'] : 'application/octet-stream';
			}

			$blob_id = $client->upload_blob( $file_data, $type );
			if ( is_wp_error( $blob_id ) ) {
				return $this->fail_send( $log_entry, $blob_id->get_error_message(), true, $mail_data );
			}

			$part = array(
				'blobId'      => $blob_id,
				'type'        => $type,
				'name'        => $name,
				'disposition' => ! empty( $embed_args['disposition'] ) ? $this->one_line( (string) $embed_args['disposition'] ) : 'inline',
			);
			$cid = isset( $embed_args['cid'] ) ? trim( $this->one_line( (string) $embed_args['cid'] ), " \t<>" ) : '';
			if ( '' !== $cid ) {
				$part['cid'] = $cid;
			}
			$jmap_attachments[] = $part;
		}

		if ( $skipped ) {
			$notes[] = sprintf(
				/* translators: %d: number of attachments */
				__( 'Attachments left out because they are not readable files of at most 25 MB: %d', 'bulwark-jmap-mail' ),
				$skipped
			);
		}

		$log_entry['note'] = implode( ' ', $notes );

		// Build the email object.
		$email_create_id = 'wp-' . wp_generate_password( 12, false );
		$media_type      = strtolower( trim( explode( ';', (string) $content_type, 2 )[0] ) );
		$boundary        = $this->extract_boundary( (string) $content_type );
		if ( '' === $boundary ) {
			$boundary = $parsed['boundary'];
		}
		$multipart_parts = null;
		if ( 'multipart/alternative' === $media_type && '' !== $boundary ) {
			$multipart_parts = $this->parse_multipart_alternative( $raw_message, $boundary, $charset );
		}
		$is_html = ( 'text/html' === $media_type );

		$email_object = array(
			'from'       => array( array( 'name' => $from_name, 'email' => $from_email ) ),
			'subject'    => $subject,
			'keywords'   => array(
				'$draft' => true,
				'$seen'  => true,
			),
			'mailboxIds' => array( $sent_mailbox_id => true ),
		);

		if ( ! empty( $to_addresses ) ) {
			$email_object['to'] = $to_addresses;
		}

		if ( ! empty( $cc_addresses ) ) {
			$email_object['cc'] = $cc_addresses;
		}
		if ( ! empty( $bcc_addresses ) ) {
			$email_object['bcc'] = $bcc_addresses;
		}
		if ( ! empty( $reply_to_addresses ) ) {
			$email_object['replyTo'] = $reply_to_addresses;
		}
		if ( ! empty( $parsed['sender'] ) ) {
			// Like From: only an address of the account.
			$sender_invalid   = 0;
			$sender_addresses = $this->valid_addresses( $parsed['sender'], $sender_invalid, $charset );
			if ( 1 === count( $sender_addresses ) && Bulwark_JMAP_Client::find_identity( $identities, $sender_addresses[0]['email'] ) ) {
				$email_object['sender'] = $sender_addresses;
			}
		}
		if ( ! empty( $parsed['in_reply_to'] ) ) {
			$email_object['inReplyTo'] = $parsed['in_reply_to'];
		}
		if ( ! empty( $parsed['references'] ) ) {
			$email_object['references'] = $parsed['references'];
		}
		if ( ! empty( $parsed['message_id'] ) ) {
			$email_object['messageId'] = $parsed['message_id'];
		}
		foreach ( $parsed['extra_headers'] as $header ) {
			$values = array_map(
				function ( $val ) use ( $charset ) {
					return $this->one_line( $this->convert_to_utf8( $val, $charset ) );
				},
				$header['values']
			);
			if ( count( $values ) === 1 ) {
				$email_object[ 'header:' . $header['name'] ] = $values[0];
			} else {
				$email_object[ 'header:' . $header['name'] . ':all' ] = $values;
			}
		}

		$body_for_link_check = $message;
		if ( is_array( $multipart_parts ) && ( null !== $multipart_parts['text'] || null !== $multipart_parts['html'] ) ) {
			$body_for_link_check = (string) ( $multipart_parts['text'] ?? '' ) . "\n" . (string) ( $multipart_parts['html'] ?? '' );
			if ( null !== $multipart_parts['html'] ) {
				$plain_text = null !== $multipart_parts['text']
					? $multipart_parts['text']
					: $this->html_to_plain_text( $multipart_parts['html'] );
				$email_object['bodyValues'] = array(
					'text' => array( 'value' => $plain_text ),
					'html' => array( 'value' => $multipart_parts['html'] ),
				);
				$email_object['textBody'] = array( array( 'partId' => 'text', 'type' => 'text/plain' ) );
				$email_object['htmlBody'] = array( array( 'partId' => 'html', 'type' => 'text/html' ) );
			} else {
				$email_object['bodyValues'] = array(
					'text' => array( 'value' => $multipart_parts['text'] ),
				);
				$email_object['textBody'] = array( array( 'partId' => 'text', 'type' => 'text/plain' ) );
			}
		} elseif ( $is_html ) {
			// Send as multipart with plain text fallback.
			$plain_text = $this->html_to_plain_text( $message );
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
		$log_entry['attachment_count'] = $attachment_count;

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
			return $this->fail_send( $log_entry, $email_create_responses->get_error_message(), true, $mail_data );
		}

		foreach ( $email_create_responses as $resp ) {
			if ( isset( $resp[0] ) && 'error' === $resp[0] ) {
				$error_msg = $this->format_jmap_error( isset( $resp[1] ) && is_array( $resp[1] ) ? $resp[1] : array(), __( 'JMAP error', 'bulwark-jmap-mail' ) );
				return $this->fail_send( $log_entry, $error_msg, true, $mail_data );
			}
		}

		// Check for errors in Email/set response.
		if ( isset( $email_create_responses[0][1]['notCreated'] ) && ! empty( $email_create_responses[0][1]['notCreated'] ) ) {
			$errors      = $email_create_responses[0][1]['notCreated'];
			$first_error = reset( $errors );
			$error_msg   = $this->format_jmap_error( is_array( $first_error ) ? $first_error : array(), __( 'Failed to create email', 'bulwark-jmap-mail' ) );
			return $this->fail_send( $log_entry, $error_msg, true, $mail_data );
		}

		if ( ! isset( $email_create_responses[0][1]['created'][ $email_create_id ]['id'] ) || '' === (string) $email_create_responses[0][1]['created'][ $email_create_id ]['id'] ) {
			return $this->fail_send( $log_entry, __( 'JMAP email creation did not return an email id', 'bulwark-jmap-mail' ), true, $mail_data );
		}

		$email_id = (string) $email_create_responses[0][1]['created'][ $email_create_id ]['id'];
		$log_entry['email_id'] = $email_id;

		$submission = array(
			'accountId' => $account_id,
			'create'    => array(
				'sub-1' => array(
					'emailId'    => $email_id,
					'identityId' => $identity_id,
				),
			),
		);
		$keep_sent = ! empty( $this->options['keep_sent'] ) && ! $this->holds_account_link( $body_for_link_check );
		if ( $keep_sent ) {
			$submission['onSuccessUpdateEmail'] = array(
				'#sub-1' => array(
					'keywords/$draft' => null,
					'keywords/$seen'  => true,
				),
			);
		} else {
			$submission['onSuccessDestroyEmail'] = array( '#sub-1' );
		}

		$submission_responses = $client->request( array(
			array( 'EmailSubmission/set', $submission, '0' ),
		) );

		$submission_created = ! is_wp_error( $submission_responses )
			&& isset( $submission_responses[0][0], $submission_responses[0][1]['created']['sub-1']['id'] )
			&& 'EmailSubmission/set' === $submission_responses[0][0]
			&& '' !== (string) $submission_responses[0][1]['created']['sub-1']['id'];

		if ( ! $submission_created && ( ! $keep_sent || ! is_wp_error( $submission_responses ) ) ) {
			// Nothing was sent, so no unsent copy should remain in Sent. Without an
			// answer it may have gone out: a copy that should be kept stays then.
			$client->request( array(
				array( 'Email/set', array( 'accountId' => $account_id, 'destroy' => array( $email_id ) ), '0' ),
			) );
		}

		if ( is_wp_error( $submission_responses ) ) {
			return $this->fail_send( $log_entry, $submission_responses->get_error_message(), true, $mail_data );
		}

		foreach ( $submission_responses as $resp ) {
			if ( isset( $resp[0] ) && 'error' === $resp[0] ) {
				$error_msg = $this->format_jmap_error( isset( $resp[1] ) && is_array( $resp[1] ) ? $resp[1] : array(), __( 'JMAP error', 'bulwark-jmap-mail' ) );
				return $this->fail_send( $log_entry, $error_msg, true, $mail_data );
			}
		}

		// Check for errors in EmailSubmission/set response.
		if ( isset( $submission_responses[0][1]['notCreated'] ) && ! empty( $submission_responses[0][1]['notCreated'] ) ) {
			$errors      = $submission_responses[0][1]['notCreated'];
			$first_error = reset( $errors );
			$error_msg   = $this->format_jmap_error( is_array( $first_error ) ? $first_error : array(), __( 'Failed to submit email', 'bulwark-jmap-mail' ) );
			return $this->fail_send( $log_entry, $error_msg, true, $mail_data );
		}

		if ( ! $submission_created ) {
			return $this->fail_send( $log_entry, __( 'JMAP email submission did not return a submission id', 'bulwark-jmap-mail' ), true, $mail_data );
		}

		Bulwark_JMAP_Mail_Log::add( array_merge( $log_entry, array( 'status' => 'sent' ) ) );
		Bulwark_JMAP_Connection::set( $this->options['server_url'], 'error', '' );
		do_action( 'wp_mail_succeeded', $mail_data );

		return true;
	}

	/**
	 * Format a JMAP error or SetError payload into a readable message.
	 *
	 * @param array  $error    JMAP error payload.
	 * @param string $fallback Fallback error message.
	 * @return string
	 */
	private function format_jmap_error( $error, $fallback ) {
		if ( ! empty( $error['description'] ) ) {
			return (string) $error['description'];
		}
		if ( ! empty( $error['type'] ) ) {
			return (string) $error['type'];
		}
		return $fallback;
	}

	/**
	 * Whether a mail carries a link that resets a password or confirms a change
	 * to an account. Such a mail is never kept in Sent.
	 *
	 * @param string $message Mail body.
	 * @return bool
	 */
	private function holds_account_link( $message ) {
		$text = html_entity_decode( (string) $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return (bool) preg_match(
			'/[?&](action=(rp|resetpass)\b|confirm_key=|newuseremail=|adminhash=|key=[A-Za-z0-9]{20}\b)|(lost-password|show-reset-form)[^\s"\'<>]*[?&]key=/',
			$text
		);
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
	 * @param array  $mail_data WordPress mail data context.
	 * @return bool
	 */
	private function fail_send( $log_entry, $message, $notify = true, $mail_data = array() ) {
		if ( $notify ) {
			Bulwark_JMAP_Connection::set( $this->options['server_url'], 'error', $message );
		}

		Bulwark_JMAP_Mail_Log::add( array_merge( $log_entry, array(
			'status' => 'failed',
			'error'  => $message,
		) ) );

		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $message, $mail_data ) );

		return false;
	}

	/**
	 * Parse wp_mail headers into structured data.
	 */
	private function parse_headers( $headers ) {
		$result = array(
			'from_name'     => '',
			'from_email'    => '',
			'sender'        => array(),
			'cc'            => array(),
			'bcc'           => array(),
			'reply_to'      => array(),
			'in_reply_to'   => array(),
			'references'    => array(),
			'message_id'    => array(),
			'extra_headers' => array(),
			'content_type'  => 'text/plain',
			'charset'       => '',
			'boundary'      => '',
		);

		if ( empty( $headers ) ) {
			return $result;
		}

		$raw_lines = array();
		if ( is_string( $headers ) ) {
			$unfolded  = preg_replace( "/\n[ \t]+/", ' ', str_replace( array( "\r\n", "\r" ), "\n", $headers ) );
			$raw_lines = explode( "\n", $unfolded );
		} elseif ( is_array( $headers ) ) {
			foreach ( $headers as $header ) {
				if ( ! is_string( $header ) ) {
					continue;
				}
				// One entry is one header, as in wp_mail(): a line break in a name or
				// address from a form must not start another one.
				if ( ! empty( $raw_lines ) && preg_match( '/^[ \t]+/', $header ) ) {
					$raw_lines[ count( $raw_lines ) - 1 ] .= ' ' . $this->one_line( $header );
				} else {
					$raw_lines[] = $this->one_line( $header );
				}
			}
		}

		$reserved_headers = array(
			'to',
			'subject',
			'date',
			'mime-version',
			'x-mailer',
		);

		foreach ( $raw_lines as $header ) {
			if ( false === strpos( $header, ':' ) ) {
				continue;
			}

			list( $raw_name, $value ) = explode( ':', trim( $header ), 2 );
			$raw_name = trim( $raw_name );
			$name     = strtolower( $raw_name );
			$value    = $this->one_line( $value );

			switch ( $name ) {
				case 'from':
					$from_mailbox = $this->parse_mailbox( $value );
					if ( null !== $from_mailbox ) {
						$result['from_name']  = isset( $from_mailbox['name'] ) ? $from_mailbox['name'] : '';
						$result['from_email'] = $from_mailbox['email'];
					}
					break;
				case 'sender':
					if ( '' !== $value ) {
						$result['sender'][] = $value;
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
				case 'in-reply-to':
					$result['in_reply_to'] = array_merge( $result['in_reply_to'], $this->parse_message_ids( $value ) );
					break;
				case 'references':
					$result['references'] = array_merge( $result['references'], $this->parse_message_ids( $value ) );
					break;
				case 'message-id':
					$result['message_id'] = array_merge( $result['message_id'], $this->parse_message_ids( $value ) );
					break;
				case 'content-type':
					$type = trim( explode( ';', $value, 2 )[0] );
					if ( '' !== $type ) {
						$result['content_type'] = $type;
					}
					if ( preg_match( '/;\s*charset\s*=\s*"?([^";\s]+)"?/i', $value, $charset_matches ) ) {
						$result['charset'] = trim( $charset_matches[1] );
					}
					$boundary = $this->extract_boundary( $value );
					if ( '' !== $boundary ) {
						$result['boundary'] = $boundary;
					}
					break;
				default:
					// Content-* belongs to a body part. On the mail itself the server refuses it (RFC 8621, 4.1.3).
					if ( in_array( $name, $reserved_headers, true ) || 0 === strpos( $name, 'content-' ) ) {
						break;
					}
					if ( ! preg_match( '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $raw_name ) ) {
						break;
					}
					if ( ! isset( $result['extra_headers'][ $name ] ) ) {
						$result['extra_headers'][ $name ] = array(
							'name'   => $raw_name,
							'values' => array(),
						);
					}
					$result['extra_headers'][ $name ]['values'][] = $value;
					break;
			}
		}

		return $result;
	}

	/**
	 * Parse RFC 5322 Message-ID list into bare IDs without angle brackets for JMAP.
	 *
	 * @param string $value Raw header value.
	 * @return array
	 */
	private function parse_message_ids( $value ) {
		if ( preg_match_all( '/<([^<>\s]+)>/', (string) $value, $matches ) && ! empty( $matches[1] ) ) {
			return array_values( array_filter( array_map( 'trim', $matches[1] ), 'strlen' ) );
		}

		$parts = preg_split( '/[\s,]+/', trim( (string) $value ) );
		$ids   = array();
		foreach ( $parts as $part ) {
			$id = trim( $part, " \t<>" );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Text for a header: line breaks would start another one.
	 *
	 * @param string $text Header text.
	 * @return string
	 */
	private function one_line( $text ) {
		return trim( preg_replace( '/[\r\n\0]+/', ' ', (string) $text ) );
	}

	/**
	 * The sender wp_mail() uses when none is given.
	 *
	 * @return string
	 */
	private function default_sender() {
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );

		return 'wordpress@' . preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Split a comma-separated RFC 5322 mailbox list while respecting quoted strings,
	 * comments, and angle brackets.
	 *
	 * @param string $value Raw address list string.
	 * @return array
	 */
	private function split_mailbox_list( $value ) {
		$items       = array();
		$current     = '';
		$len         = strlen( $value );
		$in_quotes   = false;
		$escaped     = false;
		$angle_depth = 0;
		$paren_depth = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $value[ $i ];

			if ( $escaped ) {
				$current .= $ch;
				$escaped  = false;
				continue;
			}

			if ( '\\' === $ch && ( $in_quotes || $paren_depth > 0 ) ) {
				$current .= $ch;
				$escaped  = true;
				continue;
			}

			if ( '"' === $ch && 0 === $paren_depth ) {
				$in_quotes = ! $in_quotes;
				$current  .= $ch;
				continue;
			}

			if ( ! $in_quotes ) {
				if ( '(' === $ch ) {
					$paren_depth++;
				} elseif ( ')' === $ch && $paren_depth > 0 ) {
					$paren_depth--;
				} elseif ( 0 === $paren_depth ) {
					if ( '<' === $ch ) {
						$angle_depth++;
					} elseif ( '>' === $ch && $angle_depth > 0 ) {
						$angle_depth--;
					} elseif ( ',' === $ch && 0 === $angle_depth ) {
						$trimmed = trim( $current );
						if ( '' !== $trimmed ) {
							$items[] = $trimmed;
						}
						$current = '';
						continue;
					}
				}
			}

			$current .= $ch;
		}

		// A quote or bracket nobody closed would swallow the addresses behind it.
		if ( $in_quotes || $angle_depth > 0 || $paren_depth > 0 ) {
			return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' ) );
		}

		$trimmed = trim( $current );
		if ( '' !== $trimmed ) {
			$items[] = $trimmed;
		}

		return $items;
	}

	/**
	 * Parse a single mailbox string into a name/email pair.
	 *
	 * @param string $addr Single mailbox string.
	 * @return array|null
	 */
	private function parse_mailbox( $addr ) {
		$addr      = trim( (string) $addr );
		$len       = strlen( $addr );
		$in_quotes = false;
		$escaped   = false;
		$lt_pos    = false;
		$gt_pos    = false;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $addr[ $i ];

			if ( $escaped ) {
				$escaped = false;
				continue;
			}

			if ( '\\' === $ch && $in_quotes ) {
				$escaped = true;
				continue;
			}

			if ( '"' === $ch ) {
				$in_quotes = ! $in_quotes;
				continue;
			}

			if ( ! $in_quotes ) {
				if ( '<' === $ch && false === $lt_pos ) {
					$lt_pos = $i;
				} elseif ( '>' === $ch && false !== $lt_pos ) {
					$gt_pos = $i;
					break;
				}
			}
		}

		if ( false !== $lt_pos && false !== $gt_pos && $gt_pos > $lt_pos ) {
			$email    = trim( substr( $addr, $lt_pos + 1, $gt_pos - $lt_pos - 1 ) );
			$raw_name = trim( substr( $addr, 0, $lt_pos ) );
			if ( '' === $email ) {
				return null;
			}

			if ( strlen( $raw_name ) >= 2 && '"' === $raw_name[0] && '"' === $raw_name[ strlen( $raw_name ) - 1 ] ) {
				$name = preg_replace( '/\\\\(.)/', '$1', substr( $raw_name, 1, -1 ) );
			} else {
				$name = $raw_name;
			}
			$name = $this->one_line( $name );

			return '' === $name ? array( 'email' => $email ) : array( 'name' => $name, 'email' => $email );
		}

		if ( '' === $addr ) {
			return null;
		}

		// A name with an odd quote in it.
		if ( preg_match( '/^(.*)<([^<>]+)>[^<>]*$/s', $addr, $matches ) ) {
			$name = $this->one_line( trim( $matches[1], " \"\t" ) );
			$email = trim( $matches[2] );
			return '' === $name ? array( 'email' => $email ) : array( 'name' => $name, 'email' => $email );
		}

		return array( 'email' => $addr );
	}

	/**
	 * Extract a MIME boundary parameter from a Content-Type header value.
	 *
	 * @param string $value Content-Type header value.
	 * @return string
	 */
	private function extract_boundary( $value ) {
		if ( preg_match( '/;\s*boundary\s*=\s*(?:"([^"]+)"|([^;\s]+))/i', (string) $value, $matches ) ) {
			return '' !== $matches[1] ? trim( $matches[1] ) : trim( $matches[2] );
		}
		return '';
	}

	/**
	 * Parse a pre-built multipart/alternative body into decoded UTF-8 plain and HTML parts.
	 *
	 * @param string $raw_message     Raw MIME body.
	 * @param string $boundary        MIME boundary string.
	 * @param string $default_charset Fallback charset for parts that omit one.
	 * @param int    $depth           Recursion depth guard.
	 * @return array|null
	 */
	private function parse_multipart_alternative( $raw_message, $boundary, $default_charset, $depth = 0 ) {
		if ( '' === $boundary || $depth > 5 ) {
			return null;
		}

		$normalized = str_replace( array( "\r\n", "\r" ), "\n", (string) $raw_message );
		$pattern    = '/(?:^|\n)--' . preg_quote( $boundary, '/' ) . '(--)?[ \t]*(?:\n|$)/';
		if ( ! preg_match_all( $pattern, $normalized, $matches, PREG_OFFSET_CAPTURE ) || count( $matches[0] ) < 2 ) {
			return null;
		}

		$plain = null;
		$html  = null;
		$count = count( $matches[0] );

		for ( $i = 0; $i < $count - 1; $i++ ) {
			if ( isset( $matches[1][ $i ][0] ) && '--' === $matches[1][ $i ][0] ) {
				break;
			}

			$part_start = $matches[0][ $i ][1] + strlen( $matches[0][ $i ][0] );
			$part_end   = $matches[0][ $i + 1 ][1];
			$part_raw   = substr( $normalized, $part_start, max( 0, $part_end - $part_start ) );

			$sep_pos = strpos( $part_raw, "\n\n" );
			if ( false !== $sep_pos ) {
				$header_block = substr( $part_raw, 0, $sep_pos );
				$part_body    = substr( $part_raw, $sep_pos + 2 );
			} elseif ( 0 === strpos( $part_raw, "\n" ) ) {
				$header_block = '';
				$part_body    = substr( $part_raw, 1 );
			} else {
				continue;
			}

			$header_block  = preg_replace( "/\n[ \t]+/", ' ', $header_block );
			$part_type     = 'text/plain';
			$part_charset  = '';
			$part_boundary = '';
			$part_encoding = '';

			foreach ( explode( "\n", (string) $header_block ) as $line ) {
				if ( false === strpos( $line, ':' ) ) {
					continue;
				}
				list( $h_name, $h_val ) = explode( ':', trim( $line ), 2 );
				$h_name = strtolower( trim( $h_name ) );
				$h_val  = trim( $h_val );

				if ( 'content-type' === $h_name ) {
					$media = strtolower( trim( explode( ';', $h_val, 2 )[0] ) );
					if ( '' !== $media ) {
						$part_type = $media;
					}
					if ( preg_match( '/;\s*charset\s*=\s*"?([^";\s]+)"?/i', $h_val, $cs_matches ) ) {
						$part_charset = trim( $cs_matches[1] );
					}
					$part_boundary = $this->extract_boundary( $h_val );
				} elseif ( 'content-transfer-encoding' === $h_name ) {
					$part_encoding = strtolower( $h_val );
				}
			}

			if ( 'base64' === $part_encoding ) {
				$decoded = base64_decode( preg_replace( '/\s+/', '', $part_body ), true );
				if ( false !== $decoded ) {
					$part_body = $decoded;
				}
			} elseif ( 'quoted-printable' === $part_encoding ) {
				$part_body = quoted_printable_decode( $part_body );
			}

			if ( 0 === strpos( $part_type, 'multipart/' ) && '' !== $part_boundary ) {
				$nested = $this->parse_multipart_alternative( $part_body, $part_boundary, $default_charset, $depth + 1 );
				if ( is_array( $nested ) ) {
					if ( null === $plain && null !== $nested['text'] ) {
						$plain = $nested['text'];
					}
					if ( null === $html && null !== $nested['html'] ) {
						$html = $nested['html'];
					}
				}
			} elseif ( 'text/plain' === $part_type && null === $plain ) {
				$effective_charset = '' !== $part_charset ? $part_charset : $default_charset;
				$plain             = $this->convert_to_utf8( $part_body, $effective_charset );
			} elseif ( 'text/html' === $part_type && null === $html ) {
				$effective_charset = '' !== $part_charset ? $part_charset : $default_charset;
				$html              = $this->convert_to_utf8( $part_body, $effective_charset );
			}
		}

		if ( null === $plain && null === $html ) {
			return null;
		}

		return array(
			'text' => $plain,
			'html' => $html,
		);
	}

	/**
	 * Convert HTML mail body to a readable plain-text fallback.
	 *
	 * @param string $html HTML body.
	 * @return string
	 */
	private function html_to_plain_text( $html ) {
		$text = preg_replace( '/<br\s*\/?>/i', "\n", (string) $html );
		$text = preg_replace( '/<\/(?:p|div|h[1-6]|li|tr|blockquote)\s*>/i', "\n", (string) $text );
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	/**
	 * Convert a string from the configured mail charset to UTF-8 for JMAP JSON.
	 *
	 * @param string $value   Raw string.
	 * @param string $charset Declared charset.
	 * @return string
	 */
	private function convert_to_utf8( $value, $charset ) {
		if ( '' === $value || '' === $charset ) {
			return $value;
		}
		if ( 0 === strcasecmp( $charset, 'UTF-8' ) || 0 === strcasecmp( $charset, 'UTF8' ) ) {
			return $value;
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			try {
				$converted = @mb_convert_encoding( $value, 'UTF-8', $charset );
				if ( false !== $converted ) {
					return $converted;
				}
			} catch ( Throwable $e ) {
				// Unknown charset throws ValueError on PHP 8+; fall back below.
			}
		}
		if ( function_exists( 'iconv' ) ) {
			$converted = @iconv( $charset, 'UTF-8//IGNORE', $value );
			if ( false !== $converted ) {
				return $converted;
			}
		}
		return $value;
	}

	/**
	 * Convert an address field to JMAP EmailAddress objects, leaving out what
	 * is not an email address.
	 *
	 * @param string|array $addresses Comma separated string or list.
	 * @param int          $invalid   Counts what was left out.
	 * @param string       $charset   Declared mail charset.
	 * @return array
	 */
	private function valid_addresses( $addresses, &$invalid, $charset = 'UTF-8' ) {
		if ( empty( $addresses ) ) {
			return array();
		}
		if ( is_string( $addresses ) ) {
			$addresses = array( $addresses );
		} elseif ( ! is_array( $addresses ) ) {
			return array();
		}

		$result = array();
		foreach ( $addresses as $raw ) {
			if ( ! is_string( $raw ) ) {
				continue;
			}
			foreach ( $this->split_mailbox_list( $raw ) as $item ) {
				$parsed = $this->parse_mailbox( $item );
				if ( null === $parsed || ! is_email( $parsed['email'] ) ) {
					++$invalid;
					continue;
				}
				if ( isset( $parsed['name'] ) ) {
					$parsed['name'] = $this->one_line( $this->convert_to_utf8( $parsed['name'], $charset ) );
				}
				$result[] = $parsed;
			}
		}

		return $result;
	}
}
