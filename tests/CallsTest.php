<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Hub;
use OCA\TalkAi\Listener\CallListener;
use OCA\TalkAi\Service\Bot;
use OCA\TalkAi\Service\Bots;
use OCA\TalkAi\Service\Calls;
use OCA\TalkAi\Service\Conversation;
use OCA\TalkAi\Service\Switches;
use OCP\EventDispatcher\Event;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Calls the bot answers by voice: which calls it joins, which of the app's bots takes one,
 * "/call", and that the listener hands Talk's call events to the service and nothing else.
 */
class CallsTest extends TestCase {
	use MemoryConfig;

	public static function calls(): array {
		return [
			'a person alone with the bot' => ['', true, true, true, 1, 'users', ''],
			'switched off (or no internal secret)' => ['calls are switched off or the internal secret is not set', false, true, true, 1, 'users', ''],
			'no bot of the app enabled here' => ['none of the bots is enabled in the conversation', true, false, false, 1, 'users', ''],
			'more people in the conversation' => ['more than one person in the conversation', true, true, true, 2, 'users', ''],
			'a guest calls' => ['started by a guest', true, true, true, 1, 'guests', ''],
			'no bot here answers the person' => ['none of the bots here answers the person', true, true, false, 1, 'users', ''],
			'the bot off for the person' => ['the bot is switched off (user)', true, true, true, 1, 'users', 'user'],
			'the bot off in the conversation' => ['the bot is switched off (room)', true, true, true, 1, 'users', 'room'],
		];
	}

	#[DataProvider('calls')]
	public function testTheBotJoinsOnlyACallWithAPersonAloneWithIt(string $why, bool $on, bool $here, bool $mayUse, int $people, string $actorType, string $off): void {
		$this->assertSame($why, Calls::why($on, $here, $mayUse, $people, $actorType, $off));
	}

	public static function choices(): array {
		$everyone = fn (string $id) => true;
		return [
			'the main bot and a further bot: the main bot' => ['', ['', 'gemini'], null, $everyone],
			'only a further bot' => ['gemini', ['gemini'], null, $everyone],
			'two further bots: the first' => ['claude', ['claude', 'gemini'], null, $everyone],
			'the chosen one' => ['gemini', ['', 'gemini'], 'gemini', $everyone],
			'the main bot chosen' => ['', ['', 'gemini'], '', $everyone],
			'the chosen one not enabled here' => ['', ['', 'claude'], 'gemini', $everyone],
			'a bot the person may not use is skipped' => ['gemini', ['claude', 'gemini'], null, fn (string $id) => $id !== 'claude'],
			'the chosen one the person may not use' => ['', ['', 'claude'], 'claude', fn (string $id) => $id !== 'claude'],
			'none the person may use' => [null, ['claude'], null, fn (string $id) => false],
			'none enabled' => [null, [], null, $everyone],
		];
	}

	#[DataProvider('choices')]
	public function testOneBotTakesTheCall(?string $taker, array $enabled, ?string $chosen, \Closure $mayUse): void {
		$this->assertSame($taker, Calls::choose($enabled, $chosen, $mayUse));
	}

	/** Calls with these of the app's bots enabled in the conversation, the person a moderator or not. */
	private function service(array $enabled, bool $moderator): Calls {
		$conversation = $this->createStub(Conversation::class);
		$conversation->method('room')->willReturn(new \stdClass());
		$conversation->method('isModerator')->willReturn($moderator);
		$bot = $this->createStub(Bot::class);
		$bot->method('nameOf')->willReturnCallback(fn (string $id) => $id === '' ? 'Claude' : ucfirst($id));
		$appConfig = $this->memoryConfig();
		$bots = new Bots($appConfig);
		$bots->set('gemini', ['name' => 'Gemini', 'engine' => 'antigravity-cli']);
		$switches = $this->createStub(Switches::class);
		$hub = $this->createStub(Hub::class);
		$users = $this->createStub(IUserManager::class);
		$l10n = $this->createStub(IFactory::class);
		$urls = $this->createStub(IURLGenerator::class);
		$calls = new class($appConfig, $conversation, $switches, $bot, $hub, $users, $l10n, $urls, new NullLogger(), $bots, new EnglishTexts()) extends Calls {
			public array $enabled = [];

			protected function enabledBots(string $token): array {
				return $this->enabled;
			}
		};
		$calls->enabled = $enabled;
		return $calls;
	}

	protected function tearDown(): void {
		(new Bots($this->memoryConfig()))->use('');
	}

	public function testAModeratorChoosesTheCallBotAndResetsIt(): void {
		$calls = $this->service(['', 'gemini'], true);
		$this->assertNull($calls->command('room1', 'ewa', 'call me later'), 'no command');
		$this->assertSame('📞 Claude answers calls in this conversation.', $calls->command('room1', 'ewa', '/call'));
		$this->assertSame('', $calls->command('room1', 'ewa', '/call Gemini'), 'the main bot leaves it to Gemini');
		(new Bots($this->memoryConfig()))->use('gemini');
		$this->assertSame('📞 Gemini answers calls in this conversation from now on.', $calls->command('room1', 'ewa', '/call gemini'));
		$this->assertSame('nextcloudapp://talk_ai/gemini', $this->values[Calls::KEY . sha1('room1')]);
		$this->assertSame('', $calls->command('room1', 'ewa', '/call'), 'the main bot answers that');
		(new Bots($this->memoryConfig()))->use('');
		$this->assertSame('📞 Gemini answers calls in this conversation.', $calls->command('room1', 'ewa', '@Claude /call'));
		$this->assertSame('📞 Calls here are answered by the default bot again: Claude.', $calls->command('room1', 'ewa', '/call default'));
		$this->assertArrayNotHasKey(Calls::KEY . sha1('room1'), $this->values);
		$this->assertSame('⚠️ There is no bot named “Siri” in this conversation. Bots here: Claude, Gemini.', $calls->command('room1', 'ewa', '/call Siri'));
	}

	public function testOnlyModeratorsChooseTheCallBot(): void {
		$calls = $this->service(['gemini'], false);
		(new Bots($this->memoryConfig()))->use('gemini');
		$this->assertSame('⚠️ Only the moderators of this conversation can choose which bot answers calls.', $calls->command('room1', 'ben', '/call Gemini'));
		$this->assertSame('📞 Gemini answers calls in this conversation.', $calls->command('room1', 'ben', '/call'), 'anyone may ask');
		$this->assertSame([], $this->values ? array_filter(array_keys($this->values), fn ($k) => str_starts_with($k, Calls::KEY)) : []);
	}

	public function testTheScenarioAsksForSpokenAnswers(): void {
		foreach (['read aloud', 'speak', 'no', 'lists', 'links', 'language the person speaks', 'speech recognition'] as $part) {
			$this->assertStringContainsString($part, Calls::SYSTEM);
		}
	}

	public function testTheListenerIgnoresOtherEvents(): void {
		$calls = $this->createMock(Calls::class);
		$calls->expects($this->never())->method('started');
		$calls->expects($this->never())->method('ended');
		$listener = new CallListener($calls, new NullLogger());
		$listener->handle(new Event());
		$listener->handle(new class extends Event {
			public function getRoom(): object {
				return new \stdClass();
			}
		});
	}

	public function testTheListenerKnowsTalksCallEvents(): void {
		$this->assertSame('OCA\Talk\Events\CallStartedEvent', CallListener::STARTED);
		$this->assertSame(['OCA\Talk\Events\CallEndedEvent', 'OCA\Talk\Events\CallEndedForEveryoneEvent'], CallListener::ENDED);
	}
}
