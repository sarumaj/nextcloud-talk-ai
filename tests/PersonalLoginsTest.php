<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use OCA\TalkAi\Ai\Config;
use OCA\TalkAi\Ai\Engine\AntigravityCli;
use OCA\TalkAi\Ai\Engine\Missing;
use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\Errors;
use OCA\TalkAi\Ai\Hub;
use OCA\TalkAi\Ai\OpenAiApi;
use OCA\TalkAi\Ai\PersonalHomes;
use OCA\TalkAi\Ai\PersonalLogins;
use OCA\TalkAi\Ai\Request;
use OCA\TalkAi\Controller\PersonalController;
use OCA\TalkAi\Listener\UserDeletedListener;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;

/**
 * People's own sign-ins to a CLI engine (PersonalHomes, PersonalLogins): a home per person
 * and engine, the policy for those without one, the sign-in run apart from the request with a
 * fake Antigravity CLI (tests/fixtures/fake-agy-login) on a real pseudo-terminal, and what removes
 * a home again (signing out, the user's deletion, clean()).
 */
class PersonalLoginsTest extends TestCase {
	use MemoryConfig;

	private string $root;
	private string $shared;

	protected function setUp(): void {
		$base = sys_get_temp_dir() . '/talkai-personal-' . bin2hex(random_bytes(4));
		$this->root = $base . '/homes';
		$this->shared = $base . '/shared';
		mkdir($this->shared . '/' . dirname(AntigravityCli::SIGN_IN), 0700, true);
		touch($this->shared . '/' . AntigravityCli::SIGN_IN);
		$this->values = [
			'personal_homes' => $this->root,
			'personal_login_antigravity-cli' => 'yes',
			'ai_engine_antigravity-cli' => json_encode(['binary' => dirname(__DIR__) . '/tests/fixtures/fake-agy-login', 'php' => PHP_BINARY,
				'home' => $this->shared, 'path' => '/usr/local/bin:/usr/bin:/bin']),
		];
	}

	protected function tearDown(): void {
		Engines::person(null);
		Engines::personalCredentials(null);
		// A runner still going (a failed test) is stopped by its cancel file before the tree goes.
		foreach (glob($this->root . '/*/login') ?: [] as $dir) {
			@touch($dir . '/cancel');
		}
		usleep(300000);
		PersonalHomes::removeTree(dirname($this->root));
	}

	private function homes(): PersonalHomes {
		return new PersonalHomes($this->memoryConfig(), $this->createStub(IConfig::class));
	}

	private function logins(): PersonalLogins {
		$appConfig = $this->memoryConfig();
		return new PersonalLogins(new PersonalHomes($appConfig, $this->createStub(IConfig::class)), new Config($appConfig, $this->createStub(ICrypto::class)));
	}

	private function signIn(string $uid): string {
		$home = $this->homes()->prepare($uid, 'antigravity-cli');
		mkdir($home . '/' . dirname(AntigravityCli::SIGN_IN), 0700, true);
		touch($home . '/' . AntigravityCli::SIGN_IN);
		return $home;
	}

	/** The status once $done says so, within ten seconds. */
	private function until(string $uid, callable $done, string $engine = 'antigravity-cli'): array {
		$logins = $this->logins();
		$deadline = microtime(true) + 10;
		do {
			$status = $logins->status($uid, $engine);
			if ($done($status)) {
				return $status;
			}
			usleep(100000);
		} while (microtime(true) < $deadline);
		$this->fail('the sign-in did not get there: ' . json_encode($status) . ' output: ' . PersonalLogins::output($this->homes()->personDir($uid) . '/login'));
	}

	private function settingsOf(object $engine): array {
		return (new \ReflectionProperty(AntigravityCli::class, 'settings'))->getValue(Engines::bare($engine));
	}

