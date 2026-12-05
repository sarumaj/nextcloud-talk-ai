<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\AppInfo\Application;
use OCA\TalkAi\Service\Bots;
use OCP\IAppConfig;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/** The further bots: their addresses, and the engine, model and people they answer with. */
class BotsTest extends TestCase {
	private array $values = [];

	private function appConfig(): IAppConfig {
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $this->values[$key] ?? $default);
		$appConfig->method('setValueString')->willReturnCallback(function ($app, $key, $value) {
			$this->values[$key] = $value;
			return true;
		});
		return $appConfig;
	}

	protected function tearDown(): void {
		(new Bots($this->appConfig()))->use('');
	}

	public function testAddressesAndActorIds(): void {
		$this->assertSame(Application::BOT_URL, Bots::url(''));
		$this->assertSame('nextcloudapp://talk_ai/gemini', Bots::url('gemini'));
		$this->assertSame(['', 'gemini', null, null, null], array_map([Bots::class, 'idOf'],
			[Application::BOT_URL, 'nextcloudapp://talk_ai/gemini', 'nextcloudapp://other', 'nextcloudapp://talk_ai/../x', 'https://talk_ai/gemini']));
		$this->assertSame('bot-' . sha1('nextcloudapp://talk_ai/gemini'), Bots::actorId('gemini'));
		$this->assertSame('bot-' . sha1(Application::BOT_URL), Application::botActorId(), 'the bot by default');
	}

	public function testABotSteersTheEngineModelAndFallbackAndDropsScenarioEngines(): void {
		$this->values = ['ai_engine' => 'claude-cli', 'ai_fallback' => '["anthropic"]', 'ai_scenarios' => '{"chat": {"engine": "openai", "model": "m", "prompt": "Be brief."}}'];
		$bots = new Bots($this->appConfig());
		$bots->set('gemini', ['name' => 'Gemini', 'engine' => 'antigravity-cli', 'model' => 'gemini-4-carbon', 'fallback' => ['gemini'], 'users' => []]);
		$this->assertSame(['gemini' => ['name' => 'Gemini', 'engine' => 'antigravity-cli', 'model' => 'gemini-4-carbon', 'fallback' => ['gemini']]], $bots->all(), 'empty fields are left out');
		$engines = new Engines($this->appConfig());
		$bots->use('gemini');
		$this->assertSame(['gemini', 'antigravity-cli', ['gemini'], ['prompt' => 'Be brief.']], [Bots::current(), $engines->chosen(), $engines->fallback(), $engines->scenario('chat')]);
		$this->assertSame('bot-' . sha1('nextcloudapp://talk_ai/gemini'), Application::botActorId());
		$this->assertSame([['engine' => 'antigravity-cli', 'model' => 'gemini-4-carbon', 'fallback' => ['gemini']]], $engines->botChoices());
		$bots->use('gone');
		$this->assertSame(['', 'claude-cli', ['anthropic'], 'openai'], [Bots::current(), $engines->chosen(), $engines->fallback(), $engines->scenario('chat')['engine']],
			'a bot no longer there is the bot');
		$bots->remove('gemini');
		$this->assertSame([], $bots->all());
	}

	public function testWhomABotAnswers(): void {
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(fn ($user, $group) => $user === 'ewa' && $group === 'family');
		$bots = new Bots($this->appConfig(), $groups);
		$bots->set('open', ['name' => 'Open', 'engine' => 'gemini']);
		$bots->set('mine', ['name' => 'Mine', 'engine' => 'antigravity-cli', 'users' => ['dawid'], 'groups' => ['family']]);
		$this->assertTrue($bots->mayUse('open', 'anyone'));
		$this->assertTrue($bots->mayUse('', 'anyone'), 'the bot: the access settings, not these');
		$this->assertSame([true, true, false, false], [$bots->mayUse('mine', 'dawid'), $bots->mayUse('mine', 'ewa'), $bots->mayUse('mine', 'jan'), $bots->mayUse('mine', 'guest:x')]);
	}
}
