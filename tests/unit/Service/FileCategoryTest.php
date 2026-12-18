<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Tests\Unit\Service;

use OCA\Wrapped\Service\FileCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileCategoryTest extends TestCase {
	public static function mimetypes(): array {
		return [
			['image/jpeg', FileCategory::Images],
			['video/mp4', FileCategory::Videos],
			['audio/mpeg', FileCategory::Audio],
			['application/vnd.openxmlformats-officedocument.wordprocessingml.document', FileCategory::Documents],
			['application/vnd.oasis.opendocument.text', FileCategory::Documents],
			['application/pdf', FileCategory::Documents],
			['text/markdown', FileCategory::Documents],
			['text/csv', FileCategory::Spreadsheets],
			['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', FileCategory::Spreadsheets],
			['application/vnd.oasis.opendocument.spreadsheet', FileCategory::Spreadsheets],
			['application/vnd.ms-excel', FileCategory::Spreadsheets],
			['application/vnd.openxmlformats-officedocument.presentationml.presentation', FileCategory::Presentations],
			['application/vnd.oasis.opendocument.presentation', FileCategory::Presentations],
			['application/zip', FileCategory::Other],
		];
	}

	#[DataProvider('mimetypes')]
	public function testCategorizesMimetypes(string $mimetype, FileCategory $expected): void {
		$this->assertSame($expected, FileCategory::fromMimetype($mimetype));
	}
}
