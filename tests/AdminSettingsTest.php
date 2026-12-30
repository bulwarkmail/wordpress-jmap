<?php

return array(
	'send_test_email_uses_jmap_even_when_disabled_and_another_pre_wp_mail_filter_exists' => function () {
		$server = new Test_JMAP_Server();
		$server->install();

		update_option( 'bulwark_jmap_settings', array(
			'enabled'        => 0,
			'server_url'     => 'https://mail.example.org',
			'username'       => 'user@example.org',
			'password'       => 'app-password',
			'from_name'      => 'Example Site',
			'from_email'     => 'noreply@example.org',
			'test_recipient' => 'admin@example.org',
		) );

		// Another plugin observes wp_mail via pre_wp_mail without short-circuiting.
		add_filter( 'pre_wp_mail', function ( $return ) {
			return $return;
		}, 5, 2 );

		$_POST['test_type'] = 'email';
		$settings           = new Bulwark_JMAP_Admin_Settings();
		$settings->ajax_test_connection();
		unset( $_POST['test_type'] );

		assert_true( ! empty( $GLOBALS['test_json_response']['success'] ), 'AJAX test email should report success' );
		assert_same( array(), $GLOBALS['test_fallback_sent'], 'test email must not fall back to PHP mail()' );
		assert_same( 1, count( $server->submissions ), 'test email must be submitted through JMAP' );
	},
);
