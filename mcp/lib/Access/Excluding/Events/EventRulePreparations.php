<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Events;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Throwable;

/** Closed native preparation composition, outside policy locks; no concrete module, second engine, cached facts or permissive fallback. */
final readonly class EventRulePreparations {
	/** @var array<string,EventRuleNativePreparation> Explicit native providers, with at most one per closed family. */
	private array $providers;

	/** @param list<EventRuleNativePreparation> $preparations Explicit code bindings; an absent family remains unavailable.
	 * @throws PolicyUnavailable Unknown, duplicate or invalid family binding, without private exception chains.
	 */
	public function __construct(array $preparations) {
		try {
			if (!array_is_list($preparations)) { throw new PolicyUnavailable(); }
			$providers = [];
			foreach ($preparations as $provider) {
				if (!$provider instanceof EventRuleNativePreparation) { throw new PolicyUnavailable(); }
				$family = $provider->family();
				if (!in_array($family, ['series', 'occurrence'], true) || isset($providers[$family])) { throw new PolicyUnavailable(); }
				$providers[$family] = $provider;
			}
			$this->providers = $providers;
		} catch (Throwable) { throw new PolicyUnavailable('Native event preparation unavailable'); }
	}

	/** @param string $actorId Enabled session actor, independently revalidated by the native provider.
	 * @param EventRuleSelection $selection Exact selected native source with typed original RID when applicable.
	 * @return EventRuleNativeContext Coherent fresh facts; ownership/classification are supplied only by the native provider.
	 * @throws InvalidArgumentException Uniform native missing/denied selection. @throws PolicyUnavailable Missing binding or indeterminate/incoherent native facts.
	 */
	public function prepare(string $actorId, EventRuleSelection $selection): EventRuleNativeContext {
		try {
			$family = $selection->family();
			if (($family === 'series' && !$selection instanceof PersonalEventSelection)
				|| ($family === 'occurrence' && !$selection instanceof PersonalOccurrenceSelection)) { throw new PolicyUnavailable(); }
			$provider = $this->providers[$family] ?? throw new PolicyUnavailable();
			$context = $provider->prepare($actorId, $selection);
			$base = $selection->baseSelection();
			$rid = $selection instanceof PersonalOccurrenceSelection ? $selection->rid : null;
			if ($context->actorId !== $actorId || $context->uid !== $base->uid || $context->rid?->key() !== $rid?->key()) { throw new PolicyUnavailable(); }
			$personal = EventExclusionIdentity::personal($actorId, $base->uid);
			$key = $rid === null ? $personal->key() : (new OccurrenceExclusionIdentity($personal, $rid))->key();
			if ($context->key() !== $key) { throw new PolicyUnavailable(); }
			return $context;
		} catch (InvalidArgumentException) { throw new InvalidArgumentException('Event selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Native event preparation unavailable'); }
	}
}
