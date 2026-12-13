<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Notification;

use OCA\Faktura\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Nextcloud concept: apps store notifications with a subject key and
 * parameters; a notifier turns them into text in the recipient's language
 * when the notification is displayed.
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urls,
		private IUserManager $users,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Faktura');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();
		$page = $this->urls->linkToRouteAbsolute('faktura.page.index');
		switch ($notification->getSubject()) {
			case 'member_added':
				$by = (string)($params['by'] ?? '');
				$notification->setParsedSubject($l->t('%1$s added you to the company "%2$s" in Faktura', [
					$this->users->getDisplayName($by) ?? $by,
					(string)($params['company'] ?? ''),
				]));
				$notification->setLink($page);
				break;
			case 'inbox_imported':
				$count = (int)($params['count'] ?? 0);
				$notification->setParsedSubject($l->n('%n new receipt from "%s" is waiting as a draft', '%n new receipts from "%s" are waiting as drafts', $count, [(string)($params['source'] ?? '')]));
				$notification->setLink($page . '#/expenses');
				break;
			case 'inbox_failed':
				$notification->setParsedSubject($l->t('The receipt inbox "%s" cannot be checked', [(string)($params['source'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Receipt inbox for details.'));
				$notification->setLink($page . '#/settings/inbox');
				break;
			case 'backup_failed':
				$notification->setParsedSubject($l->t('The backup of "%s" failed', [(string)($params['company'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Backup for details.'));
				$notification->setLink($page . '#/settings/backup');
				break;
			case 'bank_sync_summary':
				$booked = (int)($params['booked'] ?? 0);
				$review = (int)($params['review'] ?? 0);
				$notification->setParsedSubject($l->n('%n payment assigned automatically', '%n payments assigned automatically', $booked)
					. ', ' . $l->n('%n to review', '%n to review', $review));
				$notification->setParsedMessage($l->t('Bank sync of "%s". Automatic bookings can be undone in the bank view.', [(string)($params['company'] ?? '')]));
				$notification->setLink($page . '#/bank');
				break;
			case 'bank_sync_expiring':
				$notification->setParsedSubject($l->n('The bank access to "%s" expires in %n day', 'The bank access to "%s" expires in %n days', (int)($params['days'] ?? 0), [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('Connect the bank again under Company settings > Bank sync, so that payments keep arriving.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			case 'bank_sync_expired':
				$notification->setParsedSubject($l->t('The bank access to "%s" has expired', [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('Connect the bank again under Company settings > Bank sync, so that payments keep arriving.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			case 'bank_sync_failed':
				$notification->setParsedSubject($l->t('The bank sync of "%s" failed', [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Bank sync for details.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			default:
				throw new UnknownNotificationException();
		}
		$notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app.svg')));
		return $notification;
	}
}