	public function testEachPersonHasAPrivateHomePerEngineNamedByAHash(): void {
		$homes = $this->homes();
		$anna = $homes->prepare('anna', 'antigravity-cli');
		$odd = $homes->prepare('../ben/..', 'antigravity-cli');
		$this->assertStringStartsWith($this->root . '/', $anna);
		$this->assertMatchesRegularExpression('#^' . preg_quote($this->root, '#') . '/[a-f0-9]{32}/antigravity-cli$#', $odd, 'an id never makes a path');
		$this->assertNotSame(dirname($anna), dirname($odd));
		foreach ([$this->root, dirname($anna), $anna] as $dir) {
			$this->assertSame('0700', substr(sprintf('%o', fileperms($dir)), -4), $dir);
		}
		$this->assertSame('0600', substr(sprintf('%o', fileperms(dirname($anna) . '/person.json')), -4));
		$this->assertNull($homes->settings('antigravity-cli', 'anna'), 'a home without its sign-in is none');
		$this->signIn('anna');
		$this->assertSame(['home' => $anna], $homes->settings('antigravity-cli', 'anna'));
		$this->assertNull($homes->settings('antigravity-cli', 'ben'));
		$this->assertNull($homes->settings('claude-cli', 'anna'), 'no personal sign-in for an engine without one');
		$this->assertGreaterThan(0, $homes->info('anna', 'antigravity-cli')['used'], 'last used');
		$this->values['personal_login_antigravity-cli'] = 'no';
		$this->assertNull($this->homes()->settings('antigravity-cli', 'anna'), 'not offered: the shared sign-in, whatever is there');
	}

	public function testASymbolicLinkWhereAHomeShouldBeIsRefused(): void {
		$homes = $this->homes();
		mkdir($this->root, 0700, true);
		symlink($this->shared, $homes->personDir('anna'));
		$this->assertFalse($homes->signedIn('anna', 'antigravity-cli'), 'the shared sign-in behind a link is not the person\'s');
		$this->expectException(\RuntimeException::class);
		$homes->prepare('anna', 'antigravity-cli');
	}

	public function testThePolicySaysWhoGetsTheSharedSignIn(): void {
		$homes = $this->homes();
		$this->assertTrue($homes->shared('antigravity-cli', 'anna', false), 'Talk: the shared sign-in by default');
		$this->assertFalse($homes->shared('antigravity-cli', 'anna', true), 'a key bound to a person: never by default');
		$this->values['personal_fallback_antigravity-cli'] = 'no';
		$this->values['personal_fallback_api_antigravity-cli'] = 'yes';
		$this->assertFalse($homes->shared('antigravity-cli', 'anna', false));
		$this->assertTrue($homes->shared('antigravity-cli', 'anna', true));
		$this->assertTrue($homes->shared('codex-cli', 'anna', true), 'an engine without personal sign-ins answers everyone as before');
		$this->values['personal_login_antigravity-cli'] = 'no';
		$this->assertTrue($homes->shared('antigravity-cli', 'anna', false));
	}

	public function testTheEnginesRunOnThePersonsHomeOrAskThemToSignIn(): void {
		$anna = $this->signIn('anna');
		Engines::personalCredentials($this->homes());
		$appConfig = $this->memoryConfig();
		$engines = new Engines($appConfig, new Config($appConfig, $this->createStub(ICrypto::class)));
		Hub::asPerson('anna', fn () => $this->assertSame($anna, $this->settingsOf($engines->get('antigravity-cli'))['home']));
		Hub::asPerson('ben', fn () => $this->assertSame($this->shared, $this->settingsOf($engines->get('antigravity-cli'))['home'], 'Talk: the shared one'));
		Hub::asPerson('nextcloud', fn () => $this->assertSame($this->shared, $this->settingsOf($engines->get('antigravity-cli'))['home']));
		Hub::asPerson('guest:x', fn () => $this->assertSame($this->shared, $this->settingsOf($engines->get('antigravity-cli'))['home']));
		Engines::person('ben', true);
		$engine = $engines->get('antigravity-cli');
		$this->assertInstanceOf(Missing::class, Engines::bare($engine));
		$this->assertSame(Errors::SIGN_IN_FIRST, $engine->status()->reason);
		$this->assertSame('personal_sign_in_required', OpenAiApi::engineError(Errors::SIGN_IN_FIRST)->errorCode);
		$this->assertTrue(Errors::passOn(Errors::SIGN_IN_FIRST), 'a fallback chain goes on to the next engine');
		Engines::person('anna', true);
		$this->assertSame($anna, $this->settingsOf($engines->get('antigravity-cli'))['home']);
		Engines::person(null);
		$this->assertSame($this->shared, $this->settingsOf($engines->get('antigravity-cli'))['home']);
		$this->assertSame([null, false], Engines::currentPerson());
		// A worker that runs for hours sees a sign-in made or removed meanwhile.
		Engines::person('ben', true);
		$this->assertInstanceOf(Missing::class, Engines::bare($engines->get('antigravity-cli')));
		$ben = $this->signIn('ben');
		$this->assertSame($ben, $this->settingsOf($engines->get('antigravity-cli'))['home']);
		$this->homes()->remove('ben', 'antigravity-cli');
		$this->assertInstanceOf(Missing::class, Engines::bare($engines->get('antigravity-cli')));
	}

