<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use MediaWiki\Language\RawMessage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;

final class ManagedMediaMoveGuard {

	public static function onMovePageIsValidMove( Title $oldTitle, Title $newTitle, Status $status ): void {
		if (
			$oldTitle->inNamespace( NS_FILE ) &&
			self::usesReservedManagedMediaPrefix( $oldTitle->getDBkey() )
		) {
			$status->fatal( self::renameError() );
			return;
		}

		if (
			$newTitle->inNamespace( NS_FILE ) &&
			self::usesReservedManagedMediaPrefix( $newTitle->getDBkey() )
		) {
			$status->fatal( self::renameError() );
		}
	}

	private static function usesReservedManagedMediaPrefix( string $name ): bool {
		return str_starts_with( $name, 'Nwmf-' );
	}

	private static function renameError(): RawMessage {
		return new RawMessage( 'Managed media files cannot be renamed.' );
	}

}
