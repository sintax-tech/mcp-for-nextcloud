<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\AdministrativeItemRule;
use OCA\Mcp\Access\Excluding\ItemProtectionDirectory;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Controller\ItemProtectionController;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * UI-SC administrative routes: opaque entries only. The answer, the refusals and the log carry the entry id, its type,
 * its number of rules and the creation of the rule, never a title, an item date, a participant, a link, a UID, a RID
 * or the account that made a personal mark, even when the directory behind it returned more. Rules are added only
 * by card id, typed administrative event identity or the owner's occurrence reference. Admin-only; CSRF stays on.
 */
final class ItemProtectionRoutesTest extends TestCase {
	private const SECRETS = ['SECRET-TITLE-7f3a', '2027-01-12T09:30', 'secret-uid-91@cloud.example', 'alice-secret', 'date:20270112'];

	private ItemProtectionDirectory&MockObject $directory;
	/** @var list<string> */
	private array $logged = [];
	/** @var array<string, mixed> */
	private array $params = [];

	/**
	 * Focused controller boundary.
	 * @param bool $active Explicit code activation used only by the unit fixture.
	 * @return ItemProtectionController Result of this operation.
	 */
	private function controller(bool $active = true): ItemProtectionController {
		$this->directory = $this->createMock(ItemProtectionDirectory::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => $this->params[$key] ?? $default);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('root');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
			$logger->method($level)->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
				$this->logged[] = $message . ' ' . json_encode($context);
			});
		}
		return new ItemProtectionController('mcp', $request, $this->directory, $session, $logger, new \OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability(new \OCA\Mcp\Access\Excluding\CollectionExclusionActivation($active), new \OCA\Mcp\Access\Excluding\Cards\CardRuleActivation($active), new \OCA\Mcp\Access\Excluding\Events\EventRuleActivation($active)));
	}

	/**
	 * Focused body boundary.
	 * @param JSONResponse $response Controller response whose public JSON data is inspected.
	 * @return array Result of this operation.
	 */
	private static function body(JSONResponse $response): array {
		return $response->getData();
	}

	/**
	 * Focused assert no secret boundary.
	 * @param mixed $value Value whose public projection or refusal is inspected.
	 * @return void No value is returned.
	 */
	private function assertNoSecret(mixed $value): void {
		$text = json_encode($value) . implode("\n", $this->logged);
		foreach (self::SECRETS as $secret) {
			$this->assertStringNotContainsString($secret, $text, 'leaked to the administrator');
		}
	}

	/**
	 * Exercise test entries are opaque even when the directory returns more.
	 * @return void No value is returned.
	 */
	public function testEntriesAreOpaqueEvenWhenTheDirectoryReturnsMore(): void {
		$controller = $this->controller();
		$this->directory->expects($this->once())->method('entries')->with(1)->willReturn(['revision' => '12', 'totalRules' => 3, 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'entries' => [
			['id' => 'pm-4f2a9c', 'type' => 'personal.uid', 'rules' => 1, 'createdAt' => 1796120000, 'title' => self::SECRETS[0], 'start' => self::SECRETS[1], 'uid' => self::SECRETS[2], 'owner' => self::SECRETS[3]],
			['id' => 'ar-07aa12', 'type' => 'deck.card', 'rules' => 2, 'createdAt' => 1796110000, 'rid' => self::SECRETS[4]],
		]]);
		$body = self::body($controller->index());
		$this->assertSame([
			['id' => 'pm-4f2a9c', 'type' => 'personal.uid', 'rules' => 1, 'createdAt' => 1796120000],
			['id' => 'ar-07aa12', 'type' => 'deck.card', 'rules' => 2, 'createdAt' => 1796110000],
		], $body['entries']);
		$this->assertSame(['12', 3, false], [$body['revision'], $body['totalRules'], $body['hasMore']]);
		$this->assertNoSecret($body);
	}

	/**
	 * The preparation callback must return a deferred callable, not throw TypeError before directory access.
	 * @return void No value is returned.
	 */
	public function testIndexDelegatesTheRequestedPageExactlyOnce(): void {
		$controller = $this->controller();
		$this->directory->expects($this->once())->method('entries')->with(2)->willReturn([
			'revision' => '12', 'entries' => [], 'totalRules' => 0, 'page' => 2, 'pageSize' => 50, 'hasMore' => false,
		]);
		$response = $controller->index(2);
		$this->assertSame(200, $response->getStatus());
		$this->assertSame(2, $response->getData()['page']);
	}

	/** @return array<string, array{array<string, string>, AdministrativeItemRule}> */
	public static function rules(): array {
		return [
			'card' => [['kind' => 'card', 'identifier' => '42'], AdministrativeItemRule::card('42')],
			'occurrence by reference' => [['kind' => 'occurrence', 'identifier' => 'or-8f1c2e7a'], AdministrativeItemRule::occurrenceFromReference('or-8f1c2e7a')],
		];
	}

	/**
	 * Exercise test rules are added only by the supplied identifier.
	 * @param array<string,mixed> $params Request parameters used by the route test.
	 * @param AdministrativeItemRule $expected Expected typed value or public answer.
	 * @return void No value is returned.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('rules')]
	public function testRulesAreAddedOnlyByTheSuppliedIdentifier(array $params, AdministrativeItemRule $expected): void {
		$controller = $this->controller();
		$this->params = $params + ['expectedRevision' => '12'];
		$this->directory->expects($this->once())->method('addAdministrativeRule')->with('root', '12', $this->equalTo($expected))
			->willReturn(['revision' => '13', 'receiptId' => 'r9', 'changed' => true]);
		$this->assertSame(['revision' => '13', 'receiptId' => 'r9', 'changed' => true], self::body($controller->create()));
	}

	/**
	 * Exercise test an event rule needs its scheduling type and for a common event its owner.
	 * @return void No value is returned.
	 */
	public function testAnEventRuleNeedsItsSchedulingTypeAndForACommonEventItsOwner(): void {
		foreach ([['eventType' => 'common'], ['eventType' => 'other'], []] as $extra) {
			$controller = $this->controller();
			$this->params = ['kind' => 'event', 'identifier' => 'u@x', 'expectedRevision' => '12'] + $extra;
			$this->directory->expects($this->never())->method('addAdministrativeRule');
			$this->assertSame(400, $controller->create()->getStatus());
		}
	}

	/**
	 * Exercise test a malformed rule is refused before the directory.
	 * @return void No value is returned.
	 */
	public function testAMalformedRuleIsRefusedBeforeTheDirectory(): void {
		foreach ([['kind' => 'card', 'identifier' => '042'], ['kind' => 'board', 'identifier' => '7'], ['kind' => 'occurrence', 'identifier' => "or\n1"], ['kind' => 'card', 'identifier' => '42', 'expectedRevision' => 'x']] as $params) {
			$controller = $this->controller();
			$this->params = $params + ['expectedRevision' => '12'];
			$this->directory->expects($this->never())->method('addAdministrativeRule');
			$this->assertSame(400, $controller->create()->getStatus());
		}
	}

	/**
	 * Exercise test unknown expired and used references answer the same without details.
	 * @return void No value is returned.
	 */
	public function testUnknownExpiredAndUsedReferencesAnswerTheSameWithoutDetails(): void {
		$answers = [];
		foreach (['unknown', 'expired', 'used'] as $why) {
			$controller = $this->controller();
			$this->params = ['kind' => 'occurrence', 'identifier' => 'or-' . $why, 'expectedRevision' => '12'];
			$this->directory->method('addAdministrativeRule')->willThrowException(new InvalidArgumentException($why . ' ' . self::SECRETS[2]));
			$response = $controller->create();
			$answers[] = [$response->getStatus(), self::body($response)];
			$this->assertNoSecret(self::body($response));
		}
		$this->assertSame([[404, ['error' => 'NotFound']], [404, ['error' => 'NotFound']], [404, ['error' => 'NotFound']]], $answers);
	}

	/**
	 * Exercise test stale and unavailable are mapped for every write.
	 * @return void No value is returned.
	 */
	public function testStaleAndUnavailableAreMappedForEveryWrite(): void {
		foreach ([[new PolicyConflict(), 409], [new PolicyUnavailable('x'), 503]] as [$failure, $status]) {
			$controller = $this->controller();
			$this->params = ['kind' => 'card', 'identifier' => '42', 'expectedRevision' => '12', 'receiptId' => 'r9'];
			$this->directory->method('addAdministrativeRule')->willThrowException($failure);
			$this->directory->method('remove')->willThrowException($failure);
			$this->assertSame([$status, $status], [$controller->create()->getStatus(), $controller->destroy('ar-07aa12')->getStatus()]);
		}
		$controller = $this->controller();
		$this->params = ['receiptId' => 'r9'];
		$this->directory->method('undo')->willThrowException(new PolicyUnavailable('x'));
		$this->assertSame(503, $controller->undo()->getStatus());
	}

	/**
	 * A foreign, expired, reused receipt or one whose revision moved: one generic refusal, never a conflict of its own.
	 * @return void No value is returned.
	 */
	public function testUndoRefusesEveryUnusableReceiptTheSame(): void {
		$answers = [];
		foreach ([new InvalidArgumentException('foreign'), new InvalidArgumentException('expired'), new InvalidArgumentException('reused'), new PolicyConflict()] as $failure) {
			$controller = $this->controller();
			$this->params = ['receiptId' => 'r9'];
			$this->directory->method('undo')->willThrowException($failure);
			$response = $controller->undo();
			$answers[] = [$response->getStatus(), $response->getData()];
		}
		$this->assertSame(array_fill(0, 4, [404, ['error' => 'NotFound']]), $answers);
	}

	/**
	 * A closed activation barrier answers every route like an unreadable policy: same body, no message in the log.
	 * @return void No value is returned.
	 */
	public function testAClosedBarrierIsUnavailableWithTheSameBodyOnEveryRoute(): void {
		$controller = $this->controller();
		$this->params = ['kind' => 'card', 'identifier' => '42', 'expectedRevision' => '12', 'receiptId' => 'r9'];
		$closed = new ScopeInactive('deck.card barrier closed: ' . self::SECRETS[0]);
		foreach (['entries', 'addAdministrativeRule', 'remove', 'undo'] as $method) {
			$this->directory->method($method)->willThrowException($closed);
		}
		$answers = [$controller->index(), $controller->create(), $controller->destroy('ar-07aa12'), $controller->undo()];
		$this->assertSame(array_fill(0, 4, [503, ['error' => 'Unavailable']]),
			array_map(static fn (JSONResponse $r): array => [$r->getStatus(), $r->getData()], $answers));
		$this->assertNoSecret($answers);
	}

	/**
	 * Exercise test routes are admin only and keep csrf.
	 * @return void No value is returned.
	 */
	public function testRoutesAreAdminOnlyAndKeepCsrf(): void {
		foreach (['index', 'create', 'destroy', 'undo'] as $method) {
			$this->assertSame([], (new \ReflectionMethod(ItemProtectionController::class, $method))->getAttributes(), $method);
		}
	}
	/**
	 * The native session is admitted before the real gate; no administrative read occurs while closed.
	 * @return void No value is returned.
	 */
	public function testClosedActivationDoesNotReadTheAdministrativeDirectory(): void {
		$controller = $this->controller(false);
		$this->directory->expects($this->never())->method('entries');
		$response = $controller->index();
		$this->assertSame([503, ['error' => 'Unavailable']], [$response->getStatus(), $response->getData()]);
	}

}
