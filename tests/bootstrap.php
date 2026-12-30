<?php
/**
 * Minimal WordPress test shim for Bulwark JMAP Mail unit tests.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$GLOBALS['test_filters']       = array();
$GLOBALS['test_options']       = array();
$GLOBALS['test_http_handler']  = null;
$GLOBALS['test_fallback_sent'] = array();
$GLOBALS['test_php_warnings']  = array();
$GLOBALS['test_json_response'] = null;
$GLOBALS['test_bloginfo']      = array(
	'name'        => 'Example Site',
	'admin_email' => 'admin@example.org',
	'charset'     => 'UTF-8',
);

set_error_handler( function ( $severity, $message, $file, $line ) {
	if ( ! ( error_reporting() & $severity ) ) {
		return false;
	}
	$GLOBALS['test_php_warnings'][] = sprintf( '%s in %s:%d', $message, basename( $file ), $line );
	return true;
} );

function test_wp_reset() {
	$GLOBALS['test_filters']       = array();
	$GLOBALS['test_options']       = array();
	$GLOBALS['test_http_handler']  = null;
	$GLOBALS['test_fallback_sent'] = array();
	$GLOBALS['test_php_warnings']  = array();
	$GLOBALS['test_json_response'] = null;
	$GLOBALS['test_bloginfo']      = array(
		'name'        => 'Example Site',
		'admin_email' => 'admin@example.org',
		'charset'     => 'UTF-8',
	);
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors     = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->errors[ $code ][] = $message;
				if ( '' !== $data ) {
					$this->error_data[ $code ] = $data;
				}
			}
		}

		public function get_error_code() {
			$codes = array_keys( $this->errors );
			return empty( $codes ) ? '' : $codes[0];
		}

		public function get_error_message( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return isset( $this->errors[ $code ][0] ) ? $this->errors[ $code ][0] : '';
		}

		public function get_error_data( $code = '' ) {
			if ( '' === $code ) {
				$code = $this->get_error_code();
			}
			return isset( $this->error_data[ $code ] ) ? $this->error_data[ $code ] : '';
		}
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function add_filter( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['test_filters'][ $hook_name ][ $priority ][] = array(
		'callback'      => $callback,
		'accepted_args' => $accepted_args,
	);
	return true;
}

function add_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $hook_name, $callback, $priority, $accepted_args );
}

function remove_filter( $hook_name, $callback, $priority = 10 ) {
	if ( empty( $GLOBALS['test_filters'][ $hook_name ][ $priority ] ) ) {
		return false;
	}
	$removed = false;
	foreach ( $GLOBALS['test_filters'][ $hook_name ][ $priority ] as $idx => $entry ) {
		if ( $entry['callback'] === $callback ) {
			unset( $GLOBALS['test_filters'][ $hook_name ][ $priority ][ $idx ] );
			$removed = true;
		}
	}
	if ( empty( $GLOBALS['test_filters'][ $hook_name ][ $priority ] ) ) {
		unset( $GLOBALS['test_filters'][ $hook_name ][ $priority ] );
	}
	return $removed;
}

function remove_action( $hook_name, $callback, $priority = 10 ) {
	return remove_filter( $hook_name, $callback, $priority );
}

function has_filter( $hook_name, $callback = false ) {
	if ( empty( $GLOBALS['test_filters'][ $hook_name ] ) ) {
		return false;
	}
	if ( false === $callback ) {
		return true;
	}
	foreach ( $GLOBALS['test_filters'][ $hook_name ] as $priority => $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry['callback'] === $callback ) {
				return $priority;
			}
		}
	}
	return false;
}

function apply_filters( $hook_name, $value, ...$args ) {
	if ( empty( $GLOBALS['test_filters'][ $hook_name ] ) ) {
		return $value;
	}
	$priorities = $GLOBALS['test_filters'][ $hook_name ];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_merge( array( $value ), $args );
			$call_args = array_slice( $call_args, 0, $entry['accepted_args'] );
			$value     = call_user_func_array( $entry['callback'], $call_args );
		}
	}
	return $value;
}

function do_action( $hook_name, ...$args ) {
	if ( empty( $GLOBALS['test_filters'][ $hook_name ] ) ) {
		return;
	}
	$priorities = $GLOBALS['test_filters'][ $hook_name ];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as $entry ) {
			$call_args = array_slice( $args, 0, $entry['accepted_args'] );
			call_user_func_array( $entry['callback'], $call_args );
		}
	}
}

function get_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['test_options'] ) ? $GLOBALS['test_options'][ $option ] : $default;
}

function update_option( $option, $value, $autoload = null ) {
	$GLOBALS['test_options'][ $option ] = $value;
	return true;
}

function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( ! array_key_exists( $option, $GLOBALS['test_options'] ) ) {
		$GLOBALS['test_options'][ $option ] = $value;
		return true;
	}
	return false;
}

function delete_option( $option ) {
	unset( $GLOBALS['test_options'][ $option ] );
	return true;
}

function current_time( $type, $gmt = 0 ) {
	return time();
}

function get_bloginfo( $show = '' ) {
	return isset( $GLOBALS['test_bloginfo'][ $show ] ) ? $GLOBALS['test_bloginfo'][ $show ] : '';
}

function network_home_url( $path = '' ) {
	return 'https://example.org/' . ltrim( $path, '/' );
}

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url_raw( $url ) {
	return filter_var( trim( (string) $url ), FILTER_SANITIZE_URL );
}

function wp_strip_all_tags( $text, $remove_breaks = false ) {
	if ( null === $text ) {
		return '';
	}
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	$text = strip_tags( $text );
	if ( $remove_breaks ) {
		$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
	}
	return trim( $text );
}

function sanitize_text_field( $str ) {
	$filtered = wp_strip_all_tags( (string) $str, true );
	return trim( $filtered );
}

function sanitize_email( $email ) {
	$email = trim( (string) $email );
	if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) {
		return '';
	}
	list( $local, $domain ) = explode( '@', $email, 2 );
	$local  = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
	$domain = preg_replace( '/[^a-zA-Z0-9\.-]/', '', $domain );
	if ( '' === $local || '' === $domain || false === strpos( $domain, '.' ) ) {
		return '';
	}
	return $local . '@' . $domain;
}

function is_email( $email ) {
	return '' !== sanitize_email( $email ) && sanitize_email( $email ) === trim( (string) $email );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
	return json_encode( $data, $flags, $depth );
}

function wp_generate_password( $length = 12, $special_chars = true ) {
	return substr( str_repeat( 'abcdefghij0123456789', 2 ), 0, $length );
}

function wp_check_filetype( $filename ) {
	$map = array(
		'pdf'  => 'application/pdf',
		'txt'  => 'text/plain',
		'csv'  => 'text/csv',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'gif'  => 'image/gif',
		'svg'  => 'image/svg+xml',
		'html' => 'text/html',
		'json' => 'application/json',
		'zip'  => 'application/zip',
	);
	$ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
	if ( isset( $map[ $ext ] ) ) {
		return array( 'ext' => $ext, 'type' => $map[ $ext ] );
	}
	return array( 'ext' => false, 'type' => false );
}

function wp_remote_get( $url, $args = array() ) {
	if ( is_callable( $GLOBALS['test_http_handler'] ) ) {
		return call_user_func( $GLOBALS['test_http_handler'], 'GET', $url, $args );
	}
	return new WP_Error( 'no_handler', 'No test HTTP handler configured' );
}

function wp_remote_post( $url, $args = array() ) {
	if ( is_callable( $GLOBALS['test_http_handler'] ) ) {
		return call_user_func( $GLOBALS['test_http_handler'], 'POST', $url, $args );
	}
	return new WP_Error( 'no_handler', 'No test HTTP handler configured' );
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}

function wp_remote_retrieve_header( $response, $header ) {
	$header = strtolower( $header );
	if ( empty( $response['headers'] ) ) {
		return '';
	}
	foreach ( $response['headers'] as $k => $v ) {
		if ( strtolower( $k ) === $header ) {
			return $v;
		}
	}
	return '';
}

function check_ajax_referer( $action = -1, $query_arg = false ) {
	return 1;
}

function current_user_can( $capability ) {
	return true;
}

function wp_send_json_success( $data = null ) {
	$GLOBALS['test_json_response'] = array( 'success' => true, 'data' => $data );
}

function wp_send_json_error( $data = null ) {
	$GLOBALS['test_json_response'] = array( 'success' => false, 'data' => $data );
}

function wp_mail( $to, $subject, $message, $headers = '', $attachments = array(), $embeds = array() ) {
	$atts = apply_filters( 'wp_mail', compact( 'to', 'subject', 'message', 'headers', 'attachments', 'embeds' ) );

	$pre_wp_mail = apply_filters( 'pre_wp_mail', null, $atts );
	if ( null !== $pre_wp_mail ) {
		return $pre_wp_mail;
	}

	$GLOBALS['test_fallback_sent'][] = $atts;
	return true;
}

/**
 * Fake JMAP server for tests.
 */