	public function testASignInFileReachedThroughALinkIsNoSignIn(): void {
		$home = $this->homes()->prepare('anna', 'antigravity-cli');
		symlink($this->shared . '/.gemini', $home . '/.gemini');
		$this->assertFileExists($home . '/' . AntigravityCli::SIGN_IN);
		$this->assertFalse($this->homes()->signedIn('anna', 'antigravity-cli'), 'the shared sign-in behind a link in the home is not anna\'s');
		$this->assertNull($this->homes()->settings('antigravity-cli', 'anna'));
		$this->homes()->remove('anna', 'antigravity-cli');
		$this->assertFileExists($this->shared . '/' . AntigravityCli::SIGN_IN, 'removing a home never follows a link out of it');
	}

	public function testAQuestionRunsTheCliWithThePersonsHomeAlone(): void {
		$anna = $this->signIn('anna');
		file_put_contents($anna . '/script.json', json_encode([[['text' => 'Hi Anna.']]]));
		$values = $this->values;
		$values['ai_engine_antigravity-cli'] = json_encode(['binary' => dirname(__DIR__) . '/tests/fixtures/fake-agy', 'home' => $this->shared, 'timeout' => 20, 'flags' => ['mcp' => false]]);
		$this->values = $values;
		Engines::personalCredentials($this->homes());
		$appConfig = $this->memoryConfig();
		$engines = new Engines($appConfig, new Config($appConfig, $this->createStub(ICrypto::class)));
		$turn = Hub::asPerson('anna', fn () => $engines->get('antigravity-cli')->turn(new Request('', [Request::message('user', [Request::text('hello')])])));
		$this->assertSame('Hi Anna.', $turn->text);
		$this->assertFileExists($anna . '/log.jsonl', 'the CLI ran with the person\'s HOME');
		$this->assertFileDoesNotExist($this->shared . '/log.jsonl', 'and never saw the shared one');
	}

	public function testASignInRunsFromTheUrlThroughARefusedCodeToSignedIn(): void {
		$logins = $this->logins();
		$started = $logins->start('anna', 'antigravity-cli');
		$this->assertContains($started['state'], ['starting', 'waiting']);
		$waiting = $this->until('anna', fn (array $s) => $s['state'] === 'waiting');
		$this->assertStringStartsWith('https://accounts.google.com/o/oauth2/auth?access_type=offline&client_id=fake.apps&', $waiting['url']);
		$this->assertStringEndsWith('&scope=openid%20email&state=' . substr($waiting['url'], (int)strrpos($waiting['url'], '=') + 1), $waiting['url']);
		$this->assertDoesNotMatchRegularExpression('/\s|\x1b|Click/', $waiting['url'], 'the link alone, not its text');
		$this->assertStringNotContainsString('evil', $waiting['url'], 'only a URL on the provider\'s host');
		$this->assertTrue($waiting['input']);
		$home = $this->homes()->personDir('anna') . '/antigravity-cli';
		$this->assertFileExists($home . '/.gemini/antigravity-cli/installation_id');
		$this->assertFalse($this->homes()->signedIn('anna', 'antigravity-cli'), 'agy\'s files before the sign-in are no sign-in');
		$this->assertGreaterThan(time(), $waiting['deadline']);
		$again = $logins->start('anna', 'antigravity-cli');
		$this->assertSame($waiting['url'], $again['url'], 'a second start gives the sign-in already running');

		$this->assertSame('checking', $logins->submit('anna', 'antigravity-cli', 'wrong-code')['state']);
		try {
			$logins->submit('anna', 'antigravity-cli', 'good-code');
			$this->fail('one code at a time: not while the last one is checked');
		} catch (\DomainException $e) {
			$this->assertSame('not-waiting', $e->getMessage());
		}
		$this->until('anna', fn (array $s) => $s['state'] === 'waiting');
		$this->assertFalse($this->homes()->signedIn('anna', 'antigravity-cli'), 'a refused code signs nobody in');
		try {
			$logins->submit('anna', 'antigravity-cli', "good-code\nrm -rf /");
			$this->fail('a code with a new line goes nowhere');
		} catch (\DomainException $e) {
			$this->assertSame('bad-code', $e->getMessage());
		}
		$checking = $logins->submit('anna', 'antigravity-cli', 'https://localhost/callback?state=1&code=good-code');
		$this->assertSame('checking', $checking['state']);
		$done = $this->until('anna', fn (array $s) => $s['state'] === 'signed-in');
		$this->assertSame('anna@example.com', $done['account']);
		$this->assertGreaterThan(0, $done['since']);
		$person = $this->homes()->personDir('anna');
		$this->until('anna', fn () => !is_dir($person . '/login'));
		$this->assertDirectoryDoesNotExist($person . '/login', 'the attempt leaves nothing behind');
		$this->assertSame(['home' => $person . '/antigravity-cli'], $this->homes()->settings('antigravity-cli', 'anna'));

		$lines = array_map(fn (string $l) => json_decode($l, true), file($person . '/fake-login.log') ?: []);
		$this->assertContains(['menu' => 'Google OAuth'], $lines, 'the runner chose Google OAuth in the menu, once');
		$this->assertCount(3, $lines);
		$this->assertSame($lines[1]['url'], $waiting['url'], 'the URL exactly as the CLI made it');
		$log = $lines[0];
		$this->assertTrue($log['tty'], 'the CLI had a terminal');
		$this->assertSame($person . '/antigravity-cli', $log['cwd']);
		$this->assertSame([], array_diff($log['env'], ['HOME', 'PATH', 'LANG', 'AGY_CLI_DISABLE_AUTO_UPDATE', 'TERM', 'NO_COLOR', 'PWD', 'SHLVL', '_']),
			'nothing else of the server\'s environment');
		$this->assertSame(['state' => 'signed-in'], array_intersect_key($logins->status('anna', 'antigravity-cli'), ['state' => 1]));
		try {
			$logins->start('anna', 'antigravity-cli');
			$this->fail('signed in already');
		} catch (\DomainException $e) {
			$this->assertSame('signed-in', $e->getMessage());
		}
	}

