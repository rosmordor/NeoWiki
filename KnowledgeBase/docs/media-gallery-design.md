# Media gallery design and implementation plan

Status: Step 2 data and lifecycle decisions confirmed on 2026-12-29. Their architectural amendment remains a draft.
Step 3 is implemented and locally exercised, including a coordinated restore. Production deployment validation remains.

## Goal

Provide a reusable media gallery for Subjects, starting with Person pages and later supporting Organizations and other
Schemas. Users can upload photos, browse previews, open a photo at full size, navigate between photos and download them.
The design also accommodates videos.

## Design

### Person data

Add an optional, multi-valued `Media` property to the Person Schema, backed by a new structured Value Type. Its values
contain opaque reference IDs, not file titles, versions or bytes:

```json
{
  "propertyType": "media",
  "value": [
    { "referenceId": "<opaque-reference-id>" }
  ]
}
```

The Subject's revision slot is authoritative for which references that revision contains. Generate a globally unique,
opaque ID for each attachment; do not encode a Subject ID or file details in it. The ID is not a credential and must
not grant access by itself. A protected reference record maps each reference to a managed-file ID, selected upload
timestamp and content fingerprint. A separate protected managed-file record, keyed by that ID, holds the opaque File
title and the original Subject ID and storage identity. Use an algorithm-tagged SHA-256 fingerprint to detect a version
mismatch; it is not an authorization mechanism. Both records are authoritative and must retain the mappings needed by
historical revisions.

**Approved architectural exception:** the complete media mapping cannot live on the Subject page because readers can
retrieve that page's raw slot and revision history even when they cannot read the referenced file. It also cannot live
in a publicly readable File-page slot: file readers might not be allowed to read the original Subject. Protected
metadata records are separate sources of truth from the Subject's slot. The human-approved exception to
[ADR 4](../../docs/adr/004-use-dedicated-slot.md) is recorded in
[draft ADR 43](../../docs/adr/043-protected-media-references.md), pending validation. A lookup index may be derived from
those records, but is not a substitute for backing them up or transferring them.

The metadata pages must be protected against unauthorized access on every MediaWiki read and enumeration surface,
including raw revisions, exports and search, while authorized administrators can transfer them. Resolving a reference
requires confirming that it is present in the requested, readable Subject page revision and that the caller may read
the File page and selected file version, including any revision-deletion restrictions. Never resolve a reference using
an unrelated readable Subject as authorization. Missing, mismatched and inaccessible media must not disclose their
titles, versions or other restricted information. Readers of a Subject page can nevertheless see the opaque IDs and
the number of references in its raw JSON; this exposure is accepted.

