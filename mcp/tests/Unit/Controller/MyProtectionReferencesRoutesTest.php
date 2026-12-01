<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Excluding\Personal\OccurrenceAdmissionReferences;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Controller\MyProtectionReferencesController;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * UI-SC, coordinator decision of 01/12/2026: the owner issues a protection reference for one occurrence only by an
 * explicit request, with the exact native selection (collection, object, UID, window and original RID) read from
 * Calendar; lists and revokes their own live references. The session owner is always the actor; malformed selections
 * are refused before the service; unknown, foreign, expired and used references answer the same. CSRF stays on.
 *
 * Runs once EX-2b/EX-2c (PersonalEventSelection, PersonalOccurrenceSelection) are integrated before UI-SC.
 */
final class MyProtectionReferencesRoutesTest extends TestCase {
	private OccurrenceAdmissionReferences&MockObject $references;
	/** @var array<string, mixed> */
	private array $params = [];

	/**
	 * Focused controller boundary.
	 * @param ?string $session Native unit-session user ID, or null for an anonymous actor.
	 * @param bool $active Explicit code activation used only by the unit fixture.
	 * @return MyProtectionReferencesController Result of this operation.
	 */
	private function controller(?string $session = 'alice', bool $active = true): MyProtectionReferencesController {
		$this->references = $this->createMock(OccurrenceAdmissionReferences::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => $this->params[$key] ?? $default);
		$user = null;
		if ($session !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($session);
			$user->method('isEnabled')->willReturn(true);
		}
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);
		return new MyProtectionReferencesController('mcp', $request, $this->references, $userSession, new \OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability(new \OCA\Mcp\Access\Excluding\CollectionExclusionActivation($active), new \OCA\Mcp\Access\Excluding\Cards\CardRuleActivation($active), new \OCA\Mcp\Access\Excluding\Events\EventRuleActivation($active)));
	}

	/**
	 * Focused body boundary.
	 * @param JSONResponse $response Controller response whose public JSON data is inspected.
	 * @return array Result of this operation.
	 */
	private static function body(JSONResponse $response): array {
		return $response->getData();
	}

	/** @return array<string, string> a complete issue request for the occurrence of 15/12/2026 10:00 UTC */
	private static function selection(): array {
		return ['expectedRevision' => '12', 'calendarUri' => 'team', 'objectUri' => 'retro.ics', 'uid' => 'retro@cloud.example',
			'from' => '2026-12-01', 'to' => '2027-02-28', 'rid' => 'instant:20261215T100000Z'];
	}

	/**
	 * Exercise test without a session nothing is asked.
	 * @return void No value is returned.
	 */
	public function testWithoutASessionNothingIsAsked(): void {
		$controller = $this->controller(null);
		$this->references->expects($this->never())->method($this->anything());
		$this->assertSame(401, $controller->index()->getStatus());
	}

	/**
	 * Exercise test the owner lists only their own live references.
	 * @return void No value is returned.
	 */
	public function testTheOwnerListsOnlyTheirOwnLiveReferences(): void {
		$controller = $this->controller();
		$listed = ['revision' => '12', 'items' => [['reference' => 'or-8f1c2e7a', 'uid' => 'retro@cloud.example', 'rid' => 'instant:20261215T100000Z', 'createdAt' => 1796120000, 'expiresAt' => 1796724800]], 'page' => 2, 'pageSize' => 50, 'hasMore' => false];
		$this->references->expects($this->once())->method('list')->with('alice', 2)->willReturn($listed);
		$this->assertSame($listed, self::body($controller->index(2)));
	}

	/**
	 * Exercise test issuing carries the exact native selection of the session owner.
	 * @return void No value is returned.
	 */
	public function testIssuingCarriesTheExactNativeSelectionOfTheSessionOwner(): void {
		$controller = $this->controller();
		$this->params = self::selection();
		$this->references->expects($this->once())->method('issue')->with('alice', '12', $this->callback(static fn (PersonalOccurrenceSelection $s): bool =>
			[$s->event->calendarUri, $s->event->objectUri, $s->event->uid, $s->rid->key()] === ['team', 'retro.ics', 'retro@cloud.example', 'instant:20261215T100000Z']))
			->willReturn(['revision' => '13', 'reference' => 'or-8f1c2e7a', 'expiresAt' => 1796724800]);
		$this->assertSame(['revision' => '13', 'reference' => 'or-8f1c2e7a', 'expiresAt' => 1796724800], self::body($controller->create()));
	}

	/**
	 * Exercise test a whole day occurrence keeps its date type.
	 * @return void No value is returned.
	 */
	public function testAWholeDayOccurrenceKeepsItsDateType(): void {
		$controller = $this->controller();
		$this->params = ['rid' => 'date:20261215'] + self::selection();
		$this->references->expects($this->once())->method('issue')->with('alice', '12', $this->callback(static fn (PersonalOccurrenceSelection $s): bool => $s->rid->key() === 'date:20261215'))
			->willReturn(['revision' => '13', 'reference' => 'or-1', 'expiresAt' => 1]);
		$this->assertSame(200, $controller->create()->getStatus());
	}

	/**
	 * Exercise test a malformed selection is refused before the service.
	 * @return void No value is returned.
	 */
	public function testAMalformedSelectionIsRefusedBeforeTheService(): void {
		foreach ([['rid' => '20261215'], ['rid' => 'instant:2026-12-15 10:00'], ['rid' => 'date:2026121'], ['objectUri' => ''], ['uid' => ''], ['to' => '2027-06-01'], ['expectedRevision' => 'x']] as $broken) {
			$controller = $this->controller();
			$this->params = $broken + self::selection();
			$this->references->expects($this->never())->method('issue');
			$this->assertSame(400, $controller->create()->getStatus(), json_encode($broken));
		}
	}

	/**
	 * Exercise test unknown foreign expired and used references answer the same.
	 * @return void No value is returned.
	 */
	public function testUnknownForeignExpiredAndUsedReferencesAnswerTheSame(): void {
		$answers = [];
		foreach (['unknown', 'foreign', 'expired', 'used'] as $why) {
			$controller = $this->controller();
			$this->params = ['expectedRevision' => '12'];
			$this->references->method('revoke')->willThrowException(new InvalidArgumentException($why));
			$response = $controller->destroy('or-' . $why);
			$answers[] = [$response->getStatus(), self::body($response)];
		}
		$this->assertSame(array_fill(0, 4, [404, ['error' => 'NotFound']]), $answers);
	}

	/**
	 * Exercise test stale and unavailable are mapped.
	 * @return void No value is returned.
	 */
	public function testStaleAndUnavailableAreMapped(): void {
		foreach ([[new PolicyConflict(), 409], [new PolicyUnavailable('x'), 503]] as [$failure, $status]) {
			$controller = $this->controller();
			$this->params = self::selection();
			$this->references->method('issue')->willThrowException($failure);
			$this->references->method('revoke')->willThrowException($failure);
			$this->assertSame([$status, $status], [$controller->create()->getStatus(), $controller->destroy('or-1')->getStatus()]);
		}
	}

	/**
	 * A closed activation barrier answers every route with the same generic unavailability, never a 500 or its message.
	 * @return void No value is returned.
	 */
	public function testAClosedBarrierIsUnavailableWithTheSameBodyOnEveryRoute(): void {
		$controller = $this->controller();
		$this->params = self::selection();
		$closed = new ScopeInactive('occurrence barrier closed for alice');
		$this->references->method('list')->willThrowException($closed);
		$this->references->method('issue')->willThrowException($closed);
		$this->references->method('revoke')->willThrowException($closed);
		$this->assertSame(array_fill(0, 3, [503, ['error' => 'Unavailable']]),
			array_map(static fn (JSONResponse $r): array => [$r->getStatus(), $r->getData()], [$controller->index(), $controller->create(), $controller->destroy('or-1')]));
	}

	/**
	 * Exercise test every route keeps csrf and needs no admin.
	 * @return void No value is returned.
	 */
	public function testEveryRouteKeepsCsrfAndNeedsNoAdmin(): void {
		foreach (['index', 'create', 'destroy'] as $method) {
			$names = array_map(static fn (\ReflectionAttribute $a): string => $a->getName(), (new \ReflectionMethod(MyProtectionReferencesController::class, $method))->getAttributes());
			$this->assertSame([\OCP\AppFramework\Http\Attribute\NoAdminRequired::class], $names, $method);
		}
	}
	/**
	 * References are unavailable before policy reads when the joint activation is closed.
	 * @return void No value is returned.
	 */
	public function testClosedActivationDoesNotReadReferences(): void {
		$controller = $this->controller('alice', false);
		$this->references->expects($this->never())->method('list');
		$response = $controller->index();
		$this->assertSame([503, ['error' => 'Unavailable']], [$response->getStatus(), $response->getData()]);
	}

	/**
	 * Reference issuance shares the strict date parser, without native admission on malformed input.
	 * @return void No value is returned.
	 */
	public function testReferenceDatesRejectWarningsAndValueErrorsBeforeAdmission(): void {
		foreach (['2030-02-30', "2030-01-01\0", '2030-01-01garbage'] as $date) {
			$controller = $this->controller();
			$this->params = ['from' => $date, 'to' => '2030-03-01'] + self::selection();
			$this->references->expects($this->never())->method('issue');
			$response = $controller->create();
			$this->assertSame([400, ['error' => 'Invalid']], [$response->getStatus(), $response->getData()]);
		}
	}

}
