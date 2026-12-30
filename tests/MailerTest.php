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
);
