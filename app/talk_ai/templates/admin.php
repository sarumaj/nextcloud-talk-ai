<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array $_ */
/** @var \OCP\IL10N $l */
$sections = [
	'general' => [$l->t('General'), $l->t('Who the bot answers and what goes with each question.')],
	'ai' => [$l->t('AI limits and access'), $l->t('For every question to the AI, in Talk, document jobs and the OCS API.')],
	'quotas' => [$l->t('Quotas and costs'), $l->t('Limits per person and day; 0 means no limit.')],
	'documents' => [$l->t('Document sandbox'), $l->t('Limits of the documents built with code. The runner (sandbox/runner.py) caps them with its own limits.')],
	'retention' => [$l->t('Retention'), $l->t('How long what the app keeps is kept. People can delete their own data at once ("delete my data").')],
	'debug' => [$l->t('Debugging'), $l->t('Off by default: no questions or answers are logged.')],
];
$docs = 'https://git.ciepiela.org/dawid/nextcloud-talk-ai/src/branch/main/docs/admin.md';
?>
<div id="talk-ai-admin" class="section">
	<h2><?php p($l->t('AI in Talk')); ?></h2>
	<p class="settings-hint"><?php p($l->t('The assistant in Talk answers through the AI connection below.')); ?>
		<a href="<?php p($docs); ?>" target="_blank" rel="noreferrer"><?php p($l->t('Administrator\'s guide')); ?> ↗</a></p>

	<h3><?php p($l->t('Status')); ?></h3>
	<p><button type="button" id="talk-ai-check"><?php p($l->t('Check again (probes tool calling and the sandbox)')); ?></button></p>
	<table class="talk-ai-table" id="talk-ai-health" aria-label="<?php p($l->t('Health check')); ?>">
		<thead><tr><th scope="col"><?php p($l->t('Part')); ?></th><th scope="col"><?php p($l->t('State')); ?></th><th scope="col"><?php p($l->t('Without it')); ?></th></tr></thead>
		<tbody><tr><td colspan="3"><?php p($l->t('Loading …')); ?></td></tr></tbody>
	</table>

	<section id="talk-ai-connection" aria-labelledby="talk-ai-connection-title">
		<h3 id="talk-ai-connection-title"><?php p($l->t('AI connection')); ?></h3>
		<p class="settings-hint"><?php p($l->t('The engine that answers. Keys are stored encrypted and never shown again; the page only says whether one is set. Also: occ talk_ai:engine.')); ?></p>
		<div class="talk-ai-field">
			<label for="talk-ai-engine"><?php p($l->t('Engine')); ?></label>
			<select id="talk-ai-engine"></select>
			<span id="talk-ai-engine-state" role="status"></span>
		</div>
		<div id="talk-ai-engine-panel"></div>

		<h4><?php p($l->t('Fallback chain')); ?></h4>
		<p class="settings-hint"><?php p($l->t('When the engine is not ready, busy, rate-limited or fails on the provider\'s side, the next one answers.')); ?></p>
		<ol id="talk-ai-fallback"></ol>
		<div class="talk-ai-field">
			<label for="talk-ai-fallback-add"><?php p($l->t('Add to the chain')); ?></label>
			<select id="talk-ai-fallback-add"></select>
			<button type="button" id="talk-ai-fallback-add-button"><?php p($l->t('Add')); ?></button>
		</div>
		<p><button type="button" class="primary" id="talk-ai-choose"><?php p($l->t('Use this engine and chain')); ?></button> <span id="talk-ai-choose-state" role="status"></span></p>

		<h4><?php p($l->t('Scenarios')); ?></h4>
		<p class="settings-hint"><?php p($l->t('Per kind of question: another engine or model, and instructions added to its prompt.')); ?></p>
		<table class="talk-ai-table" id="talk-ai-scenarios" aria-label="<?php p($l->t('Scenarios')); ?>">
			<thead><tr><th scope="col"><?php p($l->t('Scenario')); ?></th><th scope="col"><?php p($l->t('Engine')); ?></th><th scope="col"><?php p($l->t('Model')); ?></th>
				<th scope="col"><?php p($l->t('Extra prompt')); ?></th></tr></thead>
			<tbody></tbody>
		</table>
		<p><button type="button" id="talk-ai-scenarios-save"><?php p($l->t('Save the scenarios')); ?></button> <span id="talk-ai-scenarios-state" role="status"></span></p>

		<h4><?php p($l->t('Further bots')); ?></h4>
		<p class="settings-hint"><?php p($l->t('Additional bots in Talk, each with its own engine, model, fallback and access limits. Also: occ talk_ai:bot.')); ?></p>
		<div id="talk-ai-bots"></div>
		<p><button type="button" id="talk-ai-add-bot"><?php p($l->t('Add a bot')); ?></button></p>

		<h4><?php p($l->t('Use per day (30 days)')); ?></h4>
		<p class="settings-hint" id="talk-ai-running"></p>
		<table class="talk-ai-table" id="talk-ai-usage" aria-label="<?php p($l->t('Use per day')); ?>">
			<thead><tr><th scope="col"><?php p($l->t('Day')); ?></th><th scope="col"><?php p($l->t('Engine')); ?></th><th scope="col"><?php p($l->t('Questions')); ?></th>
				<th scope="col"><?php p($l->t('Errors')); ?></th><th scope="col"><?php p($l->t('Tokens in')); ?></th><th scope="col"><?php p($l->t('Tokens out')); ?></th>
				<th scope="col"><?php p($l->t('From the cache')); ?></th><th scope="col"><?php p($l->t('Cost (USD, where reported)')); ?></th></tr></thead>
			<tbody></tbody>
		</table>
	</section>

	<section id="talk-ai-api" aria-labelledby="talk-ai-api-title">
		<h3 id="talk-ai-api-title"><?php p($l->t('OpenAI-compatible API')); ?></h3>
		<p class="settings-hint"><?php p($l->t('Other apps use the engines through an OpenAI-compatible API, each with a key of its own. Base URL: /index.php/apps/talk_ai/v1. Also: occ talk_ai:api-key.')); ?></p>
		<div class="talk-ai-field">
			<input type="checkbox" class="checkbox" id="talk-ai-api-enabled">
			<label for="talk-ai-api-enabled"><?php p($l->t('The API answers (off: 404)')); ?></label>
			<span id="talk-ai-api-state" role="status"></span>
		</div>
		<table class="talk-ai-table" id="talk-ai-api-keys" aria-label="<?php p($l->t('API keys')); ?>">
			<thead><tr><th scope="col"><?php p($l->t('Name')); ?></th><th scope="col"><?php p($l->t('Models (separated by commas, * for all)')); ?></th>
				<th scope="col"><?php p($l->t('Per minute')); ?></th><th scope="col"><?php p($l->t('Per day')); ?></th><th scope="col"><?php p($l->t('At once')); ?></th>
				<th scope="col"><?php p($l->t('For user')); ?></th><th scope="col"><?php p($l->t('Created')); ?></th><th scope="col"><?php p($l->t('Last used')); ?></th><th scope="col"></th></tr></thead>
			<tbody><tr><td colspan="9"><?php p($l->t('Loading …')); ?></td></tr></tbody>
		</table>
		<p class="settings-hint"><?php p($l->t('Limits: 0 means no limit. Changes are saved as you make them.')); ?></p>
		<fieldset class="talk-ai-style" id="talk-ai-api-create">
			<legend><strong><?php p($l->t('Create a key')); ?></strong></legend>
			<div class="talk-ai-field">
				<label for="talk-ai-api-name"><?php p($l->t('Name (the client app)')); ?></label>
				<input id="talk-ai-api-name" type="text" placeholder="<?php p($l->t('e.g. opengym')); ?>">
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-api-models"><?php p($l->t('Models (separated by commas, * for all)')); ?></label>
				<input id="talk-ai-api-models" type="text" aria-describedby="talk-ai-api-models-help">
				<p class="settings-hint" id="talk-ai-api-models-help"></p>
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-api-rate"><?php p($l->t('Per minute')); ?></label>
				<input id="talk-ai-api-rate" type="number" min="0" value="10">
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-api-daily"><?php p($l->t('Per day')); ?></label>
				<input id="talk-ai-api-daily" type="number" min="0" value="500">
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-api-concurrent"><?php p($l->t('At once')); ?></label>
				<input id="talk-ai-api-concurrent" type="number" min="0" value="2">
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-api-user"><?php p($l->t('For user (optional user id)')); ?></label>
				<input id="talk-ai-api-user" type="text">
			</div>
			<p><button type="button" class="primary" id="talk-ai-api-create-button"><?php p($l->t('Create key')); ?></button> <span id="talk-ai-api-create-state" role="status"></span></p>
			<div id="talk-ai-api-new" hidden>
				<label for="talk-ai-api-new-key"><?php p($l->t('The new key, shown only now: copy it into the client app\'s settings.')); ?></label>
				<input id="talk-ai-api-new-key" type="text" readonly autocomplete="off">
				<button type="button" id="talk-ai-api-copy"><?php p($l->t('Copy')); ?></button>
				<button type="button" id="talk-ai-api-dismiss"><?php p($l->t('Hide the key')); ?></button> <span id="talk-ai-api-copy-state" role="status"></span>
			</div>
		</fieldset>
	</section>

	<p class="settings-hint"><?php p($l->t('The settings below are saved as you change them; the line at the bottom of the window says whether they were.')); ?></p>
	<form id="talk-ai-form" novalidate>
	<?php foreach ($sections as $section => [$title, $hint]) { ?>
		<fieldset>
			<legend><h3><?php p($title); ?></h3></legend>
			<p class="settings-hint"><?php p($hint); ?></p>
			<?php foreach ($_['fields'] as $key => [$fieldSection, $type, $default, $min, $max, $label, $help]) {
				if ($fieldSection !== $section) {
					continue;
				} ?>
				<div class="talk-ai-field">
					<?php if ($type === 'bool') { ?>
						<input type="checkbox" class="checkbox" id="talk-ai-<?php p($key); ?>" name="<?php p($key); ?>" aria-describedby="talk-ai-<?php p($key); ?>-help">
						<label for="talk-ai-<?php p($key); ?>"><?php p($l->t($label)); ?></label>
					<?php } else { ?>
						<label for="talk-ai-<?php p($key); ?>"><?php p($l->t($label)); ?></label>
						<?php if ($type === 'text') { ?>
							<textarea id="talk-ai-<?php p($key); ?>" name="<?php p($key); ?>" rows="3" aria-describedby="talk-ai-<?php p($key); ?>-help"></textarea>
						<?php } else { ?>
							<input id="talk-ai-<?php p($key); ?>" name="<?php p($key); ?>" type="<?php p(in_array($type, ['int', 'float'], true) ? 'number' : 'text'); ?>"
								<?php if ($min !== null) { ?>min="<?php p($min); ?>"<?php } ?> <?php if ($max !== null) { ?>max="<?php p($max); ?>"<?php } ?>
								<?php if ($type === 'float') { ?>step="0.01"<?php } ?> aria-describedby="talk-ai-<?php p($key); ?>-help">
						<?php } ?>
					<?php } ?>
					<p class="settings-hint" id="talk-ai-<?php p($key); ?>-help"><?php p($l->t($help)); ?> <span class="talk-ai-error" role="alert"></span></p>
				</div>
			<?php } ?>
			<?php if ($section === 'ai') { ?>
				<div class="talk-ai-field">
					<label for="talk-ai-ai-groups"><?php p($l->t('Who may ask the AI (group ids, separated by commas)')); ?></label>
					<input id="talk-ai-ai-groups" type="text" placeholder="<?php p($l->t('everyone')); ?>" aria-describedby="talk-ai-ai-groups-help">
					<p class="settings-hint" id="talk-ai-ai-groups-help"><?php p($l->t('Empty: everyone. Guests follow "Answer guests" above.')); ?></p>
				</div>
			<?php } ?>
		</fieldset>
	<?php } ?>

		<fieldset>
			<legend><h3><?php p($l->t('Features per group')); ?></h3></legend>
			<p class="settings-hint"><?php p($l->t('Group ids, separated by commas. Empty: everyone (youth mode: nobody).')); ?></p>
			<?php foreach ([
				'documents' => $l->t('Writing files (documents, spreadsheets, slides, flash cards)'),
				'sandbox' => $l->t('Document sandbox (documents built with code)'),
				'web' => $l->t('Web search, web pages and citations'),
				'calendar' => $l->t('Calendar and tasks'),
				'harvester' => $l->t('Harvester recipes and jobs'),
				'youth' => $l->t('Youth mode (no web search, content suitable for minors)'),
			] as $feature => $label) { ?>
				<div class="talk-ai-field">
					<label for="talk-ai-feature-<?php p($feature); ?>"><?php p($label); ?></label>
					<input id="talk-ai-feature-<?php p($feature); ?>" data-feature="<?php p($feature); ?>" type="text" placeholder="<?php p($l->t('everyone')); ?>">
				</div>
			<?php } ?>
		</fieldset>

		<fieldset>
			<legend><h3><?php p($l->t('Emergency stop')); ?></h3></legend>
			<p class="settings-hint"><?php p($l->t('The bot stops at once where it is switched off; running document jobs there are cancelled. Also: occ talk_ai:stop.')); ?></p>
			<div class="talk-ai-field">
				<label for="talk-ai-rooms-off"><?php p($l->t('Conversations switched off (tokens, separated by commas)')); ?></label>
				<input id="talk-ai-rooms-off" type="text">
			</div>
			<div class="talk-ai-field">
				<label for="talk-ai-users-off"><?php p($l->t('People switched off (user ids, separated by commas)')); ?></label>
				<input id="talk-ai-users-off" type="text">
			</div>
		</fieldset>

		<fieldset>
			<legend><h3><?php p($l->t('House styles')); ?></h3></legend>
			<p class="settings-hint"><?php p($l->t('Templates, logo, colours and fonts the bot uses without being asked, per group. Several styles can be chosen by name ("in the club style").')); ?></p>
			<div id="talk-ai-styles"></div>
			<button type="button" id="talk-ai-add-style"><?php p($l->t('Add a house style')); ?></button>
		</fieldset>

		<p class="talk-ai-savebar"><span id="talk-ai-saved" role="status" aria-live="polite"><?php p($l->t('Each change is saved as you make it.')); ?></span></p>
	</form>

	<h3><?php p($l->t('Document jobs')); ?></h3>
	<table class="talk-ai-table" id="talk-ai-jobs" aria-label="<?php p($l->t('Document jobs')); ?>">
		<thead><tr><th scope="col">#</th><th scope="col"><?php p($l->t('Created')); ?></th><th scope="col"><?php p($l->t('Person')); ?></th><th scope="col"><?php p($l->t('State')); ?></th>
			<th scope="col"><?php p($l->t('Document')); ?></th><th scope="col"><?php p($l->t('Seconds')); ?></th><th scope="col"><?php p($l->t('Tool calls')); ?></th>
			<th scope="col"><?php p($l->t('Tokens (est.)')); ?></th><th scope="col"><?php p($l->t('Rating')); ?></th><th scope="col"><?php p($l->t('Outcome')); ?></th><th scope="col"></th></tr></thead>
		<tbody></tbody>
	</table>

	<h3><?php p($l->t('Statistics (30 days)')); ?></h3>
	<div id="talk-ai-stats"></div>

	<h3><?php p($l->t('Golden set per AI connection')); ?></h3>
	<p class="settings-hint"><?php p($l->t('The acceptance cases with a model, to judge a change of model before it is used: occ talk_ai:golden <test account>.')); ?></p>
	<div id="talk-ai-golden"></div>

	<h3><?php p($l->t('Answers')); ?></h3>
	<p class="settings-hint"><?php p($l->t('Each answer with its request id (also in the log), model, estimated tokens, duration and the tools it ran: why the bot said what it said.')); ?></p>
	<table class="talk-ai-table" id="talk-ai-requests" aria-label="<?php p($l->t('Answers')); ?>">
		<thead><tr><th scope="col"><?php p($l->t('Time')); ?></th><th scope="col"><?php p($l->t('Request')); ?></th><th scope="col"><?php p($l->t('Person')); ?></th>
			<th scope="col"><?php p($l->t('State')); ?></th><th scope="col"><?php p($l->t('Tokens in/out')); ?></th><th scope="col"><?php p($l->t('ms')); ?></th><th scope="col"><?php p($l->t('Tools')); ?></th></tr></thead>
		<tbody></tbody>
	</table>
</div>
