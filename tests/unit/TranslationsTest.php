<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The translations are machine-made: a dropped or renamed placeholder would show
 * a raw "{count}" or lose the number, so every string keeps the source's set.
 */
class TranslationsTest extends TestCase {
	public static function languages(): array {
		$files = glob(__DIR__ . '/../../l10n/*.json');
		self::assertNotEmpty($files);
		$languages = [];
		foreach ($files as $file) {
			$languages[basename($file, '.json')] = [$file];
		}
		return $languages;
	}

	#[DataProvider('languages')]
	public function testKeepsPlaceholdersAndPluralForms(string $file): void {
		$l10n = json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
		$this->assertMatchesRegularExpression('/nplurals=(\d+)/', $l10n['pluralForm']);
		preg_match('/nplurals=(\d+)/', $l10n['pluralForm'], $match);
		$plurals = (int)$match[1];

		foreach ($l10n['translations'] as $source => $translation) {
			if (preg_match('/^_(.*)_::_(.*)_$/s', $source, $forms)) {
				$this->assertIsArray($translation, $source);
				$this->assertCount($plurals, $translation, $source);
				$expected = self::placeholders($forms[2]);
			} else {
				$this->assertIsString($translation, $source);
				$translation = [$translation];
				$expected = self::placeholders($source);
			}
			foreach ($translation as $text) {
				$this->assertNotSame('', $text, $source);
				$this->assertSame($expected, self::placeholders($text), "$source => $text");
			}
		}
	}

	private static function placeholders(string $text): array {
		preg_match_all('/\{[a-zA-Z0-9_]+\}|%(?:\d+\$)?[nsd]/', $text, $matches);
		$found = array_unique($matches[0]);
		sort($found);
		return $found;
	}
}
