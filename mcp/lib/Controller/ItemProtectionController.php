<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\AdministrativeItemRule;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\ItemProtectionDirectory;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Administrative item protections (UI-SC, Data protection tab): opaque entries, rules added by the identifier the owner
 * supplies, removal and undo. Admin-only and CSRF-protected (no attribute lowers either). Every answer is projected to
 * id, type, rule count and rule creation, whatever the directory returned, and nothing about an item reaches a refusal
 * or the log: the account of a personal mark, titles, item dates, UIDs and RIDs never leave the server.
 */
class ItemProtectionController extends Controller {
	/** The only fields of an entry an administrator receives. */
	private const ENTRY_FIELDS = ['id' => true, 'type' => true, 'rules' => true, 'createdAt' => true];

	/**
	 * @param string $appName app id
	 * @param IRequest $request current request
	 * @param ItemProtectionDirectory $directory opaque protections (EX-2 facade)
	 * @param IUserSession $userSession the signed-in administrator
	 * @param LoggerInterface $logger receives the route and the refusal class only
	 * @param ItemProtectionAvailability $availability Joint code activation gate, evaluated only after native session admission.
	 * @return void No value is returned.
	 */
	public function __construct(string $appName, IRequest $request, private ItemProtectionDirectory $directory,
		private IUserSession $userSession, private LoggerInterface $logger, private ItemProtectionAvailability $availability = new ItemProtectionAvailability()) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param int $page 1-based page of entries
	 * @return JSONResponse {revision, entries: list<{id, type, rules, createdAt}>, totalRules, page, pageSize, hasMore}
	 */
	public function index(int $page = 1): JSONResponse {
		return $this->run('index', function () use ($page): Closure {
			if ($page < 1 || $page > 10000) {
				throw new InvalidArgumentException('Invalid request');
			}
			return fn (): array => $this->opaque($this->directory->entries($page));
		});
	}

	/** @return JSONResponse {revision, receiptId, changed} of adding one administrative rule */
	public function create(): JSONResponse {
		return $this->run('create', function (): Closure {
			[$admin, $revision, $rule] = [$this->admin(), $this->revision(), $this->rule()];
			return fn (): array => self::receipt($this->directory->addAdministrativeRule($admin, $revision, $rule));
		});
	}

	/**
	 * @param string $ref opaque entry id
	 * @return JSONResponse {revision, receiptId, changed} of removing a rule or a personal mark
	 */
	public function destroy(string $ref): JSONResponse {
		return $this->run('destroy', function () use ($ref): Closure {
			[$admin, $revision] = [$this->admin(), $this->revision()];
			return fn (): array => self::receipt($this->directory->remove($admin, $revision, $ref));
		});
	}

	/** @return JSONResponse {revision, receiptId, changed} of undoing the administrator's own last change; any unusable receipt is one generic 404 */
	public function undo(): JSONResponse {
		return $this->run('undo', function (): Closure {
			[$admin, $receipt] = [$this->admin(), $this->text('receiptId')];
			if ($receipt === '' || strlen($receipt) > 128) {
				throw new InvalidArgumentException('Invalid request');
			}
			return function () use ($admin, $receipt): array {
				try {
					return self::receipt($this->directory->undo($admin, $receipt));
				} catch (PolicyConflict) {
					// A receipt whose revision moved is refused like a foreign, expired or reused one.
					throw new InvalidArgumentException('Not found');
				}
			};
		});
	}

