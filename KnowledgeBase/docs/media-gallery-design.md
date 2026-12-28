# Media gallery design and implementation plan

Status: Proposal. The stored reference format and storage integration need confirmation before implementation.

## Goal

Provide a reusable media gallery for Subjects, starting with Person pages and later supporting Organizations and other
Schemas. Users can upload photos, browse previews, open a photo at full size, navigate between photos and download them.
The design also accommodates videos.

## Design

### Person data

Add a multi-valued `Media` property to the Person Schema. Its values reference MediaWiki files; they do not contain the
file bytes. The references are stored with the Subject in the page's revision slot. Gallery display and editing use
MediaWiki APIs and honor the permissions on the Subject's page and the file.

Choose the reference format before implementation. It must handle renamed and deleted files, wiki export and import,
and historical page revisions. A plain file title can become stale on rename; a MediaWiki page ID can change when a
wiki is imported into a different installation. Define how historical revisions resolve file versions rather than
assuming that a historical reference automatically displays historical bytes.

The gallery is initially enabled for Person, but its implementation should not be tied to the Person Schema. Removing
a reference from one Subject does not automatically delete the file, which may be shared. Missing or inaccessible files
are reported without exposing restricted information.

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
does not provide entity-prefixed keys. A custom integration must handle temporary files, originals, thumbnails,
transcodes, archived versions, moves, deletion and restoration. An existing backend may be reusable, but this is not
established. Prove the mapping works with MediaWiki's repository operations before committing to it.

### Security and operations

Validate upload permissions, file types and sizes, generated paths, and media access on the server. Keep private media
and derivatives inaccessible through public storage URLs; file permissions must not be assumed to inherit automatically
from the Subject page. Do not treat an object prefix as an authorization boundary.

For S3, use a private bucket, least-privilege short-lived credentials, encryption at rest and in transit, and logging
and monitoring. Back up the wiki database and media together, and test restoration. Account for storage, requests,
transfer, video processing and retained versions.

## Implementation plan

1. **Prototype storage integration.** Test upload, thumbnail generation, rename, versioning, deletion and restoration
   with the required paths on local storage and an S3-compatible backend. Determine how MediaWiki repository operations
   map to paths, including files with no Subject. Stop for a design decision if the required layout cannot be supported.
2. **Confirm data and lifecycle.** Decide the stored file reference format, migration and rename strategy, historical
   revision behavior, shared-file ownership and cleanup after partial uploads. Obtain human confirmation for any change
   to stored data formats or departure from an ADR.
3. **Implement storage and security.** Add configuration and the proven adapter or repository integration. Enforce
   authorization and validate uploads and paths. Document deployment, backup and recovery.
4. **Add the data model.** Add the multi-valued property and a safe update procedure for existing Person Schemas.
   Keep the implementation reusable for other Schemas.
5. **Build the gallery.** Implement the preview grid, upload flow, accessible viewer, navigation, downloads and error
   states. Handle multiple photos without overwriting existing files.
6. **Add video support.** Configure and test supported formats, playback, upload limits and any required background
   transcoding.
7. **Validate and deploy.** Work test-first. Cover filename collisions, permissions, partial failures, file moves,
   missing files, shared files, historical revisions, and both storage backends. Run `make ci` and `make tsci` in the
   development stack, and document any checks that cannot run.

## Relevant architecture

- [Data lives in MediaWiki revision slots](../../docs/architecture.md#data-lives-on-the-page).
- [ADR 18: Views and Layouts](../../docs/adr/018-views.md).
- [ADR 24: Frontend Extension Mechanism](../../docs/adr/024-frontend-extension-mechanism.md).
- [ADR 27: Access Control](../../docs/adr/027-access-control.md).
- [MediaWiki FileBackend](https://www.mediawiki.org/wiki/Manual:FileBackend.php).