An isolated [privacy experiment](../../prototypes/media-storage/README.md#run-the-metadata-privacy-experiment)
found that a page-read permission hook alone does not hide metadata titles from `list=allpages` or indexed search
results. The storage integration must not rely on that hook alone. MediaWiki also warns against relying on
[per-page read access extensions](https://www.mediawiki.org/wiki/Security_issues_with_authorization_extensions)
to protect private content in an otherwise public wiki. A separate private metadata wiki is being
[prototyped](../../prototypes/media-storage/README.md#run-the-separate-metadata-wiki-experiment); it is not yet a
production decision.

Each attachment is pinned to the selected file version until an editor explicitly updates it. Updating it creates a
new reference and leaves the old mapping available to old page revisions. A historical page revision must display
the version that revision selected, not silently substitute the latest version. If that version is deleted,
suppressed, missing or does not match its fingerprint, it is unavailable.

The gallery is initially enabled for Person, but its implementation should not be tied to the Person Schema. A file
may be shared through separate reference IDs. Removing a reference or deleting its original Subject does not delete the
file, its history or the metadata needed to resolve other and historical references. The original Subject identifies
the storage location, not an additional read-permission requirement for another Subject sharing the file.

### Upgrade and transfer

Add the `Media` property only when it is absent. Keep existing definitions and Subject data unchanged; report an
incompatible existing definition rather than replacing or automatically converting it.

Backup and transfer must include Subject page revisions, protected metadata pages, File pages and all referenced file
versions and bytes. A Subject-only export is insufficient. The Subject wiki retains file bytes; a local lookup index may
map opaque File titles to storage paths, but must be rebuildable from the protected managed-file records. Preserve
reference IDs, file titles, version identifiers and fingerprints; do not depend on MediaWiki page IDs, which can change
between installations. If a destination has a
conflicting title, reference ID or version, do not overwrite or silently substitute another file: report the conflict
and leave the reference unresolved until an administrator resolves it. Missing metadata or file versions are likewise
unavailable. The export/import mechanism and these guarantees still need implementation and testing.
The [separate-wiki experiment](../../prototypes/media-storage/README.md#run-the-separate-metadata-wiki-experiment)
found that Action API export transfers only the current metadata revision; `Special:Export` with history enabled
transfers the tested metadata revisions. Full transfer of Subject revisions, file pages and bytes, and conflict
handling remain untested.

### User interface

Show a responsive grid of previews, loading thumbnails lazily. Provide an accessible full-size viewer with previous and
next controls, keyboard navigation, a close control and a download action. Uploads show progress and actionable errors.
The gallery must work for one photo or dozens and retain its state across refreshes where practical.

Support for videos needs compatible MediaWiki media handling, accepted formats and, where required, transcoding.
[TimedMediaHandler](https://www.mediawiki.org/wiki/Extension:TimedMediaHandler) is a candidate, not an installed
dependency or a guarantee that every video format will work.

### Storage

MediaWiki remains responsible for file registration, metadata, history and media operations. A storage integration would
map managed files to paths under a configured root, for example:

```text
persons/<subject-id>/<media-id>/photo.jpg
organizations/<subject-id>/<media-id>/photo.jpg
```

The generated media ID prevents collisions when filenames repeat. The original filename can be retained as metadata.
For S3, these paths are object-key prefixes, not directories.

`MEDIA_STORAGE_PATH` is a proposed server-side setting, not a MediaWiki setting. It would select a local directory, a
mounted network filesystem, or an S3 bucket and prefix. Local and network filesystems need a suitable mounted path;
S3 needs a compatible backend and separate region and authentication configuration. Credentials must not be stored in
the repository. MediaWiki's own files that are not associated with a Subject still need a defined storage location.

MediaWiki's standard upload handling does not preserve slashes as file-title hierarchy, and its normal repository layout
does not provide Subject-prefixed keys. The local and MinIO prototypes exercised originals, thumbnails, archived
versions, deletion and restoration, but not transcodes, security or Amazon S3. The storage prototype now maps opaque
File titles through a derived index to Subject paths. A maintenance command reads and validates the protected
managed-file records before atomically rebuilding and checking the local index. The production media route checks the
requested Subject revision and File page, confirms that the revision contains the opaque reference, resolves only the
selected version, applies file-version deletion permissions and verifies its fingerprint before streaming bytes.
Integration tests cover authorized and denied reads, historical versions, missing versions, fingerprint mismatch and
restoration of the local media directory. Local Caddy checks cover originals, archived originals, `img_auth.php`,
`thumb.php`, percent-encoded File titles and ordinary file requests. A local private-wiki test exercised BotPassword
login, record lookup and index rebuilding; it did not validate shared authentication or production HTTPS transport.
An isolated coordinated restore of both wiki databases and the media volume recovered current and archived file bytes
for different Subject revisions and checked denied and inconsistent reads. It did not independently test restoration
of multiple revisions of the metadata pages.

### File titles and renaming

Disable MediaWiki file-title renames for Subject-associated files. Enforce this on the server for all rename paths,
including the API, rather than only hiding a UI control. The restriction applies regardless of the caller; unrelated
MediaWiki files retain their normal rename behavior. Changing a displayed caption or label does not rename the file.

The prototype derives the Subject path from identifiers encoded in the file title. Do not use that title convention
in the implementation: a File page can be readable by people who cannot read the original Subject. Managed file titles
and any File-page marker must not expose that Subject's ID. Use a protected, durable managed-file record to map the file
to its storage location, and a server-managed, non-sensitive marker to distinguish it from an ordinary file even after
all Subject references are removed. Protect the marker from ordinary edits and revision operations. A marked file with
missing or inconsistent metadata must fail closed, including for rename, and report a repairable error.
The implementation reserves the opaque `Nwmf-` File-title prefix as this marker and rejects moves both from and to
that prefix, independently of the derived index. File-page edits and revision operations do not alter the title.

To correct a file associated with the wrong Subject, an administrator creates a new file for the correct Subject and
updates the intended current references. Keep the original file, its metadata and its history so shared and historical
references continue to work. This recovery does not rename or silently reassociate the original.

### Partial uploads

If a file is created but saving the Subject reference fails, keep the file and its managed metadata. Report the failure
and allow a retry or administrator reconciliation; do not delete the file merely because no current reference is
found. Temporary upload data can be cleaned separately using MediaWiki's lifecycle. The storage and metadata workflow
must account for failures and retries without reporting success for an incomplete operation.

### Security and operations

Validate upload permissions, file types and sizes, generated paths, and media access on the server. Keep private media
and derivatives inaccessible through public storage URLs; file permissions must not be assumed to inherit automatically
from the Subject page. Do not treat an object prefix as an authorization boundary.

For S3, use a private bucket, least-privilege short-lived credentials, encryption at rest and in transit, and logging
and monitoring. Back up the wiki database and media together, and test restoration. Account for storage, requests,
transfer, video processing and retained versions.

## Implementation plan

1. **Prototype storage integration (completed for the original mapping).** Test upload, thumbnail generation,
   versioning, deletion and restoration with the required paths on local storage and an S3-compatible backend. Test
   that Subject-associated file renames are rejected and unrelated file renames still work, including via the API.
   Determine how MediaWiki repository operations map to paths, including files with no Subject. Stop for a design
   decision if the required layout cannot be supported.
2. **Confirm data and lifecycle (decisions confirmed; amendment in draft).** Decide the stored file reference format,
   migration, association identification and administrator recovery procedure, historical revision behavior,
   shared-file ownership and cleanup after partial uploads. Obtain human confirmation for any change to stored data
   formats or departure from an ADR.
3. **Implement storage and security (implemented; production validation pending).** The local storage root, FileRepo
   integration, metadata reader, permission-checked
   media route and derived-index rebuild are implemented. Integration tests cover current and archived versions,
   revision-deleted versions, unauthorized Subject and File page reads, missing mappings, fingerprint mismatches and
   local storage restore. Caddy rules deny native file routes and the development stack no longer mounts this volume
   under the web root; local live checks cover managed paths and ordinary files. A local private metadata wiki verified
   BotPassword login, record lookup and index rebuilding. An isolated coordinated restore exercised the Subject
   database, private metadata database and media volume.
4. **Add the data model.** Add the multi-valued property and a safe update procedure for existing Person Schemas.
   Keep the implementation reusable for other Schemas.
5. **Build the gallery.** Implement the preview grid, upload flow, accessible viewer, navigation, downloads and error
   states. Handle multiple photos without overwriting existing files.
6. **Add video support.** Configure and test supported formats, playback, upload limits and any required background
   transcoding.
7. **Validate and deploy.** Work test-first. Cover filename collisions, permissions, partial failures, rename rejection
   and unaffected unrelated file renames, missing files, shared files, historical revisions, and both storage backends.
   Run `make ci` and `make tsci` in the development stack, and document any checks that cannot run.

## Relevant architecture

- [Data lives in MediaWiki revision slots](../../docs/architecture.md#data-lives-on-the-page).
- [ADR 18: Views and Layouts](../../docs/adr/018-views.md).
- [ADR 24: Frontend Extension Mechanism](../../docs/adr/024-frontend-extension-mechanism.md).
- [ADR 27: Access Control](../../docs/adr/027-access-control.md).
- [MediaWiki FileBackend](https://www.mediawiki.org/wiki/Manual:FileBackend.php).
