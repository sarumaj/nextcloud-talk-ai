<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

return [
	'routes' => [
		// The bot's answer, worked out off the request that posted the question:
		// the listener hands the question to this route (signed) and walks away.
		['name' => 'process#run', 'url' => '/process', 'verb' => 'POST'],
		// A document job (built in the sandbox), handed over the same way.
		['name' => 'document#run', 'url' => '/document', 'verb' => 'POST'],
		// The status of a slow answer or job, shown while it runs.
		['name' => 'ticker#run', 'url' => '/ticker', 'verb' => 'POST'],
		// The administration page.
		['name' => 'settings#save', 'url' => '/settings', 'verb' => 'PUT'],
		['name' => 'settings#status', 'url' => '/settings/status', 'verb' => 'GET'],
		['name' => 'settings#cancel', 'url' => '/settings/jobs/{id}/cancel', 'verb' => 'POST'],
		['name' => 'settings#upload', 'url' => '/settings/styles/{style}/files', 'verb' => 'POST'],
		// The AI connection on the administration page.
		['name' => 'settings#ai', 'url' => '/settings/ai', 'verb' => 'GET'],
		['name' => 'settings#choose', 'url' => '/settings/ai/choice', 'verb' => 'PUT'],
		['name' => 'settings#saveScenarios', 'url' => '/settings/ai/scenarios', 'verb' => 'PUT'],
		['name' => 'settings#saveBot', 'url' => '/settings/ai/bots/{id}', 'verb' => 'PUT'],
		['name' => 'settings#removeBot', 'url' => '/settings/ai/bots/{id}', 'verb' => 'DELETE'],
		['name' => 'settings#saveEngine', 'url' => '/settings/ai/engines/{name}', 'verb' => 'PUT'],
		['name' => 'settings#clearKey', 'url' => '/settings/ai/engines/{name}/key', 'verb' => 'DELETE'],
		['name' => 'settings#models', 'url' => '/settings/ai/engines/{name}/models', 'verb' => 'GET'],
		['name' => 'settings#test', 'url' => '/settings/ai/engines/{name}/test', 'verb' => 'POST'],
		['name' => 'settings#probe', 'url' => '/settings/ai/engines/{name}/probe', 'verb' => 'POST'],
		// The OpenAI-compatible API's switch and keys on the administration page.
		['name' => 'api_keys#index', 'url' => '/settings/api', 'verb' => 'GET'],
		['name' => 'api_keys#enable', 'url' => '/settings/api', 'verb' => 'PUT'],
		['name' => 'api_keys#create', 'url' => '/settings/api/keys', 'verb' => 'POST'],
		['name' => 'api_keys#update', 'url' => '/settings/api/keys/{id}', 'verb' => 'PUT'],
		['name' => 'api_keys#revoke', 'url' => '/settings/api/keys/{id}', 'verb' => 'DELETE'],
		// A person's own sign-ins to engines, on their personal settings page.
		['name' => 'personal#index', 'url' => '/personal/logins', 'verb' => 'GET'],
		['name' => 'personal#start', 'url' => '/personal/logins/{engine}', 'verb' => 'POST'],
		['name' => 'personal#submit', 'url' => '/personal/logins/{engine}/code', 'verb' => 'PUT'],
		['name' => 'personal#saveKey', 'url' => '/personal/logins/{engine}/key', 'verb' => 'PUT'],
		['name' => 'personal#cancel', 'url' => '/personal/logins/{engine}/cancel', 'verb' => 'POST'],
		['name' => 'personal#signOut', 'url' => '/personal/logins/{engine}', 'verb' => 'DELETE'],
		// The engines' state for Prometheus, with the bearer token of metrics_token.
		['name' => 'metrics#run', 'url' => '/metrics', 'verb' => 'GET'],
		// A question of the OCS API, handed over the same way (Ai\Tickets).
		['name' => 'ticket#run', 'url' => '/api/v1/run', 'verb' => 'POST'],
		// The OpenAI-compatible API for other apps, with a key of `occ talk_ai:api-key` (off by default).
		['name' => 'open_ai#models', 'url' => '/v1/models', 'verb' => 'GET'],
		['name' => 'open_ai#completions', 'url' => '/v1/chat/completions', 'verb' => 'POST'],
	],
	// The AI layer for other clients: /ocs/v2.php/apps/talk_ai/api/v1/… (docs/developer.md).
	'ocs' => [
		['name' => 'api#status', 'url' => '/api/v1/status', 'verb' => 'GET'],
		['name' => 'api#ask', 'url' => '/api/v1/ask', 'verb' => 'POST'],
		['name' => 'api#result', 'url' => '/api/v1/result/{id}', 'verb' => 'GET'],
		['name' => 'api#forget', 'url' => '/api/v1/forget', 'verb' => 'POST'],
	],
];
