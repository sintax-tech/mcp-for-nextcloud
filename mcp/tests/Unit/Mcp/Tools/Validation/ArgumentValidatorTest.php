<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools\Validation;

use InvalidArgumentException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use PHPUnit\Framework\TestCase;

/**
 * Covers the list-of-types form (e.g. ["string", "null"]) plus the nested objects and arrays the batch tools need.
 *
 * Both batch tools depend on this and name nested fields differently in their own schemas: files_move_batch
 * takes moves[] of {from,to}, talk_send_batch takes items[] of {message,reply_to}. The cases from both live
 * here, so a nested list of objects is proven once for each shape rather than twice for the same one.
 */
final class ArgumentValidatorTest extends TestCase {
	/** Nested schema failures expose a safe rule and field, never the rejected value. */
	public function testFailureIncludesStructuredRule(): void {
		try {
			ArgumentValidator::validate(['properties' => ['limit' => ['type' => 'integer', 'maximum' => 100]]], ['limit' => 987654]);
			$this->fail('accepted invalid limit');
		} catch (InvalidArgumentException $e) {
			$this->assertSame(['field' => 'limit', 'rule' => 'expected integer; maximum 100'], $e->details());
			$this->assertStringNotContainsString('987654', json_encode($e->details()));
		}
	}

