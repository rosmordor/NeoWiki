<?php

declare( strict_types = 1 );

namespace ProfessionalWiki\NeoWiki\Media;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Wikimedia\Rdbms\IDatabase;

final class ManagedMediaIndex {

	public const string TABLE = 'neowiki_managed_media';

	public function __construct(
		private readonly IDatabase $db,
	) {
	}

	/**
	 * @param array<array<string, mixed>> $records
	 */
	public function rebuild( array $records ): void {
		$validatedRecords = [];
		$managedIds = [];
		$fileTitles = [];
		$storagePaths = [];

		foreach ( $records as $record ) {
			$validated = ManagedMediaRecord::validate( $record );
			$storagePath = ManagedMediaRecord::storagePath( $validated );
			$storagePathHash = hash( 'sha256', $storagePath, true );

			if (
				isset( $managedIds[$validated['managedFileId']] ) ||
				isset( $fileTitles[$validated['fileTitle']] ) ||
				isset( $storagePaths[$storagePathHash] )
			) {
				throw new InvalidArgumentException(
					'Managed media records must have unique IDs, titles and storage paths.'
				);
			}

			$managedIds[$validated['managedFileId']] = true;
			$fileTitles[$validated['fileTitle']] = true;
			$storagePaths[$storagePathHash] = true;
			$validatedRecords[] = $validated + [ 'storagePathHash' => $storagePathHash ];
		}

		$this->db->startAtomic( __METHOD__ );
		try {
			$this->db->delete( self::TABLE, '*', __METHOD__ );

			if ( $validatedRecords !== [] ) {
				$this->db->newInsertQueryBuilder()
					->insertInto( self::TABLE )
					->rows( array_map(
						static fn ( array $record ): array => [
							'nwmf_managed_id' => $record['managedFileId'],
							'nwmf_file_title' => $record['fileTitle'],
							'nwmf_schema' => $record['schema'],
							'nwmf_subject_id' => $record['originalSubject'],
							'nwmf_media_id' => $record['mediaId'],
							'nwmf_file_name' => $record['fileName'],
							'nwmf_storage_path_hash' => $record['storagePathHash'],
						],
						$validatedRecords
					) )
					->caller( __METHOD__ )
					->execute();
			}

			$this->db->endAtomic( __METHOD__ );
		} catch ( Throwable $error ) {
			$this->db->cancelAtomic( __METHOD__ );
			throw $error;
		}
	}

	/**
	 * @return array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }
	 */
	public function getByFileTitle( string $fileName ): array {
		if ( !preg_match( '/^Nwmf-([a-f0-9]{32})\.[A-Za-z0-9]{1,10}$/D', $fileName, $matches ) ) {
			throw new RuntimeException( 'Managed media File title is invalid.' );
		}

		return $this->getByConditions( [
			'nwmf_managed_id' => $matches[1],
			'nwmf_file_title' => "File:$fileName",
		] );
	}

	/**
	 * @return array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }
	 */
	public function getByManagedFileId( string $managedFileId ): array {
		if ( !preg_match( '/^[a-f0-9]{32}$/D', $managedFileId ) ) {
			throw new RuntimeException( 'Managed media ID is invalid.' );
		}

		return $this->getByConditions( [ 'nwmf_managed_id' => $managedFileId ] );
	}

	/**
	 * @param array<string, string> $conditions
	 * @return array{
	 *     managedFileId:string,
	 *     fileTitle:string,
	 *     schema:string,
	 *     originalSubject:string,
	 *     mediaId:string,
	 *     fileName:string
	 * }
	 */
	private function getByConditions( array $conditions ): array {
		$row = $this->db->newSelectQueryBuilder()
			->select( '*' )
			->from( self::TABLE )
			->where( $conditions )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			throw new RuntimeException( 'Managed media record is missing from the derived index.' );
		}

		return [
			'managedFileId' => $row->nwmf_managed_id,
			'fileTitle' => $row->nwmf_file_title,
			'schema' => $row->nwmf_schema,
			'originalSubject' => $row->nwmf_subject_id,
			'mediaId' => $row->nwmf_media_id,
			'fileName' => $row->nwmf_file_name,
		];
	}

}