	public function testCancellingStopsTheCliAndTakesTheHalfMadeHome(): void {
		$logins = $this->logins();
		$logins->start('anna', 'antigravity-cli');
		$this->until('anna', fn (array $s) => $s['state'] === 'waiting');
		$person = $this->homes()->personDir('anna');
		$runner = (int)json_decode((string)file_get_contents($person . '/login/state.json'), true)['pid'];
		$logins->cancel('anna');
		$this->assertDirectoryDoesNotExist($person . '/login');
		$this->assertDirectoryDoesNotExist($person . '/antigravity-cli');
		$this->assertSame('signed-out', $logins->status('anna', 'antigravity-cli')['state']);
		usleep(300000);
		$this->assertFalse(file_exists('/proc/' . $runner) && str_contains((string)@file_get_contents('/proc/' . $runner . '/cmdline'), 'login.php'), 'the runner ended');
	}

	public function testACliThatFailsSaysSo(): void {
		mkdir($this->root, 0700, true);
		file_put_contents($this->root . '/fake-login.json', json_encode(['mode' => 'exit']));
		$this->logins()->start('anna', 'antigravity-cli');
		$failed = $this->until('anna', fn (array $s) => $s['state'] === 'failed');
		$this->assertSame('failed', $failed['reason']);
		$this->assertSame('', $failed['url']);
	}

	public function testSigningOutAndTheUsersDeletionRemoveTheHomes(): void {
		$this->signIn('anna');
		$ben = $this->signIn('ben');
		$logins = $this->logins();
		$this->assertTrue($logins->signOut('anna', 'antigravity-cli'));
		$this->assertDirectoryDoesNotExist($this->homes()->personDir('anna') . '/antigravity-cli');
		$this->assertDirectoryExists($ben, 'another person\'s stays');
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('ben');
		$keys = $this->createMock(\OCA\TalkAi\Ai\ApiKeys::class);
		$keys->expects($this->once())->method('revokeForUser')->with('ben')->willReturn(1);
		(new UserDeletedListener($logins, $keys, $this->createStub(\Psr\Log\LoggerInterface::class)))->handle(new UserDeletedEvent($user));
		$this->assertDirectoryDoesNotExist(dirname($ben));
	}

