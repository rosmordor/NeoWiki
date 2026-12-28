# Local media storage experiment

This is an isolated experiment, not a NeoWiki extension or a deployable storage adapter. It is not
registered in the running wiki. It uses a temporary SQLite wiki and a temporary filesystem repository.
It does not choose the format of a stored Subject reference.

The experiment encodes a Subject ID and media ID in a globally unique MediaWiki file title. For example,
`Nwp-persons-s123-m456-photo.png` is mapped to `persons/s123/m456/photo.png`; the title convention and
short example IDs are for the experiment only. MediaWiki retains its normal layout for unrelated files.
Archived versions, thumbnails and deleted files use separate MediaWiki storage zones.

The integration test exercises `LocalFile` upload, re-upload, thumbnail creation and purge, delete and
restore, and files belonging to different Subjects or media IDs. It checks generated original, thumbnail
and archived URLs against the filesystem, but does not start a web server. The experiment has not tested
the upload API, browser access, transcodes, security, concurrent operations, restarts or S3.

The test registers a prototype move guard: MediaWiki page and API moves of encoded titles are rejected,
including by administrators, and unrelated file moves still work. Direct `LocalFile::move` calls are also
rejected. The guard is registered only by the test, not the running wiki. It identifies associated files
solely by the experimental title convention, which can collide with ordinary wiki file titles. A real
integration needs a durable way to identify associated files and an administrator recovery procedure.
Do not configure this repository or backend in a live wiki.

## Run the experiment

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
