#!/bin/sh
set -eu

root="$(CDPATH= cd -- "$(dirname "$0")/../.." && pwd)"
image="${MEDIA_PROTOTYPE_IMAGE:-neowiki-neowiki-mediawiki:latest}"

docker run --rm --network none \
	--mount "type=bind,source=$root/prototypes/media-storage,target=/prototype,readonly" \
	--mount "type=bind,source=$root/Docker/mediawiki/vendor,target=/var/www/html/w/vendor,readonly" \
	-e NEOWIKI_PRIVATE_METADATA_HTTP_TEST=1 -e MW_SKIP_EXTERNAL_DEPENDENCIES=1 \
	--entrypoint /bin/sh "$image" -c '
		set -eu
		cd /var/www/html/w
		subject=/tmp/neowiki-media-prototype-subject-http
		metadata=/tmp/neowiki-media-prototype-metadata-http
		restore=/tmp/neowiki-media-prototype-restore-http
		mkdir "$subject" "$metadata" "$restore"
		export NEOWIKI_PROTOTYPE_PASSWORD="$(php -r '"'"'echo bin2hex(random_bytes(16));'"'"')"
		for wiki in subject metadata restore; do
			if [ "$wiki" = subject ]; then
				root="$subject"
				port=8081
			elif [ "$wiki" = metadata ]; then
				root="$metadata"
				port=8082
			else
				root="$restore"
				port=8083
			fi
			MW_CONFIG_FILE="$root/LocalSettings.php" php maintenance/run.php install \
				--dbtype sqlite --dbname prototype --dbpath "$root" --confpath "$root" \
				--server "http://127.0.0.1:$port" --scriptpath /w \
				--pass "$NEOWIKI_PROTOTYPE_PASSWORD" "Prototype $wiki" PrototypeAdmin >/dev/null
		done
		MW_CONFIG_FILE="$subject/LocalSettings.php" php maintenance/run.php createAndPromote \
			PrototypeReader "$NEOWIKI_PROTOTYPE_PASSWORD" >/dev/null
		MW_CONFIG_FILE="$subject/LocalSettings.php" php maintenance/run.php createAndPromote \
			PrototypeDeniedReader "$NEOWIKI_PROTOTYPE_PASSWORD" >/dev/null
		printf "\nrequire \"/prototype/PrivateMetadataSettings.php\";\n" >> "$metadata/LocalSettings.php"
		printf "\nrequire \"/prototype/PrivateMetadataSettings.php\";\n" >> "$restore/LocalSettings.php"
		printf "\nrequire \"/prototype/SubjectAccessSettings.php\";\n" >> "$subject/LocalSettings.php"
		MW_CONFIG_FILE="$metadata/LocalSettings.php" NEOWIKI_PRIVATE_METADATA=1 \
			php maintenance/run.php createAndPromote --custom-groups=metadata-reader \
			PrototypeMetadataReader "$NEOWIKI_PROTOTYPE_PASSWORD" >/dev/null
		MW_CONFIG_FILE="$subject/LocalSettings.php" NEOWIKI_MEDIA_GATEWAY=1 NEOWIKI_SUBJECT_WIKI=1 \
			php -S 127.0.0.1:8081 -t /var/www/html /prototype/subject-router.php \
			>"$subject/server.log" 2>&1 &
		subject_pid=$!
		MW_CONFIG_FILE="$metadata/LocalSettings.php" NEOWIKI_PRIVATE_METADATA=1 \
			php -S 127.0.0.1:8082 -t /var/www/html >"$metadata/server.log" 2>&1 &
		metadata_pid=$!
		MW_CONFIG_FILE="$restore/LocalSettings.php" NEOWIKI_PRIVATE_METADATA=1 \
			php -S 127.0.0.1:8083 -t /var/www/html >"$restore/server.log" 2>&1 &
		restore_pid=$!
		MW_CONFIG_FILE="$subject/LocalSettings.php" NEOWIKI_MEDIA_GATEWAY=1 \
			NEOWIKI_SUBJECT_API_URL=http://127.0.0.1:8081/w/api.php \
			NEOWIKI_SUBJECT_MEDIA_ENDPOINT_URL=http://127.0.0.1:8081/w/private-media.php \
			NEOWIKI_METADATA_API_URL=http://127.0.0.1:8082/w/api.php \
			NEOWIKI_METADATA_SERVICE_USERNAME=PrototypeMetadataReader \
			NEOWIKI_METADATA_SERVICE_PASSWORD="$NEOWIKI_PROTOTYPE_PASSWORD" \
			php -S 127.0.0.1:8084 -t /var/www/html /prototype/subject-router.php \
			>"$subject/gateway.log" 2>&1 &
		gateway_pid=$!
		cleanup() {
			kill "$subject_pid" "$metadata_pid" "$restore_pid" "$gateway_pid" 2>/dev/null || true
			wait "$subject_pid" "$metadata_pid" "$restore_pid" "$gateway_pid" 2>/dev/null || true
		}
		trap cleanup EXIT
		for port in 8081 8082 8083 8084; do
			attempt=0
			until curl -fs -o /dev/null "http://127.0.0.1:$port/w/api.php?action=query&meta=siteinfo&format=json"; do
				attempt=$((attempt + 1))
				if [ "$attempt" -ge 60 ]; then
					echo "Prototype wiki on port $port did not start" >&2
					exit 1
				fi
				sleep 1
			done
		done
		if ! php -d zend.exception_ignore_args=1 /prototype/PrivateMetadataHttpTest.php; then
			cat "$subject/gateway.log" "$subject/server.log" "$metadata/server.log" >&2
			exit 1
		fi
		if ! MW_CONFIG_FILE="$subject/LocalSettings.php" NEOWIKI_MEDIA_GATEWAY=1 \
			NEOWIKI_MEDIA_PROTOTYPE=1 MW_SKIP_EXTERNAL_DEPENDENCIES=1 \
			NEOWIKI_METADATA_API_URL=http://127.0.0.1:8082/w/api.php \
			NEOWIKI_METADATA_SERVICE_USERNAME=PrototypeMetadataReader \
			NEOWIKI_METADATA_SERVICE_PASSWORD="$NEOWIKI_PROTOTYPE_PASSWORD" \
			vendor/bin/phpunit --bootstrap tests/phpunit/bootstrap.php /prototype/PrototypeMediaRepoTest.php; then
			cat "$subject/server.log" >&2
			exit 1
		fi
		if ! MW_INSTALL_PATH=/var/www/html/w MW_CONFIG_FILE="$subject/LocalSettings.php" \
			NEOWIKI_MEDIA_GATEWAY=1 NEOWIKI_SUBJECT_WIKI=1 \
			NEOWIKI_METADATA_API_URL=http://127.0.0.1:8082/w/api.php \
			NEOWIKI_METADATA_SERVICE_USERNAME=PrototypeMetadataReader \
			NEOWIKI_METADATA_SERVICE_PASSWORD="$NEOWIKI_PROTOTYPE_PASSWORD" \
			php maintenance/run.php /prototype/RebuildPrototypeManagedFileIndex.php; then
			cat "$subject/server.log" "$metadata/server.log" >&2
			exit 1
		fi
	'
