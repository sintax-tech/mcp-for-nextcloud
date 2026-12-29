#!/bin/sh
# SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
# SPDX-License-Identifier: AGPL-3.0-or-later
# Source-only check of the app releases a cell asks for; never starts an engine, downloads or installs anything.

. "$CI_DIR/tables/release.sh"

# check_cell_release <app> <1 when the cell has the app> <release asked for>: whether the cell script of the app has a pin for it.
check_cell_release() {
	[ "$2" != 1 ] && [ -z "$3" ] || MCP_IT_NC="${MCP_IT_NC:-}" MCP_IT_DB="${MCP_IT_DB:-}" RUNNER_TEMP="${RUNNER_TEMP:-/nonexistent}" \
		sh "$CI_DIR/$1/cell.sh" check
}

# check_releases: whether every app the cell has, or asks for a release of, has one that is pinned. It runs before anything is
# started. Mail and the apps of every cell have one fixed pin and no variable.
check_releases() {
	check_release || return 1
	check_cell_release forms "${MCP_IT_WITH_FORMS:-0}" "${MCP_IT_FORMS_ANALYSIS_PIN:-}" || return 1
	check_cell_release polls "${MCP_IT_WITH_POLLS:-0}" '' || return 1
	check_cell_release collectives "${MCP_IT_WITH_COLLECTIVES:-0}" "${MCP_IT_COLLECTIVES_RELEASE:-}" || return 1
	check_cell_release news "${MCP_IT_WITH_NEWS:-0}" "${MCP_IT_NEWS_RELEASE:-}" || return 1
}
