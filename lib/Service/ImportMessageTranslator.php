<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Payment\Import\ImportMessage;
use OCA\Faktura\Payment\Import\InvalidValueException;
use OCP\IL10N;
use Throwable;

/**
 * Translates the parsers' import messages into the user's language.
 *
 * The English templates live in lib/Payment/Import; their translations are
 * in build-tools/l10n-de.py ("bank import messages"). An unknown template is
 * shown in English.
 */
class ImportMessageTranslator {
	public function __construct(
		private IL10N $l,
	) {
	}

	public function translate(ImportMessage $message): string {
		return $message->render(fn (string $template, array $params): string => $this->l->t($template, $params));
	}

	/**
	 * @param iterable<ImportMessage> $messages
	 * @return list<string>
	 */
	public function translateAll(iterable $messages): array {
		$result = [];
		foreach ($messages as $message) {
			$result[] = $this->translate($message);
		}
		return $result;
	}

	/** For exceptions that carry an ImportMessage (ImportException, InvalidValueException). */
	public function exception(Throwable $e): string {
		return $this->translate(InvalidValueException::messageOf($e));
	}
}
