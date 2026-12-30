<?php

function make_default_options( array $overrides = array() ) {
	return array_merge(
		array(
			'enabled'    => 1,
			'keep_sent'  => 1,
			'server_url' => 'https://mail.example.org',
			'username'   => 'user@example.org',
			'password'   => 'app-password',
			'from_name'  => 'Example Shop',
			'from_email' => 'noreply@example.org',
		),
		$overrides
	);
}

return array(
	'v110_security_invariants_remain_intact' => function () {
		$server = new Test_JMAP_Server();
		$server->install();

		// 1. Remote http:// is upgraded to https://.
		assert_same( 'https://mail.example.org', Bulwark_JMAP_Client::secure_server_url( 'http://mail.example.org' ) );
		assert_same( 'http://localhost:8080', Bulwark_JMAP_Client::secure_server_url( 'http://localhost:8080' ) );

		// 2. keep_sent = 0 destroys sent copy, and password-reset links are never kept even when keep_sent = 1.
		new Bulwark_JMAP_Mailer( make_default_options( array( 'keep_sent' => 1 ) ) );
		assert_true(
			wp_mail( 'customer@example.org', 'Reset', 'Visit https://example.org/wp-login.php?action=rp&key=ABCDEFGHIJKLMNOPQRST' ),
			'password reset email should send'
		);
		assert_same( array(), $server->emails, 'password reset email must never remain in Sent' );

		// 3. Stream wrappers and missing files are skipped, mail still sends, and log notes it.
		assert_true(
			wp_mail( 'customer@example.org', 'Stream check', 'Hello', '', array( 'php://filter/resource=/etc/passwd', '/nonexistent-110-file.pdf' ) ),
			'mail with refused/missing attachments still sends'
		);
		$log = Bulwark_JMAP_Mail_Log::get_entries();
		assert_same( 0, $log[0]['attachment_count'] );
		assert_contains( '2', $log[0]['note'] );

		// 4. Unauthorized From is replaced with configured sender and Reply-To preserves wanted sender.
		assert_true(
			wp_mail( 'customer@example.org', 'Contact', 'Hi', array( 'From: Visitor <visitor@other.example>' ) )
		);
		$emails = array_values( $server->emails );
		$last   = end( $emails );
		assert_same( 'noreply@example.org', $last['from'][0]['email'] ?? null );
		assert_same( 'visitor@other.example', $last['replyTo'][0]['email'] ?? null );
	},

	'jmap_zero_ids_for_account_identity_mailbox_blob_email_and_submission_succeed' => function () {
		$server             = new Test_JMAP_Server();
		$server->account_id = '0';
		$server->identities = array(
			array( 'id' => '0', 'name' => 'Site', 'email' => 'noreply@example.org' ),
		);
		$server->mailboxes  = array(
			'drafts' => '0',
			'sent'   => '0',
		);
		$server->custom_handler = function ( $method, $url, $args, $srv ) {
			if ( 'POST' === $method && false !== strpos( $url, '/jmap/upload/' ) ) {
				return $srv->json_response( 201, array(
					'accountId' => '0',
					'blobId'    => '0',
					'type'      => 'text/plain',
					'size'      => strlen( (string) $args['body'] ),
				) );
			}
			if ( 'POST' === $method && 'https://mail.example.org/jmap' === $url ) {
				$payload = json_decode( $args['body'], true );
				$call    = $payload['methodCalls'][0];
				if ( 'Email/set' === $call[0] ) {
					$cid = array_key_first( $call[1]['create'] );
					$srv->emails['0'] = $call[1]['create'][ $cid ];
					return $srv->json_response( 200, array(
						'methodResponses' => array(
							array( 'Email/set', array( 'created' => array( $cid => array( 'id' => '0' ) ) ), $call[2] ),
						),
					) );
				}
				if ( 'EmailSubmission/set' === $call[0] ) {
					$srv->submissions['0'] = $call[1]['create']['sub-1'];
					return $srv->json_response( 200, array(
						'methodResponses' => array(
							array( 'EmailSubmission/set', array( 'created' => array( 'sub-1' => array( 'id' => '0' ) ) ), $call[2] ),
						),
					) );
				}
			}
			return null;
		};
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$tmp = tempnam( sys_get_temp_dir(), 'wp_jmap_zero_' );
		file_put_contents( $tmp, 'hello' );
		try {
			$result = wp_mail( 'reader@example.org', 'Zero ID mail', 'Body', '', array( 'note.txt' => $tmp ) );
			assert_true( $result, 'wp_mail must succeed when server returns JMAP id "0"' );
			assert_same( '0', $server->submissions['0']['emailId'] ?? null );
			assert_same( '0', $server->submissions['0']['identityId'] ?? null );
			$log = Bulwark_JMAP_Mail_Log::get_entries();
			assert_same( 'sent', $log[0]['status'] ?? null );
			assert_same( '0', $log[0]['email_id'] ?? null );
		} finally {
			@unlink( $tmp );
		}
	},

	'refused_submission_is_removed_from_sent_even_when_keep_sent_is_enabled' => function () {
		$server = new Test_JMAP_Server();
		$server->mailboxes = array( 'sent' => 'mb-sent', 'inbox' => 'mb-inbox' );
		$server->fail_submission = function ( $args, $call_id ) {
			return array(
				array(
					'EmailSubmission/set',
					array(
						'notCreated' => array(
							'sub-1' => array(
								'type'        => 'invalidRecipients',
								'description' => 'Recipient rejected',
							),
						),
					),
					$call_id,
				),
			);
		};
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options( array( 'keep_sent' => 1 ) ) );

		assert_false( wp_mail( 'customer@example.org', 'Refused with keep_sent', 'Body' ) );
		assert_same( array(), $server->emails, 'refused email must be removed from Sent even when keep_sent is enabled' );

		$server->fail_submission = null;
		assert_true( wp_mail( 'customer@example.org', 'Accepted with keep_sent', 'Body' ) );
		assert_same( 1, count( $server->emails ), 'accepted email should remain in Sent when keep_sent is enabled' );
		$sent = reset( $server->emails );
		assert_true( empty( $sent['keywords']['$draft'] ), 'sent copy should not keep $draft' );
		assert_true( ! empty( $sent['keywords']['$seen'] ), 'sent copy should keep $seen' );
	},

	'quoted_comma_names_array_lists_and_cc_bcc_only_recipients_work_with_validation' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$to = '"Doe, Jane" <jane@example.org>, "O\\"Brien, Pat" <pat@example.org>';
		$headers = array(
			'Cc: "Support, Billing" <billing@example.org>, Help <help@example.org>, not-an-email',
			'Reply-To: "Team, Ops" <ops@example.org>',
		);
		assert_true( wp_mail( $to, 'Quoted commas', 'Body', $headers ) );

		$email = reset( $server->emails );
		assert_same(
			array(
				array( 'name' => 'Doe, Jane', 'email' => 'jane@example.org' ),
				array( 'name' => 'O"Brien, Pat', 'email' => 'pat@example.org' ),
			),
			$email['to'] ?? null,
			'quoted commas in To should be preserved'
		);
		assert_same(
			array(
				array( 'name' => 'Support, Billing', 'email' => 'billing@example.org' ),
				array( 'name' => 'Help', 'email' => 'help@example.org' ),
			),
			$email['cc'] ?? null,
			'quoted comma Cc should be preserved while invalid address is dropped'
		);
		assert_same(
			array( array( 'name' => 'Team, Ops', 'email' => 'ops@example.org' ) ),
			$email['replyTo'] ?? null
		);
		$log = Bulwark_JMAP_Mail_Log::get_entries();
		assert_contains( '1', $log[0]['note'] ?? '', 'invalid Cc address should still be counted in note' );

		// Array element containing comma-separated addresses.
		assert_true( wp_mail( array( 'Ana <ana@example.org>, Ben <ben@example.org>' ), 'Array list', 'Body' ) );
		$emails = array_values( $server->emails );
		assert_same( 2, count( $emails[1]['to'] ?? array() ), 'comma list inside array element should split into two recipients' );

		// Bcc-only mail with empty To.
		assert_true( wp_mail( '', 'Bcc only', 'Body', array( 'Bcc: one@example.org, two@example.org' ) ) );
		$emails = array_values( $server->emails );
		assert_false( array_key_exists( 'to', $emails[2] ), 'empty To should be omitted from JMAP email' );
		assert_same( 2, count( $emails[2]['bcc'] ?? array() ) );
	},

	'submission_error_without_description_surfaces_jmap_error_type' => function () {
		$server = new Test_JMAP_Server();
		$server->fail_submission = function ( $args, $call_id ) {
			return array(
				array(
					'EmailSubmission/set',
					array(
						'notCreated' => array(
							'sub-1' => array( 'type' => 'invalidRecipients' ),
						),
					),
					$call_id,
				),
			);
		};
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$failed_error = null;
		add_action( 'wp_mail_failed', function ( $err ) use ( &$failed_error ) {
			$failed_error = $err;
		} );

		assert_false( wp_mail( 'bad@example.org', 'Test', 'Body' ) );
		assert_true( $failed_error instanceof WP_Error );
		assert_contains( 'invalidRecipients', $failed_error->get_error_message() );
	},

	'extra_folded_headers_and_wp_mail_content_type_are_applied' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$headers = array(
			'In-Reply-To: <parent@example.org>',
			"References: <root@example.org>\r\n <parent@example.org>",
			'List-Unsubscribe: <mailto:unsub@example.org>,',
			' <https://example.org/unsub>',
			'X-Tag: alpha',
			'X-Tag: beta',
			'MIME-Version: 1.0',
		);
		add_filter( 'wp_mail_content_type', function () {
			return 'text/html';
		} );

		assert_true( wp_mail( 'reader@example.org', 'Thread', '<p>Hello</p>', $headers ) );

		$email = reset( $server->emails );
		assert_same( array( 'parent@example.org' ), $email['inReplyTo'] ?? null );
		assert_same( array( 'root@example.org', 'parent@example.org' ), $email['references'] ?? null );
		assert_same( '<mailto:unsub@example.org>, <https://example.org/unsub>', $email['header:List-Unsubscribe'] ?? null );
		assert_same( array( 'alpha', 'beta' ), $email['header:X-Tag:all'] ?? null );
		assert_false( array_key_exists( 'header:MIME-Version', $email ) );
		assert_same( '<p>Hello</p>', $email['bodyValues']['html']['value'] ?? null );
	},

	'line_break_in_an_array_header_does_not_start_another_one' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		foreach ( array( "\n", "\r\n", "\r" ) as $break ) {
			$server->emails = array();
			assert_true( wp_mail( 'shop@example.org', 'Contact', 'Hi', array(
				'Reply-To: Ana' . $break . 'Bcc: hidden@example.org' . $break . 'X-Extra: 1 <ana@example.org>',
				'X-Form: contact' . $break . 'Cc: other@example.org',
			) ) );
			$email = reset( $server->emails );
			assert_same( null, $email['bcc'] ?? null, 'no hidden recipient' );
			assert_same( null, $email['cc'] ?? null, 'no further recipient' );
			assert_same( null, $email['header:X-Extra'] ?? null );
			assert_same( 'ana@example.org', $email['replyTo'][0]['email'] ?? null );
			assert_same( 'contact Cc: other@example.org', $email['header:X-Form'] ?? null );
		}
	},

	'sender_header_needs_an_address_of_the_account' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		assert_true( wp_mail( 'reader@example.org', 'Other', 'Hi', array( 'Sender: Boss <boss@other.example>' ) ) );
		assert_true( wp_mail( 'reader@example.org', 'Own', 'Hi', array( 'Sender: Site <noreply@example.org>' ) ) );
		$emails = array_values( $server->emails );
		assert_same( null, $emails[0]['sender'] ?? null );
		assert_same( 'noreply@example.org', $emails[1]['sender'][0]['email'] ?? null );
	},

	'content_headers_stay_off_the_mail_object' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		assert_true( wp_mail( 'reader@example.org', 'Hi', 'Body', "Content-Language: de\nContent-Transfer-Encoding: 8bit\nX-Kept: yes" ) );
		$email = reset( $server->emails );
		assert_same( array(), preg_grep( '/^header:content-/i', array_keys( $email ) ) );
		assert_same( 'yes', $email['header:X-Kept'] ?? null );
	},

	'odd_quote_in_a_name_loses_no_recipient' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		assert_true( wp_mail( 'Pipe 5" <pipe@example.org>, Ben <ben@example.org>', 'Hi', 'Body' ) );
		$email = reset( $server->emails );
		assert_same( array( 'pipe@example.org', 'ben@example.org' ), array_column( $email['to'] ?? array(), 'email' ) );
	},

	'kept_copy_stays_when_the_answer_to_the_submission_is_lost' => function () {
		foreach ( array( 1 => 1, 0 => 0 ) as $keep_sent => $copies ) {
			$server = new Test_JMAP_Server();
			$server->custom_handler = function ( $method, $url, $args ) {
				return 'POST' === $method && false !== strpos( (string) ( $args['body'] ?? '' ), 'EmailSubmission/set' )
					? new WP_Error( 'http_request_failed', 'timeout' )
					: null;
			};
			$server->install();
			$mailer = new Bulwark_JMAP_Mailer( make_default_options( array( 'keep_sent' => $keep_sent ) ) );
			assert_false( wp_mail( 'reader@example.org', 'Hi', 'Body' ) );
			assert_same( $copies, count( $server->emails ), "keep_sent $keep_sent" );
			$mailer->unregister();
		}
	},

	'non_utf8_charsets_and_unknown_charset_are_converted_safely' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options( array( 'from_name' => 'Bäckerei Müller' ) ) );

		assert_true(
			wp_mail( 'reader@example.org', 'Unknown', 'Plain', array( 'Content-Type: text/plain; charset=bogus-charset' ) ),
			'unknown charset must not throw ValueError'
		);

		assert_true(
			wp_mail(
				"M\xFCller <reader@example.org>",
				"\xDCbersicht",
				"Gr\xFC\xDF Gott",
				array(
					'Content-Type: text/plain; charset=ISO-8859-1',
					"Cc: S\xF6ren <soren@example.org>",
					"X-Note: Gr\xFC\xDFe",
				)
			),
			'ISO-8859-1 mail with UTF-8 site from_name should convert cleanly'
		);
		$emails = array_values( $server->emails );
		$email  = $emails[1];
		assert_same( 'Bäckerei Müller', $email['from'][0]['name'] ?? null );
		assert_same( 'Müller', $email['to'][0]['name'] ?? null );
		assert_same( 'Sören', $email['cc'][0]['name'] ?? null );
		assert_same( 'Übersicht', $email['subject'] ?? null );
		assert_same( 'Grüß Gott', $email['bodyValues']['text']['value'] ?? null );
		assert_same( 'Grüße', $email['header:X-Note'] ?? null );
	},

	'multipart_alternative_message_sends_plain_and_html_parts_instead_of_raw_mime' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$boundary = '----=_AltPart_42';
		$body     = implode( "\r\n", array(
			'This is a multi-part message in MIME format.',
			'',
			'--' . $boundary,
			'Content-Type: text/plain; charset=ISO-8859-1',
			'Content-Transfer-Encoding: quoted-printable',
			'',
			'Gr=FC=DFe in plain text.',
			'--' . $boundary,
			'Content-Type: text/html; charset=UTF-8',
			'Content-Transfer-Encoding: base64',
			'',
			base64_encode( '<p>Hello <strong>HTML</strong> world!</p>' ),
			'--' . $boundary . '--',
		) );

		assert_true(
			wp_mail( 'reader@example.org', 'Newsletter', $body, array( 'Content-Type: multipart/alternative; boundary="' . $boundary . '"' ) )
		);

		$email = reset( $server->emails );
		assert_same( 'Grüße in plain text.', $email['bodyValues']['text']['value'] ?? null );
		assert_same( '<p>Hello <strong>HTML</strong> world!</p>', $email['bodyValues']['html']['value'] ?? null );
		assert_same( array( array( 'partId' => 'text', 'type' => 'text/plain' ) ), $email['textBody'] ?? null );
		assert_same( array( array( 'partId' => 'html', 'type' => 'text/html' ) ), $email['htmlBody'] ?? null );
	},

	'wp_mail_from_filters_apply_and_missing_from_options_do_not_warn' => function () {
		$server = new Test_JMAP_Server();
		$server->identities = array(
			array( 'id' => 'id-1', 'name' => 'Site', 'email' => 'noreply@example.org' ),
			array( 'id' => 'id-wild', 'name' => 'Domain', 'email' => '*@example.org' ),
		);
		$server->install();
		new Bulwark_JMAP_Mailer( array(
			'enabled'    => 1,
			'keep_sent'  => 1,
			'server_url' => 'https://mail.example.org',
			'username'   => 'user@example.org',
			'password'   => 'app-password',
		) );

		add_filter( 'wp_mail_from', function () {
			return 'orders@example.org';
		} );
		add_filter( 'wp_mail_from_name', function () {
			return 'Shop Orders';
		} );

		assert_true( wp_mail( 'customer@example.org', 'Order #99', 'Confirmed.' ) );
		assert_same( array(), $GLOBALS['test_php_warnings'], 'omitted from options must not warn' );
		$email = reset( $server->emails );
		assert_same( 'orders@example.org', $email['from'][0]['email'] ?? null );
		assert_same( 'Shop Orders', $email['from'][0]['name'] ?? null );
		$sub = reset( $server->submissions );
		assert_same( 'id-wild', $sub['identityId'] ?? null );
	},

	'embeds_are_uploaded_as_inline_parts_with_cid_and_stream_wrappers_are_rejected' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$tmp = tempnam( sys_get_temp_dir(), 'jmap-embed-' );
		$png = $tmp . '.png';
		rename( $tmp, $png );
		file_put_contents( $png, 'PNGDATA' );

		add_filter( 'wp_mail_embed_args', function ( $args ) {
			if ( 'logo' === ( $args['cid'] ?? '' ) ) {
				$args['name'] = 'brand.png';
			}
			return $args;
		} );

		try {
			assert_true(
				wp_mail(
					'reader@example.org',
					'Inline image',
					'<p><img src="cid:logo"></p>',
					array( 'Content-Type: text/html; charset=UTF-8' ),
					array(),
					array(
						'logo' => $png,
						'bad'  => 'php://filter/resource=' . $png,
					)
				)
			);

			$email = reset( $server->emails );
			assert_same( 1, count( $email['attachments'] ?? array() ), 'only safe file embed should be uploaded' );
			assert_same( 'brand.png', $email['attachments'][0]['name'] ?? null );
			assert_same( 'image/png', $email['attachments'][0]['type'] ?? null );
			assert_same( 'inline', $email['attachments'][0]['disposition'] ?? null );
			assert_same( 'logo', $email['attachments'][0]['cid'] ?? null );

			$entries = Bulwark_JMAP_Mail_Log::get_entries();
			assert_contains( '1', $entries[0]['note'] ?? '', 'rejected embed should be counted in mail log note' );
		} finally {
			@unlink( $png );
		}
	},

	'wp_mail_succeeded_and_wp_mail_failed_receive_mail_data' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		$succeeded = array();
		add_action( 'wp_mail_succeeded', function ( $data ) use ( &$succeeded ) {
			$succeeded[] = $data;
		} );

		assert_true( wp_mail( 'reader@example.org', 'Welcome', 'Hi there' ) );
		assert_same( 1, count( $succeeded ), 'wp_mail_succeeded must fire on send' );
		assert_same( array( 'reader@example.org' ), $succeeded[0]['to'] ?? null );
		assert_same( 'Welcome', $succeeded[0]['subject'] ?? null );

		$failed = array();
		add_action( 'wp_mail_failed', function ( $err ) use ( &$failed ) {
			$failed[] = $err;
		} );
		$server->fail_submission = function ( $args, $call_id ) {
			return array(
				array(
					'EmailSubmission/set',
					array(
						'notCreated' => array(
							'sub-1' => array(
								'type'        => 'forbiddenFrom',
								'description' => 'Bad sender',
							),
						),
					),
					$call_id,
				),
			);
		};
		assert_false( wp_mail( 'reader@example.org', 'Fail me', 'Body' ) );
		assert_same( 1, count( $failed ) );
		$data = $failed[0]->get_error_data();
		assert_same( array( 'reader@example.org' ), $data['to'] ?? null );
		assert_same( 'Fail me', $data['subject'] ?? null );
	},

	'html_plain_text_fallback_preserves_line_breaks_and_decodes_entities' => function () {
		$server = new Test_JMAP_Server();
		$server->install();
		new Bulwark_JMAP_Mailer( make_default_options() );

		assert_true(
			wp_mail(
				'reader@example.org',
				'Order summary',
				'<p>Hello &amp; welcome!</p><p>Line 1<br>Line 2</p>',
				array( 'Content-Type: text/html; charset=UTF-8' )
			)
		);

		$email = reset( $server->emails );
		assert_same( "Hello & welcome!\nLine 1\nLine 2", $email['bodyValues']['text']['value'] ?? null );
	},
);
