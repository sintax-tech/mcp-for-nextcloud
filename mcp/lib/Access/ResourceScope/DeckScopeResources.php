<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

/**
 * The native enumeration source of the Deck family (boards of a target user, by id and title only), declared here
 * and bound by the Deck module's Registration (SC-DK). Without that binding the Deck scope cannot be administered.
 */
interface DeckScopeResources extends ScopeResourceSource {
}