	public function testTheAdministratorSeesWhoIsSignedInButNoCredentials(): void {
		$this->signIn('anna');
		$this->homes()->record('anna', 'antigravity-cli', 'anna@example.com');
		$this->homes()->prepare('ben', 'antigravity-cli');
		$all = $this->homes()->all();
		$this->assertCount(1, $all);
		$this->assertSame(['uid' => 'anna', 'engine' => 'antigravity-cli', 'account' => 'anna@example.com'], array_intersect_key($all[0], ['uid' => 1, 'engine' => 1, 'account' => 1]));
		$this->assertSame(['uid', 'engine', 'account', 'since', 'used'], array_keys($all[0]));
		// A person.json naming someone else is not believed.
		file_put_contents($this->homes()->personDir('ben') . '/person.json', json_encode(['uid' => 'anna']));
		$this->assertSame(['anna'], array_column($this->homes()->people(), 'uid'));
		$this->homes()->prepare('12345', 'antigravity-cli');
		$this->assertContains('12345', array_column($this->homes()->people(), 'uid'), 'an id of digits stays a string');
		$this->assertSame(0, $this->logins()->clean() * 0, 'and cleaning does not trip over it');
	}

	public function testCleanEndsStuckAttemptsAndTakesAbandonedHomes(): void {
		$signed = $this->signIn('anna');
		$ben = $this->homes()->prepare('ben', 'antigravity-cli');
		// What agy writes before any sign-in is no sign-in: the home still goes.
		mkdir($ben . '/.gemini/antigravity-cli', 0700, true);
		file_put_contents($ben . '/.gemini/antigravity-cli/installation_id', 'x');
		file_put_contents($ben . '/.gemini/antigravity-cli/state.db', 'x');
		$carl = $this->homes()->preparePerson('carl');
		mkdir($carl . '/login', 0700);
		file_put_contents($carl . '/login/spec.json', json_encode(['engine' => 'antigravity-cli']));
		file_put_contents($carl . '/login/state.json', json_encode(['state' => 'running', 'updated' => time() - 3600, 'deadline' => time() - 3000]));
		$this->assertSame(2, $this->logins()->clean());
		$this->assertDirectoryExists($signed);
		$this->assertDirectoryDoesNotExist($this->homes()->personDir('ben') . '/antigravity-cli', 'a home that never got its sign-in');
		$this->assertDirectoryDoesNotExist($carl . '/login');
	}

	public function testTheOutputIsReadWithoutTheTerminalsEscapes(): void {
		$dir = $this->homes()->preparePerson('anna') . '/login';
		mkdir($dir);
		file_put_contents($dir . '/output.log', "\e[1mHi\e[0m\r\n\e]8;;https://accounts.google.com/o/oauth2/auth?x=1\e\\link\e]8;;\e\\ done");
		$text = PersonalLogins::output($dir);
		$this->assertStringContainsString("\nhttps://accounts.google.com/o/oauth2/auth?x=1\n", $text, 'a hyperlink\'s target on a line of its own');
		$this->assertStringNotContainsString("\e", $text);
		$this->assertStringNotContainsString("\r", $text);
		$this->assertSame('Hi link done', trim((string)preg_replace('/\s+/', ' ', str_replace('https://accounts.google.com/o/oauth2/auth?x=1', '', $text))));
	}

	public function testAMoveAlongTheLineReadsAsABlank(): void {
		// Claude Code 2.1.358 places each word of a line by a move to its column, with no space between.
		$text = \OCA\TalkAi\Ai\TerminalText::plain("\e[2GPaste\e[8Gcode\e[13Ghere\e[18Gif\e[21Gprompted\r\r\n\e[2G>\e[3C\e[1Adone");
		$this->assertMatchesRegularExpression('/Paste code here if prompted/', $text);
		$this->assertStringContainsString('> ', $text);
		$this->assertStringNotContainsString("\e", $text);
	}

	/** Offers the engine with a fake CLI of tests/fixtures as its binary. */
	private function offer(string $engine, string $fake): void {
		$this->values['personal_login_' . $engine] = 'yes';
		$this->values['ai_engine_' . $engine] = json_encode(['binary' => dirname(__DIR__) . '/tests/fixtures/' . $fake, 'php' => PHP_BINARY,
			'home' => $this->shared, 'path' => '/usr/local/bin:/usr/bin:/bin']);
	}

