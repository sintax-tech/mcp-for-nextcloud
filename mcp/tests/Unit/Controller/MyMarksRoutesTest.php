<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Controller;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardQuery;
use OCA\Mcp\Access\Excluding\Personal\PersonalEventCandidates;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarks;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCA\Mcp\Access\Excluding\Personal\PersonalOccurrenceCandidates;
use OCA\Mcp\Access\Policy\PolicyConflict;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Policy\ScopeInactive;
use OCA\Mcp\Controller\MyMarksController;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * UI-SC personal routes: the session owner lists, picks, marks, unmarks and undoes their own marks. Every call is the
 * session user's own (a uid naming anyone else is refused before any port is asked), bounds are checked before Deck or
 * Calendar, a foreign mark or receipt answers like a missing one, a stale revision is a conflict and an unreadable
 * policy is unavailability, never an empty list. CSRF stays on: no route carries NoCSRFRequired.
 */
final class MyMarksRoutesTest extends TestCase {
	private PersonalMarks&MockObject $marks;
	private PersonalCardCandidates&MockObject $cards;
	private PersonalEventCandidates&MockObject $events;
	private PersonalOccurrenceCandidates&MockObject $occurrences;
	/** @var array<string, mixed> request parameters */
	private array $params = [];

	/**
	 * Focused controller boundary.
	 * @param ?string $session Native unit-session user ID, or null for an anonymous actor.
	 * @param bool $enabled Whether the native unit session is enabled.
	 * @param bool $active Explicit code activation used only by the unit fixture.
	 * @return MyMarksController Result of this operation.
	 */
	private function controller(?string $session = 'alice', bool $enabled = true, bool $active = true): MyMarksController {
		$this->marks = $this->createMock(PersonalMarks::class);
		$this->cards = $this->createMock(PersonalCardCandidates::class);
		$this->events = $this->createMock(PersonalEventCandidates::class);
		$this->occurrences = $this->createMock(PersonalOccurrenceCandidates::class);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => $this->params[$key] ?? $default);
		$userSession = $this->createMock(IUserSession::class);
		$user = null;
		if ($session !== null) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($session);
			$user->method('isEnabled')->willReturn($enabled);
		}
		$userSession->method('getUser')->willReturn($user);
		return new MyMarksController('mcp', $request, $this->marks, $this->cards, $this->events, $this->occurrences, $userSession, new \OCA\Mcp\Settings\PersonalMarks\ItemProtectionAvailability(new \OCA\Mcp\Access\Excluding\CollectionExclusionActivation($active), new \OCA\Mcp\Access\Excluding\Cards\CardRuleActivation($active), new \OCA\Mcp\Access\Excluding\Events\EventRuleActivation($active)));
	}

	/**
	 * @return array<string, mixed>
	 * @param JSONResponse $response Controller response whose public JSON data is inspected.
	 */
	private static function body(JSONResponse $response): array {
		return $response->getData();
	}

	/**
	 * Exercise test without an enabled session nothing is asked.
	 * @return void No value is returned.
	 */
	public function testWithoutAnEnabledSessionNothingIsAsked(): void {
		foreach ([[null, true], ['alice', false]] as [$session, $enabled]) {
			$controller = $this->controller($session, $enabled);
			$this->marks->expects($this->never())->method($this->anything());
			$this->assertSame(401, $controller->index()->getStatus());
		}
	}

	/**
	 * Exercise test another uid is refused before any port.
	 * @return void No value is returned.
	 */
	public function testAnotherUidIsRefusedBeforeAnyPort(): void {
		$controller = $this->controller();
		$this->marks->expects($this->never())->method($this->anything());
		$this->cards->expects($this->never())->method($this->anything());
		$response = $controller->index(1, 'bob');
		$this->assertSame([403, ['error' => 'Forbidden']], [$response->getStatus(), self::body($response)]);
	}

	/**
	 * Exercise test the list shows own marks with titles read again for the owner only.
	 * @return void No value is returned.
	 */
	public function testTheListShowsOwnMarksWithTitlesReadAgainForTheOwnerOnly(): void {
		$controller = $this->controller();
		$this->marks->expects($this->once())->method('list')->with('alice', 1)->willReturn(['revision' => '9', 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'items' => [
			['id' => 'm1', 'kind' => 'card', 'createdAt' => 1796120000, 'cardId' => '42'],
			['id' => 'm2', 'kind' => 'card', 'createdAt' => 1796110000, 'cardId' => '43'],
		]]);
		$this->cards->expects($this->once())->method('describe')->with('alice', ['42', '43'])->willReturn(['42' => ['title' => 'Q3 budget review', 'boardTitle' => 'Finance']]);
		$body = self::body($controller->index());
		$this->assertSame('9', $body['revision']);
		$this->assertSame([
			['id' => 'm1', 'kind' => 'card', 'createdAt' => 1796120000, 'found' => true, 'title' => 'Q3 budget review', 'context' => 'Finance'],
			['id' => 'm2', 'kind' => 'card', 'createdAt' => 1796110000, 'found' => false, 'title' => null, 'context' => null],
		], $body['items']);
		// Coordinator decision 01/12: the own-marks list has no native context, so it never says whether an administrator
		// also protects the item; that boolean exists only in the picker, where the native selection is known.
		$this->assertArrayNotHasKey('protectedByAdministrator', $body['items'][0]);
		$this->assertArrayNotHasKey('cardId', $body['items'][0], 'internal identities stay on the server');
	}

	/**
	 * Runs once EX-2b is integrated: event titles are read by the exact pointer kept with the mark, never searched by UID.
	 * @return void No value is returned.
	 */
	public function testEventMarksAreDescribedByTheirPointerAndAStaleOneIsUnavailable(): void {
		$pointer = new \OCA\Mcp\Access\Excluding\Events\PersonalEventPointer('team', 'retro.ics');
		$controller = $this->controller();
		$this->marks->method('list')->willReturn(['revision' => '9', 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'items' => [
			['id' => 'm1', 'kind' => 'event', 'createdAt' => 1796120000, 'uid' => 'retro@cloud.example', 'pointer' => $pointer],
			['id' => 'm2', 'kind' => 'event', 'createdAt' => 1796110000, 'uid' => 'old@cloud.example'],
		]]);
		$this->occurrences->expects($this->never())->method('describe');
		$this->events->expects($this->once())->method('describe')->with('alice', ['m1' => ['uid' => 'retro@cloud.example', 'pointer' => $pointer], 'm2' => ['uid' => 'old@cloud.example', 'pointer' => null]])
			->willReturn(['m1' => ['available' => true, 'title' => 'Retro', 'calendarName' => 'Team'], 'm2' => ['available' => false]]);
		$body = self::body($controller->index());
		$this->assertSame([[true, 'Retro', 'Team'], [false, null, null]], array_map(static fn (array $i): array => [$i['found'], $i['title'], $i['context']], $body['items']));
		$this->assertArrayNotHasKey('pointer', $body['items'][0], 'the pointer stays on the server');

		$controller = $this->controller();
		$this->marks->method('list')->willReturn(['revision' => '9', 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'items' => [
			['id' => 'm1', 'kind' => 'event', 'createdAt' => 1796120000, 'uid' => 'retro@cloud.example', 'pointer' => $pointer],
		]]);
		$this->events->method('describe')->willReturn([]);
		$this->assertSame(503, $controller->index()->getStatus(), 'a missing key is unavailability, never not found');
	}

	/**
	 * Runs once EX-2c is integrated: an occurrence mark is described by its pointer and original RID, by its own port.
	 * @return void No value is returned.
	 */
	public function testOccurrenceMarksAreDescribedByTheOccurrencePort(): void {
		$pointer = new \OCA\Mcp\Access\Excluding\Events\PersonalEventPointer('team', 'retro.ics');
		$controller = $this->controller();
		$this->marks->method('list')->willReturn(['revision' => '9', 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'items' => [
			['id' => 'm1', 'kind' => 'occurrence', 'createdAt' => 1796120000, 'uid' => 'retro@cloud.example', 'rid' => 'date:20261215', 'pointer' => $pointer],
		]]);
		$this->events->expects($this->never())->method('describe');
		$this->occurrences->expects($this->once())->method('describe')->with('alice', $this->callback(static fn (array $m): bool => array_keys($m) === ['m1']
			&& $m['m1']['uid'] === 'retro@cloud.example' && $m['m1']['rid']->key() === 'date:20261215' && $m['m1']['pointer'] === $pointer))
			->willReturn(['m1' => ['available' => true, 'title' => 'Retro', 'calendarName' => 'Team']]);
		$body = self::body($controller->index());
		$this->assertSame([true, 'Retro', 'Team'], [$body['items'][0]['found'], $body['items'][0]['title'], $body['items'][0]['context']]);
		$this->assertArrayNotHasKey('rid', $body['items'][0], 'the recurrence id stays on the server');

		$controller = $this->controller();
		$this->marks->method('list')->willReturn(['revision' => '9', 'page' => 1, 'pageSize' => 50, 'hasMore' => false, 'items' => [
			['id' => 'm1', 'kind' => 'occurrence', 'createdAt' => 1796120000, 'uid' => 'retro@cloud.example', 'rid' => 'garbage'],
		]]);
		$this->assertSame(503, $controller->index()->getStatus(), 'a stored RID that cannot be read is unavailability');
	}

	/**
	 * Runs once EX-2c is integrated: occurrences of one series are paged natively and checked with their exact selection.
	 * @return void No value is returned.
	 */
	public function testOccurrenceCandidatesComeFromTheSeriesSelectionWithBooleanStatus(): void {
		$controller = $this->controller();
		$this->params = ['calendarUri' => 'team', 'objectUri' => 'retro.ics', 'uid' => 'retro@cloud.example', 'from' => '2026-12-01', 'to' => '2027-02-28'];
		$this->occurrences->expects($this->once())->method('page')->with('alice', $this->callback(static fn ($s): bool => [$s->calendarUri, $s->objectUri, $s->uid] === ['team', 'retro.ics', 'retro@cloud.example']))
			->willReturnCallback(static fn (string $a, $series): array => ['page' => 1, 'pageSize' => 50, 'hasMore' => true, 'items' => [
				['selection' => new \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection($series, \OCA\Mcp\Access\Excluding\Events\OccurrenceRecurrenceId::date('20261215')),
					'title' => 'Retro', 'start' => '2026-12-15', 'end' => '2026-12-16', 'allDay' => true],
			]]);
		$this->marks->expects($this->once())->method('status')->with('alice', $this->callback(static fn (array $t): bool => count($t) === 1
			&& $t[0]->kind === PersonalMarkTarget::OCCURRENCE && $t[0]->selection instanceof \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection))
			->willReturnCallback(static fn (string $a, array $t): array => [$t[0]->key() => ['markedByYou' => true, 'protectedByAdministrator' => false]]);
		$body = self::body($controller->candidates('occurrence'));
		$this->assertTrue($body['hasMore']);
		$this->assertSame([['rid' => 'date:20261215', 'title' => 'Retro', 'start' => '2026-12-15', 'end' => '2026-12-16', 'allDay' => true, 'markedByYou' => true, 'protectedByAdministrator' => false]], $body['items']);

		$controller = $this->controller();
		$this->params = ['calendarUri' => 'team', 'uid' => 'retro@cloud.example', 'from' => '2026-12-01', 'to' => '2027-02-28'];
		$this->occurrences->expects($this->never())->method('page');
		$this->assertSame(400, $controller->candidates('occurrence')->getStatus(), 'a series without its exact object is refused before Calendar');
	}

	/**
	 * Exercise test a page out of bounds is refused before any port.
	 * @return void No value is returned.
	 */
	public function testAPageOutOfBoundsIsRefusedBeforeAnyPort(): void {
		foreach ([0, 10001] as $page) {
			$controller = $this->controller();
			$this->marks->expects($this->never())->method('list');
			$this->assertSame(400, $controller->index($page)->getStatus());
		}
	}

	/**
	 * Exercise test an unreadable policy is unavailable never an empty list.
	 * @return void No value is returned.
	 */
	public function testAnUnreadablePolicyIsUnavailableNeverAnEmptyList(): void {
		$controller = $this->controller();
		$this->marks->method('list')->willThrowException(new PolicyUnavailable('x'));
		$this->assertSame(503, $controller->index()->getStatus());
	}

	/**
	 * A closed activation barrier answers every route with the same generic unavailability, never a 500 or its message.
	 * @return void No value is returned.
	 */
	public function testAClosedBarrierIsUnavailableWithTheSameBodyOnEveryRoute(): void {
		$closed = static fn (): ScopeInactive => new ScopeInactive('deck.card barrier closed for alice');
		$answers = [];
		$controller = $this->controller();
		$this->marks->method('list')->willThrowException($closed());
		$answers[] = $controller->index();
		$controller = $this->controller();
		$this->cards->method('boards')->willThrowException($closed());
		$answers[] = $controller->candidates('card');
		$controller = $this->controller();
		$this->params = ['kind' => 'card', 'cardId' => '42', 'expectedRevision' => '12', 'receiptId' => 'r9'];
		$this->marks->method('mark')->willThrowException($closed());
		$this->marks->method('unmark')->willThrowException($closed());
		$this->marks->method('undo')->willThrowException($closed());
		array_push($answers, $controller->create(), $controller->destroy('pm-1'), $controller->undo());
		$this->assertSame(array_fill(0, 5, [503, ['error' => 'Unavailable']]),
			array_map(static fn (JSONResponse $r): array => [$r->getStatus(), $r->getData()], $answers));
	}

	/**
	 * Exercise test card candidates are bounded before deck and carry only boolean status.
	 * @return void No value is returned.
	 */
	public function testCardCandidatesAreBoundedBeforeDeckAndCarryOnlyBooleanStatus(): void {
		$controller = $this->controller();
		$this->params = ['boardId' => '7', 'q' => str_repeat('a', 101)];
		$this->cards->expects($this->never())->method('page');
		$this->assertSame(400, $controller->candidates('card')->getStatus());

		$controller = $this->controller();
		$this->params = ['boardId' => '7', 'q' => 'review'];
		$this->cards->expects($this->once())->method('page')->with('alice', $this->callback(static fn (PersonalCardQuery $q): bool => $q->boardId === '7' && $q->search === 'review' && $q->cursor === null))
			->willReturn(['items' => [['cardId' => '42', 'title' => 'Q3 budget review', 'stackTitle' => 'Doing'], ['cardId' => '44', 'title' => 'Salaries', 'stackTitle' => 'Done']], 'nextCursor' => 'c2']);
		$this->marks->expects($this->once())->method('status')->with('alice', $this->callback(static fn (array $t): bool => array_map(static fn (PersonalMarkTarget $x): string => $x->key(), $t) === ['deck.card:42', 'deck.card:44']))
			->willReturn(['deck.card:42' => ['markedByYou' => true, 'protectedByAdministrator' => false], 'deck.card:44' => ['markedByYou' => false, 'protectedByAdministrator' => true]]);
		$body = self::body($controller->candidates('card'));
		$this->assertSame('c2', $body['nextCursor']);
		$this->assertSame([[true, false], [false, true]], array_map(static fn (array $i): array => [$i['markedByYou'], $i['protectedByAdministrator']], $body['items']));
	}

	/**
	 * Exercise test a status that leaves a row out is unavailable never false.
	 * @return void No value is returned.
	 */
	public function testAStatusThatLeavesARowOutIsUnavailableNeverFalse(): void {
		$controller = $this->controller();
		$this->params = ['boardId' => '7'];
		$this->cards->method('page')->willReturn(['items' => [['cardId' => '42', 'title' => 'A', 'stackTitle' => 'B'], ['cardId' => '44', 'title' => 'C', 'stackTitle' => 'D']], 'nextCursor' => null]);
		$this->marks->method('status')->willReturn(['deck.card:42' => ['markedByYou' => false, 'protectedByAdministrator' => false]]);
		$this->assertSame(503, $controller->candidates('card')->getStatus());
	}

	/**
	 * Runs once EX-2b is integrated: an event row is asked about with its exact native selection, never by UID alone.
	 * @return void No value is returned.
	 */
	public function testEventCandidatesAskTheStatusWithTheirNativeSelection(): void {
		$controller = $this->controller();
		$this->params = ['calendarUri' => 'team', 'from' => '2026-12-01', 'to' => '2027-02-28'];
		$this->events->method('page')->willReturn(['items' => [['uid' => 'retro@cloud.example', 'objectUri' => 'retro.ics', 'title' => 'Retro', 'start' => 1796120000, 'recurring' => false]], 'hasMore' => false]);
		$this->marks->expects($this->once())->method('status')->with('alice', $this->callback(static function (array $t): bool {
			$s = $t[0]->selection;
			return count($t) === 1 && $s instanceof \OCA\Mcp\Access\Excluding\Events\PersonalEventSelection && [$s->calendarUri, $s->objectUri, $s->uid] === ['team', 'retro.ics', 'retro@cloud.example'];
		}))->willReturnCallback(static fn (string $a, array $t): array => [$t[0]->key() => ['markedByYou' => false, 'protectedByAdministrator' => true]]);
		$body = self::body($controller->candidates('event'));
		$this->assertTrue($body['items'][0]['protectedByAdministrator']);
	}

	/**
	 * Exercise test marking a card goes to the own marks with the expected revision.
	 * @return void No value is returned.
	 */
	public function testMarkingACardGoesToTheOwnMarksWithTheExpectedRevision(): void {
		$controller = $this->controller();
		$this->params = ['expectedRevision' => '9', 'kind' => 'card', 'cardId' => '42'];
		$this->marks->expects($this->once())->method('mark')->with('alice', '9', $this->callback(static fn (PersonalMarkTarget $t): bool => $t->key() === 'deck.card:42'))
			->willReturn(['revision' => '10', 'receiptId' => 'r1', 'changed' => true]);
		$response = $controller->create();
		$this->assertSame([200, ['revision' => '10', 'receiptId' => 'r1', 'changed' => true]], [$response->getStatus(), self::body($response)]);
	}

	/**
	 * Runs once EX-2b/EX-2c are integrated: an event or occurrence mark carries its exact native selection.
	 * @return void No value is returned.
	 */
	public function testMarkingAnEventOrOccurrenceCarriesItsNativeSelection(): void {
		$base = ['expectedRevision' => '9', 'calendarUri' => 'team', 'objectUri' => 'retro.ics', 'uid' => 'retro@cloud.example', 'from' => '2026-12-01', 'to' => '2027-02-28'];
		foreach ([['kind' => 'event'], ['kind' => 'occurrence', 'rid' => 'date:20261215']] as $extra) {
			$controller = $this->controller();
			$this->params = $extra + $base;
			$this->marks->expects($this->once())->method('mark')->with('alice', '9', $this->callback(static function (PersonalMarkTarget $t) use ($extra): bool {
				$event = $t->selection instanceof \OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection ? $t->selection->event : $t->selection;
				return $t->kind === $extra['kind'] && $event !== null && [$event->calendarUri, $event->objectUri, $event->uid] === ['team', 'retro.ics', 'retro@cloud.example'];
			}))->willReturn(['revision' => '10', 'receiptId' => 'r1', 'changed' => true]);
			$this->assertSame(200, $controller->create()->getStatus());
		}
	}

	/**
	 * Exercise test stale foreign and unavailable answers are mapped.
	 * @return void No value is returned.
	 */
	public function testStaleForeignAndUnavailableAnswersAreMapped(): void {
		foreach ([[new PolicyConflict(), 409], [new InvalidArgumentException('x'), 404], [new PolicyUnavailable('x'), 503]] as [$failure, $status]) {
			$controller = $this->controller();
			$this->params = ['expectedRevision' => '9', 'kind' => 'card', 'cardId' => '42', 'receiptId' => 'r1'];
			$this->marks->method('mark')->willThrowException($failure);
			$this->marks->method('unmark')->willThrowException($failure);
			$this->assertSame($status, $controller->create()->getStatus());
			$this->assertSame($status, $controller->destroy('m1')->getStatus());
		}
	}

	/**
	 * A foreign, expired, reused receipt or one whose revision moved: one generic refusal, never a conflict of its own.
	 * @return void No value is returned.
	 */
	public function testUndoRefusesEveryUnusableReceiptTheSame(): void {
		$answers = [];
		foreach ([new InvalidArgumentException('foreign'), new InvalidArgumentException('expired'), new InvalidArgumentException('reused'), new PolicyConflict()] as $failure) {
			$controller = $this->controller();
			$this->params = ['receiptId' => 'r1'];
			$this->marks->method('undo')->willThrowException($failure);
			$response = $controller->undo();
			$answers[] = [$response->getStatus(), $response->getData()];
		}
		$this->assertSame(array_fill(0, 4, [404, ['error' => 'NotFound']]), $answers);
	}

	/**
	 * Exercise test a foreign mark and a missing one answer the same.
	 * @return void No value is returned.
	 */
	public function testAForeignMarkAndAMissingOneAnswerTheSame(): void {
		$controller = $this->controller();
		$this->params = ['expectedRevision' => '9'];
		$this->marks->method('unmark')->willThrowException(new InvalidArgumentException('foreign'));
		$foreign = $controller->destroy('someone-elses');
		$missing = $controller->destroy('never-existed');
		$this->assertSame([$missing->getStatus(), self::body($missing)], [$foreign->getStatus(), self::body($foreign)]);
		$this->assertSame(['error' => 'NotFound'], self::body($foreign));
	}

	/**
	 * Exercise test a malformed mark is refused before the policy.
	 * @return void No value is returned.
	 */
	public function testAMalformedMarkIsRefusedBeforeThePolicy(): void {
		foreach ([['kind' => 'card', 'cardId' => '042'], ['kind' => 'board', 'cardId' => '42'], ['kind' => 'card'], ['cardId' => '42']] as $params) {
			$controller = $this->controller();
			$this->params = $params + ['expectedRevision' => '9'];
			$this->marks->expects($this->never())->method('mark');
			$this->assertSame(400, $controller->create()->getStatus());
		}
	}

	/**
	 * Exercise test every route keeps csrf and needs no admin.
	 * @return void No value is returned.
	 */
	public function testEveryRouteKeepsCsrfAndNeedsNoAdmin(): void {
		foreach (['index', 'candidates', 'create', 'destroy', 'undo'] as $method) {
			$names = array_map(static fn (\ReflectionAttribute $a): string => $a->getName(), (new \ReflectionMethod(MyMarksController::class, $method))->getAttributes());
			$this->assertSame([\OCP\AppFramework\Http\Attribute\NoAdminRequired::class], $names, $method);
		}
	}
	/**
	 * A real closed gate rejects list and collection pickers before any facade/native method.
	 * @return void No value is returned.
	 */
	public function testClosedActivationStopsListsAndNativeCollectionEnumeration(): void {
		$controller = $this->controller('alice', true, false);
		$this->marks->expects($this->never())->method('list');
		$this->cards->expects($this->never())->method('boards');
		$this->events->expects($this->never())->method('calendars');
		foreach ([$controller->index(), $controller->candidates('card'), $controller->candidates('event')] as $response) {
			$this->assertSame([503, ['error' => 'Unavailable']], [$response->getStatus(), $response->getData()]);
		}
	}

	/**
	 * Calendar normalization warnings, trailing bytes and NUL input are generic 400 before native calls.
	 * @return void No value is returned.
	 */
	public function testMalformedDatesCannotNormalizeOrEscapeTheRequestBoundary(): void {
		foreach (['2030-02-30', '2030-13-01', '2030-01-01T25:00:00+00:00', "2030-01-01\0", '2030-01-01garbage'] as $date) {
			$controller = $this->controller();
			$this->params = ['kind' => 'event', 'expectedRevision' => '9', 'calendarUri' => 'team',
				'objectUri' => 'event.ics', 'uid' => 'uid', 'from' => $date, 'to' => '2030-03-01'];
			$this->events->expects($this->never())->method('page');
			$this->marks->expects($this->never())->method('mark');
			foreach ([$controller->candidates('event'), $controller->create()] as $response) {
				$this->assertSame([400, ['error' => 'Invalid']], [$response->getStatus(), $response->getData()]);
			}
		}
	}

	/**
	 * Date-only, UTC Z and explicit offsets remain valid exact ISO input.
	 * @return void No value is returned.
	 */
	public function testStrictDatesKeepValidUtcAndOffsetRequests(): void {
		foreach (['2030-02-28', '2030-02-28T10:00:00Z', '2030-02-28T10:00:00-03:00'] as $date) {
			$controller = $this->controller();
			$this->params = ['calendarUri' => 'team', 'from' => $date, 'to' => '2030-03-01'];
			$this->events->expects($this->once())->method('page')->willReturn(['items' => [], 'hasMore' => false]);
			$this->assertSame(200, $controller->candidates('event')->getStatus());
		}
	}

}
