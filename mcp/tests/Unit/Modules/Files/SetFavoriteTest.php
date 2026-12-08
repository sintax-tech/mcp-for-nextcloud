<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Files\Presentation\FavoritePlanText;
use OCA\Mcp\Modules\Files\Tools\SetFavorite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Personal favorites require a fresh confirmed plan, preserve other users, and report one native attempt honestly. */
final class SetFavoriteTest extends TestCase {
	private FavoriteWriteWorld $world;

	/** @return void fresh personal store and readable, read-only shared node */
	protected function setUp(): void { $this->world = new FavoriteWriteWorld(fn (string $class): object => $this->createMock($class)); }

	/** @return void explicit boolean, bounded fingerprint, separate default-denied grant */
	public function testExplicitBooleanRequired(): void {
		$def = SetFavorite::definition();
		self::assertSame(['files', 'favorites'], [$def->module, $def->operation]);
		foreach ([[], ['favorite' => 'true'], ['favorite' => 1], ['favorite' => null]] as $args) {
			try {
				ArgumentValidator::validate($def->inputSchema, ['path' => '/shared.txt'] + $args);
				self::fail('Accepted an implicit or non-boolean favorite');
			} catch (ArgumentValidationException) { self::addToAssertionCount(1); }
		}
	}

	/** @return void plans and both no-ops never call a native writer, and show current and desired state */
	public function testPlanAndNoOpHaveNoEffects(): void {
		foreach ([false, true] as $favorite) {
			$this->world->ids['alice'] = $favorite ? [42] : [];
			$args = ['path' => '/shared.txt', 'favorite' => $favorite];
			$plan = $this->world->tool->preview($args, new ToolContext('alice'));
			self::assertSame([$favorite, $favorite, true, true], [$plan['favorite_now'], $plan['favorite_after'], $plan['nothing_to_do'], $plan['personal_only']]);
			self::assertStringContainsString('Only your favorites change', implode(' ', FavoritePlanText::set($plan)));
			self::assertSame(['nothing_to_do', false, $favorite], array_values(array_intersect_key($this->confirm($args, $plan), ['outcome'=>1, 'changed'=>1, 'favorite'=>1])));
		}
		self::assertSame([], $this->world->writes);
	}

	/** @return void a read-only received share can be favored and unfavored for alice without changing bob */
	public function testReadOnlyShareChangesTheActorOnlyAndInvalidatesTheCachedState(): void {
		foreach ([true, false] as $favorite) {
			$args = ['path' => '/shared.txt', 'favorite' => $favorite];
			$plan = $this->world->tool->preview($args, new ToolContext('alice'));
			$result = $this->confirm($args, $plan);
			self::assertSame(['changed', true, $favorite, true], [$result['outcome'], $result['changed'], $result['favorite'], $result['verified']]);
			self::assertSame($favorite, $this->world->favorites->isFavorite('alice', 42));
			self::assertSame([42], $this->world->ids['bob']);
		}
		self::assertSame([['alice', 42, true], ['alice', 42, false]], $this->world->writes);
	}

	/** @return void preview and confirm each clear the Files admission cache before checking the item */
	public function testConfirmationClearsTheFilesAdmissionCacheAgain(): void {
		$args = ['path' => '/shared.txt', 'favorite' => true];
		$plan = $this->world->tool->preview($args, new ToolContext('alice'));
		self::assertSame(1, $this->world->clears);
		$this->confirm($args, $plan);
		self::assertSame(2, $this->world->clears);
	}

	/** @return iterable<string,array{bool}> native store resolution failures before the write attempt */
	public static function unavailableStores(): iterable {
		yield 'load returns null' => [false];
		yield 'load throws' => [true];
	}

	/** @param bool $throws whether native load throws rather than returning null @return void an unresolved write store refuses before any attempt and invalidates the favorite cache */
	#[DataProvider('unavailableStores')]
	public function testMissingWriteStoreRefusesWithoutAttempting(bool $throws): void {
		$args = ['path' => '/shared.txt', 'favorite' => true];
		$plan = $this->world->tool->preview($args, new ToolContext('alice'));
		// Confirmation reads its fresh plan, then resolves the store for the attempt: only that second load fails.
		$this->world->failLoadAt = $this->world->loads + 2;
		$this->world->loadThrows = $throws;
		try {
			$this->confirm($args, $plan);
			self::fail('A missing write store became a receipt instead of an unavailable refusal');
		} catch (ToolFailure $error) {
			self::assertSame(\OCA\Mcp\Modules\Files\Presentation\FavoriteMessages::unavailable(), $error->getMessage());
		}
		self::assertSame([], $this->world->writes);
		$this->world->ids['alice'] = [42];
		self::assertTrue($this->world->favorites->isFavorite('alice', 42), 'a failed store resolution invalidated the old false');
	}

