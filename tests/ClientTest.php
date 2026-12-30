<?php

return array(
	'get_identities_and_get_mailbox_surface_jmap_method_errors' => function () {
		$server = new Test_JMAP_Server();
		$server->custom_handler = function ( $method, $url, $args, $srv ) {
			if ( 'POST' === $method && 'https://mail.example.org/jmap' === $url ) {
				$payload = json_decode( $args['body'], true );
				$call    = $payload['methodCalls'][0];
				if ( 'Identity/get' === $call[0] ) {
					return $srv->json_response( 200, array(
						'methodResponses' => array(
							array( 'error', array( 'type' => 'forbidden', 'description' => 'Submission disabled for account' ), $call[2] ),
						),
					) );
				}
				if ( 'Mailbox/query' === $call[0] ) {
					return $srv->json_response( 200, array(
						'methodResponses' => array(
							array( 'error', array( 'type' => 'accountNotFound', 'description' => 'Mailbox account unavailable' ), $call[2] ),
						),
					) );
				}
			}
			return null;
		};
		$server->install();

		$client = new Bulwark_JMAP_Client( 'https://mail.example.org', 'user@example.org', 'app-password' );
		assert_true( $client->discover_session() );

		$identity_err = $client->get_identities();
		assert_true( is_wp_error( $identity_err ) );
		assert_contains( 'Submission disabled for account', $identity_err->get_error_message() );

		$mailbox_err = $client->get_mailbox_id_by_role( 'sent' );
		assert_true( is_wp_error( $mailbox_err ) );
		assert_contains( 'Mailbox account unavailable', $mailbox_err->get_error_message() );
	},
);
