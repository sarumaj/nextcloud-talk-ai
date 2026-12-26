<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\TalkAi\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The app's own config keys never take Nextcloud's: "enabled" (and "installed_version", "types",
 * "levels") of the app id are the app manager's, so writing "enabled" = no disables the whole app,
 * its routes and occ commands too, as the emergency stop did before 1.7.1.
 */
class AppConfigKeysTest extends TestCase {
	private const NEXTCLOUDS = ['enabled', 'installed_version', 'types', 'levels'];

	public function testNoCodeUsesAKeyOfTheAppManager(): void {
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../app/talk_ai/lib', \FilesystemIterator::SKIP_DOTS));
		$keys = implode('|', self::NEXTCLOUDS);
		$found = [];
		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}
			$source = (string)file_get_contents($file->getPathname());
			if (preg_match_all("/(?:APP_ID|Engines::APP|self::APP)\\s*,\\s*'($keys)'/", $source, $m) > 0) {
				$found[] = basename($file->getPathname()) . ': ' . implode(', ', $m[1]);
			}
		}
		$this->assertSame([], $found);
	}

	public function testNoSettingIsNamedLikeOne(): void {
		$this->assertSame([], array_values(array_intersect(array_keys(\OCA\TalkAi\Service\Settings::FIELDS), self::NEXTCLOUDS)));
	}
}
