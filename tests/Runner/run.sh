#!/bin/bash
set -eu
plugin=$(cd "$(dirname "$0")/../.." && pwd)
core=${CACTI_ROOT:-$(cd "$plugin/../.." && pwd)}
vendor=${CACTI_VENDOR:-$core/include/vendor}
: "${PHPIMAGE:?Set PHPIMAGE to the PHP test image with curl and pdo_mysql}"
test -f "$vendor/bin/pest" || { echo "Install Cacti development dependencies first" >&2; exit 1; }
user="$(id -u):$(id -g)"
F=$(mktemp -d)
umask 077
D="flowview-$(openssl rand -hex 8)"
GO="$D-go"
image=${1:-mariadb:11.8}
case "$image" in
	mysql:*|mariadb:*) ;;
	*) echo "Expected a MySQL or MariaDB image" >&2; exit 1 ;;
esac
engine=${image%:*}
trap 'docker stop -t 3 "$GO" "$D" >/dev/null 2>&1 || true; for f in "$F"/{env,config.json,flowview-query}; do test ! -f "$f" || unlink "$f"; done; rmdir "$F"' EXIT
docker run --rm --user "$user" --env HOME=/tmp --env GOCACHE=/tmp/build --env GOMODCACHE=/tmp/mod \
	-v "$plugin/service/flowview-query:/work:ro" \
	-v "$F:/out" -w /work golang:1.26-bookworm \
	go build -mod=readonly -o /out/flowview-query .
pass=$(openssl rand -hex 18)
printf 'MYSQL_DATABASE=flowview\nMYSQL_USER=flowview\nMYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=%s\nFLOWVIEW_QUERY_TOKEN=%s\n' "$pass" "$(openssl rand -hex 18)" "$(openssl rand -hex 14)" >"$F/env"
printf '{"listen_host":"127.0.0.1","listen_port":8699,"port_file":"/tmp/flowview.port","use_cacti_db":true,"scheduler_interval":"60m","cacti":{"host":"127.0.0.1","port":3306,"user":"flowview","password":"%s","database":"flowview"}}' "$pass" >"$F/config.json"
docker run --rm -d \
	--network none --name "$D" --cpus=1 --memory=1200m \
	--tmpfs /var/lib/mysql:uid=999,gid=999 --env-file "$F/env" -e CLIENT="$engine" "$image" --bind-address=127.0.0.1 --skip-log-bin >/dev/null
for n in {1..60}; do
 if docker exec "$D" sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" "$CLIENT" -h127.0.0.1 -uflowview flowview -e "SELECT VERSION()"' 2>/dev/null; then break; fi
 sleep 1
done
docker run --rm --init -d --name "$GO" \
	--network "container:$D" --user "$user" --env-file "$F/env" \
	-v "$F/config.json:/conf.json:ro" \
	-v "$F/flowview-query:/bin/flowview-query:ro" \
	--entrypoint /bin/flowview-query golang:1.26-bookworm -config /conf.json >/dev/null
docker run --rm --init \
	--network "container:$D" --user "$user" --env-file "$F/env" \
	--tmpfs /work/plugins:mode=1777 \
	--tmpfs /work/include/vendor/pestphp/pest/.temp:mode=1777 \
	-v "$core:/work:ro" \
	-v "$vendor:/work/include/vendor:ro" \
	-v "$plugin:/work/plugins/flowview:ro" -e FLOWVIEW_BENCHMARK -e XDEBUG_MODE=off -e HOME=/tmp -e FLOWVIEW_API_DISPOSABLE=1 -w /work/plugins/flowview \
	--entrypoint sh "$PHPIMAGE" -ec '
	php ../../include/vendor/bin/pest --configuration=phpunit.xml --colors=never --cache-directory=/tmp/cache --display-warnings --fail-on-skipped tests/Runner/InternalApiRunnerTest.php' || { docker logs "$GO" 2>&1|tail -8; exit 1; }