class Test_JMAP_Server {
	public $account_id      = 'acc-1';
	public $identities      = array(
		array( 'id' => 'id-1', 'name' => 'Site', 'email' => 'noreply@example.org' ),
	);
	public $mailboxes       = array(
		'sent'   => 'mb-sent',
		'drafts' => 'mb-drafts',
		'inbox'  => 'mb-inbox',
	);
	public $uploads         = array();
	public $method_calls    = array();
	public $emails          = array();
	public $submissions     = array();
	public $fail_submission = null;
	public $fail_email_set  = null;
	public $fail_upload     = null;
	public $custom_handler  = null;
	private $blob_seq       = 0;
	private $email_seq      = 0;
	private $sub_seq        = 0;

	public function install() {
		$server = $this;
		$GLOBALS['test_http_handler'] = function ( $method, $url, $args ) use ( $server ) {
			return $server->handle( $method, $url, $args );
		};
	}

	public function handle( $method, $url, $args ) {
		if ( is_callable( $this->custom_handler ) ) {
			$override = call_user_func( $this->custom_handler, $method, $url, $args, $this );
			if ( null !== $override ) {
				return $override;
			}
		}

		if ( 'GET' === $method && false !== strpos( $url, '/.well-known/jmap' ) ) {
			return $this->json_response( 200, array(
				'apiUrl'          => 'https://mail.example.org/jmap',
				'uploadUrl'       => 'https://mail.example.org/jmap/upload/{accountId}/',
				'primaryAccounts' => array(
					'urn:ietf:params:jmap:mail'       => $this->account_id,
					'urn:ietf:params:jmap:submission' => $this->account_id,
				),
				'capabilities'    => array(
					'urn:ietf:params:jmap:core'       => new stdClass(),
					'urn:ietf:params:jmap:mail'       => new stdClass(),
					'urn:ietf:params:jmap:submission' => new stdClass(),
				),
			) );
		}

		if ( 'POST' === $method && false !== strpos( $url, '/jmap/upload/' ) ) {
			if ( null !== $this->fail_upload ) {
				return $this->fail_upload;
			}
			$this->blob_seq++;
			$blob_id = 'blob-' . $this->blob_seq;
			$content_type = isset( $args['headers']['Content-Type'] ) ? $args['headers']['Content-Type'] : '';
			$this->uploads[ $blob_id ] = array(
				'data' => $args['body'],
				'type' => $content_type,
				'url'  => $url,
			);
			return $this->json_response( 201, array(
				'accountId' => $this->account_id,
				'blobId'    => $blob_id,
				'type'      => $content_type,
				'size'      => strlen( (string) $args['body'] ),
			) );
		}

		if ( 'POST' === $method && 'https://mail.example.org/jmap' === $url ) {
			if ( ! is_string( $args['body'] ) || '' === $args['body'] ) {
				return $this->json_response( 400, array( 'detail' => 'Invalid JSON body' ) );
			}
			$payload = json_decode( $args['body'], true );
			if ( ! is_array( $payload ) || ! isset( $payload['methodCalls'] ) ) {
				return $this->json_response( 400, array( 'detail' => 'Malformed JMAP payload' ) );
			}
			$responses = array();
			foreach ( $payload['methodCalls'] as $call ) {
				list( $name, $call_args, $call_id ) = $call;
				$this->method_calls[] = $call;
				$responses = array_merge( $responses, $this->dispatch_method( $name, $call_args, $call_id ) );
			}
			return $this->json_response( 200, array( 'methodResponses' => $responses ) );
		}

		return new WP_Error( 'http_request_failed', 'Unexpected URL: ' . $url );
	}

