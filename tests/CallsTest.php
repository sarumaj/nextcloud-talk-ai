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
	/** @var list<array{string, array}> the requests to the External App */
	private array $requests = [];
	/** @var list<string> the bot each readiness check ran as */
	private array $checkedAs = [];

	/**
	 * Calls with Talk and AppAPI faked: the app's bots in Talk (the main bot, Gemini, Claude,
	 * and another app's bot), these of them enabled in the conversation; the person a
	 * moderator or not.
	 *
	 * @param list<string> $enabled
	 */
	private function service(array $enabled, bool $moderator, array $further = ['gemini' => [], 'claude' => []]): Calls {
		$conversation = $this->createStub(Conversation::class);
		$conversation->method('room')->willReturn(new \stdClass());
		$conversation->method('isModerator')->willReturn($moderator);
		$conversation->method('numberOfPeople')->willReturn(1);
		$appConfig = $this->memoryConfig();
		$this->values['call_internal_secret'] = 's3cret';
		$bots = new Bots($appConfig);
		foreach ($further as $id => $limits) {
			$bots->set($id, ['name' => ucfirst($id), 'engine' => 'antigravity-cli'] + $limits);
		}
		$bot = $this->createStub(Bot::class);
		$bot->method('nameOf')->willReturnCallback(fn (string $id) => $id === '' ? 'Claude Main' : ucfirst($id));
		$bot->method('name')->willReturnCallback(fn () => Bots::current() === '' ? 'Claude Main' : ucfirst(Bots::current()));
		$hub = $this->createStub(Hub::class);
		$hub->method('refused')->willReturnCallback(function () {
			$this->checkedAs[] = Bots::current();
			return '';
		});
		$l10n = $this->createStub(IFactory::class);
		$l10n->method('getUserLanguage')->willReturn('de');
		$urls = $this->createStub(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example/');
		$talkIds = ['' => 1, 'gemini' => 2, 'claude' => 3];
		$rows = array_map(fn (string $id) => new class($talkIds[$id]) {
			public function __construct(
				private int $id,
			) {
			}

			public function getBotId(): int {
				return $this->id;
			}

			public function getState(): int {
				return 1;
			}
		}, $enabled);
		$test = $this;
		$services = [
			'OCA\Talk\Model\BotConversationMapper' => new class([...$rows, new class() {
				public function getBotId(): int {
					return 7; // another app's bot
				}

				public function getState(): int {
					return 1;
				}
			}]) {
				public function __construct(
					private array $rows,
				) {
				}

				public function findForToken(string $token): array {
					return $this->rows;
				}
			},
			'OCA\Talk\Model\BotServerMapper' => new class(array_combine(array_map([Bots::class, 'url'], array_keys($talkIds)), $talkIds)) {
				public function __construct(
					private array $ids,
				) {
				}

				public function findByUrl(string $url): object {
					if (!isset($this->ids[$url])) {
						throw new \RuntimeException('no such bot');
					}
					$id = $this->ids[$url];
					return new class($id) {
						public function __construct(
							private int $id,
						) {
						}

						public function getId(): int {
							return $this->id;
						}
					};
				}
			},
			'OCA\AppAPI\PublicFunctions' => new class($test) {
				public function __construct(
					private CallsTest $test,
				) {
				}

				public function exAppRequest(string $app, string $route, ?string $user, string $method, array $params): array {
					$this->test->requested($route, $params);
					return ['error' => ''];
				}
			},
		];
		return new class($appConfig, $conversation, $this->createStub(Switches::class), $bot, $hub, $this->createStub(IUserManager::class), $l10n, $urls, new NullLogger(), $bots, new EnglishTexts(), $services) extends Calls {
			public function __construct(mixed ...$args) {
				$this->services = array_pop($args);
				parent::__construct(...$args);
			}

			private array $services;

			protected function service(string $class): object {
				return $this->services[$class];
			}

			protected function exAppReady(): bool {
				return true;
			}
		};
	}

	public function requested(string $route, array $params): void {
		$this->requests[] = [$route, $params];
	}

	/** A call started by Ewa (a user) in the conversation "room1". */
	private function start(Calls $calls): void {
		$attendee = new class() {
			public function getActorType(): string {
				return 'users';
			}

			public function getActorId(): string {
				return 'ewa';
			}

			public function getDisplayName(): string {
				return 'Ewa';
			}
		};
		$calls->started(new class() {
			public function getToken(): string {
				return 'room1';
			}
		}, new class($attendee) {
			public function __construct(
				private object $attendee,
			) {
			}

			public function getAttendee(): object {
				return $this->attendee;
			}
		});
	}

	public function testTheCallBotJoinsAsItselfAndTheRequestIsTheMainBotsAgain(): void {
		$this->start($this->service(['gemini', 'claude'], false));
		$this->assertCount(1, $this->requests);
		[$route, $params] = $this->requests[0];
		$this->assertSame('/call/join', $route);
		$this->assertSame(['claude', 'Claude', 'room1', 'ewa', 'de', 's3cret', 'https://cloud.example'],
			[$params['bot_id'], $params['bot'], $params['token'], $params['user'], $params['language'], $params['secret'], $params['backend']],
			'the first enabled further bot (by id), with its name');
		$this->assertSame(['claude', 'gemini'], $this->checkedAs, 'its readiness checked as that bot, then the other\'s');
		$this->assertSame([['id' => 'claude', 'name' => 'Claude'], ['id' => 'gemini', 'name' => 'Gemini']], $params['bots'],
			'the other enabled bot can be addressed by name, the call bot first');
		$this->assertSame('', Bots::current(), 'the request is the main bot\'s again');
	}

	public function testTheMainBotTakesTheCallAndTheChosenOneOverridesIt(): void {
		$calls = $this->service(['gemini', ''], true);
		$this->start($calls);
		$this->assertSame('', $this->requests[0][1]['bot_id']);
		(new Bots($this->memoryConfig()))->use('gemini');
		$calls->command('room1', 'ewa', '/call Gemini');
		(new Bots($this->memoryConfig()))->use('');
		$this->start($calls);
		$this->assertSame(['gemini', 'Gemini'], [$this->requests[1][1]['bot_id'], $this->requests[1][1]['bot']]);
	}

	public function testOnlyEnabledBotsThatAnswerThePersonCanBeAddressed(): void {
		$this->start($this->service(['', 'claude'], false, ['gemini' => [], 'claude' => ['users' => ['jan']]]));
		$this->assertSame([['id' => '', 'name' => 'Claude Main']], $this->requests[0][1]['bots'],
			'Claude answers only Jan, Gemini is not enabled here');
		$this->assertSame(['', 'gemini', 'claude'], Calls::addressable(['', 'gemini', 'claude'], '', fn () => true));
		$this->assertSame(['gemini', ''], Calls::addressable(['', 'gemini', 'claude'], 'gemini', fn (string $id) => $id !== 'claude'));
	}

	public function testNoBotOfTheAppHereOrNoneForThePersonMeansNoJoin(): void {
		$this->start($this->service([], false));
		$this->start($this->service(['claude'], false, ['claude' => ['users' => ['jan']]]));
		$this->assertSame([], $this->requests);
	}

	protected function tearDown(): void {
		(new Bots($this->memoryConfig()))->use('');
	}

	public function testAModeratorChoosesTheCallBotAndResetsIt(): void {
		$calls = $this->service(['', 'gemini'], true);
		$this->assertNull($calls->command('room1', 'ewa', 'call me later'), 'no command');
		$this->assertSame('📞 Claude Main answers calls in this conversation.', $calls->command('room1', 'ewa', '/call'));
		$this->assertSame('', $calls->command('room1', 'ewa', '/call Gemini'), 'the main bot leaves it to Gemini');
		(new Bots($this->memoryConfig()))->use('gemini');
		$this->assertSame('📞 Gemini answers calls in this conversation from now on.', $calls->command('room1', 'ewa', '/call gemini'));
		$this->assertSame('nextcloudapp://talk_ai/gemini', $this->values[Calls::KEY . sha1('room1')]);
		$this->assertSame('', $calls->command('room1', 'ewa', '/call'), 'the main bot answers that');
		(new Bots($this->memoryConfig()))->use('');
		$this->assertSame('📞 Gemini answers calls in this conversation.', $calls->command('room1', 'ewa', '@Claude Main /call'), 'Talk\'s form of a mention');
		$this->assertSame('📞 Gemini answers calls in this conversation.', $calls->command('room1', 'ewa', '@"Claude Main" /call'));
		$this->assertSame('', $calls->command('room1', 'ewa', '@Gemini /call'), 'Gemini answers what is asked of it');
		(new Bots($this->memoryConfig()))->use('gemini');
		$this->assertSame('📞 Gemini answers calls in this conversation.', $calls->command('room1', 'ewa', '@Gemini /call'));
		(new Bots($this->memoryConfig()))->use('');
		$this->assertSame('📞 Calls here are answered by the default bot again: Claude Main.', $calls->command('room1', 'ewa', '/call default'));
		$this->assertArrayNotHasKey(Calls::KEY . sha1('room1'), $this->values);
		$this->assertSame('⚠️ There is no bot named “Siri” in this conversation. Bots here: Claude Main, Gemini.', $calls->command('room1', 'ewa', '/call Siri'));
		$this->assertNull($calls->command('room1', 'ewa', '@Ben could you /call the plumber?'), 'for a person, not a /call');
		$this->assertNull($calls->command('room1', 'ewa', '@Siri /call'), 'no bot of the app here by that name');
		$this->assertSame('⚠️ There is no bot named “Siri” in this conversation. Bots here: –.', $this->service([], true)->command('room1', 'ewa', '/call Siri'));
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
