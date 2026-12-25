<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Settings;

use OCA\TalkAi\Ai\PersonalHomes;
use OCA\TalkAi\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Settings\ISettings;

/**
 * The person's own sign-ins to engines (Personal settings → AI in Talk): only where the
 * administrator offers them (PersonalHomes::offered()); else the section is not shown.
 */
class Personal implements ISettings {
	public function __construct(
		private PersonalHomes $homes,
	) {
	}

	public function getForm(): TemplateResponse {
		\OCP\Util::addScript(Application::APP_ID, 'personal');
		\OCP\Util::addStyle(Application::APP_ID, 'personal');
		return new TemplateResponse(Application::APP_ID, 'personal', []);
	}

	public function getSection(): ?string {
		return $this->homes->offeredEngines() !== [] ? Application::APP_ID : null;
	}

	public function getPriority(): int {
		return 50;
	}
}
