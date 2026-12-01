<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Db\{IdentityKey, PolicyStateMapper};
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use Throwable;

/** Coherent read-only administrative rule views with native enrichment outside the revision window. */
final class CollectionExclusionCatalog {
	public const PAGE_SIZE = 50;
	public const MAX_PAGE = 10000;

	/** @param PolicyStateMapper $state Read-only revision observations on the shared connection.
	 * @param CollectionExclusionConfig $config Exact validated policy document.
	 * @param NativeCollectionResources $native Native collection names/IDs only, with ACL and no MCP filtering.
	 */
	public function __construct(private PolicyStateMapper $state,
		private CollectionExclusionConfig $config, private NativeCollectionResources $native) {}

	/** @param string $actor Authenticated administrator UID. @param int $page Bounded one-based page.
	 * @return array Rule page and its revision; unavailable native names never erase the true persisted rules.
	 */
	public function index(string $actor, int $page = 1): array {
		$this->query($actor, $page, '');
		$snapshot = $this->snapshot();
		$rules = $snapshot['rules'];
		usort($rules, static fn (array $a, array $b): int => ($b['createdAt'] <=> $a['createdAt']) ?: strcmp($a['ruleId'], $b['ruleId']));
		$rows = array_slice($rules, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
		$names = []; $unavailable = false;
		foreach ([['deck.board'], ['calendar.collection', 'calendar.subscription']] as $families) {
			$kinds = array_values(array_intersect($families, array_column($rows, 'kind')));
			if ($kinds === []) { continue; }
			try {
				foreach ($this->native->candidatesForKinds($actor, $kinds) as $candidate) {
					$names[$candidate['kind'] . ':' . $candidate['resourceId']] = $candidate['name'];
				}
			} catch (PolicyUnavailable) { $unavailable = true; }
		}
		$entries = array_map(static function (array $rule) use ($names): array {
			$key = $rule['kind'] . ':' . $rule['resourceId'];
			return ['id' => $rule['ruleId'], 'kind' => $rule['kind'], 'resourceId' => $rule['resourceId'], 'createdAt' => $rule['createdAt'],
				'name' => $names[$key] ?? null, 'found' => array_key_exists($key, $names)];
		}, $rows);
		return ['revision' => $snapshot['revision'], 'entries' => $entries, 'totalRules' => count($rules),
			'page' => $page, 'pageSize' => self::PAGE_SIZE, 'hasMore' => $page * self::PAGE_SIZE < count($rules), 'metadataUnavailable' => $unavailable];
	}

	/** @param string $actor Session administrator. @param string $kind Exact collection family.
	 * @param int $page One-based page. @param string $search At most 100 UTF-8 characters of collection metadata.
	 * @return array Native selector page with the same persisted revision used to mark excluded rows.
	 * @throws PolicyUnavailable On native discovery failure; unlike rule enrichment this is never a partial selector.
	 */
	public function candidates(string $actor, string $kind, int $page = 1, string $search = ''): array {
		$this->query($actor, $page, $search);
		if (!in_array($kind, CollectionIdentity::KINDS, true)) { throw new InvalidArgumentException('Invalid request'); }
		$snapshot = $this->snapshot();
		$excluded = [];
		foreach ($snapshot['rules'] as $rule) { $excluded[$rule['kind'] . ':' . $rule['resourceId']] = true; }
		$items = array_values(array_filter($this->native->candidates($actor, $kind),
			static fn (array $item): bool => $search === '' || mb_stripos($item['name'], $search) !== false));
		usort($items, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['name'], $a['resourceId']]
			<=> [mb_strtolower($b['name']), $b['name'], $b['resourceId']]);
		return ['revision' => $snapshot['revision'], 'items' => array_map(static fn (array $item): array => $item + [
			'excluded' => isset($excluded[$item['kind'] . ':' . $item['resourceId']]),
		], array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE)),
			'page' => $page, 'pageSize' => self::PAGE_SIZE, 'hasMore' => $page * self::PAGE_SIZE < count($items)];
	}

	/** @return array{revision:string,rules:list<array{ruleId:string,kind:string,resourceId:string,createdAt:int}>} One coherent read window; never acquires the write mutex. */
	private function snapshot(): array {
		try {
			for ($attempt = 0; $attempt < 2; ++$attempt) {
				$before = DecimalCounter::validate($this->state->state()['revision'], DecimalCounter::MAX);
				$raw = $this->config->read();
				$after = DecimalCounter::validate($this->state->state()['revision'], DecimalCounter::MAX);
				if ($before === $after) {
					return ['revision' => $after, 'rules' => $raw === null ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['rules']];
				}
			}
		} catch (Throwable) { throw new PolicyUnavailable('Collection exclusion catalog unavailable'); }
		throw new PolicyUnavailable('Collection policy changed during the read');
	}

	/** @param string $actor Session UID. @param int $page One-based page. @param string $search Metadata search text.
	 * @return void Bounds and actor identity are checked before native metadata or policy reads.
	 */
	private function query(string $actor, int $page, string $search): void {
		IdentityKey::user($actor);
		if ($page < 1 || $page > self::MAX_PAGE || !mb_check_encoding($search, 'UTF-8') || str_contains($search, "\0") || mb_strlen($search) > 100) {
			throw new InvalidArgumentException('Invalid request');
		}
	}
}
