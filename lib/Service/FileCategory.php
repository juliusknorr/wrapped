<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Julius Knorr
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Wrapped\Service;

enum FileCategory: string {
	case Documents = 'documents';
	case Spreadsheets = 'spreadsheets';
	case Presentations = 'presentations';
	case Images = 'images';
	case Videos = 'videos';
	case Audio = 'audio';
	case Other = 'other';

	public static function fromMimetype(string $mimetype): self {
		return match (true) {
			str_starts_with($mimetype, 'image/') => self::Images,
			str_starts_with($mimetype, 'video/') => self::Videos,
			str_starts_with($mimetype, 'audio/') => self::Audio,
			str_contains($mimetype, 'spreadsheet') || str_contains($mimetype, 'ms-excel') || $mimetype === 'text/csv' => self::Spreadsheets,
			str_contains($mimetype, 'presentation') || str_contains($mimetype, 'powerpoint') => self::Presentations,
			str_starts_with($mimetype, 'text/')
				|| $mimetype === 'application/pdf'
				|| str_contains($mimetype, 'wordprocessing')
				|| str_contains($mimetype, 'opendocument.text')
				|| $mimetype === 'application/msword' => self::Documents,
			default => self::Other,
		};
	}
}
