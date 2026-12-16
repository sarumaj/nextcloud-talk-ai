<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Document\OdpWriter;
use OCA\TalkAi\Document\OdsWriter;
use OCA\TalkAi\Document\OdtWriter;
use OCA\TalkAi\Document\TextExtractor;
use OCA\TalkAi\Service\Actions;
use OCA\TalkAi\Service\Bot;
use OCA\TalkAi\Service\Calendar;
use OCA\TalkAi\Service\Capabilities;
use OCA\TalkAi\Service\Confirmations;
use OCA\TalkAi\Service\Conversation;
use OCA\TalkAi\Service\Dispatcher;
use OCA\TalkAi\Service\Harvester;
use OCA\TalkAi\Service\Jobs;
use OCA\TalkAi\Service\Office;
use OCA\TalkAi\Service\Policy;
use OCA\TalkAi\Service\Reply;
use OCA\TalkAi\Service\Requests;
use OCA\TalkAi\Service\Sandbox;
use OCA\TalkAi\Service\Web;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Which tools go with a question: all that are allowed, always the same, for the prompt cache. */
class ToolChoiceTest extends TestCase {
	private function tools(array $features = [], ?\OCP\IAppConfig $appConfig = null, ?Jobs $jobs = null, ?Conversation $conversation = null): array {
		$reply = new Reply($conversation ?? $this->createStub(Conversation::class), $this->createStub(TextExtractor::class), $this->createStub(OdtWriter::class),
			$this->createStub(OdsWriter::class), $this->createStub(OdpWriter::class), $this->createStub(Office::class), $this->createStub(Bot::class),
			$this->createStub(Web::class), $this->createStub(Calendar::class), $this->createStub(Harvester::class), $this->createStub(Requests::class), $this->createStub(Actions::class),
			$this->createStub(Capabilities::class), $this->createStub(\OCA\TalkAi\Ai\Hub::class), $this->createStub(Sandbox::class), $this->createStub(Dispatcher::class), $jobs ?? $this->createStub(Jobs::class),
			$this->createStub(Policy::class), $this->createStub(Confirmations::class), new FakeProgress(), $this->createStub(\OCP\IConfig::class),
			$appConfig ?? $this->createStub(\OCP\IAppConfig::class), new EnglishTexts(), new NullLogger());
		$set = function (string $name, mixed $value) use ($reply): void {
			$p = new \ReflectionProperty(Reply::class, $name);
			$p->setValue($reply, $value);
		};
		$set('features', $features + ['documents' => true, 'sandbox' => true, 'web' => true, 'calendar' => true]);
		$set('canBuild', true);
		$set('room', new class {
			public function getToken(): string {
				return 'room1';
			}
		});
		return (new \ReflectionMethod(Reply::class, 'tools'))->invoke($reply);
	}

	/** What the model reads of the tools: their names, descriptions and arguments, in order. */
	private static function listing(array $tools): string {
		return implode("\n", array_map(fn ($name, $t) => $name . ': ' . $t['description'] . json_encode($t['input']), array_keys($tools), $tools));
	}

	public function testEveryQuestionGetsTheSameTools(): void {
		$tools = $this->tools();
		$this->assertSame(Reply::CORE_TOOLS, array_slice(array_keys($tools), 0, count(Reply::CORE_TOOLS)));
		foreach (['chemistry', 'create_poll', 'finance', 'find_images', 'redo_document', 'my_profile', 'exam', 'formula', 'grades', 'measurement', 'numerics', 'law'] as $name) {
			$this->assertArrayHasKey($name, $tools);
		}
		$this->assertArrayNotHasKey('more_tools', $tools);
		// Built twice, the same to the byte: the system prompt stays cacheable.
		$this->assertSame(self::listing($tools), self::listing($this->tools()));
	}

	public function testSwitchedOffFeaturesTakeTheirTools(): void {
		$tools = $this->tools(['web' => false, 'calendar' => false]);
		foreach (['read_url', 'lookup', 'cite', 'calendar'] as $name) {
			$this->assertArrayNotHasKey($name, $tools);
		}
		$this->assertArrayHasKey('read_file', $tools);
		$this->assertArrayNotHasKey('formula', $this->tools(['sandbox' => false]), 'formula images need the sandbox');
	}

	public function testTheWorkshopBuildsImagesToo(): void {
		$create = $this->tools()['create_document'];
		$this->assertContains('png', $create['input']['properties']['format']['enum']);
		$this->assertContains('svg', $create['input']['properties']['format']['enum']);
		$this->assertStringContainsString('Unknown format', ($create['run'])('ewa', ['task' => 'x', 'format' => 'bmp', 'name' => 'x']));
		$this->assertStringContainsString('"Water cycle.jpg"', ($create['run'])('ewa', ['task' => 'A diagram', 'format' => 'JPEG', 'name' => 'Water cycle.jpeg']));
	}

	/**
	 * create_document and redo_document with document_folder set to $configured and the
	 * person's folders $existing: the tools, and the folders the jobs got.
	 *
	 * @return array{0: array, 1: \ArrayObject<int, string>}
	 */
	private function folderTools(string $configured, array $existing = []): array {
		$appConfig = $this->createStub(\OCP\IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $key === 'document_folder' ? $configured : $default);
		$conversation = $this->createStub(Conversation::class);
		$conversation->method('hasFolder')->willReturnCallback(fn ($user, $path) => in_array($path, $existing, true));
		$folders = new \ArrayObject();
		$jobs = $this->createStub(Jobs::class);
		$jobs->method('add')->willReturnCallback(function ($user, $token, $message, $format, $name, $task, $options) use ($folders) {
			$folders[] = $options['folder'];
			return count($folders);
		});
		$jobs->method('queued')->willReturn([]);
		// redo_document finds the latest job with the folder it was given.
		$jobs->method('ofRoom')->willReturnCallback(fn () => [['id' => count($folders), 'user_id' => 'ewa', 'task' => 'x', 'format' => 'docx', 'name' => 'x',
			'options' => ['folder' => $folders[count($folders) - 1]], 'delivered' => []]]);
		return [$this->tools([], $appConfig, $jobs, $conversation), $folders];
	}