	private function dispatch_method( $name, $args, $call_id ) {
		if ( 'Core/echo' === $name ) {
			return array( array( 'Core/echo', $args, $call_id ) );
		}

		if ( 'Identity/get' === $name ) {
			return array( array( 'Identity/get', array( 'list' => $this->identities ), $call_id ) );
		}

		if ( 'Mailbox/query' === $name ) {
			$role = isset( $args['filter']['role'] ) ? $args['filter']['role'] : '';
			$ids  = isset( $this->mailboxes[ $role ] ) ? array( $this->mailboxes[ $role ] ) : array();
			return array( array( 'Mailbox/query', array( 'ids' => $ids ), $call_id ) );
		}

		if ( 'Email/set' === $name ) {
			if ( null !== $this->fail_email_set ) {
				return call_user_func( $this->fail_email_set, $args, $call_id );
			}
			$created = array();
			foreach ( ( $args['create'] ?? array() ) as $cid => $obj ) {
				$this->email_seq++;
				$id = 'email-' . $this->email_seq;
				$this->emails[ $id ] = $obj;
				$created[ $cid ] = array( 'id' => $id );
			}
			$destroyed = array();
			foreach ( ( $args['destroy'] ?? array() ) as $did ) {
				if ( isset( $this->emails[ $did ] ) ) {
					unset( $this->emails[ $did ] );
					$destroyed[] = $did;
				}
			}
			$resp = array( 'created' => $created );
			if ( ! empty( $destroyed ) ) {
				$resp['destroyed'] = $destroyed;
			}
			return array( array( 'Email/set', $resp, $call_id ) );
		}

		if ( 'EmailSubmission/set' === $name ) {
			if ( null !== $this->fail_submission ) {
				return call_user_func( $this->fail_submission, $args, $call_id );
			}
			$created          = array();
			$updated_emails   = array();
			$destroyed_emails = array();
			foreach ( ( $args['create'] ?? array() ) as $cid => $obj ) {
				$this->sub_seq++;
				$id = 'sub-' . $this->sub_seq;
				$this->submissions[ $id ] = $obj;
				$created[ $cid ] = array( 'id' => $id );

				$patch_key = '#' . $cid;
				if ( isset( $args['onSuccessUpdateEmail'][ $patch_key ] ) && isset( $this->emails[ $obj['emailId'] ] ) ) {
					$this->apply_patch( $this->emails[ $obj['emailId'] ], $args['onSuccessUpdateEmail'][ $patch_key ] );
					$updated_emails[ $obj['emailId'] ] = null;
				}
				if ( ! empty( $args['onSuccessDestroyEmail'] ) && in_array( $patch_key, $args['onSuccessDestroyEmail'], true ) ) {
					unset( $this->emails[ $obj['emailId'] ] );
					$destroyed_emails[] = $obj['emailId'];
				}
			}
			$res = array( array( 'EmailSubmission/set', array( 'created' => $created ), $call_id ) );
			if ( ! empty( $updated_emails ) || ! empty( $destroyed_emails ) ) {
				$es = array();
				if ( ! empty( $updated_emails ) ) {
					$es['updated'] = $updated_emails;
				}
				if ( ! empty( $destroyed_emails ) ) {
					$es['destroyed'] = $destroyed_emails;
				}
				$res[] = array( 'Email/set', $es, $call_id );
			}
			return $res;
		}

		return array( array( 'error', array( 'type' => 'unknownMethod', 'description' => $name ), $call_id ) );
	}

	private function apply_patch( &$email, $patch ) {
		foreach ( $patch as $path => $value ) {
			$parts = explode( '/', $path );
			if ( count( $parts ) === 2 ) {
				$prop = $parts[0];
				$key  = str_replace( array( '~1', '~0' ), array( '/', '~' ), $parts[1] );
				if ( ! isset( $email[ $prop ] ) || ! is_array( $email[ $prop ] ) ) {
					$email[ $prop ] = array();
				}
				if ( null === $value ) {
					unset( $email[ $prop ][ $key ] );
				} else {
					$email[ $prop ][ $key ] = $value;
				}
			} else {
				$email[ $path ] = $value;
			}
		}
	}

	public function json_response( $code, $data ) {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => json_encode( $data ),
		);
	}
}

require_once ABSPATH . 'includes/class-connection.php';
require_once ABSPATH . 'includes/class-jmap-client.php';
require_once ABSPATH . 'includes/class-mail-log.php';
require_once ABSPATH . 'includes/class-jmap-mailer.php';
require_once ABSPATH . 'includes/class-admin-settings.php';
