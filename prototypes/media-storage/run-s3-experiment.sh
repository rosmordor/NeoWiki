#!/bin/sh
set -eu

: "${MEDIA_S3_EXTENSION_DIR:?Set MEDIA_S3_EXTENSION_DIR to the AWS extension directory}"
: "${MEDIA_S3_SDK_DIR:?Set MEDIA_S3_SDK_DIR to the extracted AWS PHP SDK directory}"
if [ ! -f "$MEDIA_S3_EXTENSION_DIR/extension.json" ]; then
	echo "AWS extension not found in MEDIA_S3_EXTENSION_DIR" >&2
	exit 1
fi
if [ ! -f "$MEDIA_S3_SDK_DIR/aws-autoloader.php" ]; then
	echo "AWS PHP SDK not found in MEDIA_S3_SDK_DIR" >&2
	exit 1
fi

root="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
suffix="$$"
network="neowiki-media-s3-$suffix"
server="neowiki-media-s3-server-$suffix"
server_image="${MEDIA_S3_IMAGE:-docker.io/coollabsio/minio:RELEASE.2025-04-22T22-12-26Z}"
wiki_image="${MEDIA_PROTOTYPE_IMAGE:-neowiki-neowiki-mediawiki:latest}"
key="$(openssl rand -hex 16)"
secret="$(openssl rand -hex 24)"

network_id="$(docker network create --internal "$network")"
server_id=
cleanup() {
	if [ -n "$server_id" ] && docker inspect "$server_id" >/dev/null 2>&1; then
		docker stop --time 2 "$server_id" >/dev/null
	fi
	docker network rm "$network_id" >/dev/null
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

server_id="$(docker run --detach --rm --name "$server" --network "$network" --network-alias s3 \
	-e MINIO_ROOT_USER="$key" -e MINIO_ROOT_PASSWORD="$secret" \
	"$server_image" server /data --address :9090 --console-address :9091)"
docker run --rm --network "$network" \
	--mount "type=bind,source=$root/prototypes/media-storage,target=/prototype,readonly" \
	--mount "type=bind,source=$root/Docker/mediawiki/vendor,target=/var/www/html/w/vendor,readonly" \
	--mount "type=bind,source=$MEDIA_S3_EXTENSION_DIR,target=/aws-extension,readonly" \
	--mount "type=bind,source=$MEDIA_S3_SDK_DIR,target=/aws-sdk,readonly" \
	-e NEOWIKI_MEDIA_S3_PROTOTYPE=1 -e NEOWIKI_MEDIA_S3_ENDPOINT=http://s3:9090 \
	-e NEOWIKI_MEDIA_S3_KEY="$key" -e NEOWIKI_MEDIA_S3_SECRET="$secret" \
	-e MW_SKIP_EXTERNAL_DEPENDENCIES=1 --entrypoint /bin/sh "$wiki_image" -c '
		set -eu
		i=0
		until curl -fs -o /dev/null http://s3:9090/minio/health/ready; do
			i=$((i + 1))
			if [ "$i" -ge 60 ]; then
				echo "S3 test server did not become ready" >&2
				exit 1
			fi
			sleep 1
		done
		cd /var/www/html/w
		root=/tmp/neowiki-media-prototype-s3
		mkdir "$root"
		export MW_CONFIG_FILE="$root/LocalSettings.php"
		password="$(php -r '"'"'echo bin2hex(random_bytes(16));'"'"')"
		php maintenance/run.php install \
			--dbtype sqlite --dbname s3prototype --dbpath "$root" --confpath "$root" \
			--server http://127.0.0.1 --scriptpath /w \
			--pass "$password" "S3 media prototype" PrototypeAdmin >/dev/null
		printf "\nrequire_once \"/aws-sdk/aws-autoloader.php\";\nwfLoadExtension( \"AWS\", \"/aws-extension/extension.json\" );\n" >> "$MW_CONFIG_FILE"
		vendor/bin/phpunit --no-configuration --do-not-cache-result \
			--bootstrap tests/phpunit/bootstrap.php /prototype/PrototypeS3MediaRepoTest.php
	'
