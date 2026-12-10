<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use InvalidArgumentException;
use Throwable;

/**
 * A single value (amount, date, mapping setting) is invalid. Like
 * ImportException it carries a translatable message.
 */
final class InvalidValueException extends InvalidArgumentException {
	public readonly ImportMessage $importMessage;

	/** @param list<string|int|ImportMessage> $params */
	public function __construct(string $template, array $params = []) {
		$this->importMessage = new ImportMessage($template, $params);
		parent::__construct($this->importMessage->render());
	}

	/** The translatable message of an exception (raw text for foreign ones). */
	public static function messageOf(Throwable $e): ImportMessage {
		return match (true) {
			$e instanceof self, $e instanceof ImportException => $e->importMessage,
			default => ImportMessage::raw($e->getMessage()),
		};
	}
}
