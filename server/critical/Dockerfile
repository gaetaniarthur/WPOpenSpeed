# WP OpenSpeed critical CSS generator. A THROWAWAY container, created by server/bin/wp-openspeed-critical for each
# run; it never stays up. Debian's Chromium (signed package, pinned version), Node and the dependencies from
# package-lock.json (integrity checked by npm ci). esbuild is the same binary as the minifier: its sha256 is checked.
FROM node:24-bookworm-slim@sha256:f3690d9da7fcdea20facb2f14f08cbd0f6e442164d8b4bae44f11e850597b48f

# Debian replaces old Chromium builds in its security archive: when this exact version is gone, build with
# --build-arg CHROMIUM_VERSION=<the current one> (apt-cache policy chromium-headless-shell).
ARG CHROMIUM_VERSION=156.0.8078.149-1~deb12u1
RUN apt-get update \
 && apt-get install -y --no-install-recommends "chromium-headless-shell=${CHROMIUM_VERSION}" fonts-liberation \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/wp-openspeed-critical
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund \
 && echo "e1698a3d5c6c0798fee4fd3b5cc816651f460c63d390a7a26ea4beb0b1884100  node_modules/@esbuild/linux-x64/bin/esbuild" | sha256sum -c - \
 && npm cache clean --force
COPY wp-openspeed-critical.mjs ./

# Never root. The effective uid comes from the host (--user); HOME in /tmp (read-only filesystem, /tmp is a tmpfs).
ENV HOME=/tmp NODE_ENV=production OPENSPEED_CHROME=/usr/lib/chromium/chromium-headless-shell
USER 65534:65534
ENTRYPOINT ["node", "/opt/wp-openspeed-critical/wp-openspeed-critical.mjs"]

# Cleanup jobs can exclude these short-lived workers with label!=wp-openspeed.keep=1.
LABEL wp-openspeed.keep="1"