	/**
	 * @return array<string, mixed> a root with one declared argument and an array whose items declare other names
	 */
	private function nestedSchema(): array {
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'path' => ['type' => 'string'],
			'moves' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
				'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']]]],
		]];
	}

	/** @return array{field: string, rule: string} the details the validator gives for an argument set */
	private function details(array $arguments): array {
		try {
			ArgumentValidator::validate($this->nestedSchema(), $arguments);
		} catch (\OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException $e) {
			return $e->details();
		}
		$this->fail('accepted ' . json_encode($arguments));
	}

	/** A name nobody declared is not echoed: the field is the object it was found in, and never empty. */
	public function testAnUndeclaredPropertyNamesTheParentInsteadOfEchoingIt(): void {
		$root = $this->details(['bogus' => 'secret-value']);
		$this->assertSame('arguments', $root['field']);
		$this->assertNotSame('', $root['rule']);
		$nested = $this->details(['moves' => [['from' => '/a', 'bogus' => 'x']]]);
		$this->assertSame('moves[0]', $nested['field']);
		$this->assertStringNotContainsString('bogus', json_encode([$root, $nested]));
		$this->assertStringNotContainsString('secret-value', json_encode([$root, $nested]));
	}

	/** A name the schema declares somewhere is the argument the client meant, so it is named in the field. */
	public function testAPropertyDeclaredAtAnotherLevelIsNamedAsTheField(): void {
		$this->assertSame('from', $this->details(['from' => '/a'])['field']);
		$this->assertSame('moves[0].path', $this->details(['moves' => [['path' => '/a']]])['field']);
	}

	/** @return array<string, mixed> schema with a nullable string and no default */
	private function schema(): array {
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'duedate' => ['type' => ['string', 'null'], 'maxLength' => 10],
		]];
	}

	public function testNullableAcceptsNullStringAndAbsence(): void {
		$this->assertSame(['duedate' => null], ArgumentValidator::validate($this->schema(), ['duedate' => null]));
		$this->assertSame(['duedate' => '2026-10-01'], ArgumentValidator::validate($this->schema(), ['duedate' => '2026-10-01']));
		$this->assertSame([], ArgumentValidator::validate($this->schema(), []));
	}

	public function testNullableRejectsOtherTypesAndBrokenConstraints(): void {
		foreach ([5, true, '2026-10-01-extra'] as $value) {
			try {
				ArgumentValidator::validate($this->schema(), ['duedate' => $value]);
				$this->fail('accepted ' . var_export($value, true));
			} catch (InvalidArgumentException $e) {
				$this->assertSame('Invalid argument: duedate', $e->getMessage());
			}
		}
	}

	/** @return array<string, mixed> a schema with one nested object and one array of objects, as talk_send_batch needs */
	private function batchSchema(): array {
		return ['properties' => [
			'target' => [
				'type' => 'object',
				'properties' => [
					'user' => ['type' => 'string', 'maxLength' => 64],
					'kind' => ['type' => 'string', 'enum' => ['deck_card', 'url']],
				],
				'required' => ['user'],
			],
			'items' => [
				'type' => 'array',
				'minItems' => 1,
				'maxItems' => 2,
				'items' => [
					'type' => 'object',
					'properties' => [
						'message' => ['type' => 'string', 'minLength' => 1],
						'reply_to' => ['type' => 'integer', 'minimum' => 1, 'default' => 0],
					],
					'required' => ['message'],
				],
			],
		], 'required' => ['items']];
	}

	public function testNestedObjectAndArrayOfObjectsAreValidated(): void {
		$out = ArgumentValidator::validate($this->batchSchema(), [
			'target' => ['user' => 'alice', 'kind' => 'deck_card'],
			'items' => [['message' => 'oi'], ['message' => 'tchau', 'reply_to' => 7]],
		]);

		$this->assertSame(['user' => 'alice', 'kind' => 'deck_card'], $out['target']);
		$this->assertSame([['message' => 'oi', 'reply_to' => 0], ['message' => 'tchau', 'reply_to' => 7]], $out['items']);
	}

	public function testAnAbsentNestedObjectStaysAbsentAndGainsNoDefaults(): void {
		$this->assertSame(['items' => [['message' => 'oi', 'reply_to' => 0]]], ArgumentValidator::validate($this->batchSchema(), ['items' => [['message' => 'oi']]]));
	}

	public function testUnknownKeyInsideANestedObjectNamesThePath(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => [['message' => 'oi', 'surprise' => 1]]]);
			$this->fail('accepted an unknown nested key');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Unknown argument: items[0].surprise', $e->getMessage());
		}
	}

	public function testMissingRequiredKeyInsideAnArrayElementNamesThePath(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => [['message' => 'oi'], ['reply_to' => 3]]]);
			$this->fail('accepted an array element without its required key');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Missing argument: items[1].message', $e->getMessage());
		}
	}

	public function testBrokenScalarInsideAnArrayElementNamesThePath(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => [['message' => 'oi'], ['message' => 'tchau', 'reply_to' => 0]]]);
			$this->fail('accepted reply_to below the minimum');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: items[1].reply_to', $e->getMessage());
		}
	}

	public function testEnumRefusesAValueOutsideTheList(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['target' => ['user' => 'alice', 'kind' => 'calendar_event'], 'items' => [['message' => 'oi']]]);
			$this->fail('accepted a kind outside the enum');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: target.kind', $e->getMessage());
		}
	}

	public function testArrayBoundariesAreEnforced(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => [['message' => 'a'], ['message' => 'b'], ['message' => 'c']]]);
			$this->fail('accepted more items than maxItems');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: items', $e->getMessage());
		}

		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => []]);
			$this->fail('accepted fewer items than minItems');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: items', $e->getMessage());
		}
	}

	public function testAListIsNotAnObjectAndAnObjectIsNotAList(): void {
		try {
			ArgumentValidator::validate($this->batchSchema(), ['target' => ['alice'], 'items' => [['message' => 'oi']]]);
			$this->fail('accepted a list where an object was declared');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: target', $e->getMessage());
		}

		try {
			ArgumentValidator::validate($this->batchSchema(), ['items' => ['message' => 'oi']]);
			$this->fail('accepted an object where a list was declared');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Invalid argument: items', $e->getMessage());
		}
	}

	public function testScalarAndStringValuesAreStillRefusedForStructuredProperties(): void {
		foreach (['items', 'target'] as $key) {
			try {
				ArgumentValidator::validate($this->batchSchema(), [$key => 'nope', 'items' => []]);
				$this->fail('accepted a string for ' . $key);
			} catch (InvalidArgumentException $e) {
				$this->assertSame('Invalid argument: ' . $key, $e->getMessage());
			}
		}
	}

	public function testAListOfArgumentsIsStillRefusedAtTheRoot(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid arguments');
		ArgumentValidator::validate($this->batchSchema(), [['message' => 'oi']]);
	}

	/** @return array<string, mixed> a schema with a list of {from,to}, as files_move_batch declares */
	private function movesSchema(): array {
		return ['type' => 'object', 'additionalProperties' => false, 'properties' => [
			'moves' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => [
				'type' => 'object', 'additionalProperties' => false,
				'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']],
				'required' => ['from', 'to'],
			]],
		]];
	}

	/** The registry validates the batch, not the handler, and every broken shape is named where it broke. */
	public function testValidatesAListOfObjects(): void {
		$schema = $this->movesSchema();
		$this->assertSame([['from' => '/a', 'to' => '/b']],
			ArgumentValidator::validate($schema, ['moves' => [['from' => '/a', 'to' => '/b']]])['moves']);
		$casos = [
			[[['from' => '/a']], 'Missing argument: moves[0].to'],
			[[['from' => '/a', 'to' => '/b', 'extra' => 1]], 'Unknown argument: moves[0].extra'],
			[[['from' => 1, 'to' => '/b']], 'Invalid argument: moves[0].from'],
			['nao-lista', 'Invalid argument: moves'],
		];
		foreach ($casos as [$moves, $esperado]) {
			try {
				ArgumentValidator::validate($schema, ['moves' => $moves]);
				$this->fail('accepted ' . json_encode($moves));
			} catch (InvalidArgumentException $e) {
				$this->assertSame($esperado, $e->getMessage());
			}
		}
	}

	public function testEnforcesItemCountBounds(): void {
		$schema = ['type' => 'object', 'properties' => ['paths' => ['type' => 'array', 'maxItems' => 2]]];
		$this->assertSame(['paths' => ['/a', '/b']], ArgumentValidator::validate($schema, ['paths' => ['/a', '/b']]));
		$this->expectException(InvalidArgumentException::class);
		ArgumentValidator::validate($schema, ['paths' => ['/a', '/b', '/c']]);
	}

	/** An object property applies defaults and rejects unknown keys, exactly like a top-level schema. */
	public function testValidatesAnObjectProperty(): void {
		$schema = ['type' => 'object', 'properties' => ['payload' => [
			'type' => 'object', 'additionalProperties' => false, 'properties' => ['name' => ['type' => 'string']],
		]]];
		$this->assertSame(['payload' => ['name' => 'x']], ArgumentValidator::validate($schema, ['payload' => ['name' => 'x']]));
		try {
			ArgumentValidator::validate($schema, ['payload' => ['outro' => 'x']]);
			$this->fail('accepted an unknown key in an object property');
		} catch (InvalidArgumentException $e) {
			$this->assertSame('Unknown argument: payload.outro', $e->getMessage());
		}
	}

	public function testConstStillApplies(): void {
		$schema = ['properties' => ['confirm' => ['type' => 'boolean', 'const' => true]], 'required' => ['confirm']];
		$this->assertSame(['confirm' => true], ArgumentValidator::validate($schema, ['confirm' => true]));
		$this->expectException(InvalidArgumentException::class);
		ArgumentValidator::validate($schema, ['confirm' => false]);
	}

	/** A number is an integer or a finite float, within its bounds; NaN, infinities and strings are refused. */
	public function testNumberAcceptsIntegersAndFiniteFloatsOnly(): void {
		$schema = ['properties' => ['n' => ['type' => 'number', 'minimum' => -10, 'maximum' => 10]]];
		foreach ([3, 2.5, -10, 10.0, 0.1] as $ok) {
			$this->assertSame(['n' => $ok], ArgumentValidator::validate($schema, ['n' => $ok]));
		}
		foreach ([NAN, INF, -INF, 10.5, -11, '2.5', true, null] as $bad) {
			try {
				ArgumentValidator::validate($schema, ['n' => $bad]);
				$this->fail('accepted ' . var_export($bad, true));
			} catch (InvalidArgumentException $e) {
				$this->assertSame(['field' => 'n', 'rule' => 'expected number; minimum -10; maximum 10'], $e->details());
			}
		}
	}

	/** A map validates every value against one schema and counts its entries; a failure names only the map. */
	public function testAMapValidatesItsValuesAndNamesOnlyTheMap(): void {
		$schema = ['properties' => ['cells' => ['type' => 'object', 'minProperties' => 1, 'maxProperties' => 2,
			'additionalProperties' => ['type' => ['string', 'number', 'boolean']]]]];
		$this->assertSame(['cells' => ['A1' => 'x', 'B2' => 2.5]], ArgumentValidator::validate($schema, ['cells' => ['A1' => 'x', 'B2' => 2.5]]));
		$this->assertSame(['cells' => ['C3' => false]], ArgumentValidator::validate($schema, ['cells' => ['C3' => false]]));
		$cases = [
			[[], 'expected object; minimum items 1; maximum items 2'],
			[['A1' => 1, 'B1' => 2, 'C1' => 3], 'expected object; minimum items 1; maximum items 2'],
			[['SECRETKEY' => ['nested' => 'SECRETVALUE']], 'expected string or number or boolean'],
			[['SECRETKEY' => null], 'expected string or number or boolean'],
			[['SECRETKEY' => NAN], 'expected string or number or boolean'],
			[['x', 'y'], 'expected object'],
		];
		foreach ($cases as [$cells, $rule]) {
			try {
				ArgumentValidator::validate($schema, ['cells' => $cells]);
				$this->fail('accepted ' . json_encode($cells, JSON_PARTIAL_OUTPUT_ON_ERROR));
			} catch (InvalidArgumentException $e) {
				$this->assertSame('Invalid argument: cells', $e->getMessage());
				$this->assertSame(['field' => 'cells', 'rule' => $rule], $e->details());
				$this->assertStringNotContainsString('SECRET', $e->getMessage() . json_encode($e->details()));
			}
		}
	}

	/** An entry may be a plain string or an object; each form follows its own rules and a failure names the exact field. */
	public function testAStringOrObjectEntryFollowsTheRulesOfItsForm(): void {
		$schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['emails' => ['type' => 'array', 'items' => [
			'type' => ['string', 'object'], 'minLength' => 1, 'maxLength' => 5, 'additionalProperties' => false,
			'required' => ['value'], 'properties' => ['value' => ['type' => 'string', 'maxLength' => 5], 'preferred' => ['type' => 'boolean']],
		]]]];
		$valid = ['emails' => ['a@b', ['value' => 'c@d', 'preferred' => true]]];
		$this->assertSame($valid, ArgumentValidator::validate($schema, $valid));
		foreach ([['a@b', ''], ['a@b', '123456'], ['a@b', 7], ['a@b', null], ['a@b', []], ['a@b', ['x']], ['a@b', ['preferred' => true]],
			['a@b', ['value' => 7]], ['a@b', ['value' => '123456']], ['a@b', ['value' => 'x', 'other' => 1]]] as $emails) {
			try {
				ArgumentValidator::validate($schema, ['emails' => $emails]);
				$this->fail('accepted ' . json_encode($emails));
			} catch (InvalidArgumentException $e) {
				$this->assertStringStartsWith('emails[1]', $e->details()['field']);
			}
		}
	}

	/** A map is never the root of a call, and declares no properties of its own. */
	public function testAMapWithDeclaredPropertiesOrAtTheRootIsAProgrammingError(): void {
		$this->expectException(\LogicException::class);
		ArgumentValidator::validate(['properties' => ['m' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']],
			'additionalProperties' => ['type' => 'string']]]], ['m' => ['a' => 'x']]);
	}
}
