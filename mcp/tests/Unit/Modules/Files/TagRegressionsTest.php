<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Modules\Files\Presentation\TaggingMessages;
use OCA\Mcp\Modules\Files\Presentation\TaggingPlanText;
use OCA\Mcp\Modules\Files\Tagging\SetTagReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The #39 review of the published files_list_tags and files_set_tag over the verbatim native DAV pipeline of NC34 and
 * NC35: folders behave like files, an alias the Files gate hides refuses the item, the plan shows the user-visible tags
 * now and after the change (to an administrator too) and signs them by ID and name, and a receipt the native pipeline
 * cannot confirm says so instead of guessing.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TagRegressionsTest extends TestCase {
	private SetTagWorld $world;

	/** @return iterable<string,array{string}> the supported source pins */
	public static function pins(): iterable {
		yield 'NC34 server v34.0.4' => ['34'];
		yield 'NC35 server v35.0.1' => ['35'];
	}

	/**
	 * A folder is listed, assigned and unassigned through the same native relation as a file.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testAFolderIsListedAssignedAndUnassignedLikeAFile(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->relations[SetTagWorld::FOLDER] = [SetTagWorld::RESTRICTED];
		self::assertSame(['/d48', [SetTagWorld::RESTRICTED]], $this->listed('/d48'));

		$assign = ['path' => '/d48', 'tag' => 'Contract', 'assigned' => true];
		$plan = $this->world->preview->plan($assign, 'alice');
		self::assertSame([true, 'assign', false], [$plan['isDir'], $plan['change'], $plan['nothing_to_do']]);
		$receipt = $this->confirm($assign, $plan);
		self::assertSame([true, SetTagReceipt::CHANGED, true], [$receipt['changed'], $receipt['outcome'], $receipt['assigned']]);
		self::assertSame(['/d48', [SetTagWorld::CONTRACT, SetTagWorld::RESTRICTED]], $this->listed('/d48'), 'native order, by tag ID');

		$remove = ['path' => '/d48', 'tag_id' => SetTagWorld::CONTRACT, 'assigned' => false];
		$receipt = $this->confirm($remove, $this->world->preview->plan($remove, 'alice'));
		self::assertSame([true, SetTagReceipt::CHANGED, false], [$receipt['changed'], $receipt['outcome'], $receipt['assigned']]);
		self::assertSame([['assign', '48', SetTagWorld::CONTRACT], ['unassign', '48', SetTagWorld::CONTRACT]], $this->world->writes);
		self::assertContains('PUT systemtags-relations/files/48/1', $this->world->native->methods);
		self::assertContains('DELETE systemtags-relations/files/48/1', $this->world->native->methods);
	}

	/**
	 * An item reachable at its own path but also through an alias the Files gate hides is refused like a missing one,
	 * by the listing, the plan and the confirmed call, before its relation reaches DAV.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testAnAliasHiddenByTheFilesGateRefusesTheItemLikeAMissingOne(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->relations[SetTagWorld::ALIASED] = [SetTagWorld::CONTRACT];
		$path = '/f' . SetTagWorld::ALIASED . '.txt';
		self::assertSame(SetTagWorld::notFound(), $this->world->refusal(fn () => $this->world->lister->handle(['path' => $path], 'alice')));
		foreach ([true, false] as $assigned) {
			$arguments = ['path' => $path, 'tag' => 'Contract', 'assigned' => $assigned];
			self::assertSame(SetTagWorld::notFound(), $this->world->refusal(fn () => $this->world->preview->plan($arguments, 'alice')));
			self::assertSame(SetTagWorld::notFound(), $this->world->refusal(fn () => $this->world->handler->handle(
				$arguments + ['confirm' => true, PlanState::ARGUMENT => str_repeat('a', 64)], 'alice')));
		}
		self::assertSame([], $this->world->writes);
		self::assertNotContains('PROPFIND systemtags-relations/files/' . SetTagWorld::ALIASED, $this->world->native->methods,
			'the relation of the aliased item never reached DAV');
		self::assertSame([SetTagWorld::CONTRACT], $this->world->relations[SetTagWorld::ALIASED]);
	}

	/**
	 * The plan shows the user-visible tags of the item now and after the change, for an assignment, a removal and a
	 * no-op, without naming an invisible or an exclusion tag in its data or its text.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testThePlanShowsTheVisibleTagsNowAndAfterTheChangeAndNothingElse(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->relations[SetTagWorld::OWN] = [SetTagWorld::RESTRICTED, SetTagWorld::SECRET, SetTagWorld::EXCLUSION];
		$restricted = ['id' => SetTagWorld::RESTRICTED, 'name' => 'Restricted'];

		$assign = $this->world->preview->plan(['path' => '/f42.txt', 'tag' => 'Contract', 'assigned' => true], 'alice');
		self::assertSame([[$restricted], [$restricted, ['id' => SetTagWorld::CONTRACT, 'name' => 'Contract']]], [$assign['tags_now'], $assign['tags_after']]);
		$remove = $this->world->preview->plan(['path' => '/f42.txt', 'tag_id' => SetTagWorld::RESTRICTED, 'assigned' => false], 'alice');
		self::assertSame([[$restricted], []], [$remove['tags_now'], $remove['tags_after']]);

		$text = implode("\n", TaggingPlanText::set($assign) ?? []);
		self::assertStringContainsString('Tags you can see on it now: **Restricted**.', $text);
		self::assertStringContainsString('Tags you can see on it after the change: **Restricted**, **Contract**.', $text);
		self::assertStringContainsString('Tags you can see on it after the change: none.', implode("\n", TaggingPlanText::set($remove) ?? []));
		foreach ([$assign, $remove] as $plan) {
			$this->assertNoHiddenTag(json_encode($plan, JSON_THROW_ON_ERROR) . implode("\n", TaggingPlanText::set($plan) ?? []));
		}
		self::assertSame([], $this->world->writes, 'the plans wrote nothing');
	}

	/**
	 * A no-op plan keeps its "nothing to do" line and still shows both lists, for a tag already assigned and one
	 * already absent.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testANoOpPlanStillShowsTheVisibleTagsNowAndAfter(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->relations[SetTagWorld::OWN] = [SetTagWorld::RESTRICTED, SetTagWorld::SECRET];
		$restricted = ['id' => SetTagWorld::RESTRICTED, 'name' => 'Restricted'];

		$already = $this->world->preview->plan(['path' => '/f42.txt', 'tag' => 'Restricted', 'assigned' => true], 'alice');
		self::assertSame([true, [$restricted], [$restricted]], [$already['nothing_to_do'], $already['tags_now'], $already['tags_after']]);
		self::assertSame([
			'Nothing to do: **/f42.txt** already has the tag **Restricted**.', '',
			'- Tags you can see on it now: **Restricted**.',
			'- Tags you can see on it after the change: **Restricted**.',
		], TaggingPlanText::set($already));

		$absent = $this->world->preview->plan(['path' => '/f42.txt', 'tag' => 'Contract', 'assigned' => false], 'alice');
		self::assertSame([true, [$restricted], [$restricted]], [$absent['nothing_to_do'], $absent['tags_now'], $absent['tags_after']]);
		self::assertSame([
			'Nothing to do: **/f42.txt** does not have the tag **Contract**.', '',
			'- Tags you can see on it now: **Restricted**.',
			'- Tags you can see on it after the change: **Restricted**.',
		], TaggingPlanText::set($absent));
		foreach ([$already, $absent] as $plan) {
			$this->assertNoHiddenTag(json_encode($plan, JSON_THROW_ON_ERROR) . implode("\n", TaggingPlanText::set($plan) ?? []));
		}
	}

	/**
	 * To an administrator, whom the native relation and catalog answer with invisible tags too, an invisible tag named by
	 * ID or by name, to assign or to remove, is refused like a missing one with nothing written; in the valid calls the
	 * whole plan and its whole text name no invisible and no exclusion tag. files_list_tags keeps its published answer.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testAnAdministratorCanNeitherNameNorSeeAnInvisibleTag(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->admin = true;
		$this->world->relations[SetTagWorld::OWN] = [SetTagWorld::RESTRICTED, SetTagWorld::SECRET, SetTagWorld::EXCLUSION];
		$restricted = ['id' => SetTagWorld::RESTRICTED, 'name' => 'Restricted'];
		self::assertSame(['/f42.txt', [SetTagWorld::SECRET, SetTagWorld::RESTRICTED]], $this->listed('/f42.txt'),
			'the published files_list_tags answer of an administrator is unchanged');

		foreach ([['tag_id' => SetTagWorld::SECRET], ['tag' => 'Secret']] as $named) {
			foreach ([true, false] as $assigned) {
				$arguments = ['path' => '/f42.txt', 'assigned' => $assigned] + $named;
				self::assertSame(SetTagWorld::notFound(), $this->world->refusal(fn () => $this->world->preview->plan($arguments, 'alice')), json_encode($arguments));
				self::assertSame(SetTagWorld::notFound(), $this->world->refusal(fn () => $this->world->handler->handle(
					$arguments + ['confirm' => true, PlanState::ARGUMENT => str_repeat('a', 64)], 'alice')), json_encode($arguments));
			}
		}
		self::assertSame([], array_filter($this->world->native->methods, static fn (string $m): bool => !str_starts_with($m, 'PROPFIND ')));

		$cases = [
			[['tag' => 'Contract', 'assigned' => true], [$restricted, ['id' => SetTagWorld::CONTRACT, 'name' => 'Contract']]],
			[['tag_id' => SetTagWorld::RESTRICTED, 'assigned' => false], []],
			[['tag' => 'Restricted', 'assigned' => true], [$restricted]],
		];
		foreach ($cases as [$arguments, $after]) {
			$plan = $this->world->preview->plan(['path' => '/f42.txt'] + $arguments, 'alice');
			self::assertSame([[$restricted], $after], [$plan['tags_now'], $plan['tags_after']], json_encode($arguments));
			$this->assertNoHiddenTag(json_encode($plan, JSON_THROW_ON_ERROR) . "\n" . implode("\n", TaggingPlanText::set($plan) ?? []));
		}
		self::assertSame([], $this->world->writes);
	}

	/**
	 * A change of another visible tag of the item between the plan and the confirmation, an added one or a renamed one,
	 * makes the plan stale: nothing is written and the new plan shows the new state.
	 *
	 * @param string $major source pin
	 * @return void
	 */
	#[DataProvider('pins')]
	public function testAnotherVisibleTagAddedOrRenamedAfterThePlanMakesItStaleWithoutWriting(string $major): void {
		$this->world = new SetTagWorld($this, $major);
		$arguments = ['path' => '/f42.txt', 'tag' => 'Contract', 'assigned' => true];
		$plan = $this->world->preview->plan($arguments, 'alice');
		$this->world->relations[SetTagWorld::OWN] = [SetTagWorld::RESTRICTED];
		$changed = $this->stale($arguments, $plan);
		self::assertSame([['id' => SetTagWorld::RESTRICTED, 'name' => 'Restricted']], $changed->plan['tags_now']);

		$plan = $this->world->preview->plan($arguments, 'alice');
		$this->world->names[SetTagWorld::RESTRICTED] = 'Restricted (old)';
		$changed = $this->stale($arguments, $plan);
		self::assertSame([['id' => SetTagWorld::RESTRICTED, 'name' => 'Restricted (old)']], $changed->plan['tags_now']);
		self::assertSame([], $this->world->writes);
	}

	/** @return iterable<string,array{string,bool,string,bool,array<string,mixed>}> each failing write and read-back, for both changes, and the receipt it gives */
	public static function uncertain(): iterable {
		foreach (self::pins() as $pin => [$major]) {
			foreach ([[true, 'assign'], [false, 'remove']] as [$assigned, $change]) {
				$was = !$assigned;
				yield $change . ', fails before commit, read-back works, on ' . $pin => [$major, $assigned, 'before', false,
					['changed' => false, 'outcome' => SetTagReceipt::NOT_CHANGED, 'assigned' => $was]];
				yield $change . ', fails before commit, read-back fails, on ' . $pin => [$major, $assigned, 'before', true,
					['changed' => null, 'outcome' => SetTagReceipt::UNCERTAIN, 'assigned' => null, 'tags' => null]];
				yield $change . ', fails after commit, read-back works, on ' . $pin => [$major, $assigned, 'after', false,
					['changed' => true, 'outcome' => SetTagReceipt::CHANGED, 'assigned' => $assigned]];
				yield $change . ', fails after commit, read-back fails, on ' . $pin => [$major, $assigned, 'after', true,
					['changed' => null, 'outcome' => SetTagReceipt::UNCERTAIN, 'assigned' => null, 'tags' => null]];
				yield $change . ', acknowledged, read-back fails, on ' . $pin => [$major, $assigned, '', true,
					['changed' => true, 'outcome' => SetTagReceipt::CHANGED, 'assigned' => null, 'tags' => null]];
			}
		}
	}

	/**
	 * A receipt says what is known after the one write attempt: a write that raised after the native commit is a change
	 * when the read-back shows it, no change when the read-back shows the old state, and uncertain (changed: null) when
	 * the read-back fails too; never a guessed false, and never a second attempt.
	 *
	 * @param string $major source pin
	 * @param bool $assigned whether the call assigns the tag (else it removes it)
	 * @param string $failWrite when the native store fails the write: '', 'before' or 'after' its commit
	 * @param bool $failReadBack whether the native relation read fails once the write was attempted
	 * @param array<string,mixed> $expected the receipt fields that tell what is known
	 * @return void
	 */
	#[DataProvider('uncertain')]
	public function testAReceiptSaysWhatIsKnownAfterTheOneWriteAttempt(string $major, bool $assigned, string $failWrite, bool $failReadBack, array $expected): void {
		$this->world = new SetTagWorld($this, $major);
		$this->world->relations[SetTagWorld::OWN] = $assigned ? [] : [SetTagWorld::CONTRACT];
		$this->world->failWrite = $failWrite;
		$this->world->readsFailAfterWrite = $failReadBack;
		$arguments = ['path' => '/f42.txt', 'tag' => 'Contract', 'assigned' => $assigned];
		$receipt = $this->confirm($arguments, $this->world->preview->plan($arguments, 'alice'));
		self::assertSame($expected, array_intersect_key($receipt, $expected));
		$error = match (true) {
			$failWrite === '' => null,
			$failReadBack => TaggingMessages::writeUncertain(),
			default => TaggingMessages::writeFailed(),
		};
		self::assertSame($error, $receipt['error'] ?? null);
		self::assertSame($failWrite === 'before' ? [] : [[$assigned ? 'assign' : 'unassign', '42', SetTagWorld::CONTRACT]], $this->world->writes);
		self::assertCount(1, array_filter($this->world->native->methods, static fn (string $m): bool => str_starts_with($m, 'PUT ') || str_starts_with($m, 'DELETE ')),
			'one attempt, no automatic retry');
	}

	/**
	 * @param array<string,mixed> $arguments plan arguments
	 * @param array<string,mixed> $plan the stale plan
	 * @return PlanChanged the refusal of its confirmation, after checking it wrote nothing
	 */
	private function stale(array $arguments, array $plan): PlanChanged {
		try {
			$this->confirm($arguments, $plan);
		} catch (PlanChanged $changed) {
			self::assertSame(TaggingMessages::planChanged(), $changed->plan['warnings'][0]['message']);
			return $changed;
		}
		self::fail('A plan whose visible tags changed was confirmed');
	}

	/** @param string $text plan data or text @return void it names no invisible and no exclusion tag */
	private function assertNoHiddenTag(string $text): void {
		foreach (['Secret', 'Hide from MCP', '"' . SetTagWorld::SECRET . '"', '"' . SetTagWorld::EXCLUSION . '"'] as $leak) {
			self::assertStringNotContainsString($leak, $text);
		}
	}

	/**
	 * @param string $path path to list
	 * @return array{string,list<string>} the listed path and the IDs of its tags
	 */
	private function listed(string $path): array {
		$listed = json_decode($this->world->lister->handle(['path' => $path], 'alice')['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		return [$listed['path'], array_column($listed['tags'], 'id')];
	}

	/**
	 * @param array<string,mixed> $arguments plan arguments
	 * @param array<string,mixed> $plan the plan they produced
	 * @return array<string,mixed> the decoded result of the confirmed call
	 */
	private function confirm(array $arguments, array $plan): array {
		$result = $this->world->tool->execute($arguments + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], new ToolContext('alice'));
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}
}
