<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleLimit};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** The bounded shared envelope validates every rule and admission reference before returning a snapshot. */
final class EventRuleDocumentTest extends TestCase {
	/** @return void Genuine absence and explicit empty documents stay distinct at the config boundary. */
	public function testAbsentAndExplicitEmptyAreValidWithoutCreatingRules(): void {
		$codec = new EventRuleDocument();
		self::assertSame(['rules' => [], 'admissionRefs' => []], $codec->decode(null));
		self::assertSame(['rules' => [], 'admissionRefs' => []], $codec->decode($codec->encode([], [])));
	}

	/** @return void Personal and administrative layers with equal UID remain separate typed rules. */
	public function testTypedRulesRoundTripWithoutChangingTheirKeys(): void {
		$codec = new EventRuleDocument();
		$rules = [new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1),
			new EventExclusionRule(str_repeat('b', 32), EventExclusionIdentity::administrative('scheduled', 'uid', null), 2)];
		$decoded = $codec->decode($codec->encode($rules, []));
		self::assertCount(2, $decoded['rules']);
		foreach ($rules as $index => $rule) {
			self::assertSame($rule->id, $decoded['rules'][$index]->id);
			self::assertSame($rule->identity->key(), $decoded['rules'][$index]->identity->key());
		}
	}

	/** @return void Unknown versions, extra fields, list/object confusion and unsupported families invalidate the whole read. */
	public function testMalformedEnvelopesAndUnknownFamiliesFailClosed(): void {
		$codec = new EventRuleDocument();
		foreach (['', '{}', '[]', '{"v":2,"rules":[],"admissionRefs":[]}', '{"v":1,"rules":{},"admissionRefs":[]}',
			'{"v":1,"rules":[],"admissionRefs":{}}', '{"v":1,"rules":[],"admissionRefs":[],"extra":true}',
			'{"v":1,"rules":[{"ruleId":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","family":"unknown","identity":{},"createdAt":0}],"admissionRefs":[]}'] as $raw) {
			try { $codec->decode($raw); self::fail('Invalid policy became a valid empty/partial read'); }
			catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void A corrupt late record is not ignored even when earlier records already deny access. */
	public function testWholeDocumentValidationPrecedesAnyResult(): void {
		$codec = new EventRuleDocument();
		$raw = $codec->encode([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1)], []);
		$document = json_decode($raw, true);
		$document['rules'][] = ['SECRET' => 'UID'];
		$this->expectException(PolicyUnavailable::class);
		$codec->decode(json_encode($document, JSON_THROW_ON_ERROR));
	}

	/** @return void Duplicate opaque IDs or duplicate typed identities cannot create ambiguous remove/undo behavior. */
	public function testDuplicateRulesAreRefusedBeforeEncoding(): void {
		$codec = new EventRuleDocument();
		$a = new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', 'uid'), 1);
		foreach ([[$a, $a], [$a, new EventExclusionRule(str_repeat('b', 32), $a->identity, 2)]] as $rules) {
			try { $codec->encode($rules, []); self::fail('Ambiguous duplicate accepted'); }
			catch (InvalidArgumentException $error) { self::assertSame('Invalid or duplicate event rule', $error->getMessage()); }
		}
	}

	/** @return void A reference is never a rule/receipt ID, and a missing occurrence codec cannot silently drop one. */
	public function testUnknownAdmissionCodecClosesTheRead(): void {
		$this->expectException(PolicyUnavailable::class);
		(new EventRuleDocument())->decode('{"v":1,"rules":[],"admissionRefs":[{"ref":"event-admission:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","owner":"alice","identity":{"event":{"kind":"admin.uid","subjectId":null,"uid":"uid"},"rid":{"type":"date","value":"20260101"}},"createdAt":1}]}');
	}

	/** @return void The count cap is inclusive, and one extra record fails before a config write can occur. */
	public function testRuleCountLimitIsExplicitAndCheckedBeforeWrite(): void {
		$codec = new EventRuleDocument();
		$rules = [];
		for ($i = 0; $i < EventRuleDocument::MAX_ENTRIES; ++$i) {
			$rules[] = new EventExclusionRule(sprintf('%032x', $i), EventExclusionIdentity::personal('alice', 'uid-' . $i), 1);
		}
		self::assertCount(EventRuleDocument::MAX_ENTRIES, $codec->decode($codec->encode($rules, []))['rules']);
		$rules[] = new EventExclusionRule(str_repeat('f', 32), EventExclusionIdentity::personal('alice', 'overflow'), 1);
		$this->expectException(EventRuleLimit::class);
		$codec->encode($rules, []);
	}

	/** @return void The byte cap is inclusive and does not silently truncate a UID when it is exceeded. */
	public function testExactEncodedByteBoundaryIsAcceptedAndOneMoreByteIsRefused(): void {
		$codec = new EventRuleDocument();
		$rule = static fn (string $uid): EventExclusionRule => new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', $uid), 1);
		$overhead = strlen($codec->encode([$rule('x')], [])) - 1;
		$uid = str_repeat('x', EventRuleDocument::MAX_BYTES - $overhead);
		$raw = $codec->encode([$rule($uid)], []);
		self::assertSame(EventRuleDocument::MAX_BYTES, strlen($raw));
		self::assertSame($uid, $codec->decode($raw)['rules'][0]->identity->baseIdentity()->uid);
		$this->expectException(EventRuleLimit::class);
		$codec->encode([$rule($uid . 'x')], []);
	}

	/** @return void UTF-8 data is capped in encoded bytes, not a misleading character count. */
	public function testOversizeDocumentIsRejectedOnBothReadAndWrite(): void {
		$codec = new EventRuleDocument();
		try {
			$codec->encode([new EventExclusionRule(str_repeat('a', 32), EventExclusionIdentity::personal('alice', str_repeat('é', EventRuleDocument::MAX_BYTES)), 1)], []);
			self::fail('Oversize policy accepted');
		} catch (EventRuleLimit $error) { self::assertSame('Event exclusion policy capacity exceeded', $error->getMessage()); }
		$this->expectException(PolicyUnavailable::class);
		$codec->decode(str_repeat(' ', EventRuleDocument::MAX_BYTES + 1));
	}
}
