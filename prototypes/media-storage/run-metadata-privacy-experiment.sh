#!/bin/sh
set -eu

root="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
image="${MEDIA_PROTOTYPE_IMAGE:-neowiki-neowiki-mediawiki:latest}"

docker run --rm --network none \
	--mount "type=bind,source=$root/prototypes/media-storage,target=/prototype,readonly" \
	--mount "type=bind,source=$root/Docker/mediawiki/vendor,target=/var/www/html/w/vendor,readonly" \
	-e NEOWIKI_MEDIA_PROTOTYPE=1 -e MW_SKIP_EXTERNAL_DEPENDENCIES=1 \
	--entrypoint /bin/sh "$image" -c '
		set -eu
		cd /var/www/html/w
		root=/tmp/neowiki-media-prototype-metadata
		mkdir "$root"
		export MW_CONFIG_FILE="$root/LocalSettings.php"
		password="$(php -r '"'"'echo bin2hex(random_bytes(16));'"'"')"
		php maintenance/run.php install \
			--dbtype sqlite --dbname metadataprototype --dbpath "$root" --confpath "$root" \
			--server http://127.0.0.1 --scriptpath /w \
			--pass "$password" "Metadata prototype" PrototypeAdmin >/dev/null
		printf "\nif ( getenv( \"NEOWIKI_PRIVATE_METADATA\" ) === \"1\" ) { require \"/prototype/PrivateMetadataSettings.php\"; }\n" >> "$MW_CONFIG_FILE"
		vendor/bin/phpunit --no-configuration --do-not-cache-result \
			--bootstrap tests/phpunit/bootstrap.php /prototype/PrototypeMetadataPrivacyTest.php
		NEOWIKI_PRIVATE_METADATA=1 vendor/bin/phpunit --no-configuration --do-not-cache-result \
			--bootstrap tests/phpunit/bootstrap.php /prototype/PrototypePrivateMetadataWikiTest.php
	'