	public function testAClaudeCodeIsHandedInAndARefusedOneAskedForAnew(): void {
		// The fake reads its terminal raw, as Claude Code does: a code and its Enter in one write would
		// be a paste and never handed in, so the attempt would stay "checking" for good.
		$this->offer('claude-cli', 'fake-claude-login');
		$logins = $this->logins();
		$logins->start('anna', 'claude-cli');
		$first = $this->until('anna', fn (array $s) => $s['state'] === 'waiting', 'claude-cli');
		$this->assertSame('checking', $logins->submit('anna', 'claude-cli', 'wrong-code')['state']);
		// Refused: the runner presses Enter for the retry, and the CLI asks anew with a new URL.
		$again = $this->until('anna', fn (array $s) => $s['state'] === 'waiting' && $s['url'] !== $first['url'], 'claude-cli');
		$this->assertNotSame($first['url'], $again['url']);
		$logins->submit('anna', 'claude-cli', 'good-code');
		$this->assertSame('signed-in', $this->until('anna', fn (array $s) => $s['state'] === 'signed-in', 'claude-cli')['state']);
	}

	public function testClaudesSetupTokenIsKeptInTheHomeAndNeverInTheOutput(): void {
		$this->offer('claude-cli', 'fake-claude-login');
		$logins = $this->logins();
		$logins->start('anna', 'claude-cli');
		$waiting = $this->until('anna', fn (array $s) => $s['state'] === 'waiting', 'claude-cli');
		$person = $this->homes()->personDir('anna');
		$lines = array_map(fn (string $l) => json_decode($l, true), file($person . '/fake-login.log') ?: []);
		$this->assertSame(['setup-token'], $lines[0]['argv']);
		$this->assertSame($lines[1]['url'], $waiting['url']);
		$this->assertTrue($waiting['input']);
		$logins->submit('anna', 'claude-cli', 'good-code');
		// The runner's last word, before a status read takes the attempt away.
		$deadline = microtime(true) + 10;
		while (microtime(true) < $deadline && (json_decode((string)@file_get_contents($person . '/login/state.json'), true)['state'] ?? '') !== 'signed-in') {
			usleep(100000);
		}
		$output = (string)file_get_contents($person . '/login/output.log');
		$this->assertStringContainsString('Your OAuth token (valid for 1 year)', $output);
		$this->assertStringContainsString('[credential]', $output);
		$done = $this->until('anna', fn (array $s) => $s['state'] === 'signed-in', 'claude-cli');
		$this->assertSame('signed-in', $done['state']);
		$token = (string)(array_values(array_filter(array_map(fn (string $l) => json_decode($l, true), file($person . '/fake-login.log') ?: []), fn ($e) => isset($e['token'])))[0]['token'] ?? '');
		$home = $person . '/claude-cli';
		$this->assertSame($token, file_get_contents($home . '/' . \OCA\TalkAi\Ai\Engine\ClaudeCli::TOKEN_FILE));
		$this->assertSame('0600', substr(sprintf('%o', fileperms($home . '/' . \OCA\TalkAi\Ai\Engine\ClaudeCli::TOKEN_FILE)), -4));
		$this->assertStringNotContainsString('sk-ant-oat', $output, 'the token never in what the runner saves of the screen');
		$engine = new \OCA\TalkAi\Ai\Engine\ClaudeCli(['home' => $home]);
		$env = (new \ReflectionMethod($engine, 'env'))->invoke($engine);
		$this->assertSame($token, $env['CLAUDE_CODE_OAUTH_TOKEN'], 'Claude Code gets it as its token');
		$this->assertSame(['home' => $home], $this->homes()->settings('claude-cli', 'anna'));
	}

	public function testCodexShowsItsLinkAndCodeAndSignsInByItself(): void {
		$this->offer('codex-cli', 'fake-codex-login');
		$logins = $this->logins();
		$logins->start('anna', 'codex-cli');
		$waiting = $this->until('anna', fn (array $s) => $s['state'] === 'waiting', 'codex-cli');
		$this->assertSame('https://auth.openai.com/codex/device', $waiting['url']);
		$this->assertSame('QX7K-4MZP', $waiting['code']);
		$this->assertFalse($waiting['input'], 'nothing to paste back');
		try {
			$logins->submit('anna', 'codex-cli', 'anything');
			$this->fail('Codex takes no code');
		} catch (\DomainException $e) {
			$this->assertSame('not-waiting', $e->getMessage());
		}
		touch($this->root . '/fake-codex-approved');
		$this->until('anna', fn (array $s) => $s['state'] === 'signed-in', 'codex-cli');
		$this->assertTrue($this->homes()->signedIn('anna', 'codex-cli'));
		$this->assertFalse($this->homes()->signedIn('anna', 'antigravity-cli'), 'one engine\'s sign-in is not another\'s');
	}

