# Local media storage experiment

These are isolated experiments, not a NeoWiki extension or a deployable storage adapter. They are not
registered in the running wiki. The storage experiment uses temporary SQLite wikis with either filesystem
storage or an S3-compatible MinIO server.

The experiment encodes a Subject ID and media ID in a globally unique MediaWiki file title. For example,
`Nwp-persons-s123-m456-photo.png` is mapped to `persons/s123/m456/photo.png`; the title convention and
short example IDs are for the experiment only. MediaWiki retains its normal layout for unrelated files.
Archived versions, thumbnails and deleted files use separate MediaWiki storage zones.

A separate index prototype maps opaque `Nwmf-<id>.<ext>` File titles to the same Subject path shape. Its maintenance
command reads all protected managed-file records, validates them, and atomically rebuilds the local index. This
service identity and transport are for the isolated experiment, not production.

The integration test exercises `LocalFile` upload, re-upload, thumbnail creation and purge, delete and
restore, and files belonging to different Subjects or media IDs. A separate browser test uses real
multipart uploads through the MediaWiki API in a disposable wiki. It checks the stored paths, HTTP
responses, original bytes and browser rendering of originals and MediaWiki-generated thumbnails for
two Subjects uploading different files with the same original filename. A separate S3-compatible
test covers uploads, thumbnail generation and purge, MediaWiki file versions, deletion and restoration,
the rename guard and unrelated files. Originals and archives use the Subject path; deleted versions use
MediaWiki's content-hashed keys in the deleted zone. The experiment does not test Amazon S3, S3 bucket
versioning, transcodes, security, concurrent operations or restarts.

The test registers a prototype move guard: MediaWiki page and API moves of encoded titles are rejected,
including by administrators, and unrelated file moves still work. Direct `LocalFile::move` calls are also
rejected. The guard is registered only by the test, not the running wiki. It identifies associated files
solely by the experimental title convention, which can collide with ordinary wiki file titles. A real
integration needs a durable way to identify associated files and an administrator recovery procedure.
Do not configure this repository or backend in a live wiki.

## Run the browser experiment

The test needs the development MediaWiki image and its installed vendor dependencies, Node.js 20+, Docker
(or a compatible CLI), and Chrome. Install the existing browser-test dependencies if needed:

```sh
npm ci --prefix tests/e2e --no-audit --no-fund
node prototypes/media-storage/BrowserPrototypeTest.mjs
```

On macOS the test uses Google Chrome from `/Applications`; set `CHROME_BIN` to use another browser
executable. On other platforms it uses Playwright's installed Chromium unless `CHROME_BIN` is set.
Set `MEDIA_PROTOTYPE_IMAGE` if the development image is not named `neowiki-neowiki-mediawiki:latest`.

The test starts and removes its own container, publishes its test server on a random loopback port,
and creates its SQLite wiki and media inside the container. It mounts the prototype and MediaWiki
vendor dependencies read-only; it does not mount the running wiki's configuration or media. Anonymous
uploads are enabled **only in this disposable wiki**. Its minimal media server is for the test and
does not provide authorization or production privacy guarantees.

## Run the metadata privacy experiment

```sh
sh prototypes/media-storage/run-metadata-privacy-experiment.sh
```

This starts a network-isolated, disposable SQLite wiki using the development image and its installed
MediaWiki vendor dependencies. It does not mount the running wiki's configuration or data. It simulates a
page-level read restriction and checks that an authorized reader can read and export the page while an
unauthorized reader cannot. The experiment also demonstrates that the same restriction does not hide the
page title from `list=allpages` or from the search API when a search index returns the page. Search results
are supplied by a mock search engine because full-text search is unavailable in the test SQLite schema.

The same runner tests a whole-wiki read restriction: anonymous and ordinary registered users cannot read,
export, list or search the metadata through the Action API, while an administrator can. Search results in
both tests use the mock search engine.

## Run the separate metadata wiki experiment

```sh
sh prototypes/media-storage/run-private-metadata-http-experiment.sh
```

This creates three disposable SQLite wikis in a network-isolated container, with separate databases and
loopback HTTP servers. A public page holds an opaque reference; a second wiki holds sample metadata, denies anonymous
and ordinary users wiki-wide read access, and grants a test-only service account read access without write rights. The
Subject wiki keeps file bytes outside its web
root. Using real HTTP sessions, the experiment checks
anonymous Action API reads, exports, listing and search, plus raw and Special-page access, and confirms an
administrator can export and import the full metadata history into the third private wiki with
`Special:Export?history=1`. The Action API export omits earlier revisions; a Subject-only export omits the
metadata. The experiment uploads file bytes to a non-web directory on the Subject wiki. The gateway checks
the caller's Subject revision and `File:` page, confirms the revision contains the opaque reference, reads the
protected reference record and its separate managed-file record with a test-only metadata-wiki account, then
requests the pinned version from the Subject-wiki endpoint using the caller's session and verifies its SHA-256
fingerprint. The endpoint checks the caller's `Authority` for the `File:` page and selected version. The test rejects
anonymous access and references absent from historical revisions, denies a logged-in user without `File:` page read
permission, and checks private cache headers. Because public-wiki `img_auth.php` does not enforce
per-File-page reads, the test router blocks native `img_auth.php` URLs; this is not a production routing solution.
After the HTTP fixture creates a managed-file record, the test runs the Subject-wiki maintenance command to rebuild and
read back the local index. It also revision-deletes a pinned archived version and confirms the gateway returns a
generic unavailable response.

