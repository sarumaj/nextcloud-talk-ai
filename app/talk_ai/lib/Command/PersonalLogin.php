<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Command;

use OCA\TalkAi\Ai\PersonalHomes;
use OCA\TalkAi\Ai\PersonalLogins;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ talk_ai:personal-login: who signed in to which engine with their own account (never the
 * credentials), and removing one.
 *
 *     occ talk_ai:personal-login                                   every personal sign-in
 *     occ talk_ai:personal-login remove anna --engine=antigravity-cli
 *     occ talk_ai:personal-login remove anna                        all of anna's
 */
class PersonalLogin extends Command {
	public function __construct(
		private PersonalHomes $homes,
		private PersonalLogins $logins,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('talk_ai:personal-login')
			->setDescription('Lists the people signed in to an engine with their own account, or removes a sign-in')
			->addArgument('action', InputArgument::OPTIONAL, 'list or remove', 'list')
			->addArgument('user', InputArgument::OPTIONAL, 'The user id (remove)')
			->addOption('engine', null, InputOption::VALUE_REQUIRED, 'Only this engine\'s sign-in (remove); default: all of the person\'s')
			->addOption('json', null, InputOption::VALUE_NONE, 'The list as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$action = (string)$input->getArgument('action');
		if ($action === 'list') {
			$all = $this->homes->all();
			if ($input->getOption('json')) {
				$output->writeln((string)json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
				return 0;
			}
			foreach (array_keys(PersonalHomes::ENGINES) as $engine) {
				$output->writeln($engine . ': personal sign-ins ' . ($this->homes->offered($engine) ? 'offered' : 'not offered (occ config:app:set talk_ai personal_login_' . $engine . ' --value yes)')
					. '; without one: Talk ' . ($this->homes->shared($engine, '', false) ? 'the shared sign-in' : 'sign in first')
					. ', API keys ' . ($this->homes->shared($engine, '', true) ? 'the shared sign-in' : 'sign in first') . '.');
			}
			if ($all === []) {
				$output->writeln('No personal sign-ins.');
			}
			foreach ($all as $row) {
				$output->writeln(sprintf('%s: %s%s, since %s, last used %s', $row['uid'], $row['engine'], $row['account'] !== '' ? ' as ' . $row['account'] : '',
					$row['since'] > 0 ? date('Y-m-d H:i', $row['since']) : '?', $row['used'] > 0 ? date('Y-m-d H:i', $row['used']) : 'never'));
			}
			return 0;
		}
		if ($action !== 'remove') {
			$output->writeln('<error>The action is list or remove.</error>');
			return 1;
		}
		$user = (string)$input->getArgument('user');
		$engine = $input->getOption('engine');
		if ($user === '' || ($engine !== null && !isset(PersonalHomes::ENGINES[(string)$engine]))) {
			$output->writeln('<error>Use: talk_ai:personal-login remove <user> [--engine=' . implode('|', array_keys(PersonalHomes::ENGINES)) . ']</error>');
			return 1;
		}
		if ($engine === null) {
			$this->logins->removePerson($user);
			$output->writeln('Removed every personal sign-in of ' . $user . '.');
			return 0;
		}
		$removed = $this->logins->signOut($user, (string)$engine);
		$output->writeln($removed ? 'Removed ' . $user . '\'s sign-in to ' . $engine . '.' : $user . ' had no sign-in to ' . $engine . '.');
		return 0;
	}
}
