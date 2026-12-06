# syntax=docker/dockerfile:1
#
# Renderer service (decisions 16, 70, 79, 102): Node 22 + HyperFrames + Remotion + chrome-headless-shell + FFmpeg 8.
# Reproduces the relevant steps of the official HyperFrames image
# (heygen-com/hyperframes, packages/cli/src/docker/Dockerfile.render), with these changes:
#   - browsers go to /opt (the official image uses /root/.cache, unreadable by the non-root user below);
#   - Debian's `chromium` package is not installed (its arm64 build crashes, issue #2039; the pinned
#     headless shell is used for both render and snapshot);
#   - hyperframes comes from renderer/package-lock.json (`npm ci` into /opt/renderer-modules, every transitive
#     dependency pinned by integrity hash) instead of `npm install -g`;
#   - runs as a non-root user with the same UID/GID as the PHP image, so files in the `media` volume match.
# Remotion (decision 102): remotion, @remotion/renderer, react, react-dom from the same lockfile (its compositor
# binary is the lockfile's optional @remotion/compositor-linux-<arch>-gnu package); the templates in
# renderer/remotion are bundled in the `remotion-bundle` stage with @remotion/bundler (a devDependency, never in
# the final image) into /opt/remotion-bundle. Renders use the pinned headless shell below and work offline.
# Bump together: the hyperframes version in renderer/package.json + package-lock.json
# (`docker compose run --rm --no-deps renderer node bin/print-lockfile.mjs > renderer/package-lock.json`),
# HYPERFRAMES_VERSION, REMOTION_VERSION (all five Remotion/React packages are pinned in package.json),
# PLAYWRIGHT_VERSION, PUPPETEER_BROWSERS_VERSION, the headless-shell version, GSAP_VERSION,
# the FFmpeg URLs/SHA-256 and the base image digest. @lottiefiles/dotlottie-web (decision 107) and three (T24b) are
# bumped in package.json + package-lock.json together with renderer/vendor.lock.json (version and the sha256 of their files).
#
# Accepted risk: the chrome-headless-shell archive is downloaded by playwright-core (arm64) or
# @puppeteer/browsers (amd64) over HTTPS from the vendors' CDNs at a pinned version, but its checksum is not
# verified here (neither tool publishes one we could pin). The installer packages themselves are pinned.
# Digest resolved by BuildKit for this tag on 05/12/2026 (`docker compose build renderer` log, FROM step).
FROM node:22.23.5-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS base

ARG HYPERFRAMES_VERSION=0.10.15
ARG PLAYWRIGHT_VERSION=1.61.1
# Same version as hyperframes' own dependency in renderer/package-lock.json.
ARG PUPPETEER_BROWSERS_VERSION=3.3.1
ARG CHROME_HEADLESS_SHELL_VERSION=158.0.8127.88
# Set by BuildKit from --platform; selects the FFmpeg build and the headless-shell source.
ARG TARGETARCH
ARG UID=1000
ARG GID=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates curl unzip xz-utils \
        libgbm1 libnss3 libatk-bridge2.0-0 libdrm2 libxcomposite1 \
        libxdamage1 libxrandr2 libcups2 libasound2 libpangocairo-1.0-0 \
        libxshmfence1 libgtk-3-0 libxkbcommon0 \
        fonts-liberation fonts-noto-color-emoji fonts-noto-cjk fonts-noto-core \
        fonts-noto-extra fonts-noto-ui-core fonts-freefont-ttf fonts-dejavu-core \
        fonts-inter \
        fontconfig \
    && rm -rf /var/lib/apt/lists/* && apt-get clean && fc-cache -f

# Static FFmpeg BtbN n8.0.1, pinned per arch by SHA-256 (same values as the official image).
ARG FFMPEG_RELEASE=https://github.com/BtbN/FFmpeg-Builds/releases/download/autobuild-2026-02-28-12-59
ARG FFMPEG_BUILD=ffmpeg-n8.0.1-66-g27b8d1a017
ARG FFMPEG_SHA256_AMD64=26d2ecd0cefba99f9d1ea92252a3a4f743a58df4c1c3cf9f8bbaaa40b1fca5b0
ARG FFMPEG_SHA256_ARM64=d72cc324cb65dd92a9ffe699cc95ccbacfef4def8d3ad9fe2b5164a6a71b9595
RUN case "$TARGETARCH" in \
        amd64) FF_ARCH=linux64; FF_SHA256="$FFMPEG_SHA256_AMD64" ;; \
        arm64) FF_ARCH=linuxarm64; FF_SHA256="$FFMPEG_SHA256_ARM64" ;; \
        *) echo "unsupported TARGETARCH '$TARGETARCH'" >&2; exit 1 ;; \
    esac \
    && curl -fsSL -o /tmp/ffmpeg.tar.xz "$FFMPEG_RELEASE/$FFMPEG_BUILD-$FF_ARCH-gpl-8.0.tar.xz" \
    && echo "$FF_SHA256  /tmp/ffmpeg.tar.xz" | sha256sum -c - \
    && tar -xJf /tmp/ffmpeg.tar.xz -C /usr/local/bin --strip-components=2 --wildcards '*/bin/ffmpeg' '*/bin/ffprobe' \
    && rm /tmp/ffmpeg.tar.xz \
    && ffmpeg -version | grep -F "ffmpeg version ${FFMPEG_BUILD#ffmpeg-}" \
    && ffprobe -version | grep -F "ffprobe version ${FFMPEG_BUILD#ffmpeg-}"

