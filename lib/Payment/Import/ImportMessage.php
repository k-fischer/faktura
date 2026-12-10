<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use JsonSerializable;
use Stringable;

/**
 * A user visible import message (warning or error) as an English sprintf
 * template plus parameters, so that the parsers stay free of Nextcloud
 * dependencies and the app can translate the message later
 * (IL10N::t($template, $params)).
 *
 * Parameters may be messages themselves (e.g. "Line 4 skipped: <reason>");
 * they are rendered with the same translator. Templates use positional
 * placeholders (%1$s) so translations can reorder them, and never "%n",
 * which Nextcloud's l10n reserves for plurals.
 */
final class ImportMessage implements Stringable, JsonSerializable {
	/**
	 * @param list<string|int|ImportMessage> $params
	 */
	public function __construct(
		public readonly string $template,
		public readonly array $params = [],
	) {
	}

	/** A text without template (e.g. a message from a library); shown as is. */
	public static function raw(string $text): self {
		return new self('%s', [$text]);
	}

	/**
	 * @param ?callable(string, list<string>): string $translate (template, rendered params) => text; default: English
	 */
	public function render(?callable $translate = null): string {
		$params = array_map(static fn ($p): string => $p instanceof self ? $p->render($translate) : (string)$p, $this->params);
		if ($translate !== null) {
			return $translate($this->template, $params);
		}
		return vsprintf($this->template, $params);
	}

	public function __toString(): string {
		return $this->render();
	}

	/** @return array{message: string, params: list<mixed>} */
	public function toArray(): array {
		return [
			'message' => $this->template,
			'params' => array_map(static fn ($p) => $p instanceof self ? $p->toArray() : $p, $this->params),
		];
	}

	/** @return array{message: string, params: list<mixed>} */
	public function jsonSerialize(): array {
		return $this->toArray();
	}

	/**
	 * Reverse of toArray(). A plain string (warnings stored before messages
	 * had templates) becomes a raw message.
	 */
	public static function fromArray(mixed $data): self {
		if (!is_array($data) || !isset($data['message'])) {
			return self::raw(is_scalar($data) ? (string)$data : '');
		}
		$params = [];
		foreach ((array)($data['params'] ?? []) as $p) {
			$params[] = is_array($p) ? self::fromArray($p) : (is_int($p) ? $p : (string)$p);
		}
		return new self((string)$data['message'], $params);
	}
}
