<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\Config;
use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\OpenAiApi;
use OCA\TalkAi\Controller\ApiKeysController;
use OCA\TalkAi\Service\Bots;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

/**
 * The OpenAI-compatible API's keys on the administration page (ApiKeysController): what
 * `occ talk_ai:api-key` does, for administrators alone, the key shown once and never listed.
 */
class ApiKeysPageTest extends TestCase {
	use MemoryConfig;

	protected function setUp(): void {
		$this->values = ['ai_engine' => 'anthropic'];
	}

	private function keys(): ApiKeys {
		$config = $this->createStub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$random = $this->createStub(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(fn (int $n) => substr(str_repeat(bin2hex(random_bytes(32)), 2), 0, $n));
		return new ApiKeys($this->memoryConfig(), $config, $random);
	}

	private function controller(): ApiKeysController {
		$appConfig = $this->memoryConfig();
		$api = new OpenAiApi(new Engines($appConfig), new Config($appConfig, $this->createStub(ICrypto::class)), new Bots($appConfig), $appConfig);
		$users = $this->createStub(IUserManager::class);
		$users->method('userExists')->willReturnCallback(fn (string $uid) => $uid === 'anna');
		return new ApiKeysController('talk_ai', $this->createStub(IRequest::class), $this->keys(), $api, $appConfig, $users);
	}

	public function testAKeyIsShownOnceAtItsCreationAndNeverListed(): void {
		$created = $this->controller()->create('opengym', ['talk-ai', 'engine/anthropic'], '10', 500, '2', 'anna');
		$this->assertSame(200, $created->getStatus());
		$key = $created->getData()['key'];
		$this->assertMatchesRegularExpression('/^tai_[a-f0-9]{12}_[A-Za-z0-9]{40}$/', $key);
		$this->assertArrayNotHasKey('hash', $created->getData()['record']);
		$this->assertSame('anna', $this->keys()->find($key)['user']);
		$listed = $this->controller()->index()->getData();
		$this->assertCount(1, $listed['keys']);
		$this->assertSame(['talk-ai', 'engine/anthropic'], $listed['keys'][0]['models']);
		$this->assertStringNotContainsString(substr($key, 18), (string)json_encode($listed), 'the secret is in no listing');
		$this->assertArrayNotHasKey('hash', $listed['keys'][0]);
		$this->assertContains('talk-ai', $listed['models']);
	}

	public function testWhatIsNoKeyIsRefusedAtItsField(): void {
		$controller = $this->controller();
		$this->assertSame(['rate'], array_keys($controller->create('a', ['*'], '-1')->getData()['errors']));
		$this->assertSame(['daily'], array_keys($controller->create('a', ['*'], 1, '1.5')->getData()['errors']));
		$this->assertSame(['user'], array_keys($controller->create('a', ['*'], user: 'mallory')->getData()['errors']));
		$this->assertSame(['models'], array_keys($controller->create('a', [])->getData()['errors']));
		$this->assertSame(['name'], array_keys($controller->create('no spaces', ['*'])->getData()['errors']));
		$this->assertSame(400, $controller->create('a', ['*'], ['10'])->getStatus(), 'a list is no number');
		$this->assertSame([], $this->keys()->all());
	}

	public function testModelsAndLimitsChangeAndTheRestStays(): void {
		[$key, $record] = $this->keys()->create('opengym', ['talk-ai'], 10, 500, 2, 'anna');
		$updated = $this->controller()->update($record['id'], 'engine/anthropic, bot/gemini', '0', 100, '1');
		$this->assertSame(200, $updated->getStatus());
		$now = $this->keys()->find($key);
		$this->assertSame(['engine/anthropic', 'bot/gemini'], $now['models']);
		$this->assertSame([0, 100, 1], [$now['rate'], $now['daily'], $now['concurrent']]);
		$this->assertSame(['opengym', 'anna', $record['created'], $record['hash']], [$now['name'], $now['user'], $now['created'], $now['hash']]);
		$this->assertSame(400, $this->controller()->update($record['id'], [], 1, 1, 1)->getStatus());
		$this->assertSame(400, $this->controller()->update($record['id'], ['*'], 'x', 1, 1)->getStatus());
		$this->assertSame(404, $this->controller()->update('000000000000', ['*'], 1, 1, 1)->getStatus());
	}

	public function testAChangeWithoutEveryLimitOrWithOddModelsIsRefusedAndChangesNothing(): void {
		[$key, $record] = $this->keys()->create('opengym', ['talk-ai'], 10, 500, 2);
		$missing = $this->controller()->update($record['id'], ['*']);
		$this->assertSame(400, $missing->getStatus());
		$this->assertSame(['rate', 'daily', 'concurrent'], array_keys($missing->getData()['errors']), 'a limit left out is not "none"');
		$this->assertSame(400, $this->controller()->update($record['id'], [['*']], 1, 1, 1)->getStatus());
		$this->assertSame(400, $this->controller()->update($record['id'], [str_repeat('m', 101)], 1, 1, 1)->getStatus());
		$this->assertSame(400, $this->controller()->create('other', ['talk-ai', 7])->getStatus());
		$now = $this->keys()->find($key);
		$this->assertSame([['talk-ai'], 10, 500, 2], [$now['models'], $now['rate'], $now['daily'], $now['concurrent']]);
	}

	public function testARevokedKeyIsGoneAndNotBroughtBackByAChange(): void {
		[$key, $record] = $this->keys()->create('opengym', ['*'], 10, 500, 2);
		$this->assertSame(404, $this->controller()->revoke('opengym')->getStatus(), 'by id alone, not by name');
		$this->assertSame(200, $this->controller()->revoke($record['id'])->getStatus());
		$this->assertNull($this->keys()->find($key));
		$this->assertSame(404, $this->controller()->update($record['id'], ['*'], 1, 1, 1)->getStatus());
		$this->assertNull($this->keys()->find($key));
		$this->assertSame(404, $this->controller()->revoke($record['id'])->getStatus());
	}

	public function testADeletedUsersKeysAreRevoked(): void {
		[$anna] = $this->keys()->create('a', ['*'], 1, 1, 1, 'anna');
		[$ben] = $this->keys()->create('b', ['*'], 1, 1, 1, 'ben');
		[$none] = $this->keys()->create('c', ['*'], 1, 1, 1);
		$this->assertSame(1, $this->keys()->revokeForUser('anna'));
		$this->assertNull($this->keys()->find($anna));
		$this->assertNotNull($this->keys()->find($ben));
		$this->assertNotNull($this->keys()->find($none));
		$this->assertSame(0, $this->keys()->revokeForUser(''));
	}

	public function testTheSwitchAndTheEmergencyStopShow(): void {
		$this->assertFalse($this->controller()->index()->getData()['enabled']);
		$this->assertTrue($this->controller()->enable(true)->getData()['enabled']);
		$this->assertSame('yes', $this->values[OpenAiApi::ENABLED]);
		$this->values['bot_enabled'] = 'no';
		$this->assertTrue($this->controller()->index()->getData()['stopped']);
		$this->assertFalse($this->controller()->enable(false)->getData()['enabled']);
		$this->assertSame('no', $this->values[OpenAiApi::ENABLED]);
	}

	public function testOnlyAdministratorsReachIt(): void {
		$open = ['NoAdminRequired', 'PublicPage', 'SubAdminRequired', 'AuthorizedAdminSetting', 'NoCSRFRequired'];
		foreach ((new \ReflectionClass(ApiKeysController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			foreach ($method->getAttributes() as $attribute) {
				$this->assertNotContains((new \ReflectionClass($attribute->getName()))->getShortName(), $open, $method->getName() . ' is reachable by more than administrators');
			}
			$this->assertStringNotContainsString('@NoAdminRequired', (string)$method->getDocComment());
			$this->assertStringNotContainsString('@PublicPage', (string)$method->getDocComment());
		}
	}
}