	/**
	 * With document_folder moved (HomeLab: "System/Talk-AI"), the tool names that folder, and a
	 * folder under the built-in "Talk-AI" (from older descriptions or paths in the chat) is
	 * moved there, so "Talk-AI" does not come back at the top of the person's files.
	 */
	public function testDocumentsGoToTheConfiguredFolder(): void {
		[$tools, $folders] = $this->folderTools('/System/Talk-AI/');
		$create = $tools['create_document'];
		$this->assertSame('A folder in the person\'s files (default System/Talk-AI/<date>)', $create['input']['properties']['target_folder']['description']);
		foreach (['Talk-AI/2026-12-16', 'Talk-AI', '/Talk-AI/2026-12-16/', './Talk-AI/2026-12-16', 'Projekte/Talk-AI/2026', 'Talk-AI-alt/2026', 'System/Talk-AI/2026-12-16', ''] as $folder) {
			($create['run'])('ewa', ['task' => 'x', 'format' => 'docx', 'name' => 'x', 'target_folder' => $folder]);
		}
		$this->assertSame(['System/Talk-AI/2026-12-16', 'System/Talk-AI', 'System/Talk-AI/2026-12-16', 'System/Talk-AI/2026-12-16', 'Projekte/Talk-AI/2026',
			'Talk-AI-alt/2026', 'System/Talk-AI/2026-12-16', ''], $folders->getArrayCopy());

		$default = $this->createStub(\OCP\IAppConfig::class);
		$default->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $default);
		$this->assertSame('A folder in the person\'s files (default Talk-AI/<date>)', $this->tools([], $default)['create_document']['input']['properties']['target_folder']['description']);
	}

	/** A folder chosen inside "Talk-AI" gets its name once, however often the folder is passed on (create, then "again"). */
	public function testAFolderInsideTalkAiIsNotRepeated(): void {
		foreach (['Talk-AI/Dokumente/2026-12-16' => 'Talk-AI/Dokumente/2026-12-16', 'Talk-AI/2026-12-16' => 'Talk-AI/Dokumente/2026-12-16'] as $given => $expected) {
			// After the first delivery "Talk-AI" exists, as the configured folder's parent: no reason to keep a folder there.
			[$tools, $folders] = $this->folderTools('Talk-AI/Dokumente', ['Talk-AI', 'Talk-AI/Dokumente', 'Talk-AI/2026-12-16']);
			($tools['create_document']['run'])('ewa', ['task' => 'x', 'format' => 'docx', 'name' => 'x', 'target_folder' => $given]);
			($tools['redo_document']['run'])('ewa', ['changes' => 'shorter']);
			($tools['redo_document']['run'])('ewa', ['changes' => 'shorter still']);
			$this->assertSame([$expected, $expected, $expected], $folders->getArrayCopy(), $given);
		}
		[$tools, $folders] = $this->folderTools('System/Talk-AI');
		($tools['create_document']['run'])('ewa', ['task' => 'x', 'format' => 'docx', 'name' => 'x', 'target_folder' => 'Talk-AI/2026-12-16']);
		($tools['redo_document']['run'])('ewa', ['changes' => 'shorter']);
		$this->assertSame(['System/Talk-AI/2026-12-16', 'System/Talk-AI/2026-12-16'], $folders->getArrayCopy());
	}

	/**
	 * A folder in "Talk-AI" the person already has (Talk-AI/Archiv) is theirs and used as asked,
	 * a new folder in it too; a stray top-level "Talk-AI" and the bot's dated folders in it (what
	 * the bug left) move, existing or not.
	 */
	public function testThePersonsOwnFolderInTalkAiIsHonoured(): void {
		[$tools, $folders] = $this->folderTools('System/Talk-AI', ['Talk-AI', 'Talk-AI/Archiv', 'Talk-AI/2026-12-16']);
		foreach (['Talk-AI/Archiv', 'Talk-AI/Archiv/Rechnungen', 'Talk-AI//Archiv', 'Talk-AI/2026-12-16', 'Talk-AI/2026-12-17', 'Talk-AI/Neu', 'Talk-AI'] as $folder) {
			($tools['create_document']['run'])('ewa', ['task' => 'x', 'format' => 'docx', 'name' => 'x', 'target_folder' => $folder]);
		}
		$this->assertSame(['Talk-AI/Archiv', 'Talk-AI/Archiv/Rechnungen', 'Talk-AI//Archiv', 'System/Talk-AI/2026-12-16', 'System/Talk-AI/2026-12-17',
			'System/Talk-AI/Neu', 'System/Talk-AI'], $folders->getArrayCopy());
	}

	public function testAToolRuns(): void {
		$out = ($this->tools()['convert_units']['run'])('ewa', ['value' => 5, 'from' => 'km', 'to' => 'mi']);
		$this->assertStringContainsString('3.1', is_string($out) ? $out : json_encode($out));
		$points = ($this->tools()['exam']['run'])('ewa', ['action' => 'points', 'achieved' => 57, 'max' => 80, 'why' => 'I convert the marks']);
		$this->assertSame(10, $points['result']);
	}
}
