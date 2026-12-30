<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Tests\Media;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ProfessionalWiki\NeoWiki\Media\LocalMediaStorageRoot;

class LocalMediaStorageRootTest extends TestCase {

	private string $basePath;
	private string $webRoot;
	private string $storageRoot;

	protected function setUp(): void {
		parent::setUp();
		$this->basePath = sys_get_temp_dir() . '/neowiki-media-root-' . bin2hex( random_bytes( 8 ) );
		$this->webRoot = $this->basePath . '/web';
		$this->storageRoot = $this->basePath . '/media';
		mkdir( $this->webRoot, 0700, true );
		mkdir( $this->storageRoot, 0700 );
	}

	protected function tearDown(): void {
		rmdir( $this->webRoot );
		rmdir( $this->storageRoot );
		rmdir( $this->basePath );
		parent::tearDown();
	}

	public function testAcceptsWritableDirectoryOutsideWebRoot(): void {
		$this->assertSame(
			$this->storageRoot,
			LocalMediaStorageRoot::resolve( $this->storageRoot, $this->webRoot )
		);
	}

	public function testRejectsDirectoryInsideWebRoot(): void {
		$insideWebRoot = $this->webRoot . '/private-media';
		mkdir( $insideWebRoot );

		try {
			$this->expectException( InvalidArgumentException::class );
			LocalMediaStorageRoot::resolve( $insideWebRoot, $this->webRoot );
		} finally {
			rmdir( $insideWebRoot );
		}
	}

	public function testRejectsRelativePath(): void {
		$this->expectException( InvalidArgumentException::class );
		LocalMediaStorageRoot::resolve( 'media', $this->webRoot );
	}

	public function testRejectsWebRootThatIsNotADirectory(): void {
		$file = $this->basePath . '/not-a-directory';
		file_put_contents( $file, '' );

		try {
			$this->expectException( InvalidArgumentException::class );
			LocalMediaStorageRoot::resolve( $this->storageRoot, $file );
		} finally {
			unlink( $file );
		}
	}

	public function testRejectsSymlinkIntoWebRoot(): void {
		$link = $this->basePath . '/linked-media';
		symlink( $this->webRoot, $link );

		try {
			$this->expectException( InvalidArgumentException::class );
			LocalMediaStorageRoot::resolve( $link, $this->webRoot );
		} finally {
			unlink( $link );
		}
	}

}
