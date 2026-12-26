<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\AppInfo\Application;
use OCA\TalkAi\Listener\BotInvokeListener;
use OCA\TalkAi\Service\Bot;
use OCA\TalkAi\Service\Bots;
use OCA\TalkAi\Service\Calls;
use OCA\TalkAi\Service\Conversation;
use OCA\TalkAi\Service\Dispatcher;
use OCA\TalkAi\Service\Jobs;
use OCA\TalkAi\Service\Switches;
use OCP\EventDispatcher\Event;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Talk's BotInvokeEvent as the bot sees it (the fixture of Talk's events). */
class FakeBotEvent extends Event {
	public array $reactions = [];
	public array $answers = [];

	public function __construct(
		private array $message,
		private string $url = Application::BOT_URL,
	) {
		parent::__construct();
	}

	public function getBotUrl(): string {
		return $this->url;
	}

	public function getMessage(): array {
		return $this->message;
	}

	public function addReaction(string $emoji): void {
		$this->reactions[] = $emoji;
	}

	public function addAnswer(string $message, bool|int $reply = false): void {
		$this->answers[] = $message;
	}
}

class ListenerTest extends TestCase {
	private array $dispatched = [];
	private array $config = [];
	private ?Calls $calls = null;
	private ?array $active = null;
	private array $cancelled = [];
	private array $feedback = [];
	private int $people = 3;
	private array $released = [];
	private array $removed = [];
	/** The stored caption of the shared file (message 200). */
	private string $caption = 'explain this picture';
	/** Whether the shared file (message 200) is a voice message. */
	private bool $voice = false;
	/** How many of the current bot's answers an edit removes. */
	private int $answers = 1;

	protected function tearDown(): void {
		(new Bots($this->createStub(IAppConfig::class)))->use('');
	}

