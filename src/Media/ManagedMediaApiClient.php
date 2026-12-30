<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use CookieJar;
use InvalidArgumentException;
use MediaWiki\Http\HttpRequestFactory;
use RuntimeException;
use SensitiveParameter;

final class ManagedMediaApiClient {

	private CookieJar $cookieJar;

	private bool $authenticated = false;

	public function __construct(
		private readonly string $endpoint,
		private readonly HttpRequestFactory $httpRequestFactory,
	) {
		$parts = parse_url( $endpoint );
		$scheme = is_array( $parts ) ? strtolower( $parts['scheme'] ?? '' ) : '';
		$host = is_array( $parts ) ? strtolower( $parts['host'] ?? '' ) : '';
		$loopbackHttp = $scheme === 'http' && in_array( $host, [ '127.0.0.1', 'localhost' ], true );

		if (
			!is_array( $parts ) ||
			!isset( $parts['host'] ) ||
			( $scheme !== 'https' && !$loopbackHttp ) ||
			isset( $parts['user'] ) ||
			isset( $parts['pass'] ) ||
			isset( $parts['query'] ) ||
			isset( $parts['fragment'] )
		) {
			throw new InvalidArgumentException( 'Metadata API URL must use HTTPS or loopback HTTP.' );
		}

		$this->cookieJar = new CookieJar();
	}

	public function login( string $username, #[SensitiveParameter] string $password ): void {
		if ( $username === '' || $password === '' ) {
			throw new InvalidArgumentException( 'Metadata service credentials are required.' );
		}
		if ( $this->authenticated ) {
			throw new RuntimeException( 'Metadata service client is already authenticated.' );
		}

		$tokenResponse = $this->send( [
			'action' => 'query',
			'meta' => 'tokens',
			'type' => 'login',
		] );
		$result = $this->send( [
			'action' => 'login',
			'lgname' => $username,
			'lgpassword' => $password,
			'lgtoken' => $this->loginTokenFrom( $tokenResponse ),
		] );
		$this->assertLoginSucceeded( $result );

		$this->authenticated = true;
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function loginTokenFrom( array $response ): string {
		$query = $response['query'] ?? null;
		$tokens = is_array( $query ) ? ( $query['tokens'] ?? null ) : null;
		$token = is_array( $tokens ) ? ( $tokens['logintoken'] ?? null ) : null;
		if ( !is_string( $token ) ) {
			throw new RuntimeException( 'Metadata service login token is unavailable.' );
		}

		return $token;
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function assertLoginSucceeded( array $response ): void {
		$login = $response['login'] ?? null;
		if ( !is_array( $login ) || ( $login['result'] ?? null ) !== 'Success' ) {
			throw new RuntimeException( 'Metadata service login failed.' );
		}
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	public function request( array $params ): array {
		if ( ( $params['action'] ?? null ) !== 'query' ) {
			throw new InvalidArgumentException( 'Metadata service client only permits read-only queries.' );
		}
		if ( !$this->authenticated ) {
			throw new RuntimeException( 'Metadata service client is not authenticated.' );
		}

		return $this->send( $params );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function send( #[SensitiveParameter] array $params ): array {
		$params['format'] = 'json';
		$action = $params['action'] ?? null;
		if ( !in_array( $action, [ 'query', 'login' ], true ) ) {
			throw new InvalidArgumentException( 'Metadata service client only permits login and read queries.' );
		}

		$isQuery = $action === 'query';
		$url = $this->endpoint . ( $isQuery ? '?' . http_build_query( $params ) : '' );
		$options = [
			'method' => $isQuery ? 'GET' : 'POST',
			'timeout' => 15,
			'connectTimeout' => 5,
		];
		if ( !$isQuery ) {
			$options['postData'] = $params;
		}

		$request = $this->httpRequestFactory->create( $url, $options, __METHOD__ );
		$request->setCookieJar( $this->cookieJar );
		$request->execute();

		$status = $request->getStatus();
		if ( $status < 200 || $status >= 300 ) {
			throw new RuntimeException( 'Metadata API request failed.' );
		}

		$response = json_decode( $request->getContent(), true, 512, JSON_THROW_ON_ERROR );
		if ( !is_array( $response ) || isset( $response['error'] ) ) {
			throw new RuntimeException( 'Metadata API returned an error.' );
		}

		return $response;
	}

}
