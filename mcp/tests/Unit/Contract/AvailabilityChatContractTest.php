<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\{ChatAppsNegotiation, ChatAppsSetting};
use OCA\Mcp\Mcp\Prompts\PromptCatalog;
use OCA\Mcp\Mcp\Protocol\{McpProtocol, ServerIdentity};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Calendar\{AvailabilitySource, CalendarModule};
use OCA\Mcp\Modules\Calendar\Integration\CalendarAvailability;
use OCA\Mcp\Modules\Calendar\Reading\{AvailabilityCandidates, AvailabilityParticipants, AvailabilityQuery, AvailabilityWindow, CheckAvailabilityHandler, SuggestionInput, SuggestTimesHandler};
use OCA\Mcp\Modules\Calendar\Tools\{CheckAvailability, SuggestTimes};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** Both availability reads preserve the original MCP result when a screen cannot use its data. */
final class AvailabilityChatContractTest extends TestCase {
	private const ACCOUNT = 'alice';

	/** @return iterable<string, array{bool,bool,bool}> modern transport, declared MIME and admin switch */
	public static function clients(): iterable {
		yield 'legacy enabled without request capability' => [false, false, true];
		yield 'legacy disabled' => [false, false, false];
		yield 'modern declares MIME' => [true, true, true];
		yield 'modern without MIME' => [true, false, true];
		yield 'modern declares MIME but disabled' => [true, true, false];
	}

	/**
	 * @param bool $modern request uses per-call capability negotiation
	 * @param bool $declared the MCP Apps MIME was declared in this request
	 * @param bool $enabled administrator's view switch
	 * @return void
	 */
	#[DataProvider('clients')]
	public function testAvailabilityResultAndGuideFollowTheTransport(bool $modern, bool $declared, bool $enabled): void {
		$config = (new InMemoryConfig())->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$policy->setGrant(self::ACCOUNT, 'calendar', 'availability', true);
		$protocol = $this->protocol($policy, $enabled);
		$meta = $declared ? ['_meta' => [ChatAppsNegotiation::CLIENT_CAPABILITIES => [
			'extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => [ChatAppsNegotiation::MIME]]],
		]]] : [];
		$version = $modern ? McpProtocol::MODERN_VERSION : McpProtocol::VERSION;
		$hasView = $enabled && (!$modern || $declared);
		$call = static function (string $name, array $args) use ($protocol, $policy, $meta, $version): array {
			$request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
				'params' => $meta + ['name' => $name, 'arguments' => (object)$args]];
			$body = $policy->within(self::ACCOUNT, fn (): array => $protocol->handle(
				json_encode($request, JSON_THROW_ON_ERROR), $version, self::ACCOUNT));
			self::assertSame(200, $body['status']);
			self::assertArrayHasKey('result', $body['body']);
			return $body['body']['result'];
		};

		foreach ($this->windows('bob') as $tool => [$args, $original]) {
			$result = $call($tool, $args);
			if ($modern) {
				self::assertSame('complete', $result['resultType']);
				self::assertArrayHasKey(McpProtocol::META_SERVER_INFO, $result['_meta']);
				unset($result['resultType'], $result['_meta']);
			}
			if ($hasView) {
				$display = $result['structuredContent'];
				self::assertArrayHasKey('calendarAvailability', $display);
				unset($display['calendarAvailability']);
				$text = json_decode($result['content'][0]['text'], flags: JSON_THROW_ON_ERROR);
				self::assertSame(json_encode($text, JSON_THROW_ON_ERROR), json_encode($display, JSON_THROW_ON_ERROR));
				unset($result['structuredContent']);
			}
			self::assertSame(ToolResult::json($original), $result);
		}

