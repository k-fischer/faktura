<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Listener;

use OCA\Faktura\Service\BankSyncService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\MemberService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/** @template-implements IEventListener<UserDeletedEvent> */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private MemberService $members,
		private InboxService $inbox,
		private BankSyncService $bankSync,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$this->members->removeDeletedUser($event->getUser()->getUID());
			$this->inbox->removeUser($event->getUser()->getUID());
			$this->bankSync->removeUser($event->getUser()->getUID());
		}
	}
}