**These are experiments, not a privacy solution.** They do not implement a NeoWiki media Value or resolve
the reference against real Subject JSON. Blocking native upload URLs is specific to the prototype router; production
routing and storage must prevent bypasses. The experiment checks a read-only service account only in the disposable
metadata wiki; production rights configuration, identity mapping and credential lifecycle remain unvalidated.
Inter-wiki transport, file-byte backup/transfer, conflict handling and production deployment remain unresolved. The separate wiki and
gateway are prototypes, not accepted production dependencies. Page-level permission hooks alone do not meet the
protection requirements.

## Run the S3-compatible experiment

The test uses the development MediaWiki image and vendor dependencies, MinIO
`RELEASE.2025-04-22T22-12-26Z`, MediaWiki Extension:AWS 0.15.0, AWS SDK for PHP 3.416.0 and OpenSSL.
The default MinIO image is `docker.io/coollabsio/minio:RELEASE.2025-04-22T22-12-26Z`, a
community-published image. Prepare the two PHP dependencies outside the wiki:

```sh
deps="$(mktemp -d)" &&
git clone --depth 1 --branch v0.15.0 https://github.com/edwardspec/mediawiki-aws-s3.git "$deps/AWS" &&
test "$(git -C "$deps/AWS" rev-parse HEAD)" = 80f1c7b60c0d2e4186370962147c7068fe790d59 &&
curl -fsSL https://github.com/aws/aws-sdk-php/releases/download/3.416.0/aws.zip -o "$deps/aws.zip" &&
printf '%s  %s\n' 88ca925a6f372dc32e0768f0ee074f8f9211794e903c01c9d57599a6d406e0ee "$deps/aws.zip" | shasum -a 256 -c &&
mkdir "$deps/sdk" &&
unzip -q "$deps/aws.zip" -d "$deps/sdk" &&
MEDIA_S3_EXTENSION_DIR="$deps/AWS" MEDIA_S3_SDK_DIR="$deps/sdk" \
  sh prototypes/media-storage/run-s3-experiment.sh
```

The runner creates its own internal container network, MinIO server and SQLite wiki; it publishes no
ports and removes those resources afterward. It generates throwaway credentials and does not connect to
an AWS account. The development wiki's configuration and media are not mounted. `MEDIA_S3_IMAGE` and
`MEDIA_PROTOTYPE_IMAGE` can select locally available image names. The dependencies in the temporary
directory remain for reuse; remove only that directory when finished. MinIO does not verify Amazon S3
provider behavior, IAM, encryption or private-media authorization.

## Run the integration experiment

Use the running development MediaWiki container, substituting its name and a disposable test-only
administrator password below. Create a **new**, empty directory; do not use a directory belonging to
an existing wiki. The `MW_CONFIG_FILE` override prevents the installer and tests from using the
running wiki's configuration.

```sh
docker exec MEDIAWIKI_CONTAINER mkdir /tmp/neowiki-media-prototype-example
docker exec -e MW_CONFIG_FILE=/tmp/neowiki-media-prototype-example/LocalSettings.php \
  MEDIAWIKI_CONTAINER php maintenance/run.php install \
  --dbtype sqlite --dbname galleryprototype \
  --dbpath /tmp/neowiki-media-prototype-example \
  --confpath /tmp/neowiki-media-prototype-example \
  --server http://localhost --scriptpath /w \
  --pass 'REPLACE_WITH_DISPOSABLE_PASSWORD' 'Media prototype' 'PrototypeAdmin'
docker exec -e MW_CONFIG_FILE=/tmp/neowiki-media-prototype-example/LocalSettings.php \
  -e NEOWIKI_MEDIA_PROTOTYPE=1 -e MW_SKIP_EXTERNAL_DEPENDENCIES=1 \
  MEDIAWIKI_CONTAINER vendor/bin/phpunit -c extensions/NeoWiki/phpunit.xml.dist \
  --bootstrap tests/phpunit/bootstrap.php \
  extensions/NeoWiki/prototypes/media-storage/PrototypeMediaRepoTest.php
```

The tests refuse to run unless explicitly enabled, the configuration is under a
`/tmp/neowiki-media-prototype-` directory and the wiki uses SQLite. The database and configuration
created for the experiment are disposable; remove only that specific directory and its contents after
inspection. They must not be used by the running wiki.
