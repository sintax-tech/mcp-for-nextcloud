<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use InvalidArgumentException;
use JsonException;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IAppConfig;
use stdClass;
use Throwable;

/** Reads only the administrative collection rules; no content, user preferences or native mutations. */
final class CollectionExclusionStore implements CollectionExclusions {
	public const CONFIG_KEY = 'excluded_collections';
	private const EMPTY_DOCUMENT = '{"v":1,"rules":[]}';

	/** @param IAppConfig $config Official app configuration bound to the policy transaction connection. */
	public function __construct(private IAppConfig $config) {
	}

	/** {@inheritDoc} */
	public function snapshot(): array {
		return self::identities($this->read());
	}

	/**
	 * @param CollectionIdentity $identity Current native collection, including its regular/subscription kind.
	 * @return bool Whether a valid current document denies this collection.
	 * @throws PolicyUnavailable On stale-cache risk, unavailable storage or any invalid document.
	 */
	public function excludes(CollectionIdentity $identity): bool {
		return isset($this->snapshot()[$identity->key()]);
	}

	/** @param array<string,true> $snapshot Complete validated snapshot, without further storage access.
	 * @param string ...$kinds Supported families to match. @return bool Whether any family has a deny rule.
	 * @throws InvalidArgumentException For an unsupported family.
	 */
	public static function hasKind(array $snapshot, string ...$kinds): bool {
		foreach ($kinds as $kind) {
			if (!in_array($kind, CollectionIdentity::KINDS, true)) { throw new InvalidArgumentException('Invalid collection kind'); }
			foreach ($snapshot as $key => $_) { if (str_starts_with($key, $kind . ':')) { return true; } }
		}
		return false;
	}

	/** @return string Current complete document, never a cached permissive snapshot.
	 * @throws PolicyUnavailable When official cache invalidation or storage fails.
	 */
	private function read(): string {
		try {
			$this->config->clearCache(false);
			return $this->config->getValueString('mcp', self::CONFIG_KEY, self::EMPTY_DOCUMENT, true);
		} catch (Throwable) { throw new PolicyUnavailable('Collection exclusion policy unavailable'); }
	}

	/**
	 * @param string $raw Complete snapshot shared by runtime admission and receipt validation; absent key is supplied as the empty document.
	 * @return array<string, true> Typed identity set, only after validating the entire document.
	 * @throws PolicyUnavailable When malformed, including duplicate IDs or unexpected metadata.
	 */
	public static function identities(string $raw): array {
		try {
			// Preserve object/list distinctions: an empty JSON object is not an empty rule list.
			$document = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
			if (!$document instanceof stdClass || !self::hasFields($document, ['v', 'rules'])
				|| $document->v !== 1 || !is_array($document->rules)) {
				throw new InvalidArgumentException();
			}
			$identities = [];
			$ruleIds = [];
			foreach ($document->rules as $rule) {
				if (!$rule instanceof stdClass || !self::hasFields($rule, ['ruleId', 'kind', 'resourceId', 'createdAt'])
					|| !is_string($rule->ruleId) || $rule->ruleId === '' || preg_match('/[\x00-\x20\x7f]/', $rule->ruleId)
					|| !is_string($rule->kind) || !is_string($rule->resourceId)
					|| !is_int($rule->createdAt) || $rule->createdAt < 0) {
					throw new InvalidArgumentException();
				}
				$key = (new CollectionIdentity($rule->kind, $rule->resourceId))->key();
				if (isset($identities[$key]) || isset($ruleIds[$rule->ruleId])) {
					throw new InvalidArgumentException();
				}
				$identities[$key] = true;
				$ruleIds[$rule->ruleId] = true;
			}
			return $identities;
		} catch (JsonException|InvalidArgumentException) {
			throw new PolicyUnavailable('Collection exclusion policy unavailable');
		}
	}

	/**
	 * @param stdClass $object JSON object, never a coerced list.
	 * @param list<string> $fields Exact versioned field names, excluding any native content.
	 * @return bool Whether there are neither missing nor unknown fields.
	 */
	private static function hasFields(stdClass $object, array $fields): bool {
		$actual = array_keys(get_object_vars($object));
		sort($actual);
		sort($fields);
		return $actual === $fields;
	}
}
