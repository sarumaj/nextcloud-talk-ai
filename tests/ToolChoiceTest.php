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
	private function tools(array $features = [], ?\OCP\IAppConfig $appConfig = null, ?Jobs $jobs = null): array {
		$reply = new Reply($this->createStub(Conversation::class), $this->createStub(TextExtractor::class), $this->createStub(OdtWriter::class),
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
	 * With document_folder moved (HomeLab: "System/Talk-AI"), the tool names that folder, and a
	 * folder under the built-in "Talk-AI" (from older descriptions or paths in the chat) is
	 * moved there, so "Talk-AI" does not come back at the top of the person's files.
	 */
	public function testDocumentsGoToTheConfiguredFolder(): void {
		$appConfig = $this->createStub(\OCP\IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $key === 'document_folder' ? '/System/Talk-AI/' : $default);
		$folders = [];
		$jobs = $this->createStub(Jobs::class);
		$jobs->method('add')->willReturnCallback(function ($user, $token, $message, $format, $name, $task, $options) use (&$folders) {
			$folders[] = $options['folder'];
			return 1;
		});
		$jobs->method('queued')->willReturn([]);
		$create = $this->tools([], $appConfig, $jobs)['create_document'];
		$this->assertSame('A folder in the person\'s files (default System/Talk-AI/<date>)', $create['input']['properties']['target_folder']['description']);
		foreach (['Talk-AI/2026-12-16', 'Talk-AI', '/Talk-AI/2026-12-16/', 'Projekte/Talk-AI/2026', 'Talk-AI-alt/2026', 'System/Talk-AI/2026-12-16', ''] as $folder) {
			($create['run'])('ewa', ['task' => 'x', 'format' => 'docx', 'name' => 'x', 'target_folder' => $folder]);
		}
		$this->assertSame(['System/Talk-AI/2026-12-16', 'System/Talk-AI', 'System/Talk-AI/2026-12-16', 'Projekte/Talk-AI/2026', 'Talk-AI-alt/2026',
			'System/Talk-AI/2026-12-16', ''], $folders);

		$default = $this->createStub(\OCP\IAppConfig::class);
		$default->method('getValueString')->willReturnCallback(fn ($app, $key, $default = '') => $default);
		$this->assertSame('A folder in the person\'s files (default Talk-AI/<date>)', $this->tools([], $default)['create_document']['input']['properties']['target_folder']['description']);
	}

	public function testAToolRuns(): void {
		$out = ($this->tools()['convert_units']['run'])('ewa', ['value' => 5, 'from' => 'km', 'to' => 'mi']);
		$this->assertStringContainsString('3.1', is_string($out) ? $out : json_encode($out));
		$points = ($this->tools()['exam']['run'])('ewa', ['action' => 'points', 'achieved' => 57, 'max' => 80, 'why' => 'I convert the marks']);
		$this->assertSame(10, $points['result']);
	}
}
