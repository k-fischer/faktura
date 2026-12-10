<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use RuntimeException;
use Throwable;

/**
 * The import file cannot be read at all. The message is meant for the user:
 * getMessage() is English, $importMessage carries template and parameters
 * for translation.
 */
final class ImportException extends RuntimeException {
	public readonly ImportMessage $importMessage;

	/** @param list<string|int|ImportMessage> $params sprintf parameters for $template */
	public function __construct(string $template, array $params = [], ?Throwable $previous = null) {
		$this->importMessage = new ImportMessage($template, $params);
		parent::__construct($this->importMessage->render(), 0, $previous);
	}
}