		foreach ($this->windows(self::ACCOUNT) as $tool => [$args, $original]) {
			$result = $call($tool, $args);
			$text = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
			$personal = ['busy' => [], 'informative' => [], 'native_busy_conflicts' => []];
			self::assertSame($original + $personal, $text);
			if ($hasView) {
				self::assertSame($personal, array_intersect_key($result['structuredContent']['calendarAvailability'], $personal));
			} else {
				self::assertArrayNotHasKey('calendarAvailability', $result['structuredContent'] ?? []);
			}
		}
		$overview = $call('mcp_guide', []);
		self::assertStringContainsString('calendar_suggest_times once', implode(' ', $overview['structuredContent']['modules'][0]['notes']));
		self::assertSame($hasView, str_contains(implode(' ', $overview['structuredContent']['modules'][0]['notes']), 'availability timeline'));
		foreach ([['module' => 'calendar'], ['tool' => 'calendar_suggest_times']] as $args) {
			$guide = $call('mcp_guide', $args);
			self::assertSame($hasView, str_contains($guide['content'][0]['text'], 'availability timeline'));
		}
		$unrelated = $call('mcp_guide', ['tool' => 'calendar_list_events']);
		self::assertStringNotContainsString('availability timeline', $unrelated['content'][0]['text']);
	}

	/**
	 * @return iterable<string, array{array<string,mixed>,array<string,mixed>}> requests and the pre-view text payloads
	 */
	private function windows(string $participant): iterable {
		$start = new DateTimeImmutable('next Monday 09:00', new DateTimeZone('UTC'));
		$from = $start->format(DATE_ATOM);
		$to = $start->modify('+30 minutes')->format(DATE_ATOM);
		$args = ['participants' => [$participant], 'timezone' => 'UTC'];
		yield 'calendar_check_availability' => [$args + ['start' => $from, 'end' => $to], [
			'start' => $from, 'end' => $to, 'timezone' => 'UTC',
			'participants' => [['participant' => $participant, 'status' => 'unknown']], 'complete' => false,
		]];
		yield 'calendar_suggest_times' => [$args + ['from' => $from, 'to' => $to, 'duration_minutes' => 30, 'step_minutes' => 30,
			'working_hours' => ['weekdays' => [1], 'start' => '09:00', 'end' => '09:30']], [
			'timezone' => 'UTC', 'actor_included' => $participant === self::ACCOUNT, 'suggestions' => [],
			'coverage' => ['from_index' => 0, 'to_index' => 1, 'total_candidates' => 1, 'examined' => 1, 'unknown_windows' => 1],
			'partial' => true, 'truncated' => false, 'next_index' => null, 'continuation' => null,
		]];
	}

	/**
	 * @param GrantPolicy $policy grants for the authenticated caller
	 * @param bool $enabled admin switch for view negotiation
	 * @return McpProtocol endpoint with the real Calendar reads and a native boundary stub
	 */
	private function protocol(GrantPolicy $policy, bool $enabled): McpProtocol {
		$actor = $this->createStub(IUser::class);
		$actor->method('getUID')->willReturn(self::ACCOUNT);
		$actor->method('isEnabled')->willReturn(true);
		$actor->method('getEMailAddress')->willReturn('alice@example.invalid');
		$third = $this->createStub(IUser::class);
		$third->method('getUID')->willReturn('bob');
		$third->method('isEnabled')->willReturn(true);
		$third->method('getEMailAddress')->willReturn('bob@example.invalid');
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturnMap([[self::ACCOUNT, $actor], ['bob', $third]]);
		$users->method('getByEmail')->willReturnMap([['alice@example.invalid', [$actor]], ['bob@example.invalid', [$third]]]);
		$native = $this->createStub(AvailabilitySource::class);
		$native->method('checkAvailability')->willReturn([]);
		$container = $this->createStub(ContainerInterface::class);
		$window = new AvailabilityWindow();
		$query = new AvailabilityQuery($policy, new AvailabilityParticipants($users), new CalendarAvailability($container), $container);
		$container->method('get')->willReturnMap([
			[AvailabilitySource::class, $native],
			[CheckAvailability::class, new CheckAvailability(new CheckAvailabilityHandler($query, $window))],
			[SuggestTimes::class, new SuggestTimes(new SuggestTimesHandler($query, new SuggestionInput($window), new AvailabilityCandidates()))],
		]);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$logger = new NullLogger();
		$registry = new ToolRegistry([new CalendarModule($container)], $policy, $apps, $users, $logger);
		$setting = $this->createStub(IAppConfig::class);
		$setting->method('getValueBool')->willReturn($enabled);
		return new McpProtocol($registry, new PromptCatalog(), $policy, $logger,
			new ServerIdentity($apps, $this->createStub(IURLGenerator::class)),
			chatApps: new ChatAppsNegotiation(new ChatAppsSetting($setting)));
	}
}
