#!/usr/bin/env bash
set -euo pipefail
php -S 127.0.0.1:8080 -t webroot &
php -S 127.0.0.1:8090 -t server &
wait
