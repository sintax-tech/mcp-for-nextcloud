#!/bin/sh
# SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
# SPDX-License-Identifier: AGPL-3.0-or-later
# News part of the official harness: SHA-pinned release, isolated users and native mapper seed. No engine lifecycle.
set -eu
NC=${MCP_IT_NC_NAME:-mcp-it-nextcloud}
WORK="${RUNNER_TEMP:?}/mcp-it"
case "${MCP_IT_NC:?}" in
	34) DEFAULT_VERSION=28.7.0 ;;
	35) DEFAULT_VERSION=29.0.0 ;;
	*) echo 'No News runtime pin for this cell' >&2; exit 2 ;;
esac
VERSION=${MCP_IT_NEWS_RELEASE:-$DEFAULT_VERSION}
case "$MCP_IT_NC:$VERSION" in
	34:28.7.0) SHA=aaeadd2c018aa2d8e5844309d5c754ae8ba47067f06f87a0f82afe5af257dff8 ;;
	34:29.0.0|35:29.0.0) SHA=e51d400e5712b5dc65d3499ab2752e89f03c50f7cfca25cede0e81db92c4b89a ;;
	*) echo "No News release pinned as MCP_IT_NEWS_RELEASE=$VERSION for Nextcloud $MCP_IT_NC; leave it unset for $DEFAULT_VERSION" >&2; exit 2 ;;
esac

sha256_check() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum -c -
	else
		shasum -a 256 -c -
	fi
}

occ() {
	docker exec -u www-data "$NC" php /var/www/html/occ "$@"
}

case "${1:-}" in
	check) ;;
	provision)
		mkdir -p "$WORK/tools"
		if [ -n "${MCP_IT_NEWS_ARCHIVE:-}" ]; then
			cp "$MCP_IT_NEWS_ARCHIVE" "$WORK/tools/news.tar.gz"
		else
			curl -fsSL "https://github.com/nextcloud/news/releases/download/$VERSION/news.tar.gz" -o "$WORK/tools/news.tar.gz"
		fi
		echo "$SHA  $WORK/tools/news.tar.gz" | sha256_check
		docker exec -u www-data "$NC" tar -xzf /mcp-it-tools/news.tar.gz -C /var/www/html/custom_apps
		occ app:enable news
		actual=$(occ config:app:get news installed_version)
		[ "$actual" = "$VERSION" ] || { echo "Unexpected installed News $actual" >&2; exit 1; }
		password=$(openssl rand -hex 24)
		for uid in owner other denied; do
			docker exec -u www-data -e OC_PASS="$password" "$NC" php /var/www/html/occ user:add --password-from-env "mcp-it-news-$uid"
		done
		docker exec -u www-data -e NEXTCLOUD_ROOT=/var/www/html "$NC" php /mcp-it-src/mcp/tests/Integration/ci/news/seed.php /tmp/mcp-it-news-scene.json
		docker exec -u www-data "$NC" test -s /tmp/mcp-it-news-scene.json
		;;
	test-env)
		printf '%s\n' -e 'MCP_IT_WITH_NEWS=1' -e "MCP_IT_NEWS_VERSION=$VERSION" -e 'MCP_IT_NEWS_SCENE=/tmp/mcp-it-news-scene.json'
		;;
	*)
		echo 'Usage: cell.sh <check|provision|test-env>' >&2
		exit 2
		;;
esac