# Pinned chrome-headless-shell (BeginFrame capture, frames streamed to FFmpeg):
#   amd64 -> chrome-for-testing via @puppeteer/browsers; arm64 -> Playwright's linux-arm64 headless shell.
# The resolved binary path is written to /opt/headless-shell-path; the entrypoint exports it.
ENV PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright
RUN if [ "$TARGETARCH" = "amd64" ]; then \
        npx --yes "@puppeteer/browsers@${PUPPETEER_BROWSERS_VERSION}" install "chrome-headless-shell@${CHROME_HEADLESS_SHELL_VERSION}" --path /opt/puppeteer; \
    else \
        npx --yes "playwright-core@${PLAYWRIGHT_VERSION}" install chromium-headless-shell; \
    fi \
    && SHELL_PATH=$(find /opt/puppeteer /opt/ms-playwright \
        \( -name "chrome-headless-shell" -o -name "headless_shell" \) -type f 2>/dev/null | head -1) \
    && if [ -z "$SHELL_PATH" ]; then \
        echo "ERROR: chrome-headless-shell not found for ${TARGETARCH}" >&2; exit 1; \
    fi \
    && printf '%s' "$SHELL_PATH" > /opt/headless-shell-path \
    && for dir in /opt/puppeteer /opt/ms-playwright; do \
        if [ -d "$dir" ]; then chmod -R a+rX "$dir"; fi; \
    done \
    && "$SHELL_PATH" --version \
    && rm -rf /root/.npm

# --- Remotion bundle (decision 102): built here with the devDependency @remotion/bundler, copied into the final
# image below. Only the Remotion sources and the template files they are generated from are copied (the shared
# CSS they import and the HTML templates whose <style> blocks become src/templates.css), so other source changes
# do not rebuild it. remotion/build.mjs writes bundle.json (Remotion version, bundle hash, SHA-256 of the sources).
# The bundle is built twice and the two bundle hashes must be equal (T16d L4): a non-reproducible bundle would
# make the Laravel scene hashes (which include `remotion_bundle`) change on every image rebuild.
FROM base AS remotion-bundle
COPY renderer/package.json renderer/package-lock.json /opt/renderer-modules/
RUN cd /opt/renderer-modules \
    && npm ci --no-audit --no-fund \
    && rm -rf /root/.npm
COPY renderer/remotion /srv/renderer/remotion
COPY renderer/templates/hyperframes/_shared/scene.css /srv/renderer/templates/hyperframes/_shared/scene.css
COPY renderer/templates/hyperframes/image_motion/landscape/index.html /srv/renderer/templates/hyperframes/image_motion/landscape/index.html
COPY renderer/templates/hyperframes/timeline/landscape/index.html /srv/renderer/templates/hyperframes/timeline/landscape/index.html
COPY renderer/templates/hyperframes/labeled_diagram/landscape/index.html /srv/renderer/templates/hyperframes/labeled_diagram/landscape/index.html
COPY renderer/templates/hyperframes/narrator_card/landscape/index.html /srv/renderer/templates/hyperframes/narrator_card/landscape/index.html
COPY renderer/templates/hyperframes/character_clip/landscape/index.html /srv/renderer/templates/hyperframes/character_clip/landscape/index.html
RUN REMOTION_MODULES_DIR=/opt/renderer-modules node /srv/renderer/remotion/build.mjs /opt/remotion-bundle \
    && REMOTION_MODULES_DIR=/opt/renderer-modules node /srv/renderer/remotion/build.mjs /tmp/remotion-bundle-again \
    && node -e 'const read = (dir) => require(dir + "/bundle.json"); const a = read("/opt/remotion-bundle"), b = read("/tmp/remotion-bundle-again"); if (a.bundle_sha256 !== b.bundle_sha256 || a.source_sha256 !== b.source_sha256) { console.error("remotion bundle is not reproducible:", a.bundle_sha256, b.bundle_sha256); process.exit(1); } console.log("remotion bundle reproducible:", a.bundle_sha256);' \
    && rm -rf /tmp/remotion-bundle-again \
    && test -s /opt/remotion-bundle/index.html \
    && test -s /opt/remotion-bundle/bundle.json \
    && chmod -R a+rX /opt/remotion-bundle

# --- Final image.
FROM base

ARG HYPERFRAMES_VERSION=0.10.15
ARG UID=1000
ARG GID=1000

