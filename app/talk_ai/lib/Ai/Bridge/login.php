<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Ai\Bridge;

use OCA\TalkAi\Ai\TerminalText;

/*
 * A person's sign-in to a command line model (Ai\PersonalLogins), run apart from the web
 * request that started it: the request ends at once, the sign-in takes minutes (the person
 * opens a URL, signs in, pastes a code back). It needs no Nextcloud, and it talks to the app
 * through files in its directory, which only the app and this script write:
 *
 *   spec.json    what to run: {argv, env, home, signIn, pty, input, answers, timeout}; answers: the
 *                keys to press once when the screen (as plain text, TerminalText) matches a pattern
 *   state.json   written here: {state: running|signed-in|failed|expired|cancelled, pid, started,
 *                deadline, updated (a heartbeat every second), exit}
 *   output.log   what the CLI prints (at most OUTPUT bytes): the app finds the URL or code in it
 *   input        written by the app: a line for the CLI (the code the person pasted), read once
 *   cancel       written by the app: stop now
 *
 * The CLI runs in a pseudo-terminal where PHP has one (its sign-in is an interactive screen),
 * else with pipes, with the environment of spec.json alone and the person's home as its working
 * directory. It ends when the sign-in file appears in the home (after a moment, for the CLI to
 * finish writing it), when the CLI exits, when the app cancels, or at the deadline.
 *
 *   php login.php <directory>
 */

require_once dirname(__DIR__) . '/TerminalText.php';

const OUTPUT = 262144;
const GRACE = 2.0;

// What it writes is the person's alone.
umask(0077);

$dir = $argv[1] ?? '';
if ($dir === '' || !is_dir($dir) || is_link($dir)) {
	exit(2);
}
$spec = json_decode((string)@file_get_contents($dir . '/spec.json'), true);
if (!is_array($spec) || !is_array($spec['argv'] ?? null) || $spec['argv'] === [] || !is_string($spec['home'] ?? null)) {
	exit(2);
}
$home = $spec['home'];
// The attempt it serves: a new attempt in the same directory has another spec, and this runner then ends.
$attempt = @fileinode($dir . '/spec.json');
$started = time();
$deadline = $started + max(10, min(3600, (int)($spec['timeout'] ?? 600)));
$state = ['state' => 'running', 'pid' => getmypid(), 'started' => $started, 'deadline' => $deadline, 'updated' => $started, 'exit' => null];
$write = function (array $changes) use ($dir, &$state): void {
	$state = array_replace($state, $changes, ['updated' => time()]);
	$tmp = $dir . '/state.json.' . getmypid();
	if (@file_put_contents($tmp, json_encode($state)) !== false) {
		@rename($tmp, $dir . '/state.json');
	}
};

/** @var list<string> $argv */
$command = array_values(array_map('strval', $spec['argv']));
$env = array_map('strval', (array)($spec['env'] ?? []));
$pty = (bool)($spec['pty'] ?? false);
$proc = false;
$pipes = [];
if ($pty) {
	// A wide terminal, so that a long URL stays on one line of the screen.
	$wide = ['/bin/sh', '-c', 'stty cols 4000 rows 50 2>/dev/null; exec "$@"', 'sh', ...$command];
	$proc = @proc_open($wide, [['pty'], ['pty'], ['pty']], $pipes, $home, $env);
}
if (!is_resource($proc)) {
	$pty = false;
	$proc = @proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $home, $env);
}
if (!is_resource($proc)) {
	$write(['state' => 'failed', 'exit' => -1]);
	exit(1);
}
stream_set_blocking($pipes[0], false);
stream_set_blocking($pipes[1], false);
$child = proc_get_status($proc)['pid'];
$write([]);

/** The CLI and what it started: its process group where it leads one (a terminal's session), else the CLI. */
$signal = function (int $signal) use (&$proc, $child): void {
	if ($child > 0 && function_exists('posix_kill') && function_exists('posix_getpgid') && @posix_getpgid($child) === $child) {
		@posix_kill(-$child, $signal);
	}
	proc_terminate($proc, $signal);
};
$stop = function (string $final, bool $report = true) use (&$proc, &$pipes, $write, $signal): void {
	$status = proc_get_status($proc);
	if ($status['running']) {
		$signal(15);
		for ($i = 0; $i < 20 && proc_get_status($proc)['running']; $i++) {
			usleep(50000);
		}
		if (proc_get_status($proc)['running']) {
			$signal(9);
		}
	}
	foreach ($pipes as $pipe) {
		@fclose($pipe);
	}
	proc_close($proc);
	if ($report) {
		$write(['state' => $final]);
	}
	exit(0);
};

$written = 0;
$raw = '';
/** @var list<array{screen: string, keys: string}> $answers */
$answers = array_values(array_filter((array)($spec['answers'] ?? []), fn ($a) => is_array($a) && is_string($a['screen'] ?? null) && is_string($a['keys'] ?? null)));
$seen = null;
$beat = 0.0;
$signIn = $home . '/' . (string)($spec['signIn'] ?? '');
while (true) {
	$read = [$pipes[1]];
	$none = null;
	$none2 = null;
	@stream_select($read, $none, $none2, 0, 200000);
	$chunk = @fread($pipes[1], 65536);
	if (is_string($chunk) && $chunk !== '' && $written < OUTPUT) {
		$chunk = substr($chunk, 0, OUTPUT - $written);
		@file_put_contents($dir . '/output.log', $chunk, FILE_APPEND);
		$written += strlen($chunk);
		// A menu on the way (agy's "Select login method"): its choice, once, when it shows.
		$raw .= $answers !== [] ? $chunk : '';
		$screen = $answers !== [] ? TerminalText::plain($raw) : '';
		foreach ($answers as $i => $answer) {
			if (@preg_match($answer['screen'], $screen) === 1) {
				@fwrite($pipes[0], $answer['keys']);
				unset($answers[$i]);
			}
		}
	}
	if (is_file($dir . '/cancel')) {
		$stop('cancelled');
	}
	clearstatcache();
	if (@fileinode($dir . '/spec.json') !== $attempt) {
		// The attempt was removed or replaced: nothing of this one is written into another's.
		$stop('cancelled', false);
	}
	if (is_file($dir . '/input') && !is_link($dir . '/input')) {
		$line = (string)@file_get_contents($dir . '/input');
		@unlink($dir . '/input');
		if ((bool)($spec['input'] ?? false) && preg_match('/^[\x21-\x7e]{1,4096}$/', $line) === 1) {
			// Enter on a terminal is a carriage return; the terminal turns it into a new line.
			@fwrite($pipes[0], $line . ($pty ? "\r" : "\n"));
		}
	}
	if (is_file($signIn) && !is_link($signIn)) {
		$seen ??= microtime(true);
		if (microtime(true) - $seen > GRACE) {
			$stop('signed-in');
		}
	}
	$status = proc_get_status($proc);
	if (!$status['running']) {
		$rest = @stream_get_contents($pipes[1]);
		if (is_string($rest) && $rest !== '' && $written < OUTPUT) {
			@file_put_contents($dir . '/output.log', substr($rest, 0, OUTPUT - $written), FILE_APPEND);
		}
		$write(['exit' => $status['exitcode']]);
		$stop(is_file($signIn) && !is_link($signIn) ? 'signed-in' : 'failed');
	}
	if (time() >= $deadline) {
		$stop('expired');
	}
	if (microtime(true) - $beat >= 1.0) {
		$beat = microtime(true);
		$write([]);
	}
}
