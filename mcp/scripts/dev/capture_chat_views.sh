#!/bin/sh
# SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
# SPDX-License-Identifier: AGPL-3.0-or-later
# Usage: DOCKER_CONTEXT=colima sh mcp/scripts/dev/capture_chat_views.sh [--1.7.1|--mail|--talk|--my-day]
set -eu

repo=$(CDPATH='' cd -- "$(dirname "$0")/../../.." && pwd)
version=1.7.0
case "${1:-}" in
    --1.7.1|--mail|--talk|--my-day) version=1.7.1 ;;
esac
output="$repo/docs/images/$version"
mkdir -p "$output"

# Pin the browser image, its Linux fonts and the architecture for repeatable rasterization.
image='mcr.microsoft.com/playwright:v1.56.1-noble@sha256:f1e7e01021efd65dd1a2c56064be399f3e4de00fd021ac561325f2bfbb2b837a'
docker run --rm --init --platform linux/arm64 --user "$(id -u):$(id -g)" --env HOME=/tmp \
    --mount "type=bind,src=$repo,dst=/repo,readonly" --mount "type=bind,src=$output,dst=/output" \
    "$image" sh -eu -c '
        npm install --prefix /tmp/capture --no-save --no-package-lock --no-audit --no-fund --ignore-scripts \
            playwright-core@1.56.1 pngjs@7.0.0
        NODE_PATH=/tmp/capture/node_modules node /repo/mcp/scripts/dev/capture_chat_views.cjs /output "$@"
    ' sh "$@"
