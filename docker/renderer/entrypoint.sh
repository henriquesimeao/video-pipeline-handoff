#!/bin/sh
set -e

# Points HyperFrames (render and snapshot) at the pinned chrome-headless-shell installed in the image,
# never at a system Chromium (Debian's arm64 build crashes, hyperframes issue #2039).
if [ -z "${PRODUCER_HEADLESS_SHELL_PATH:-}" ] && [ -s /opt/headless-shell-path ]; then
    PRODUCER_HEADLESS_SHELL_PATH=$(cat /opt/headless-shell-path)
    export PRODUCER_HEADLESS_SHELL_PATH
fi

if [ -z "${PUPPETEER_EXECUTABLE_PATH:-}" ] && [ -n "${PRODUCER_HEADLESS_SHELL_PATH:-}" ]; then
    PUPPETEER_EXECUTABLE_PATH=$PRODUCER_HEADLESS_SHELL_PATH
    export PUPPETEER_EXECUTABLE_PATH
fi

exec "$@"