	public function testMistralTakesAPastedKey(): void {
		$this->values['personal_login_vibe-cli'] = 'yes';
		$logins = $this->logins();
		try {
			$logins->start('anna', 'vibe-cli');
			$this->fail('no CLI sign-in for Vibe');
		} catch (\DomainException $e) {
			$this->assertSame('use-key', $e->getMessage());
		}
		foreach (["abc\nMISTRAL_API_KEY=x", 'short', 'with space ' . str_repeat('a', 30)] as $bad) {
			try {
				$logins->saveKey('anna', 'vibe-cli', $bad);
				$this->fail('not a key: ' . $bad);
			} catch (\DomainException $e) {
				$this->assertSame('bad-key', $e->getMessage());
			}
		}
		$status = $logins->saveKey('anna', 'vibe-cli', str_repeat('Ab3', 11));
		$this->assertSame(['signed-in', 'key'], [$status['state'], $status['kind']]);
		$file = $this->homes()->home('anna', 'vibe-cli') . '/' . \OCA\TalkAi\Ai\Engine\VibeCli::SIGN_IN_ENV;
		$this->assertSame('MISTRAL_API_KEY=' . str_repeat('Ab3', 11) . "\n", file_get_contents($file));
		$this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
		$this->assertTrue($logins->signOut('anna', 'vibe-cli'));
		$this->assertFileDoesNotExist($file);
		$this->values['personal_login_vibe-cli'] = 'no';
		$this->expectException(\DomainException::class);
		$logins->saveKey('anna', 'vibe-cli', str_repeat('Ab3', 11));
	}

	public function testThePageActsForTheSignedInPersonAlone(): void {
		$this->signIn('anna');
		$this->signIn('ben');
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('anna');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$controller = new PersonalController('talk_ai', $this->createStub(IRequest::class), $this->homes(), $this->logins(), $session,
			$this->createStub(\Psr\Log\LoggerInterface::class));
		$this->assertSame('signed-in', $controller->index()->getData()['engines'][0]['state']);
		$this->assertSame(409, $controller->start('antigravity-cli')->getStatus());
		$this->assertSame(404, $controller->start('claude-cli')->getStatus());
		$this->assertSame(400, $controller->submit('antigravity-cli', 'two words')->getStatus());
		$this->assertSame('signed-out', $controller->signOut('antigravity-cli')->getData()['state']);
		$this->assertTrue($this->homes()->signedIn('ben', 'antigravity-cli'), 'ben\'s sign-in is not touched by anna\'s page');
		foreach ((new \ReflectionClass(PersonalController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			foreach ($method->getAttributes() as $attribute) {
				$this->assertNotContains((new \ReflectionClass($attribute->getName()))->getShortName(), ['PublicPage', 'NoCSRFRequired'], $method->getName());
			}
			foreach ($method->getParameters() as $parameter) {
				$this->assertNotContains($parameter->getName(), ['user', 'userId', 'uid'], 'no request names a person');
			}
		}
		$this->signIn('anna');
		$this->values['personal_login_antigravity-cli'] = 'no';
		$this->assertSame('signed-in', $controller->index()->getData()['engines'][0]['state'], 'a sign-in left is shown');
		$this->assertSame(404, $controller->start('antigravity-cli')->getStatus(), 'no new one');
		$this->assertSame('signed-out', $controller->signOut('antigravity-cli')->getData()['state'], 'but the person can still remove theirs');
		$this->assertSame([], $controller->index()->getData()['engines']);
		// Each offered engine has its own sign-in on the page.
		$this->values['personal_login_codex-cli'] = 'yes';
		$this->values['personal_login_vibe-cli'] = 'yes';
		$this->assertSame(['codex-cli', 'vibe-cli'], array_column($controller->index()->getData()['engines'], 'engine'));
		$this->assertSame(400, $controller->saveKey('vibe-cli', 'no')->getStatus());
		$this->assertSame('signed-in', $controller->saveKey('vibe-cli', str_repeat('k', 32))->getData()['state']);
		$this->assertFalse($this->homes()->signedIn('ben', 'vibe-cli'));
	}
}
