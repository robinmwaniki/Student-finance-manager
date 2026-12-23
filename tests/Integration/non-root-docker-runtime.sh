#!/usr/bin/env bash
set -Eeuo pipefail

IMAGE="${SFM_TEST_IMAGE:-student-finance-manager:ci}"
CONTAINER="sfm-non-root-runtime-$$"
HOST_PORT="${SFM_TEST_PORT:-18083}"
BASE_URL="http://127.0.0.1:${HOST_PORT}"

cleanup() {
    local status=$?
    if [[ $status -ne 0 ]]; then
        echo "Non-root container smoke test failed. Container logs follow:" >&2
        docker logs "$CONTAINER" >&2 2>/dev/null || true
    fi
    docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
    exit "$status"
}
trap cleanup EXIT

docker run --detach \
    --name "$CONTAINER" \
    --add-host=host.docker.internal:host-gateway \
    --publish "127.0.0.1:${HOST_PORT}:10000" \
    --env PORT=10000 \
    --env APP_ENV=production \
    --env APP_DEBUG=false \
    --env APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' \
    --env APP_URL="$BASE_URL" \
    --env LOG_CHANNEL=stderr \
    --env DB_CONNECTION=pgsql \
    --env DB_HOST=host.docker.internal \
    --env DB_PORT=5432 \
    --env DB_DATABASE=student_finance_test \
    --env DB_USERNAME=student_finance \
    --env DB_PASSWORD=student_finance_test_password \
    --env SESSION_DRIVER=file \
    --env CACHE_STORE=file \
    --env QUEUE_CONNECTION=sync \
    --env MAIL_MAILER=log \
    --env RUN_MIGRATIONS=false \
    "$IMAGE" >/dev/null

for attempt in $(seq 1 30); do
    if curl --silent --show-error --fail "$BASE_URL/up" --output /dev/null; then
        break
    fi
    if [[ "$attempt" -eq 30 ]]; then
        echo "Container did not serve the Laravel health endpoint." >&2
        exit 1
    fi
    sleep 2
done

CONTAINER_UID="$(docker exec "$CONTAINER" id -u)"
if [[ "$CONTAINER_UID" != "33" ]]; then
    echo "Container default user has UID $CONTAINER_UID; expected www-data (33)." >&2
    exit 1
fi

PROCESS_LIST="$(docker top "$CONTAINER" -eo pid,uid,args)"
if ! awk 'NR > 1 && $2 != 33 { print "Unexpected non-www-data process: " $0 > "/dev/stderr"; failed = 1 } END { exit failed }' <<< "$PROCESS_LIST"; then
    echo "One or more container processes are running outside the www-data UID." >&2
    exit 1
fi

echo "PASS: Laravel /up returned HTTP 200."
echo "PASS: container default user and every running process use UID 33 (www-data)."
