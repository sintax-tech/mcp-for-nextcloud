<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Importing\ImportLock;
use OCA\Mcp\Tests\Unit\InMemoryLocks;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use OCA\Mcp\Tests\Unit\Tools\Tasks\IneffectiveLocks;
use PHPUnit\Framework\TestCase;

/** The UID an import stores is free in every readable address book, when planned and when written, and the refusal says no more than the grants allow. */
final class ImportUidGuardTest extends TestCase {
	/** A UID no contact of the scene has; a UUID v4, as the generated ones. */
	private const UID = '3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92';

	private ContactsScene $scene;
	private InMemoryLocks $locks;

	/** @return void alice's books, over a server whose locking works */
	protected function setUp(): void {
		$this->scene = new ContactsScene($this);
		$this->scene->locks = $this->locks = new InMemoryLocks();
	}

	/** @return void a generated UID is searched by the plan as a sent one is */
	public function testThePlanSearchesTheGeneratedUid(): void {
		$carried = ['vcard' => self::withoutUid(), 'plan_state' => self::UID . '.' . str_repeat('0', 64)];
		self::assertSame(self::UID, $this->plan($carried)['after']['uid']);
		$this->scene->contacts->plant(2, 'x.vcf', self::card());
		self::assertStringContainsString('“Equipe”', $this->refusal(fn () => $this->plan($carried)));
	}

	/** @return void the confirmation searches it again, in the chosen address book too, so one plan is never stored twice */
	public function testTheConfirmationSearchesTheGeneratedUid(): void {
		$call = ['vcard' => self::withoutUid()];
		$plan = $this->plan($call);
		$this->scene->contacts->plant(2, 'x.vcf', ContactsScene::card($plan['after']['uid'], 'Bia', 'NOTE:x'));
		self::assertStringContainsString('“Equipe”', $this->refusal(fn () => $this->confirm($plan, $call)));
		unset($this->scene->contacts->cards[2]['x.vcf']);
		self::assertSame('imported', $this->confirm($plan, $call)['outcome']);
		self::assertStringContainsString('“Contatos”', $this->refusal(fn () => $this->confirm($plan, $call)));
	}

	/** @return void without the read grant the refusal names neither the address book nor the UID, and with it the book is named */
	public function testTheRefusalFollowsTheReadGrant(): void {
		$this->scene->contacts->plant(2, 'x.vcf', self::card());
		foreach ([true, false] as $reads) {
			$grants = $this->createMock(GrantPolicy::class);
			$grants->method('granted')->willReturnCallback(static fn (string $user, string $module, string $operation): bool => $operation === 'create' || ($reads && $operation === 'read'));
			$this->scene->grants = $grants;
			foreach ([fn () => $this->plan(), fn () => $this->confirm(['plan_state' => str_repeat('0', 64)])] as $call) {
				$message = $this->refusal($call);
				self::assertSame([$reads, $reads, !$reads],
					[str_contains($message, 'Equipe'), str_contains($message, self::UID), str_contains($message, 'its UID is already in use. Use another UID')], $message);
			}
		}
	}

	/** @return void another import of the UID that ended just before this one held the lock is found */
	public function testTheLastCheckRunsUnderTheLock(): void {
		$plan = $this->plan();
		$this->locks->onAcquire = fn () => $this->scene->contacts->plant(2, 'x.vcf', self::card());
		self::assertStringContainsString('“Equipe”', $this->refusal(fn () => $this->confirm($plan), false));
		self::assertSame([], $this->scene->contacts->log);
		self::assertSame([[ImportLock::key(self::UID)], []], [$this->locks->acquired, $this->locks->held]);
	}

	/** @return void while one import writes, a second one of the same UID into another address book is refused */
	public function testASecondImportIsRefusedWhileTheFirstWrites(): void {
		$team = ['addressbook' => ContactsScene::TEAM, 'confirm_shared' => true];
		$plans = [$this->plan(), $this->plan($team)];
		$second = null;
		$this->scene->contacts->onStore = function (string $data) use ($plans, $team, &$second): string {
			$second = $this->refusal(fn () => $this->confirm($plans[1], $team));
			return $data;
		};
		self::assertSame('imported', $this->confirm($plans[0])['outcome']);
		self::assertStringContainsString('in progress', (string)$second);
		self::assertCount(1, $this->scene->contacts->log);
		self::assertSame([], $this->locks->held);
	}

