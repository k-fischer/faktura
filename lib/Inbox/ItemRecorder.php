<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Db\InboxItem;
use OCA\Faktura\Db\InboxItemMapper;
use OCA\Faktura\Db\InboxSource;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;

/**
 * Books each taken attachment or file in faktura_inbox_items. The item is
 * inserted BEFORE the draft is created: its unique key makes a second run
 * at the same time (cron and "check now") skip it instead of importing it
 * twice.
 */
class ItemRecorder {
	public function __construct(
		private InboxItemMapper $items,
		private ITimeFactory $time,
	) {
	}

	public function seen(InboxSource $source, string $key): bool {
		return $this->items->exists((int)$source->getId(), $key);
	}

	public function isDuplicateContent(InboxSource $source, string $hash): bool {
		return $this->items->hashImported($source->getCompanyId(), $hash);
	}

	/**
	 * @param array{sender?: string, subject?: string} $mail
	 * @return InboxItem|null null when another run has taken the key meanwhile
	 */
	public function claim(InboxSource $source, string $key, ?string $hash, string $fileName, string $status, array $mail = [], ?string $message = null): ?InboxItem {
		$item = new InboxItem();
		$item->setCompanyId($source->getCompanyId());
		$item->setSourceId((int)$source->getId());
		$item->setItemKey($key);
		$item->setFileHash($hash);
		$item->setFileName(mb_substr($fileName, 0, 255));
		$item->setStatus($status);
		$item->setSender(isset($mail['sender']) ? mb_substr($mail['sender'], 0, 255) : null);
		$item->setSubject(isset($mail['subject']) ? mb_substr($mail['subject'], 0, 255) : null);
		$item->setMessage($message !== null ? mb_substr($message, 0, 255) : null);
		$item->setCreatedAt($this->time->getTime());
		try {
			return $this->items->insert($item);
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return null;
			}
			throw $e;
		}
	}

	public function imported(InboxItem $item, ?int $expenseId): void {
		$item->setExpenseId($expenseId);
		$this->items->update($item);
	}

	public function failed(InboxItem $item, string $message): void {
		$item->setStatus(InboxItem::FAILED);
		$item->setMessage(mb_substr($message, 0, 255));
		$this->items->update($item);
	}
}
