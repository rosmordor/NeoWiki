<?php

class PrototypeMetadataApiClient {
	private string $cookieJar;

	public function __construct( private readonly string $endpoint ) {
		$parts = parse_url( $endpoint );
		$allowedHttpHost = is_array( $parts ) &&
			( $parts['scheme'] ?? null ) === 'http' &&
			in_array( $parts['host'] ?? null, [ '127.0.0.1', 'localhost' ], true );
		if (
			!is_array( $parts ) ||
			!in_array( $parts['scheme'] ?? null, [ 'https', 'http' ], true ) ||
			( ( $parts['scheme'] ?? null ) !== 'https' && !$allowedHttpHost ) ||
			isset( $parts['user'] ) ||
			isset( $parts['pass'] ) ||
			isset( $parts['query'] ) ||
			isset( $parts['fragment'] )
		) {
			throw new InvalidArgumentException( 'Metadata API URL must use HTTPS or loopback HTTP.' );
		}
		$cookieJar = tempnam( sys_get_temp_dir(), 'nwmf-cookie-' );
		if ( $cookieJar === false || !chmod( $cookieJar, 0600 ) ) {
			throw new RuntimeException( 'Could not create a private metadata session cookie jar.' );
		}
		$this->cookieJar = $cookieJar;
	}

	public function __destruct() {
		if ( isset( $this->cookieJar ) && is_file( $this->cookieJar ) ) {
			unlink( $this->cookieJar );
		}
	}

	public function login( string $username, string $password ): void {
		if ( $username === '' || $password === '' ) {
			throw new InvalidArgumentException( 'Metadata service credentials are required.' );
		}
		$tokenResponse = $this->request( [
			'action' => 'query',
			'meta' => 'tokens',
			'type' => 'login',
		] );
		$token = $tokenResponse['query']['tokens']['logintoken'] ?? null;
		if ( !is_string( $token ) ) {
			throw new RuntimeException( 'Metadata service login token is unavailable.' );
		}
		$result = $this->request( [
			'action' => 'login',
			'lgname' => $username,
			'lgpassword' => $password,
			'lgtoken' => $token,
		] );
		if ( ( $result['login']['result'] ?? null ) !== 'Success' ) {
			throw new RuntimeException( 'Metadata service login failed.' );
		}
	}

	public function request( array $params ): array {
		$params['format'] = 'json';
		$curl = curl_init( $this->endpoint . ( $params['action'] === 'query' ? '?' . http_build_query( $params ) : '' ) );
		if ( $curl === false ) {
			throw new RuntimeException( 'Could not initialize metadata API request.' );
		}
		$options = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 15,
			CURLOPT_COOKIEFILE => $this->cookieJar,
			CURLOPT_COOKIEJAR => $this->cookieJar,
		];
		if ( $params['action'] !== 'query' ) {
			$options[CURLOPT_POST] = true;
			$options[CURLOPT_POSTFIELDS] = http_build_query( $params );
		}
		try {
			if ( !curl_setopt_array( $curl, $options ) ) {
				throw new RuntimeException( 'Could not configure metadata API request.' );
			}
			$body = curl_exec( $curl );
			if ( $body === false || curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ) !== 200 ) {
				throw new RuntimeException( 'Metadata API request failed.' );
			}
			$response = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
			if ( !is_array( $response ) || isset( $response['error'] ) ) {
				throw new RuntimeException( 'Metadata API returned an error.' );
			}
			return $response;
		} finally {
			curl_close( $curl );
		}
	}
}
