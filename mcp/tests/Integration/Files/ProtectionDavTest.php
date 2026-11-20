<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use DOMDocument;
use DOMXPath;
use OCA\Mcp\Access\ResourceScope\EffectiveProtection;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Integration\ProtectionDavPlugin;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\Support\Credential;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/**
 * Native HTTP WebDAV proof of `mcp-protection` across the real server stack (pins 34.0.4 and 35.0.1): PROPFIND answers
 * `reachable`, `excluded` and `unknown` while coexisting with native custom properties, omits it on `allprop`, refuses
 * anonymous / cross-user / disabled-app / cookie-authenticated public share requests, and refuses PROPPATCH with 403
 * without persisting into `CustomPropertiesBackend`.
 */
final class ProtectionDavTest extends ExclusionTestCase {
	private const CUSTOM_NS = 'https://example.com/ns';
	private const CUSTOM_PROPERTY = '{' . self::CUSTOM_NS . '}custom';

	public function testPropfindAnswersAllThreeProtectionStatesAndCoexistsWithCustomProperties(): void {
		$this->makeFile('home', 'open.txt', 'open');
		$secret = $this->makeFile('home', 'secret.txt', 'secret');
		$this->tag($secret);
		$this->exclude();

		$alice = $this->login(self::ALICE);
		$openUrl = $this->davUrl(self::ALICE, $this->path('home', 'open.txt'));
		$secretUrl = $this->davUrl(self::ALICE, $this->path('home', 'secret.txt'));

		foreach ([$openUrl, $secretUrl] as $url) {
			$patch = $this->proppatch($alice, $url, '<ex:custom xmlns:ex="' . self::CUSTOM_NS . '">kept</ex:custom>');
			$this->assertSame(207, $patch['status'], $patch['body']);
			$this->assertSame(200, $this->parsePropstat($patch['body'])[self::CUSTOM_PROPERTY]['status'] ?? null);
		}

		$openProps = $this->propfind($alice, $openUrl, self::propAsk(true));
		$this->assertSame(207, $openProps['status'], $openProps['body']);
		$parsedOpen = $this->parsePropstat($openProps['body']);
		$this->assertSame(['status' => 200, 'value' => EffectiveProtection::REACHABLE], $parsedOpen[ProtectionDavPlugin::PROPERTY] ?? null);
		$this->assertSame(['status' => 200, 'value' => 'kept'], $parsedOpen[self::CUSTOM_PROPERTY] ?? null);

		$secretProps = $this->propfind($alice, $secretUrl, self::propAsk(true));
		$this->assertSame(207, $secretProps['status'], $secretProps['body']);
		$parsedSecret = $this->parsePropstat($secretProps['body']);
		$this->assertSame(['status' => 200, 'value' => EffectiveProtection::EXCLUDED], $parsedSecret[ProtectionDavPlugin::PROPERTY] ?? null);
		$this->assertSame(['status' => 200, 'value' => 'kept'], $parsedSecret[self::CUSTOM_PROPERTY] ?? null);

		// Native CustomPropertiesBackend does not enumerate custom properties on allprop; native props answer 200 and mcp-protection stays absent.
		$allProps = $this->propfind($alice, $openUrl, '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:allprop/></d:propfind>');
		$this->assertSame(207, $allProps['status'], $allProps['body']);
		$parsedAll = $this->parsePropstat($allProps['body']);
		$this->assertSame(200, $parsedAll['{DAV:}getetag']['status'] ?? null);
		$this->assertSame(200, $parsedAll['{DAV:}getcontentlength']['status'] ?? null);
		$this->assertArrayNotHasKey(ProtectionDavPlugin::PROPERTY, $parsedAll);

		Server::get(IConfig::class)->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, '{}');
		try {
			$unknown = $this->propfind($alice, $openUrl, self::propAsk(false));
			$this->assertSame(207, $unknown['status'], $unknown['body']);
			$this->assertSame(['status' => 200, 'value' => EffectiveProtection::UNKNOWN],
				$this->parsePropstat($unknown['body'])[ProtectionDavPlugin::PROPERTY] ?? null);
		} finally {
			$this->setHidden([]);
		}
	}

	public function testProppatchIsRefusedWith403AndDoesNotPersist(): void {
		$secret = $this->makeFile('home', 'secret.txt', 'secret');
		$this->tag($secret);
		$this->exclude();

		$alice = $this->login(self::ALICE);
		$secretUrl = $this->davUrl(self::ALICE, $this->path('home', 'secret.txt'));
		$patch = $this->proppatch($alice, $secretUrl,
			'<mcp:mcp-protection xmlns:mcp="' . ProtectionDavPlugin::NS . '">reachable</mcp:mcp-protection>');
		$this->assertSame(207, $patch['status'], $patch['body']);
		$this->assertSame(403, $this->parsePropstat($patch['body'])[ProtectionDavPlugin::PROPERTY]['status'] ?? null, $patch['body']);

		$afterPatch = $this->propfind($alice, $secretUrl, self::propAsk(false));
		$this->assertSame(207, $afterPatch['status']);
		$this->assertSame(['status' => 200, 'value' => EffectiveProtection::EXCLUDED],
			$this->parsePropstat($afterPatch['body'])[ProtectionDavPlugin::PROPERTY] ?? null);

		$apps = Server::get(IAppManager::class);
		$apps->disableApp('mcp');
		try {
			$whileDisabled = $this->propfind($alice, $secretUrl, self::propAsk(false));
			$this->assertSame(207, $whileDisabled['status']);
			$this->assertSame(404, $this->parsePropstat($whileDisabled['body'])[ProtectionDavPlugin::PROPERTY]['status'] ?? null);
		} finally {
			$apps->enableApp('mcp');
		}
	}

	public function testNegativeRequestsNeverExposeProtection(): void {
		$this->makeFile('home', 'open.txt', 'alice');
		$this->makeFile('home', 'bob-open.txt', 'bob', self::BOB);
		$alice = $this->login(self::ALICE);
		$bob = $this->login(self::BOB);
		$aliceUrl = $this->davUrl(self::ALICE, $this->path('home', 'open.txt'));
		$bobUrl = $this->davUrl(self::BOB, $this->path('home', 'bob-open.txt'));

		// 1. Anonymous request and another user targeting Alice's tree.
		$anon = Http::request('PROPFIND', $aliceUrl, ['Depth: 0', 'Content-Type: application/xml'], self::propAsk(false));
		$this->assertSame(401, $anon['status']);
		$this->assertStringNotContainsString('reachable', $anon['body']);

		$foreign = $this->propfind($bob, $aliceUrl, self::propAsk(false));
		$this->assertContains($foreign['status'], [403, 404], $foreign['body']);
		$this->assertStringNotContainsString('reachable', $foreign['body']);

		// 2. App disabled for Bob only (plugin still loaded) and globally disabled, preserving custom properties.
		$bobPatch = $this->proppatch($bob, $bobUrl, '<ex:custom xmlns:ex="' . self::CUSTOM_NS . '">kept</ex:custom>');
		$this->assertSame(207, $bobPatch['status']);

		$apps = Server::get(IAppManager::class);
		$staff = Server::get(IGroupManager::class)->get(Fixtures::STAFF);
		$this->assertInstanceOf(IGroup::class, $staff);
		$apps->enableAppForGroups('mcp', [$staff]);
		try {
			$aliceEnabled = $this->propfind($alice, $aliceUrl, self::propAsk(false));
			$this->assertSame(['status' => 200, 'value' => EffectiveProtection::REACHABLE],
				$this->parsePropstat($aliceEnabled['body'])[ProtectionDavPlugin::PROPERTY] ?? null);

			$bobDisabled = $this->propfind($bob, $bobUrl, self::propAsk(true));
			$this->assertSame(207, $bobDisabled['status'], $bobDisabled['body']);
			$parsedBob = $this->parsePropstat($bobDisabled['body']);
			$this->assertSame(404, $parsedBob[ProtectionDavPlugin::PROPERTY]['status'] ?? null);
			$this->assertSame(['status' => 200, 'value' => 'kept'], $parsedBob[self::CUSTOM_PROPERTY] ?? null);

			$apps->disableApp('mcp');
			$allDisabled = $this->propfind($alice, $aliceUrl, self::propAsk(false));
			$this->assertSame(207, $allDisabled['status'], $allDisabled['body']);
			$this->assertSame(404, $this->parsePropstat($allDisabled['body'])[ProtectionDavPlugin::PROPERTY]['status'] ?? null);
		} finally {
			$apps->enableApp('mcp');
		}

		// 3. Public share accessed with the owner's real browser login cookie.
		$this->assertPublicShareWithOwnerCookieNeverAnswersProtection();
	}

	private function assertPublicShareWithOwnerCookieNeverAnswersProtection(): void {
		$password = bin2hex(random_bytes(24));
		$owner = Server::get(IUserManager::class)->createUser('mcp-it-dav-pub-' . bin2hex(random_bytes(4)), $password);
		$this->assertInstanceOf(IUser::class, $owner);
		$this->later(static function () use ($owner): void {
			$owner->delete();
		});
		$file = Server::get(IRootFolder::class)->getUserFolder($owner->getUID())->newFile('shared.txt', 'shared');
		$token = (string)$this->linkTo($file, $owner->getUID())->getToken();

		$browser = curl_init();
		curl_setopt_array($browser, [
			CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '',
		]);
		try {
			$loginPage = $this->browserRequest($browser, 'GET', Http::BASE . '/index.php/login');
			preg_match('/data-requesttoken="([^"]+)"/', $loginPage['body'], $match);
			$this->assertNotEmpty($match[1] ?? '', 'Login CSRF token rendered');
			$loggedIn = $this->browserRequest($browser, 'POST', Http::BASE . '/index.php/login', http_build_query([
				'user' => $owner->getUID(), 'password' => $password,
				'requesttoken' => html_entity_decode($match[1], ENT_QUOTES),
			]), ['Origin: http://localhost', 'Content-Type: application/x-www-form-urlencoded']);
			$this->assertSame(303, $loggedIn['status'], $loggedIn['body']);

			$csrfResponse = $this->browserRequest($browser, 'GET', Http::BASE . '/index.php/csrftoken', null, ['Accept: application/json']);
			$csrf = (string)(json_decode($csrfResponse['body'], true)['token'] ?? '');
			$this->assertNotSame('', $csrf, 'Session CSRF token returned');

			// Prove the cookie session itself authenticates the owner on the normal Files DAV endpoint.
			$own = $this->browserRequest($browser, 'PROPFIND', $this->davUrl($owner->getUID(), '/shared.txt'),
				self::propAsk(false), ['Depth: 0', 'Content-Type: application/xml', 'requesttoken: ' . $csrf]);
			$this->assertSame(207, $own['status'], $own['body']);
			$this->assertSame(['status' => 200, 'value' => EffectiveProtection::REACHABLE],
				$this->parsePropstat($own['body'])[ProtectionDavPlugin::PROPERTY] ?? null);

			// Unauthenticated public share endpoint must refuse with 401 even when carrying the owner's session cookie.
			$encodedToken = rawurlencode($token);
			$publicNoAuth = $this->browserRequest($browser, 'PROPFIND', Http::BASE . '/public.php/dav/files/' . $encodedToken,
				self::propAsk(false), ['Depth: 0', 'Content-Type: application/xml', 'requesttoken: ' . $csrf]);
			$this->assertSame(401, $publicNoAuth['status'], $publicNoAuth['body']);

			// Valid token-authenticated public share requests must answer 207 for the share node, with mcp-protection absent/404.
			$tokenAuth = 'Authorization: Basic ' . base64_encode($token . ':');
			$headers = [$tokenAuth, 'Depth: 0', 'Content-Type: application/xml', 'requesttoken: ' . $csrf];
			$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:mcp="' . ProtectionDavPlugin::NS
				. '"><d:prop><mcp:mcp-protection/><d:getetag/></d:prop></d:propfind>';
			foreach ([
				['/public.php/dav/files/' . $encodedToken, '/public.php/dav/files/' . $encodedToken],
				['/public.php/webdav/', '/public.php/webdav'],
			] as [$path, $expectedHref]) {
				$public = $this->browserRequest($browser, 'PROPFIND', Http::BASE . $path, $body, $headers);
				$this->assertSame(207, $public['status'], $path . ': ' . $public['body']);
				$hrefs = [];
				$props = $this->parsePropstat($public['body'], $hrefs);
				$this->assertSame([$expectedHref], array_map(static fn (string $href): string => rtrim($href, '/'), $hrefs), $path);
				$this->assertSame(200, $props['{DAV:}getetag']['status'] ?? null, $path);
				$this->assertSame(404, $props[ProtectionDavPlugin::PROPERTY]['status'] ?? 404, $path);
			}
		} finally {
			unset($browser);
		}
	}

	private function davUrl(string $uid, string $path): string {
		$segments = array_map('rawurlencode', array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== '')));
		return Http::BASE . '/remote.php/dav/files/' . rawurlencode($uid) . '/' . implode('/', $segments);
	}

	/** @return array{status:int, headers:string, body:string} */
	private function propfind(Credential $credential, string $url, string $body): array {
		return Http::request('PROPFIND', $url, [
			'Authorization: ' . $credential->authorization(), 'Depth: 0', 'Content-Type: application/xml',
		], $body);
	}

	/** @return array{status:int, headers:string, body:string} */
	private function proppatch(Credential $credential, string $url, string $propXml): array {
		return Http::request('PROPPATCH', $url, [
			'Authorization: ' . $credential->authorization(), 'Content-Type: application/xml',
		], '<?xml version="1.0"?><d:propertyupdate xmlns:d="DAV:"><d:set><d:prop>' . $propXml . '</d:prop></d:set></d:propertyupdate>');
	}

	/** @param list<string> $headers @return array{status:int, headers:string, body:string} */
	private function browserRequest(\CurlHandle $browser, string $method, string $url, ?string $body = null, array $headers = []): array {
		curl_setopt_array($browser, [
			CURLOPT_URL => $url, CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
		]);
		$raw = curl_exec($browser);
		$this->assertIsString($raw);
		$size = (int)curl_getinfo($browser, CURLINFO_HEADER_SIZE);
		return [
			'status' => (int)curl_getinfo($browser, CURLINFO_RESPONSE_CODE),
			'headers' => substr($raw, 0, $size),
			'body' => substr($raw, $size),
		];
	}

	private static function propAsk(bool $withCustom): string {
		$custom = $withCustom ? '<ex:custom/>' : '';
		return '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:mcp="' . ProtectionDavPlugin::NS
			. '" xmlns:ex="' . self::CUSTOM_NS . '"><d:prop><mcp:mcp-protection/>' . $custom . '</d:prop></d:propfind>';
	}

	/**
	 * @param list<string> $hrefs
	 * @return array<string, array{status: int, value: ?string}>
	 */
	private function parsePropstat(string $xml, array &$hrefs = []): array {
		$dom = new DOMDocument();
		$this->assertTrue(@$dom->loadXML($xml), 'Valid DAV multistatus XML: ' . $xml);
		$xpath = new DOMXPath($dom);
		$hrefs = [];
		foreach ($xpath->query('//*[local-name()="response"]/*[local-name()="href"]') ?: [] as $node) {
			$hrefs[] = trim($node->textContent);
		}
		$out = [];
		foreach ($xpath->query('//*[local-name()="propstat"]') ?: [] as $propstat) {
			$statusText = trim((string)$xpath->evaluate('string(./*[local-name()="status"])', $propstat));
			$status = preg_match('/\b(\d{3})\b/', $statusText, $m) === 1 ? (int)$m[1] : 0;
			foreach ($xpath->query('./*[local-name()="prop"]/*', $propstat) ?: [] as $prop) {
				$clark = '{' . (string)$prop->namespaceURI . '}' . $prop->localName;
				$out[$clark] = ['status' => $status, 'value' => $status === 200 ? $prop->textContent : null];
			}
		}
		return $out;
	}
}
