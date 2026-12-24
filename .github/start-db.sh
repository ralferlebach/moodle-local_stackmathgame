#!/bin/bash
# Start the job's database as a container, pulled from the first registry that serves it.
#
#   bash start-db.sh <postgres|mariadb> [image]
#
# Why not GitHub service containers: those pull from Docker Hub only, once, before the first step.
# On 16.12.2026 every job of the dev CI, the collaboration suite and the E2E workflow died in
# "Initialize containers" with
#   docker pull postgres:16 -> unauthorized: incorrect username or password
# - an anonymous pull of a public image, refused by Docker Hub; no line of plugin code ran.
# The same official images are mirrored elsewhere, so this script tries, in order:
#   mirror.gcr.io/library (Google's pull-through mirror of Docker Hub), public.ecr.aws/docker/library
#   (Amazon ECR Public, which also limits anonymous pulls per address), docker.io/library (Docker
#   Hub itself)
# Each registry gets two tries; the first image that pulls is started. Then the script waits until
# the database answers. Every attempt and its error lands in the log; the image actually used is
# printed with its digest. Nothing here needs credentials.
#
# Without an image, the one for the Moodle line in MOODLE_BRANCH is taken - the one place that says which
# database a matrix cell runs on (issue #33).
#
# Ports and settings are those the service containers had: PostgreSQL on 5432 (user postgres,
# trust), MariaDB on 3306 (root, empty password).
#
# PostgreSQL with a login of its own (the browser and load workflows): SMG_DB_USER, SMG_DB_PASSWORD
# and SMG_DB_NAME become POSTGRES_USER, POSTGRES_PASSWORD and POSTGRES_DB.
#
# Environment for tests: SMG_DB_REGISTRIES (space separated) replaces the registry list,
# SMG_DB_PAUSE the pause between tries (seconds), SMG_DB_WAIT the readiness limit (seconds).

set -u
KIND=${1:-}
# Moodle 5.3 requires PostgreSQL 17 and MariaDB 11.4; the older lines stay on what they are tested with.
case "${MOODLE_BRANCH:-}" in
    MOODLE_503_STABLE) POSTGRES=postgres:17; MARIADB=mariadb:11.4 ;;
    *) POSTGRES=postgres:16; MARIADB=mariadb:10.11 ;;
esac
case "$KIND" in
    postgres) IMAGE=${2:-$POSTGRES}; PORT=5432 ;;
    mariadb) IMAGE=${2:-$MARIADB}; PORT=3306 ;;
    *) echo "usage: start-db.sh <postgres|mariadb> [image]" >&2; exit 2 ;;
esac
REGISTRIES=${SMG_DB_REGISTRIES:-mirror.gcr.io/library public.ecr.aws/docker/library docker.io/library}
PAUSE=${SMG_DB_PAUSE:-5}
WAIT=${SMG_DB_WAIT:-90}
NAME="smg-$KIND"

pulled=''
for registry in $REGISTRIES; do
    ref="$registry/$IMAGE"
    for try in 1 2; do
        echo "pull $ref (try $try)"
        if out=$(docker pull "$ref" 2>&1); then
            pulled=$ref
            break 2
        fi
        echo "  failed: $(printf '%s' "$out" | tail -n 1)"
        [ "$try" = 1 ] && sleep "$PAUSE"
    done
done
if [ -z "$pulled" ]; then
    echo "::error::No registry served $IMAGE (tried: $REGISTRIES). See the lines above for each error."
    exit 1
fi
repo=${pulled%@*}
repo=${repo%:*}
digest=$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$pulled" 2>/dev/null \
    | grep -m 1 "^$repo@" || true)
echo "using $pulled (${digest:-digest unknown})"

docker rm -f "$NAME" > /dev/null 2>&1 || true
if [ "$KIND" = postgres ]; then
    PGUSER=${SMG_DB_USER:-postgres}
    if [ -n "${SMG_DB_USER:-}" ]; then
        set -- -e "POSTGRES_USER=$SMG_DB_USER" -e "POSTGRES_PASSWORD=${SMG_DB_PASSWORD:-}" \
            -e "POSTGRES_DB=${SMG_DB_NAME:-$SMG_DB_USER}"
    else
        set -- -e POSTGRES_USER=postgres -e POSTGRES_HOST_AUTH_METHOD=trust
    fi
    docker run -d --name "$NAME" -p "$PORT:$PORT" "$@" "$pulled" > /dev/null || exit 1
    ready() { docker exec "$NAME" pg_isready -h 127.0.0.1 -U "$PGUSER" > /dev/null 2>&1; }
else
    docker run -d --name "$NAME" -p "$PORT:$PORT" \
        -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 "$pulled" > /dev/null || exit 1
    ready() { docker exec "$NAME" mariadb-admin ping -h 127.0.0.1 -uroot --silent > /dev/null 2>&1; }
fi

waited=0
until ready; do
    if [ "$waited" -ge "$WAIT" ]; then
        echo "::error::$KIND from $pulled did not answer within ${WAIT}s"
        docker logs --tail 50 "$NAME" 2>&1
        exit 1
    fi
    sleep 2
    waited=$((waited + 2))
done
echo "$KIND ready on 127.0.0.1:$PORT after ${waited}s"