	/** @return iterable<string,array{string}> changes between the plan and confirmation */
	public static function changes(): iterable {
		foreach (['favorite', 'identity', 'grant', 'visibility', 'readability', 'unknown'] as $change) { yield $change => [$change]; }
	}

	/** @param string $change revoked precondition or stale state @return void every revocation prevents the sink */
	#[DataProvider('changes')]
	public function testConfirmationRevalidatesEverything(string $change): void {
		$args = ['path' => '/shared.txt', 'favorite' => true];
		$plan = $this->world->tool->preview($args, new ToolContext('alice'));
		match ($change) {
			'favorite' => $this->world->ids['alice'] = [42],
			'identity' => $this->world->fileId = 43,
			'grant' => $this->world->granted = false,
			'visibility' => $this->world->visible = false,
			'readability' => $this->world->readable = false,
			'unknown' => $this->world->unreadable = true,
		};
		try { $this->confirm($args, $plan); self::fail('Stale or revoked call reached the sink'); }
		catch (PlanChanged|ToolFailure) { self::assertSame([], $this->world->writes); }
	}

	/** @return void a fingerprint never approves another actor, path or requested boolean */
	public function testPlanCannotConfirmDifferentArgumentsOrActor(): void {
		$args = ['path' => '/shared.txt', 'favorite' => true];
		$plan = $this->world->tool->preview($args, new ToolContext('alice'));
		foreach ([[$args, 'bob'], [array_replace($args, ['path' => '/another.txt']), 'alice'], [array_replace($args, ['favorite' => false]), 'alice']] as [$changed, $uid]) {
			try { $this->confirm($changed, $plan, $uid); self::fail('Unrelated plan accepted'); }
			catch (PlanChanged) { self::assertSame([], $this->world->writes); }
		}
	}

	/** @return void no unknown state is planned as false, nor is a direct unconfirmed call executed */
	public function testUnknownStateAndMissingConfirmationRefuse(): void {
		$args = ['path' => '/shared.txt', 'favorite' => true];
		try { $this->world->tool->execute($args, new ToolContext('alice')); self::fail('Unconfirmed direct call executed'); }
		catch (ArgumentValidationException) { self::assertSame([], $this->world->writes); }
		$this->world->unreadable = true;
		$this->expectException(ToolFailure::class);
		$this->world->tool->preview($args, new ToolContext('alice'));
	}

	/** @return iterable<string,array{bool,string,bool,?bool,string,?bool}> writes with return-false or before/after failures and failed read-back */
	public static function attempts(): iterable {
		foreach ([true, false] as $desired) {
			foreach (['', 'false', 'before', 'after'] as $failure) {
				foreach ([false, true] as $readFails) {
					$landed = in_array($failure, ['', 'after'], true);
					$changed = $readFails ? ($failure === '' ? true : null) : $landed;
					$outcome = $changed === null ? 'uncertain' : ($changed ? 'changed' : 'not_changed');
					yield json_encode([$desired,$failure,$readFails]) => [$desired,$failure,$readFails,$changed,$outcome,$readFails ? null : ($landed ? $desired : !$desired)];
				}
			}
		}
	}

	/** @param bool $desired requested favorite @param string $failure native failure @param bool $readFails failed read-back @param bool|null $changed proven change @param string $outcome receipt @param bool|null $now observed state @return void one attempt, no native exception leaked */
	#[DataProvider('attempts')]
	public function testReceiptReportsOneAttemptHonestly(bool $desired, string $failure, bool $readFails, ?bool $changed, string $outcome, ?bool $now): void {
		$this->world->ids['alice'] = $desired ? [] : [42];
		$this->world->failure = $failure;
		$this->world->readBackFails = $readFails;
		$args = ['path' => '/shared.txt', 'favorite' => $desired];
		$plan = $this->world->tool->preview($args, new ToolContext('alice'));
		$result = $this->confirm($args, $plan);
		self::assertSame([$changed,$outcome,$now,!$readFails && $now === $desired], [$result['changed'],$result['outcome'],$result['favorite'],$result['verified']]);
		self::assertSame([['alice',42,$desired]], $this->world->writes);
		self::assertSame([42], $this->world->ids['bob']);
		self::assertStringNotContainsString('private native failure', json_encode($result));
	}

	/** @param array<string,mixed> $args requested change @param array<string,mixed> $plan preview @param string $uid actor @return array<string,mixed> decoded receipt */
	private function confirm(array $args, array $plan, string $uid = 'alice'): array {
		$result = $this->world->tool->execute($args + ['confirm'=>true, PlanState::ARGUMENT=>$plan[PlanState::ARGUMENT]], new ToolContext($uid));
		return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}
}
