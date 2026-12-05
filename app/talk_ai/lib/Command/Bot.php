<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Command;

use OCA\TalkAi\Ai\Engines;
use OCA\TalkAi\Ai\Hub;
use OCA\TalkAi\Service\Bot as TalkBot;
use OCA\TalkAi\Service\Bots;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows, adds, changes or removes the app's further bots (Service\Bots): each a bot of its
 * own in Talk with an engine, model and fallback of its own, and optionally the people and
 * groups it answers alone. The bot itself keeps the engine chosen with talk_ai:engine.
 *
 *   occ talk_ai:bot                                   every bot, ready or why not
 *   occ talk_ai:bot gemini --name Gemini --engine antigravity-cli --user dawid
 *   occ talk_ai:bot gemini --model gemini-4-carbon --fallback gemini
 *   occ talk_ai:bot gemini --remove
 */
class Bot extends Command {
	public function __construct(
		private Bots $bots,
		private TalkBot $talkBot,
		private Hub $hub,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('talk_ai:bot')
			->setDescription('Shows, adds, changes or removes a further bot: its own name in Talk, engine, model, fallback and who it answers')
			->addArgument('id', InputArgument::OPTIONAL, 'The bot\'s id: lower-case letters, digits and "-" (its address in Talk is nextcloudapp://talk_ai/<id>)')
			->addOption('name', null, InputOption::VALUE_REQUIRED, 'Its name in Talk (people write @<name>)')
			->addOption('engine', null, InputOption::VALUE_REQUIRED, 'Its engine: ' . implode(', ', Engines::NAMES))
			->addOption('model', null, InputOption::VALUE_REQUIRED, 'Its model ("" for the engine\'s)')
			->addOption('fallback', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'The engines that answer when its engine cannot, in order ("" for none)')
			->addOption('user', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A person it answers alone (with --group: or the group\'s members; "" for everyone)')
			->addOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A group whose members it answers alone ("" for none)')
			->addOption('remove', null, InputOption::VALUE_NONE, 'Remove the bot (from Talk and every conversation)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$id = (string)$input->getArgument('id');
		if ($id === '') {
			$this->line($output, '', 'the bot (talk_ai:engine)');
			foreach (array_keys($this->bots->all()) as $other) {
				$this->line($output, $other, '');
			}
			$this->bots->use('');
			return 0;
		}
		if (preg_match(Bots::ID, $id) !== 1) {
			$output->writeln('<error>An id is lower-case letters, digits and "-", at most 32</error>');
			return 2;
		}
		if ($input->getOption('remove')) {
			$this->talkBot->uninstallFurther($id);
			$this->bots->remove($id);
			$output->writeln($id . ': removed');
			return 0;
		}
		$bot = $this->bots->get($id) ?? [];
		$list = fn (string $option) => array_values(array_filter(array_map('trim', (array)$input->getOption($option)), fn ($v) => $v !== ''));
		foreach (['name', 'engine', 'model'] as $field) {
			if ($input->getOption($field) !== null) {
				$bot[$field] = trim((string)$input->getOption($field));
			}
		}
		foreach (['fallback' => 'fallback', 'user' => 'users', 'group' => 'groups'] as $option => $field) {
			if ($input->getOption($option) !== []) {
				$bot[$field] = $list($option);
			}
		}
		$errors = [];
		if (trim((string)($bot['name'] ?? '')) === '') {
			$errors[] = 'a bot needs a --name';
		}
		if (!in_array($bot['engine'] ?? '', Engines::NAMES, true)) {
			$errors[] = 'a bot needs an --engine: ' . implode(', ', Engines::NAMES);
		}
		foreach ((array)($bot['fallback'] ?? []) as $name) {
			if (!in_array($name, Engines::NAMES, true)) {
				$errors[] = 'no such engine for --fallback: ' . $name;
			}
		}
		if ($errors !== []) {
			foreach ($errors as $error) {
				$output->writeln('<error>' . $error . '</error>');
			}
			return 1;
		}
		$this->bots->set($id, $bot);
		if (!$this->talkBot->installFurther($id)) {
			$output->writeln('<comment>Talk is not installed: the bot is kept and joins Talk with the next talk_ai:check or update</comment>');
		}
		$this->line($output, $id, '');
		$this->bots->use('');
		return 0;
	}

	private function line(OutputInterface $output, string $id, string $note): void {
		$this->bots->use($id);
		$status = $this->hub->status();
		$bot = $this->bots->get($id);
		$who = $bot === null ? '' : implode(', ', [...(array)($bot['users'] ?? []), ...array_map(fn ($g) => 'group ' . $g, (array)($bot['groups'] ?? []))]);
		$output->writeln(str_pad($id === '' ? '(bot)' : $id, 16) . str_pad($this->talkBot->name(), 16)
			. ($status->engine !== '' ? $status->engine : '-') . ': ' . ($status->ready ? 'ready (' . $status->model . ')' : 'not ready: ' . $status->reason)
			. ($who !== '' ? '; answers ' . $who . ' alone' : '') . ($note !== '' ? '  ' . $note : ''));
	}
}