# hyperframes, Remotion and every dependency exactly as in renderer/package-lock.json (integrity-checked by
# npm ci; devDependencies left out). GSAP for the compositions comes from the copy vendored inside the pinned
# hyperframes package (no CDN at render time). The server writes it into each composition folder as
# `_vendor/gsap.min.js`.
ARG GSAP_VERSION=3.15.0
ARG REMOTION_VERSION=4.0.548
COPY renderer/package.json renderer/package-lock.json /opt/renderer-modules/
RUN cd /opt/renderer-modules \
    && npm ci --omit=dev --no-audit --no-fund \
    && chmod -R a+rX /opt/renderer-modules \
    && test "$(/opt/renderer-modules/node_modules/.bin/hyperframes --version)" = "${HYPERFRAMES_VERSION}" \
    && test "$(node -p 'require("/opt/renderer-modules/node_modules/@remotion/renderer/package.json").version')" = "${REMOTION_VERSION}" \
    && test -n "$(find /opt/renderer-modules/node_modules/@remotion -maxdepth 1 -name 'compositor-linux-*-gnu')" \
    && test ! -e /opt/renderer-modules/node_modules/@remotion/bundler \
    && mkdir -p /opt/renderer-vendor \
    && cp "/opt/renderer-modules/node_modules/hyperframes/dist/vendor/npm/gsap@${GSAP_VERSION}/dist/gsap.min.js" /opt/renderer-vendor/gsap.min.js \
    && chmod -R a+rX /opt/renderer-vendor \
    && rm -rf /root/.npm
# dotLottie for the `lottie` template (decision 107): dist/index.js, dist/dotlottie-player.wasm and LICENSE of the
# @lottiefiles/dotlottie-web installed above (pinned in package.json + lockfile), checked against the sha256 values of
# renderer/vendor.lock.json and copied to /opt/renderer-vendor/dotlottie/ with a manifest.json. The service writes them
# into a lottie composition as `_vendor/dotlottie/` and reports the version in /health (`dotlottie`).
# three.js for `generated_animation` pages (decision 110, T24b): build/three.module.js, build/three.core.js and LICENSE
# of `three` (pinned to the T21 version, 0.187.0), checked the same way and copied to /opt/renderer-vendor/three/; the
# service writes them as `_vendor/three/` and reports the version in /health (`three`).
COPY renderer/vendor.lock.json renderer/bin/install-vendor.mjs /opt/renderer-build/
COPY renderer/lib/vendor.mjs /opt/renderer-build/lib/vendor.mjs
RUN mkdir -p /opt/renderer-build/bin \
    && mv /opt/renderer-build/install-vendor.mjs /opt/renderer-build/bin/install-vendor.mjs \
    && node /opt/renderer-build/bin/install-vendor.mjs /opt/renderer-build/vendor.lock.json /opt/renderer-modules /opt/renderer-vendor \
    && test -s /opt/renderer-vendor/dotlottie/index.js \
    && test -s /opt/renderer-vendor/dotlottie/dotlottie-player.wasm \
    && test -s /opt/renderer-vendor/three/three.module.js \
    && test -s /opt/renderer-vendor/three/three.core.js \
    && chmod -R a+rX /opt/renderer-vendor \
    && rm -rf /opt/renderer-build
ENV PATH=/opt/renderer-modules/node_modules/.bin:$PATH \
    REMOTION_MODULES_DIR=/opt/renderer-modules \
    REMOTION_BUNDLE_DIR=/opt/remotion-bundle \
    DOTLOTTIE_DIR=/opt/renderer-vendor/dotlottie \
    THREE_DIR=/opt/renderer-vendor/three

# No telemetry and no update checks: the service has no business calling out (decision 79).
ENV CONTAINER=true \
    PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true \
    NODE_ENV=production \
    HYPERFRAMES_NO_TELEMETRY=1 \
    HF_CLI_TELEMETRY_DISABLED=1 \
    DO_NOT_TRACK=1 \
    HYPERFRAMES_NO_UPDATE_CHECK=1 \
    GSAP_FILE=/opt/renderer-vendor/gsap.min.js \
    MEDIA_ROOT=/var/www/html/storage/app/private \
    RENDERER_PORT=8080

COPY docker/renderer/entrypoint.sh /usr/local/bin/renderer-entrypoint

# Same UID/GID as the PHP image (media volume permissions). -o allows reusing an id (node is 1000).
RUN groupadd -o -g "${GID}" renderer \
    && useradd -o -m -u "${UID}" -g "${GID}" -s /bin/sh renderer \
    && chmod 0755 /usr/local/bin/renderer-entrypoint \
    && mkdir -p /srv/renderer /var/www/html/storage/app/private \
    && chown -R renderer:renderer /srv/renderer /var/www/html

# The Remotion bundle lives outside /srv/renderer: compose bind-mounts the checkout's renderer/ over that folder.
# Modes are set in the bundle stage (a chmod here would copy the 43 MB into another layer).
COPY --from=remotion-bundle /opt/remotion-bundle /opt/remotion-bundle

WORKDIR /srv/renderer
COPY --chown=renderer:renderer renderer/ /srv/renderer/

USER renderer

EXPOSE 8080
ENTRYPOINT ["renderer-entrypoint"]
CMD ["node", "server.mjs"]
