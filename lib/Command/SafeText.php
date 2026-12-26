<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;

/** Text from outside, like that of a backup ZIP, for the terminal of an administrator. */
final class SafeText {
	/** Without control characters (they could rewrite what is shown) and without console tags. */
	public static function of(mixed $text): string {
		$text = is_scalar($text) ? mb_scrub((string)$text, 'UTF-8') : '';
		return OutputFormatter::escape((string)preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text));
	}
}
