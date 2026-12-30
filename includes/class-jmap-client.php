<?php
/**
 * JMAP Client - Handles session discovery and API requests.
 *
 * @package Bulwark_JMAP_Mail
 * @license AGPL-3.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Bulwark_JMAP_Client {

	private $server_url;
	private $username;
	private $password;
	private $auth_header;
	private $api_url;
	private $account_id;
	private $upload_url;
	private $session;
	private $session_url;
	private $upload_fallback;

	public function __construct( $server_url, $username, $password ) {
		$this->server_url = self::secure_server_url( rtrim( $server_url, '/' ) );
		$this->username   = $username;
		$this->password   = $password;
		$this->auth_header = 'Basic ' . base64_encode( $username . ':' . $password );
	}

	/**
	 * The address the plugin connects to. A user name in it is dropped, and
	 * plain http stays only for this machine and the local network; anything
	 * else is reached over https.
	 *
	 * @param string $url Configured server URL.
	 * @return string
	 */
	public static function secure_server_url( $url ) {
		$url   = preg_replace( '#^(https?://)[^/?\#]*@#i', '$1', $url );
		$parts = self::split_url( $url );
		if ( ! $parts || 'http' !== $parts['scheme'] || self::is_local_host( $parts['host'] ) ) {
			return $url;
		}

		return preg_replace( '#^http:#i', 'https:', $url );
	}

	/**
	 * Whether the plugin can connect to an address at all.
	 *
	 * @param string $url Server URL.
	 * @return bool
	 */
	public static function is_server_url( $url ) {
		return null !== self::split_url( $url );
	}

	private static function is_local_host( $host ) {
		$ip = trim( $host, '[]' );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		// Single names such as a Docker service, and names reserved for local use.
		return (bool) preg_match( '/^[a-z][a-z0-9_-]*$|\.(localhost|local|internal|home\.arpa)$/', $host );
	}

	/**
	 * Split an http(s) URL. Null for anything else, including one that carries
	 * its own user name or a host with unusual characters.
	 *
	 * @param string $url URL.
	 * @return array|null
	 */
	private static function split_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = self::ascii_host( $parts['host'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( '/^([a-z0-9._-]+|\[[0-9a-f:.]+\])$/', $host ) ) {
			return null;
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 ),
			'path'   => ( isset( $parts['path'] ) ? $parts['path'] : '' )
				. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ),
		);
	}

	/**
	 * A host name in lower case, one with special characters in punycode.
	 *
	 * @param string $host Host name.
	 * @return string Empty if it can't be converted.
	 */
	private static function ascii_host( $host ) {
		if ( ! preg_match( '/[^\x00-\x7f]/', $host ) ) {
			return strtolower( $host );
		}

		$host = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : $host;
		if ( function_exists( 'idn_to_ascii' ) ) {
			return (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		}

		// WordPress ships an encoder for servers without the intl extension.
		foreach ( array( 'WpOrg\\Requests\\IdnaEncoder', 'Requests_IDNAEncoder' ) as $encoder ) {
			if ( class_exists( $encoder ) ) {
				try {
					return strtolower( $encoder::encode( $host ) );
				} catch ( Exception $e ) {
					return '';
				}
			}
		}

		return '';
	}

	private static function join_url( $parts ) {
		$default = 'https' === $parts['scheme'] ? 443 : 80;

		return $parts['scheme'] . '://' . $parts['host']
			. ( $default === $parts['port'] ? '' : ':' . $parts['port'] )
			. $parts['path'];
	}

	private static function shown_address( $url ) {
		$parts = wp_parse_url( $url );

		return esc_url_raw(
			( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' ) . ( isset( $parts['host'] ) ? $parts['host'] : '?' )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
		);
	}

	private function refused_address( $url ) {
		return new WP_Error(
			'jmap_foreign_address',
			sprintf(
				/* translators: %s: address the server pointed to */
				__( 'The server points to %s, which is not reached over https, so your password was not sent there. Set up the mail server to name an https address.', 'bulwark-jmap-mail' ),
				self::shown_address( $url )
			)
		);
	}

	private function unconfirmed_host( $host ) {
		Bulwark_JMAP_Connection::set( $this->server_url, 'pending', $host );

		return new WP_Error(
			'jmap_unconfirmed_host',
			sprintf(
				/* translators: %s: host name */
				__( 'Your mail server only answers on %s, which is not the address you entered. To send your password there, confirm it on the JMAP Mail settings page.', 'bulwark-jmap-mail' ),
				$host
			)
		);
	}

	/**
	 * Discover the JMAP session from .well-known/jmap.
	 *
	 * @return true|WP_Error
	 */
	public function discover_session() {
		if ( ! self::is_server_url( $this->server_url ) ) {
			return new WP_Error(
				'jmap_server_url',
				__( 'The JMAP Server URL is not a valid web address.', 'bulwark-jmap-mail' )
			);
		}

		$session_url = $this->server_url . '/.well-known/jmap';
		$response    = $this->request_session_document( $session_url );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			return new WP_Error(
				'jmap_session_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'JMAP session discovery failed with HTTP %d', 'bulwark-jmap-mail' ),
					$code
				)
			);
		}

		$body = wp_remote_retrieve_body( $response );
		$this->session = json_decode( $body, true );

		if ( ! is_array( $this->session ) ) {
			return new WP_Error(
				'jmap_session_invalid_json',
				__( 'JMAP session response was not valid JSON', 'bulwark-jmap-mail' )
			);
		}

		if ( empty( $this->session['apiUrl'] ) ) {
			return new WP_Error(
				'jmap_session_invalid',
				__( 'JMAP session response missing apiUrl', 'bulwark-jmap-mail' )
			);
		}

		$resolved = $this->session_endpoints();
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$this->api_url    = $this->session['apiUrl'];
		$this->upload_url = isset( $this->session['uploadUrl'] ) ? $this->session['uploadUrl'] : null;

		// Resolve the primary mail account.
		if ( isset( $this->session['primaryAccounts']['urn:ietf:params:jmap:mail'] ) && '' !== (string) $this->session['primaryAccounts']['urn:ietf:params:jmap:mail'] ) {
			$this->account_id = (string) $this->session['primaryAccounts']['urn:ietf:params:jmap:mail'];
		} else {
			return new WP_Error(
				'jmap_no_mail_account',
				__( 'No primary mail account found in JMAP session', 'bulwark-jmap-mail' )
			);
		}

		// Hosts are taken over only until the first session that works.
		Bulwark_JMAP_Connection::set( $this->server_url, 'adopt', false );
		Bulwark_JMAP_Connection::set( $this->server_url, 'pending', '' );

		return true;
	}

	/**
	 * Request the JMAP session document, following redirects explicitly.
	 *
	 * Some servers redirect /.well-known/jmap to the actual session endpoint.
	 * Handle that here so auth headers are preserved consistently.
	 *
	 * @param string $session_url Discovery or session URL.
	 * @param int    $redirects   Remaining redirects to follow.
	 * @return array|WP_Error
	 */
	private function request_session_document( $session_url, $redirects = 3 ) {
		$response = wp_remote_get( $session_url, array(
			'headers'     => array(
				'Authorization' => $this->auth_header,
				'Accept'        => 'application/json',
			),
			'httpversion' => '1.1',
			'timeout'     => 30,
			'redirection' => 0,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			if ( $redirects < 1 ) {
				return new WP_Error(
					'jmap_session_redirect_limit',
					__( 'JMAP session discovery exceeded the redirect limit', 'bulwark-jmap-mail' )
				);
			}

			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( empty( $location ) ) {
				return new WP_Error(
					'jmap_session_redirect_missing',
					__( 'JMAP session discovery redirect did not include a Location header', 'bulwark-jmap-mail' )
				);
			}

			$target = $this->redirect_target( $session_url, $location );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			return $this->request_session_document( $target, $redirects - 1 );
		}

		$this->session_url = $session_url;

		return $response;
	}

	/**
	 * Resolve a redirect location against the request URL.
	 *
	 * @param string $request_url Original request URL.
	 * @param string $location    Redirect location header value.
	 * @return string
	 */
	private function resolve_redirect_url( $request_url, $location ) {
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}

		$request_parts = wp_parse_url( $request_url );
		if ( empty( $request_parts['scheme'] ) || empty( $request_parts['host'] ) ) {
			return $location;
		}

		$origin = $request_parts['scheme'] . '://' . $request_parts['host'];
		if ( ! empty( $request_parts['port'] ) ) {
			$origin .= ':' . $request_parts['port'];
		}

		if ( 0 === strpos( $location, '//' ) ) {
			return $request_parts['scheme'] . ':' . $location;
		}

		if ( 0 === strpos( $location, '/' ) ) {
			return $origin . $location;
		}

		$path = isset( $request_parts['path'] ) ? $request_parts['path'] : '/';
		$dir  = preg_replace( '#/[^/]*$#', '/', $path );

		return $origin . $dir . ltrim( $location, '/' );
	}

	/**
	 * A redirect never leads to plain http, other than on the local address the
	 * administrator entered with it. Another host needs a confirmation.
	 *
	 * @param string $request_url URL that was redirected.
	 * @param string $location    Location header.
	 * @return string|WP_Error
	 */
	private function redirect_target( $request_url, $location ) {
		$url    = $this->resolve_redirect_url( $request_url, $location );
		$from   = self::split_url( $request_url );
		$target = self::split_url( $url );

		if ( ! $from || ! $target ) {
			return $this->refused_address( $url );
		}

		$same_origin = $from['scheme'] === $target['scheme'] && $from['host'] === $target['host'] && $from['port'] === $target['port'];
		if ( 'https' !== $target['scheme'] && ! $same_origin ) {
			return $this->refused_address( $url );
		}

		if ( $from['host'] !== $target['host'] && ! $this->may_use( $target['host'] ) ) {
			return $this->unconfirmed_host( $target['host'] );
		}

		return self::join_url( $target );
	}

	private function may_use( $host ) {
		$configured = self::split_url( $this->server_url );

		return $host === $configured['host'] || Bulwark_JMAP_Connection::may_use( $this->server_url, $host );
	}

	/**
	 * Settle where API calls and uploads go. The configured address is used
	 * wherever it answers, which covers Docker names and reverse proxies where
	 * the server names itself differently.
	 *
	 * @return true|WP_Error
	 */
	private function session_endpoints() {
		$api = $this->read_endpoint( $this->session['apiUrl'] );
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$named = null;
		if ( $api['foreign'] && ! $this->answers( $api['typed'] ) ) {
			if ( 'https' !== $api['scheme'] ) {
				return $this->refused_address( $api['named'] );
			}
			if ( ! $this->may_use( $api['host'] ) ) {
				return $this->unconfirmed_host( $api['host'] );
			}
			$named = $api['host'];
		}
		$this->session['apiUrl'] = $named ? $api['named'] : $api['typed'];

		if ( ! isset( $this->session['uploadUrl'] ) ) {
			return true;
		}

		$upload = $this->read_endpoint( $this->session['uploadUrl'] );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}

		// An upload host of its own, or the host the API is reached on.
		$use_named = $upload['foreign']
			&& 'https' === $upload['scheme']
			&& ( $named || $upload['host'] !== $api['host'] )
			&& $this->may_use( $upload['host'] );

		$this->session['uploadUrl'] = $use_named ? $upload['named'] : $upload['typed'];
		$this->upload_fallback      = $upload['foreign'] && ! $use_named && 'https' === $upload['scheme'] ? $upload['host'] : null;

		return true;
	}

	/**
	 * An address from the session document: as the server named it, and the
	 * same path on the configured address.
	 *
	 * @param string $url API or upload URL.
	 * @return array|WP_Error
	 */
	private function read_endpoint( $url ) {
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			$session         = self::split_url( $this->session_url );
			$session['path'] = $url;
			$url             = self::join_url( $session );
		}

		$target = self::split_url( $url );
		$typed  = self::split_url( $this->server_url );
		if ( ! $target ) {
			return $this->refused_address( $url );
		}
		$typed['path'] = $target['path'];

		return array(
			'scheme'  => $target['scheme'],
			'host'    => $target['host'],
			'foreign' => $target['host'] !== $typed['host'],
			'named'   => self::join_url( $target ),
			'typed'   => self::join_url( $typed ),
		);
	}

	/**
	 * Whether a JMAP API answers at an address.
	 *
	 * @param string $url API URL.
	 * @return bool
	 */
	private function answers( $url ) {
		$response = wp_remote_post( $url, array(
			'headers'     => array(
				'Authorization' => $this->auth_header,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'body'        => '{"using":["urn:ietf:params:jmap:core"],"methodCalls":[["Core/echo",{},"0"]]}',
			'data_format' => 'body',
			'httpversion' => '1.1',
			'timeout'     => 10,
			'redirection' => 0,
		) );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return isset( $body['methodResponses'][0][0] ) && 'Core/echo' === $body['methodResponses'][0][0];
	}

	/**
	 * Make a JMAP API request.
	 *
	 * @param array  $method_calls Array of method call tuples.
	 * @param array  $using        Capability URNs.
	 * @return array|WP_Error The methodResponses array or error.
	 */
	public function request( $method_calls, $using = null ) {
		if ( empty( $this->api_url ) ) {
			$result = $this->discover_session();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( null === $using ) {
			$using = array(
				'urn:ietf:params:jmap:core',
				'urn:ietf:params:jmap:mail',
				'urn:ietf:params:jmap:submission',
			);
		}

		$payload = array(
			'using'       => $using,
			'methodCalls' => $method_calls,
		);

		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return new WP_Error(
				'jmap_encode_error',
				__( 'Failed to encode JMAP request as JSON', 'bulwark-jmap-mail' )
			);
		}

		$response = wp_remote_post( $this->api_url, array(
			'headers'     => array(
				'Authorization' => $this->auth_header,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'body'        => $encoded,
			'data_format' => 'body',
			'httpversion' => '1.1',
			'timeout'     => 30,
			'redirection' => 0,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			$error_message = sprintf(
				/* translators: %d: HTTP status code */
				__( 'JMAP API request failed with HTTP %d', 'bulwark-jmap-mail' ),
				$code
			);

			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && ! empty( $body['detail'] ) ) {
				$error_message .= ': ' . $body['detail'];
			}

			return new WP_Error(
				'jmap_api_error',
				$error_message
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! isset( $body['methodResponses'] ) ) {
			return new WP_Error(
				'jmap_response_invalid',
				__( 'JMAP response missing methodResponses', 'bulwark-jmap-mail' )
			);
		}

		return $body['methodResponses'];
	}

	/**
	 * Upload a blob (attachment) to the JMAP server.
	 *
	 * @param string $data     Binary file data.
	 * @param string $type     MIME type.
	 * @return string|WP_Error The blobId or error.
	 */
	public function upload_blob( $data, $type ) {
		if ( empty( $this->upload_url ) ) {
			$result = $this->discover_session();
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( empty( $this->upload_url ) ) {
			return new WP_Error(
				'jmap_no_upload',
				__( 'JMAP server does not provide an upload URL', 'bulwark-jmap-mail' )
			);
		}

		// Replace template variables in upload URL per RFC 8620.
		$url = str_replace( '{accountId}', urlencode( $this->account_id ), $this->upload_url );

		$response = wp_remote_post( $url, array(
			'headers'     => array(
				'Authorization' => $this->auth_header,
				'Content-Type'  => $type,
			),
			'body'        => $data,
			'data_format' => 'body',
			'httpversion' => '1.1',
			'timeout'     => 60,
			'redirection' => 0,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			// The configured address takes no uploads, only the named host would.
			if ( 404 === $code && $this->upload_fallback ) {
				return $this->unconfirmed_host( $this->upload_fallback );
			}

			return new WP_Error(
				'jmap_upload_error',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'JMAP blob upload failed with HTTP %d', 'bulwark-jmap-mail' ),
					$code
				)
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! isset( $body['blobId'] ) || '' === (string) $body['blobId'] ) {
			return new WP_Error(
				'jmap_upload_invalid',
				__( 'JMAP upload response missing blobId', 'bulwark-jmap-mail' )
			);
		}

		return (string) $body['blobId'];
	}

	/**
	 * The sending identities of the account.
	 *
	 * @return array|WP_Error
	 */
	public function get_identities() {
		$responses = $this->request( array(
			array( 'Identity/get', array( 'accountId' => $this->account_id ), '0' ),
		) );

		if ( is_wp_error( $responses ) ) {
			return $responses;
		}

		$method_error = $this->extract_method_error( $responses );
		if ( null !== $method_error ) {
			return $method_error;
		}

		if ( ! isset( $responses[0][1]['list'][0]['id'] ) || '' === (string) $responses[0][1]['list'][0]['id'] ) {
			return new WP_Error(
				'jmap_no_identities',
				__( 'No sending identities found on the JMAP server', 'bulwark-jmap-mail' )
			);
		}

		return $responses[0][1]['list'];
	}

	/**
	 * The identity that may send as an address. An identity for `*@domain`
	 * covers the whole domain.
	 *
	 * @param array  $identities Identities of the account.
	 * @param string $email      Sender address.
	 * @return array|null
	 */
	public static function find_identity( $identities, $email ) {
		$email    = strtolower( $email );
		$wildcard = '*' . strstr( $email, '@' );
		foreach ( array( $email, $wildcard ) as $wanted ) {
			foreach ( $identities as $identity ) {
				if ( isset( $identity['email'], $identity['id'] ) && strtolower( $identity['email'] ) === $wanted ) {
					return $identity;
				}
			}
		}

		return null;
	}

	public function get_account_id() {
		return $this->account_id;
	}

	/**
	 * Check if the server supports email submission.
	 *
	 * @return bool
	 */
	public function supports_submission() {
		if ( empty( $this->session ) ) {
			$this->discover_session();
		}
		return isset( $this->session['capabilities']['urn:ietf:params:jmap:submission'] );
	}

	/**
	 * Get the first mailbox ID matching a given role (e.g. 'sent', 'drafts').
	 *
	 * @param string $role The JMAP mailbox role.
	 * @return string|WP_Error Mailbox ID or error.
	 */
	public function get_mailbox_id_by_role( $role ) {
		$responses = $this->request( array(
			array(
				'Mailbox/query',
				array(
					'accountId' => $this->account_id,
					'filter'    => array( 'role' => $role ),
				),
				'0',
			),
		) );

		if ( is_wp_error( $responses ) ) {
			return $responses;
		}

		$method_error = $this->extract_method_error( $responses );
		if ( null !== $method_error ) {
			return $method_error;
		}

		if ( isset( $responses[0][1]['ids'][0] ) && '' !== (string) $responses[0][1]['ids'][0] ) {
			return (string) $responses[0][1]['ids'][0];
		}

		return new WP_Error(
			'jmap_no_mailbox',
			sprintf(
				/* translators: %s: mailbox role */
				__( 'No JMAP mailbox found with role: %s', 'bulwark-jmap-mail' ),
				$role
			)
		);
	}

	/**
	 * Extract a WP_Error if any tuple in methodResponses is a JMAP error.
	 *
	 * @param array $responses JMAP methodResponses array.
	 * @return WP_Error|null
	 */
	private function extract_method_error( $responses ) {
		foreach ( $responses as $resp ) {
			if ( isset( $resp[0] ) && 'error' === $resp[0] ) {
				$type        = isset( $resp[1]['type'] ) ? (string) $resp[1]['type'] : 'unknown';
				$description = ! empty( $resp[1]['description'] ) ? (string) $resp[1]['description'] : $type;
				return new WP_Error( 'jmap_method_error', $description );
			}
		}
		return null;
	}

	/**
	 * Get the session data (for diagnostics).
	 *
	 * @return array|null
	 */
	public function get_session() {
		return $this->session;
	}
}
