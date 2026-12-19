#!/usr/bin/env bash
# Starts the app in Docker and runs tests/test_qr.py against it.
# Also fails if PHP logged any error, warning or deprecation meanwhile.
# Builds the app from the repository Dockerfile, or set IMAGE to test an existing image.
# Set PHP_VERSION to build with another PHP version, e.g. the oldest supported one:
#   PHP_VERSION=8.3.38 tests/run.sh
# Arguments select tests, e.g. tests/run.sh PayloadTest or tests/run.sh PayloadTest.test_header
set -euo pipefail
cd "$(dirname "$0")/.."

name=square-test-$$
image=${IMAGE:-square-test${PHP_VERSION:+-$PHP_VERSION}}

if [ -z "${IMAGE:-}" ]; then
    docker build ${PHP_VERSION:+--build-arg PHP_VERSION="$PHP_VERSION"} -t "$image" .
fi
docker build -q -t square-test-runner tests >/dev/null

cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$name" >/dev/null
docker run -d --name "$name" --network "$name" "$image" >/dev/null
# test-only endpoint for LzmaTest, it exists in this container only
docker cp -q tests/lzma_compress.php "$name":/var/www/html/test-lzma-compress.php
echo "Testing $image with PHP $(docker exec "$name" php -r 'echo PHP_VERSION;')"
docker run --rm --network "$name" -e BASE_URL="http://$name" square-test-runner "$@"

# PHP errors, warnings and deprecations go to the Apache error log (the container's stderr).
# With display_errors on they are printed instead, and phpqrcode captures them into errors.txt.
errors=$(
    docker logs "$name" 2>&1 | grep -o '\] PHP .*' | cut -c3- || true
    docker exec "$name" cat /var/log/phpqrcode/errors.txt 2>/dev/null \
        | sed -E 's/<[^>]*>//g; s/^[0-9-]+ [0-9:]+: //' || true
)
errors=$(printf '%s\n' "$errors" | grep -v '^\s*$' || true)
if [ -n "$errors" ]; then
    echo "FAILED: PHP logged errors during the tests (most frequent first):" >&2
    printf '%s\n' "$errors" | sort | uniq -c | sort -rn | head -10 >&2 || true
    exit 1
fi
