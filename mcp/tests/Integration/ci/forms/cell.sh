#!/bin/sh
# SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
# SPDX-License-Identifier: AGPL-3.0-or-later
# Opt-in Forms stage of the official harness. Installs a SHA-checked pinned release, creates only synthetic actors,
# and seeds through the official OCS API. It never owns the engine lifecycle.
set -eu
NC=${MCP_IT_NC_NAME:-mcp-it-nextcloud}
WORK="${RUNNER_TEMP:?}/mcp-it"
# FM-48g proves the 5.4 and 5.5 exporters on the same NC35 image. The usual CI pins remain the defaults.
case "${MCP_IT_FORMS_ANALYSIS_PIN:-}" in
 5.4.6)
  [ "$MCP_IT_NC" = 35 ] || { echo 'MCP_IT_FORMS_ANALYSIS_PIN requires NC35' >&2; exit 2; }
  VERSION=5.4.6; SHA=a1e756fc77ee4302e2c609d7f97f21fa4b6f173c76b77585fa957f3ceebd2f60
  ;;
 '')
  case "$MCP_IT_NC:${MCP_IT_DB:-}" in
   35:sqlite) VERSION=5.4.1; SHA=9cfc3776721fce1b284f57ec4a9e165c75927adbb5f06d5b5bfddd14a8f0b42e ;;
   35:*) VERSION=5.5.2; SHA=5edbb06ecce6b8b87683c71e90d438149760bb74b02aa0ddcb66617aafcc2032 ;;
   34:*) VERSION=5.4.2; SHA=c12cc4e05dd9c41cfee8df75a8cc0f759e9a95169fefabd617713a934da7943a ;;
   *) echo 'No Forms cell pinned for this server' >&2; exit 2 ;;
  esac
  ;;
 *) echo "No Forms release pinned as MCP_IT_FORMS_ANALYSIS_PIN=$MCP_IT_FORMS_ANALYSIS_PIN; use 5.4.6, or leave it unset for the default of the cell" >&2; exit 2 ;;
esac
# occ: execute PHP only in the disposable server as its web user.
occ() { docker exec -u www-data "$NC" php /var/www/html/occ "$@"; }
# provision: obtain the pinned official archive and verify its checksum before installation.
provision() {
 archive="$WORK/tools/forms-v$VERSION.tar.gz"
 sh "$(dirname "$0")/archive.sh" "$VERSION" "$SHA" "$archive"
 docker exec -u www-data "$NC" tar -xzf "/mcp-it-tools/forms-v$VERSION.tar.gz" -C /var/www/html/custom_apps
 occ app:enable forms
 actual=$(occ config:app:get forms installed_version)
 [ "$actual" = "$VERSION" ] || { echo "Unexpected installed Forms $actual" >&2; exit 1; }
 password=$(openssl rand -hex 24)
 for uid in mcp-it-forms-owner mcp-it-forms-reader mcp-it-forms-editor mcp-it-forms-outside; do
  docker exec -u www-data -e OC_PASS="$password" "$NC" php /var/www/html/occ user:add --password-from-env "$uid"
 done
 occ group:add mcp-it-forms-group
 occ group:adduser mcp-it-forms-group mcp-it-forms-reader
 docker exec -u www-data -e NEXTCLOUD_ROOT=/var/www/html "$NC" php /mcp-it-src/mcp/tests/Integration/ci/forms/seed.php
 docker exec -u www-data -e NEXTCLOUD_ROOT=/var/www/html "$NC" php /mcp-it-src/mcp/tests/Integration/ci/forms/results-seed.php
}
case "${1:-}" in
 check) ;;
 provision) provision ;;
 test-env) printf '%s\n' -e MCP_IT_WITH_FORMS=1 -e "MCP_IT_FORMS_VERSION=$VERSION" ;;
 *) echo 'Usage: forms/cell.sh check|provision|test-env' >&2; exit 2 ;;
esac