	/** @return void a failed write releases the lock */
	public function testAFailureReleasesTheLock(): void {
		$plan = $this->plan();
		$this->scene->contacts->onStore = static fn () => throw new \RuntimeException('Unexpected CardDAV status');
		try {
			$this->confirm($plan);
			self::fail('imported');
		} catch (\RuntimeException $failure) {
			self::assertSame('Unexpected CardDAV status', $failure->getMessage());
			self::assertSame([], $this->locks->held);
		}
	}

	/** @return void a server whose locking excludes nothing still plans, but neither a creation nor an update is written */
	public function testLockingThatExcludesNothingIsRefused(): void {
		$this->scene->locks = new IneffectiveLocks();
		foreach ([[], ['vcard' => ContactsScene::card('c1', 'Maria Lima', 'NOTE:x')]] as $call) {
			$plan = $this->plan($call);
			self::assertStringContainsString('file locking', $this->refusal(fn () => $this->confirm($plan, $call)));
		}
	}

	/** @return void the backup is made before the lock, and a contact that changed since then is not replaced */
	public function testTheBackupIsOutsideTheLock(): void {
		$call = ['vcard' => ContactsScene::card('c1', 'Maria Lima', 'NOTE:x')];
		$plan = $this->plan($call);
		$during = null;
		$this->scene->duringBackup = function () use (&$during): void {
			$during = $this->locks->acquired;
		};
		$newer = ContactsScene::card('c1', 'Outra', 'NOTE:y');
		$this->locks->onAcquire = fn () => $this->scene->contacts->plant(1, 'c1.vcf', $newer);
		self::assertStringContainsString('etag differs', $this->refusal(fn () => $this->confirm($plan, $call), false));
		self::assertSame([[], 1, [ImportLock::key('c1')], []], [$during, count($this->scene->saves), $this->locks->acquired, $this->locks->held]);
		self::assertSame([$newer, []], [$this->scene->contacts->cards[1]['c1.vcf']['data'], $this->scene->contacts->log]);
	}

	/** @return void a lock that cannot be released after the write does not hide the receipt */
	public function testTheReceiptSurvivesAFailedRelease(): void {
		$this->scene->locks = $locks = new FailingLocks('release');
		self::assertSame('imported', $this->confirm($this->plan())['outcome']);
		self::assertSame(['acquire', 'release'], $locks->calls);
	}

	/** @return void a lock the server could not take leaves every address book as it was */
	public function testAFailedLockWritesNothing(): void {
		$this->scene->locks = new FailingLocks('after');
		self::assertStringContainsString('could not lock', $this->refusal(fn () => $this->confirm($this->plan())));
	}

	/** @return void the key fits the 64 characters the server keeps, and tells UIDs apart */
	public function testTheKeyFitsTheServer(): void {
		self::assertSame(64, strlen(ImportLock::key(self::UID)));
		self::assertNotSame(ImportLock::key('a'), ImportLock::key('b'));
	}

	/**
	 * @param \Closure $call call that must be refused
	 * @param bool $unchanged whether the address books must be as they were before the call
	 * @return string the refusal
	 */
	private function refusal(\Closure $call, bool $unchanged = true): string {
		$before = $this->scene->contacts->state();
		try {
			$call();
		} catch (ToolFailure $refusal) {
			if ($unchanged) {
				self::assertSame($before, $this->scene->contacts->state());
			}
			return $refusal->getMessage();
		}
		self::fail('accepted');
	}

	/**
	 * @param array<string, mixed> $changes arguments that change the call
	 * @return array<string, mixed> its plan
	 */
	private function plan(array $changes = []): array {
		return $this->scene->module()->preview('contacts_import_contact', $changes + self::arguments(), 'alice');
	}

	/**
	 * @param array<string, mixed> $plan plan being confirmed
	 * @param array<string, mixed> $changes arguments that change the call
	 * @return array<string, mixed> receipt of the confirmed import
	 */
	private function confirm(array $plan, array $changes = []): array {
		$approved = array_filter(['etag' => $plan['etag'] ?? null, 'plan_state' => $plan['plan_state']]) + ['confirm' => true];
		$result = $this->scene->module()->call('contacts_import_contact', $approved + $changes + self::arguments(), 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed> a new contact for the personal book of alice */
	private static function arguments(): array {
		return ['addressbook' => ContactsScene::PERSONAL, 'vcard' => self::card()];
	}

	/** @return string a card with the UID of the test */
	private static function card(): string {
		return ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
	}

	/** @return string the same card without a UID */
	private static function withoutUid(): string {
		return str_replace('UID:' . self::UID . "\r\n", '', self::card());
	}
}
