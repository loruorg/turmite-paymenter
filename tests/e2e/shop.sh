#!/usr/bin/env bash
# A Paymenter for the end-to-end tests, on a Linux host with Docker. All containers use the host network.
#
#   shop.sh up       start it with demo data (about 1 minute)
#   shop.sh deploy   copy the extension into it, as the admin area does after an upload
#   shop.sh down     remove the containers and their data
#
# Settings: SHOP_NAME (default tm-paymenter), SHOP_PORT (default 18510), PAYMENTER (default v1.6.2).
# Paymenter gets SHOP_PORT, and MariaDB, Redis and PHP-FPM get the next ports.
set -euo pipefail

NAME=${SHOP_NAME:-tm-paymenter}
PORT=${SHOP_PORT:-18510}
VERSION=${PAYMENTER:-v1.6.2}
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SITE=http://localhost:$PORT

artisan() { docker exec -u nginx "$NAME" php artisan "$@"; }

case ${1:-} in
up)
	"$0" down
	docker run -d --label fleet=1 --name "$NAME-db" --network host --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=shop \
		-e MARIADB_DATABASE=paymenter mariadb:11.4 --port=$((PORT + 1)) --bind-address=127.0.0.1 --innodb-flush-log-at-trx-commit=0 >/dev/null
	docker run -d --label fleet=1 --name "$NAME-redis" --network host redis:8-alpine --port $((PORT + 2)) --bind 127.0.0.1 --save '' >/dev/null
	docker run -d --label fleet=1 --name "$NAME" --network host -e APP_ENV=production -e APP_KEY=base64:MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIzNDU2Nzg5MDE= \
		-e DB_CONNECTION=mariadb -e DB_HOST=127.0.0.1 -e DB_PORT=$((PORT + 1)) -e DB_DATABASE=paymenter -e DB_USERNAME=root -e DB_PASSWORD=shop \
		-e CACHE_STORE=redis -e QUEUE_CONNECTION=redis -e REDIS_HOST=127.0.0.1 -e REDIS_PORT=$((PORT + 2)) --entrypoint /bin/ash \
		"ghcr.io/paymenter/paymenter:$VERSION" -c "mkdir -p var
			sed -i 's/listen 80;/listen 127.0.0.1:$PORT;/; /listen \[::\]:80;/d; s/127.0.0.1:9000/127.0.0.1:$((PORT + 3))/' /etc/nginx/http.d/default.conf
			sed -i 's/127.0.0.1:9000/127.0.0.1:$((PORT + 3))/' /usr/local/etc/php-fpm.conf
			exec /bin/ash .github/docker/entrypoint.sh supervisord -n -c /etc/supervisord.conf" >/dev/null
	for _ in $(seq 90); do sleep 1; curl -fsS -o /dev/null -m 5 "$SITE/login" 2>/dev/null && break; done
	docker exec -i "$NAME" sh -c 'cat >/tmp/seed.php' <"$ROOT/tests/e2e/seed.php"
	artisan app:init 'Birch Hosting' "$SITE"
	artisan tinker --execute="require '/tmp/seed.php';"
	artisan optimize:clear >/dev/null
	;;
deploy)
	docker exec "$NAME" rm -rf /app/extensions/Gateways/Turmite
	docker cp -q "$ROOT/Turmite" "$NAME:/app/extensions/Gateways/Turmite"
	docker exec "$NAME" chown -R nginx:nginx /app/extensions/Gateways/Turmite
	artisan app:extension:upgrade gateway Turmite
	;;
artisan) artisan "${@:2}" ;;
down) docker rm -fv "$NAME" "$NAME-db" "$NAME-redis" >/dev/null 2>&1 || true ;;
*)
	sed -n '2,10p' "$0"
	exit 2
	;;
esac
