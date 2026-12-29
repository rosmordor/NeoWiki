#!/bin/sh
set -eu

root=/tmp/neowiki-media-prototype-browser
mkdir -p "$root/public" "$root/deleted"
export MW_CONFIG_FILE="$root/LocalSettings.php"
password="$(php -r 'echo bin2hex(random_bytes(16));')"
cd /var/www/html/w
php maintenance/run.php install \
	--dbtype sqlite --dbname browserprototype --dbpath "$root" --confpath "$root" \
	--server http://127.0.0.1 --scriptpath /w \
	--pass "$password" 'Media browser prototype' 'PrototypeAdmin'
printf '\nrequire "/prototype/BrowserSettings.php";\n' >> "$MW_CONFIG_FILE"
exec php -S 0.0.0.0:8080 -t /var/www/html /prototype/browser-router.php