	private function listener(): BotInvokeListener {
		$dispatcher = $this->createStub(Dispatcher::class);
		$dispatcher->method('dispatch')->willReturnCallback(function ($token, $user, $id, $text) {
			$this->dispatched[] = [$token, $user, $id, $text];
		});
		$conversation = $this->createStub(Conversation::class);
		$conversation->method('numberOfPeople')->willReturnCallback(fn () => $this->people);
		$bot = $this->createStub(Bot::class);
		$names = ['' => 'Claude', 'gemini' => 'Gemini'];
		$bot->method('name')->willReturnCallback(fn () => $names[Bots::current()]);
		$bot->method('nameOf')->willReturnCallback(fn ($id) => $names[$id]);
		$jobs = $this->createStub(Jobs::class);
		$jobs->method('active')->willReturnCallback(fn () => $this->active);
		$jobs->method('cancel')->willReturnCallback(function ($id) {
			$this->cancelled[] = $id;
		});
		$jobs->method('setFeedback')->willReturnCallback(function ($id, $text) {
			$this->feedback[] = $text;
		});
		$jobs->method('byMessage')->willReturnCallback(fn ($token, $file, $message) => $message === 500 ? ['id' => 9, 'user_id' => 'ewa', 'options' => []] : null);
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $this->config[$key] ?? $default);
		$switches = new Switches($appConfig, $jobs);
		$requests = $this->createStub(\OCA\TalkAi\Service\Requests::class);
		$requests->method('answeredAt')->willReturnCallback(fn ($token, $id) => $id === 100 ? time() - 60 : 0);
		$requests->method('release')->willReturnCallback(function ($token, $id) {
			$this->released[] = $id;
		});
		$conversation->method('room')->willReturn(new \stdClass());
		$conversation->method('comment')->willReturnCallback(fn ($room, $id) => $id === 200 ? new class($this->caption, $this->voice) {
			public function __construct(
				private string $caption,
				private bool $voice,
			) {
			}

			public function getMessage(): string {
				return (string)json_encode(['message' => 'file_shared', 'parameters' => ['fileId' => '7', 'metaData' => ['mimeType' => $this->voice ? 'audio/mpeg' : 'image/jpeg']
					+ ($this->caption !== '' ? ['caption' => $this->caption] : [])
					+ ($this->voice ? ['messageType' => 'voice-message'] : [])]]);
			}

			public function getParentId(): int {
				return 0;
			}
		} : null);
		$conversation->method('editedMessage')->willReturnCallback(fn ($room, $system) => ['id' => 100, 'author' => 'users/ewa',
			'text' => '{"message":"@Claude what about Tuesday?","parameters":[]}', 'time' => time() - 120]);
		$conversation->method('removeBotReplies')->willReturnCallback(function ($room, $id) {
			$this->removed[] = $id;
			return $this->answers;
		});
		return new BotInvokeListener($dispatcher, $conversation, $bot, $jobs, $switches, $appConfig, new EnglishTexts(), $requests, new NullLogger(), new Bots($appConfig), $this->calls ?? $this->createStub(Calls::class));
	}

	private static function message(string $text, string $actor = 'users/ewa', int $id = 100, array $extra = []): array {
		return ['type' => 'Create', 'actor' => ['type' => 'Person', 'id' => $actor, 'name' => 'Ewa'],
			'object' => ['type' => 'Note', 'id' => (string)$id, 'name' => 'message', 'content' => json_encode(['message' => $text, 'parameters' => []]), 'mediaType' => 'text/markdown'] + $extra,
			'target' => ['type' => 'Collection', 'id' => 'room1', 'name' => 'Family']];
	}

	public function testAnswersWhenNamedInAGroupAndIgnoresOtherwise(): void {
		$listener = $this->listener();
		$listener->handle($event = new FakeBotEvent(self::message('what is this?')));
		$this->assertSame([], $this->dispatched);
		$listener->handle($event = new FakeBotEvent(self::message('@Claude what is this?')));
		$this->assertSame(['👀'], $event->reactions);
		$this->assertSame('ewa', $this->dispatched[0][1]);
		$this->people = 1;
		$listener->handle(new FakeBotEvent(self::message('and this?', id: 101)));
		$this->assertCount(2, $this->dispatched);
	}

	public function testAFurtherBotAnswersWithItsOwnNameAndOnlyThosePeopleItIsFor(): void {
		$this->config['bots'] = '{"gemini": {"name": "Gemini", "engine": "antigravity-cli", "users": ["dawid"]}}';
		$gemini = Application::BOT_URL . '/gemini';
		$listener = $this->listener();
		$listener->handle(new FakeBotEvent(self::message('@Gemini hi', 'users/dawid'), $gemini));
		$this->assertSame('dawid', $this->dispatched[0][1]);
		$this->assertSame('gemini', Bots::current(), 'the hand-off goes as Gemini');
		$listener->handle($event = new FakeBotEvent(self::message('@Gemini hi', id: 101), $gemini));
		$this->assertCount(1, $this->dispatched, 'Gemini answers dawid alone');
		$this->assertStringContainsString('Gemini answers only some people', $event->answers[0]);
		// Talk asks Claude too, with the same message: it is Gemini's.
		$this->people = 1;
		$listener->handle(new FakeBotEvent(self::message('@Gemini hi', 'users/dawid', 102)));
		$this->assertCount(1, $this->dispatched);
		$this->assertSame('', Bots::current());
		$listener->handle(new FakeBotEvent(self::message('hi there', 'users/dawid', 103)));
		$this->assertCount(2, $this->dispatched, 'unnamed, with no one else: Claude answers');
	}

	public function testAReplyGoesToTheBotRepliedTo(): void {
		$this->config['bots'] = '{"gemini": {"name": "Gemini", "engine": "antigravity-cli"}}';
		$reply = ['inReplyTo' => ['type' => 'Note', 'actor' => ['type' => 'Person', 'id' => 'bots/' . Bots::actorId('gemini')]]];
		$listener = $this->listener();
		$listener->handle(new FakeBotEvent(self::message('and why?', extra: $reply)));
		$this->assertSame([], $this->dispatched, 'Claude was not replied to');
		$listener->handle(new FakeBotEvent(self::message('and why?', extra: $reply), Application::BOT_URL . '/gemini'));
		$this->assertCount(1, $this->dispatched);
	}

	public function testAnEditIsAnsweredAgainOnlyByTheBotThatAnswered(): void {
		$this->config['bots'] = '{"gemini": {"name": "Gemini", "engine": "antigravity-cli"}}';
		$edited = self::system('message_edited');
		$this->answers = 0;
		$this->listener()->handle(new FakeBotEvent($edited, Application::BOT_URL . '/gemini'));
		$this->assertSame([[], []], [$this->released, $this->dispatched]);
		$this->answers = 1;
		$this->listener()->handle(new FakeBotEvent($edited));
		$this->assertSame([100], $this->released);
		$this->assertCount(1, $this->dispatched);
	}

	public function testOtherBotsEventsAreNotOurs(): void {
		$this->people = 1;
		$this->listener()->handle(new FakeBotEvent(self::message('hi'), 'nextcloudapp://other'));
		$this->assertSame([], $this->dispatched);
	}

	public function testStopCancelsTheRunningJobWithoutNamingTheBot(): void {
		$this->active = ['id' => 4, 'feedback' => null];
		$this->listener()->handle($event = new FakeBotEvent(self::message('stop')));
		$this->assertSame([4], $this->cancelled);
		$this->assertSame(['✋'], $event->reactions);
		$this->assertSame([], $this->dispatched);
	}

	public function testAWaitingPreviewTakesTheNextMessageAsItsAnswer(): void {
		$this->active = ['id' => 4, 'feedback' => ''];
		$this->listener()->handle($event = new FakeBotEvent(self::message('Die Tabelle bitte breiter')));
		$this->assertSame(['Die Tabelle bitte breiter'], $this->feedback);
		$this->assertSame(['✍️'], $event->reactions);
		$this->listener()->handle($event = new FakeBotEvent(self::message('passt')));
		$this->assertSame(['👍'], $event->reactions);
		$this->assertSame([], $this->dispatched);
	}

	public function testAnOpenConfirmationIsAnsweredWithoutNamingTheBot(): void {
		$this->config['confirm_' . sha1('room1|ewa')] = '{"tool":"calendar"}';
		$this->listener()->handle(new FakeBotEvent(self::message('ja')));
		$this->assertCount(1, $this->dispatched);
	}

	public function testGuestsOnlyWhenAllowed(): void {
		$this->people = 1;
		$this->listener()->handle($event = new FakeBotEvent(self::message('hello', 'guests/abc')));
		$this->assertSame([], $this->dispatched);
		$this->assertStringContainsString('only members', $event->answers[0]);
		$this->config['allow_guests'] = 'yes';
		$this->listener()->handle(new FakeBotEvent(self::message('hello', 'guests/abc', 102)));
		$this->assertSame('guest:abc', $this->dispatched[0][1]);
	}

	public function testCallIsAnsweredAtOnceButNotForUnansweredGuestsNorWhereTheBotIsOff(): void {
		$this->people = 2;
		$this->calls = $this->createMock(Calls::class);
		$this->calls->expects($this->once())->method('command')->with('room1', 'ewa', '/call Gemini')->willReturn('📞 Gemini answers calls');
		$this->listener()->handle($event = new FakeBotEvent(self::message('/call Gemini')));
		$this->assertSame(['📞 Gemini answers calls'], $event->answers, 'in a group too, without naming the bot');
		$this->assertSame([], $this->dispatched);

		$this->calls = $this->createMock(Calls::class);
		$this->calls->expects($this->never())->method('command');
		$this->listener()->handle($event = new FakeBotEvent(self::message('/call Gemini', 'guests/abc', 101)));
		$this->people = 1;
		$this->config['rooms_off'] = '["room1"]';
		$this->listener()->handle($event = new FakeBotEvent(self::message('/call Gemini', 'users/ewa', 102)));
		$this->assertStringContainsString('in this conversation', $event->answers[0], 'the usual note where the bot is off');
	}

	public function testTheEmergencyStopAnswersWithANote(): void {
		$this->people = 1;
		$this->config['bot_enabled'] = 'no';
		$this->listener()->handle($event = new FakeBotEvent(self::message('hello')));
		$this->assertSame([], $this->dispatched);
		$this->assertStringContainsString('switched off', $event->answers[0]);
		$this->config['bot_enabled'] = 'yes';
		$this->config['rooms_off'] = '["room1"]';
		$this->listener()->handle($event = new FakeBotEvent(self::message('hello')));
		$this->assertStringContainsString('in this conversation', $event->answers[0]);
	}

	public function testAReactionOnTheStatusMessageCancelsTheJob(): void {
		$reaction = ['type' => 'Like', 'actor' => ['type' => 'Person', 'id' => 'users/ewa', 'name' => 'Ewa'], 'content' => '❌',
			'object' => ['type' => 'Note', 'id' => '500', 'name' => 'message', 'content' => '{"message":"⏳ Building …","parameters":[]}', 'mediaType' => 'text/markdown'],
			'target' => ['type' => 'Collection', 'id' => 'room1', 'name' => 'Family']];
		$this->listener()->handle(new FakeBotEvent($reaction));
		$this->assertSame([9], $this->cancelled);
	}

	private static function system(string $name, string $actor = 'users/ewa'): array {
		return ['type' => 'Activity', 'actor' => ['type' => 'Person', 'id' => $actor, 'name' => 'Ewa'],
			'object' => ['type' => 'Note', 'id' => '300', 'name' => $name, 'content' => '{"message":"","parameters":[]}', 'mediaType' => 'text/markdown'],
			'target' => ['type' => 'Collection', 'id' => 'room1', 'name' => 'Family']];
	}

	public function testAnEditedQuestionIsAnsweredAgain(): void {
		$this->listener()->handle(new FakeBotEvent(self::system('message_edited')));
		$this->assertSame([100], $this->removed);
		$this->assertSame([100], $this->released);
		$this->assertSame(['room1', 'ewa', 100, '@Claude what about Tuesday?'], $this->dispatched[0]);
	}

	public function testOnlyTheAuthorsEditCounts(): void {
		$this->listener()->handle(new FakeBotEvent(self::system('message_edited', 'users/maciej')));
		$this->assertSame([], $this->dispatched);
	}

	/** A file shared with a caption, as Talk tells bots of it: an Activity with the parsed caption. */
	private static function shared(string $parsed): array {
		// As Talk names the Activity (probed on cloud): "message" with a caption, "file_shared" without.
		return ['type' => 'Activity', 'actor' => ['type' => 'Person', 'id' => 'users/ewa', 'name' => 'Ewa'],
			'object' => ['type' => 'Note', 'id' => '200', 'name' => $parsed === '{file}' ? 'file_shared' : 'message',
				'content' => json_encode(['message' => $parsed, 'parameters' => []]), 'mediaType' => 'text/markdown'],
			'target' => ['type' => 'Collection', 'id' => 'room1', 'name' => 'Family']];
	}

	public function testAPhotoWithACaptionIsAQuestion(): void {
		$this->people = 1;
		$this->listener()->handle($event = new FakeBotEvent(self::shared('explain this picture')));
		$this->assertSame(['room1', 'ewa', 200, 'explain this picture'], $this->dispatched[0]);
		$this->assertSame(['👀'], $event->reactions);
	}

	public function testInAGroupACaptionMustNameTheBot(): void {
		$this->caption = 'was ist das';
		$this->listener()->handle(new FakeBotEvent(self::shared('was ist das')));
		$this->assertSame([], $this->dispatched);
		// Talk's parsed caption has the mention as a name; the stored one its id.
		$this->caption = '@"bot-8e89" was ist das';
		$this->listener()->handle(new FakeBotEvent(self::shared('@Claude was ist das')));
		$this->assertSame('@Claude was ist das', $this->dispatched[0][3]);
	}

	public function testAFileWithoutACaptionIsNoQuestion(): void {
		$this->people = 1;
		$this->caption = '';
		$this->listener()->handle(new FakeBotEvent(self::shared('{file}')));
		$this->assertSame([], $this->dispatched);
	}

	public function testAVoiceMessageIsAQuestionWhereTheBotIsAlone(): void {
		$this->people = 1;
		$this->caption = '';
		$this->voice = true;
		$this->listener()->handle($event = new FakeBotEvent(self::shared('{file}')));
		// Reply transcribes it; "{file}" stands for the question until then.
		$this->assertSame(['room1', 'ewa', 200, '{file}'], $this->dispatched[0]);
		$this->assertSame(['👀'], $event->reactions);
	}

	public function testInAGroupAVoiceMessageNeedsToReplyToTheBot(): void {
		$this->caption = '';
		$this->voice = true;
		$this->listener()->handle(new FakeBotEvent(self::shared('{file}')));
		$this->assertSame([], $this->dispatched);
	}

	public function testADeletedQuestionTakesItsAnswerAlong(): void {
		$this->listener()->handle(new FakeBotEvent(self::system('message_deleted', 'users/maciej')));
		$this->assertSame([100], $this->removed);
		$this->assertSame([], $this->dispatched);
	}
}
