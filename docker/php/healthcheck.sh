#!/bin/sh
# Healthcheck of the `app` service: healthy only after the entrypoint bootstrap finished
# (marker written right before php-fpm starts) and php-fpm accepts connections on port 9000.
set -e

test -f /tmp/app-bootstrapped

exec php -r '$socket = @fsockopen("127.0.0.1", 9000, $errorCode, $errorMessage, 2); exit($socket === false ? 1 : 0);'
