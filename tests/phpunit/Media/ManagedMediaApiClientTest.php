<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use InvalidArgumentException;
use JsonException;
use MediaWiki\Http\HttpRequestFactory;
use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\ManagedMediaApiClient;
use MWHttpRequest;
use RuntimeException;
use SensitiveParameterValue;

class ManagedMediaApiClientTest extends TestCase {

	public function testRejectsNonTlsRemoteMetadataEndpoints(): void {
		$this->expectException( InvalidArgumentException::class );
		new ManagedMediaApiClient( 'http://metadata.example/api.php', $this->createMock( HttpRequestFactory::class ) );
	}

	public function testRejectsWriteActions(): void {
		$client = new ManagedMediaApiClient(
			'https://metadata.example/api.php',
			$this->createMock( HttpRequestFactory::class )
		);

		$this->expectException( InvalidArgumentException::class );
		$client->request( [ 'action' => 'edit' ] );
	}

	public function testLogsInWithBotPasswordAndReusesSessionForReadQueries(): void {
		$responses = [
			'{"query":{"tokens":{"logintoken":"login-token"}}}',
			'{"login":{"result":"Success"}}',
			'{"query":{"allpages":[]}}',
		];
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->expects( $this->exactly( 3 ) )
			->method( 'create' )
			->willReturnCallback( function ( string $url, array $options ) use ( &$responses ): MWHttpRequest {
				if ( str_contains( $url, 'action=query' ) ) {
					self::assertStringContainsString( 'format=json', $url );
				} else {
					self::assertSame( 'POST', $options['method'] );
					self::assertSame( 'bot@reader', $options['postData']['lgname'] );
					self::assertSame( 'bot-password', $options['postData']['lgpassword'] );
					self::assertSame( 'login-token', $options['postData']['lgtoken'] );
				}

				$request = $this->createMock( MWHttpRequest::class );
				$request->expects( $this->once() )->method( 'setCookieJar' );
				$request->expects( $this->once() )->method( 'execute' );
				$request->method( 'getStatus' )->willReturn( 200 );
				$request->method( 'getContent' )->willReturn( array_shift( $responses ) );
				return $request;
			} );

		$client = new ManagedMediaApiClient( 'https://metadata.example/api.php', $factory );
		$client->login( 'bot@reader', 'bot-password' );

		$this->assertSame(
			[ 'query' => [ 'allpages' => [] ] ],
			$client->request( [ 'action' => 'query', 'list' => 'allpages' ] )
		);
	}

	public function testRejectsFailedMetadataLogin(): void {
		$responses = [
			'{"query":{"tokens":{"logintoken":"login-token"}}}',
			'{"login":{"result":"Failed"}}',
		];
		$factory = $this->requestFactoryForResponses( $responses );
		$client = new ManagedMediaApiClient( 'https://metadata.example/api.php', $factory );

		$this->expectException( RuntimeException::class );
		$client->login( 'bot@reader', 'bad-password' );
	}

	public function testLoginTraceRedactsPasswordAndRequestParameters(): void {
		$factory = $this->requestFactoryForResponses( [
			'{"query":{"tokens":{"logintoken":"login-token"}}}',
			'invalid json',
		] );
		$client = new ManagedMediaApiClient( 'https://metadata.example/api.php', $factory );
		$previous = ini_get( 'zend.exception_ignore_args' );
		ini_set( 'zend.exception_ignore_args', '0' );

		try {
			$client->login( 'bot@reader', 'secret-test-password' );
			$this->fail( 'Expected the invalid login response to fail.' );
		} catch ( JsonException $exception ) {
			$frames = array_column( $exception->getTrace(), null, 'function' );
			$this->assertArrayHasKey( 'login', $frames );
			$this->assertArrayHasKey( 'send', $frames );
			$this->assertInstanceOf( SensitiveParameterValue::class, $frames['login']['args'][1] );
			$this->assertInstanceOf( SensitiveParameterValue::class, $frames['send']['args'][0] );
		} finally {
			ini_set( 'zend.exception_ignore_args', $previous );
		}
	}

	private function requestFactoryForResponses( array $responses ): HttpRequestFactory {
		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback( function () use ( &$responses ): MWHttpRequest {
			$request = $this->createMock( MWHttpRequest::class );
			$request->method( 'getStatus' )->willReturn( 200 );
			$request->method( 'getContent' )->willReturn( array_shift( $responses ) );
			return $request;
		} );
		return $factory;
	}

}