	/**
	 * @param string $route route name for the log
	 * @param Closure(): Closure(): array $prepare reads the request (400 when malformed) and returns the directory call
	 * @return JSONResponse Public response or mapped refusal.
	 */
	private function run(string $route, Closure $prepare): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null || !$user->isEnabled()) {
			return new JSONResponse(['error' => 'Unauthorized'], Http::STATUS_UNAUTHORIZED);
		}
		try {
			$this->availability->assertOpen();
			$call = $prepare();
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid'], Http::STATUS_BAD_REQUEST);
		} catch (PolicyUnavailable|ScopeInactive $e) {
			$this->refused($route, $e);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		try {
			return new JSONResponse($call());
		} catch (InvalidArgumentException $e) {
			$this->refused($route, $e);
			return new JSONResponse(['error' => 'NotFound'], Http::STATUS_NOT_FOUND);
		} catch (PolicyConflict $e) {
			$this->refused($route, $e);
			return new JSONResponse(['error' => 'Conflict'], Http::STATUS_CONFLICT);
		} catch (PolicyUnavailable|ScopeInactive $e) {
			$this->refused($route, $e);
			return new JSONResponse(['error' => 'Unavailable'], Http::STATUS_SERVICE_UNAVAILABLE);
		}
	}

	/**
	 * Logs the route and the refusal class, never the message: a message may name an item.
	 * @param string $route Fixed route label used for content-free logging.
	 * @param \Throwable $e Failure whose class is logged; message and previous exceptions stay private.
	 * @return void No value is returned.
	 */
	private function refused(string $route, \Throwable $e): void {
		$this->logger->info('MCP item protection refused: {route} ({class})', ['route' => $route, 'class' => $e::class]);
	}

	/**
	 * @param array<string, mixed> $listed what the directory returned
	 * @return array<string, mixed> the page, each entry reduced to id, type, rules and createdAt
	 */
	private function opaque(array $listed): array {
		return [
			'revision' => (string)($listed['revision'] ?? ''),
			'entries' => array_values(array_map(static fn (array $entry): array => array_intersect_key($entry, self::ENTRY_FIELDS), $listed['entries'] ?? [])),
			'totalRules' => (int)($listed['totalRules'] ?? 0),
			'page' => (int)($listed['page'] ?? 1),
			'pageSize' => (int)($listed['pageSize'] ?? 50),
			'hasMore' => (bool)($listed['hasMore'] ?? false),
		];
	}

	/**
	 * @return array{revision:string, receiptId:?string, changed:bool} only the receipt envelope, nothing else
	 * @param array<string,mixed> $result Committed mutation metadata, projected to its public envelope.
	 */
	private static function receipt(array $result): array {
		return ['revision' => (string)$result['revision'], 'receiptId' => isset($result['receiptId']) ? (string)$result['receiptId'] : null, 'changed' => (bool)$result['changed']];
	}

	/**
	 * @return AdministrativeItemRule the rule from kind and the identifier the owner supplied
	 * @throws InvalidArgumentException for an unknown kind, a malformed identifier or a missing event type or owner
	 */
	private function rule(): AdministrativeItemRule {
		$identifier = $this->text('identifier');
		return match ($this->text('kind')) {
			AdministrativeItemRule::CARD => AdministrativeItemRule::card($identifier),
			AdministrativeItemRule::OCCURRENCE => AdministrativeItemRule::occurrenceFromReference($identifier),
			AdministrativeItemRule::EVENT => AdministrativeItemRule::event(match ($this->text('eventType')) {
				'scheduled' => EventExclusionIdentity::administrative('scheduled', $identifier, null),
				'common' => EventExclusionIdentity::administrative('common', $identifier, $this->required('owner')),
				default => throw new InvalidArgumentException('Invalid request'),
			}),
			default => throw new InvalidArgumentException('Invalid request'),
		};
	}

	/**
	 * @throws InvalidArgumentException unless the expected revision is a canonical decimal
	 * @return string Result of this operation.
	 */
	private function revision(): string {
		$revision = $this->text('expectedRevision');
		if (preg_match('/^(0|[1-9][0-9]{0,18})$/D', $revision) !== 1) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $revision;
	}

	/**
	 * @throws InvalidArgumentException when the parameter is empty
	 * @param string $name Request field name.
	 * @return string Result of this operation.
	 */
	private function required(string $name): string {
		$value = $this->text($name);
		if ($value === '') {
			throw new InvalidArgumentException('Invalid request');
		}
		return $value;
	}

	/**
	 * @return string a string parameter, '' when absent; never coerced from arrays
	 * @param string $name Request field name.
	 */
	private function text(string $name): string {
		$value = $this->request->getParam($name, '');
		if (!is_string($value)) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $value;
	}

	/** @return string the acting administrator's uid (the framework already admitted only administrators) */
	private function admin(): string {
		return (string)$this->userSession->getUser()?->getUID();
	}
}
