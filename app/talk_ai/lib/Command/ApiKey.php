<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Command;

use OCA\TalkAi\Ai\ApiKeys;
use OCA\TalkAi\Ai\OpenAiApi;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ talk_ai:api-key: the keys of the OpenAI-compatible API (Ai\ApiKeys), one per client app.
 *
 *     occ talk_ai:api-key                                   every key, its models, limits and last use
 *     occ talk_ai:api-key create opengym --models=engine/anthropic --rate-per-minute=10 --daily=500
 *     occ talk_ai:api-key revoke opengym
 *
 * A new key is printed once and kept only as a hash.
 */
class ApiKey extends Command {
	public function __construct(
		private ApiKeys $keys,
		private OpenAiApi $api,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('talk_ai:api-key')
			->setDescription('Lists, creates or revokes keys of the OpenAI-compatible API')
			->addArgument('action', InputArgument::OPTIONAL, 'list, create or revoke', 'list')
			->addArgument('name', InputArgument::OPTIONAL, 'The key\'s name (the client app), e.g. opengym')
			->addOption('models', null, InputOption::VALUE_REQUIRED, 'The models it may use, comma-separated (talk-ai, bot/<id>, engine/<name>), or *')
			->addOption('rate-per-minute', null, InputOption::VALUE_REQUIRED, 'Requests per minute (0: no limit)', '10')
			->addOption('daily', null, InputOption::VALUE_REQUIRED, 'Requests per 24 hours (0: no limit)', '500')
			->addOption('concurrent', null, InputOption::VALUE_REQUIRED, 'Requests at once (0: no limit)', '2')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'The Nextcloud user the key acts for (optional)', '')
			->addOption('json', null, InputOption::VALUE_NONE, 'The list or the new key as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$name = (string)$input->getArgument('name');
		switch ((string)$input->getArgument('action')) {
			case 'list':
				return $this->list($input, $output);
			case 'create':
				return $this->create($input, $output, $name);
			case 'revoke':
				if ($name === '' || !$this->keys->revoke($name)) {
					$output->writeln('<error>No key named ' . $name . '.</error>');
					return 1;
				}
				$output->writeln('Revoked ' . $name . '.');
				return 0;
			default:
				$output->writeln('<error>The action is list, create or revoke.</error>');
				return 1;
		}
	}

	private function list(InputInterface $input, OutputInterface $output): int {
		$all = $this->keys->all();
		if ($input->getOption('json')) {
			$output->writeln((string)json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			return 0;
		}
		$output->writeln('The OpenAI-compatible API is ' . ($this->api->enabled() ? 'on' : 'off (occ config:app:set talk_ai ' . OpenAiApi::ENABLED . ' --value yes)') . '.');
		$output->writeln('Models: ' . (implode(', ', $this->api->models()) ?: 'none'));
		if ($all === []) {
			$output->writeln('No keys.');
		}
		foreach ($all as $key) {
			$output->writeln(sprintf('%s (%s): models %s; %s/min, %s/day, %s at once%s; made %s, last used %s', $key['name'], $key['id'],
				implode(',', $key['models']), $key['rate'] ?: '∞', $key['daily'] ?: '∞', $key['concurrent'] ?: '∞',
				$key['user'] !== '' ? '; for ' . $key['user'] : '', date('Y-m-d', $key['created']),
				$key['last_used'] > 0 ? date('Y-m-d H:i', $key['last_used']) : 'never'));
		}
		return 0;
	}

	private function create(InputInterface $input, OutputInterface $output, string $name): int {
		$models = array_values(array_filter(array_map('trim', explode(',', (string)$input->getOption('models'))), 'strlen'));
		$user = (string)$input->getOption('user');
		if ($user !== '' && !$this->users->userExists($user)) {
			$output->writeln('<error>No user ' . $user . '.</error>');
			return 1;
		}
		$known = $this->api->models();
		foreach ($models as $model) {
			if ($model !== '*' && !in_array($model, $known, true)) {
				$output->writeln('<comment>' . $model . ' is no model now (the models: ' . (implode(', ', $known) ?: 'none') . ').</comment>');
			}
		}
		$limits = [];
		foreach (['rate-per-minute', 'daily', 'concurrent'] as $option) {
			$value = (string)$input->getOption($option);
			if (preg_match('/^\d{1,9}$/', $value) !== 1) {
				$output->writeln('<error>--' . $option . ' is a whole number, 0 for no limit.</error>');
				return 1;
			}
			$limits[] = (int)$value;
		}
		try {
			[$key, $record] = $this->keys->create($name, $models, $limits[0], $limits[1], $limits[2], $user);
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}
		if ($input->getOption('json')) {
			unset($record['hash']);
			$output->writeln((string)json_encode(['key' => $key] + $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
			return 0;
		}
		$output->writeln('The key for ' . $name . ' (shown only now; keep it in the client\'s settings):');
		$output->writeln($key);
		if (!$this->api->enabled()) {
			$output->writeln('<comment>The API is off: occ config:app:set talk_ai ' . OpenAiApi::ENABLED . ' --value yes</comment>');
		}
		return 0;
	}
}
