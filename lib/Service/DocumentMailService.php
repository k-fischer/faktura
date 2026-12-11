<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Mail\MailServerStatus;
use OCA\Faktura\Mail\MailTexts;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Sends finalized invoices, credit notes and quotes by e-mail.
 *
 * Nextcloud concept: IMailer sends through the mail server the admin set up
 * under Administration settings > Basic settings (SMTP or sendmail). The
 * sender address is the instance's; the company's address is set as
 * Reply-To so answers reach the company.
 *
 * Invoices are sent with exactly the archived files (same bytes, same hash
 * as recorded at export). Every sending is written to the audit log.
 */
class DocumentMailService {
	use TTransactional;

	private const MAX_RECIPIENTS = 10;

	public function __construct(
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private DocumentService $documentService,
		private DocumentExportService $export,
		private DocumentPreviewService $preview,
		private InvoiceDataFactory $dataFactory,
		private IMailer $mailer,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ?MailServerStatus $mailServer = null,
	) {
	}

	/**
	 * Suggested recipient, subject and text.
	 *
	 * @return array{to: string, cc: string, subject: string, body: string, attachments: list<string>, replyTo: ?string, mailServer: ?array{state: string, canConfigure: bool, settingsUrl: ?string}}
	 */
	public function suggestion(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$document = $this->sendable($companyId, $id);
		$company = $this->companies->find($companyId);
		$data = $this->invoiceData($document, $company);
		$texts = MailTexts::suggest($data, $this->isXrechnung($document, $data));
		return [
			'to' => (string)($data->buyer['email'] ?? ''),
			'cc' => '',
			'subject' => $texts['subject'],
			'body' => $texts['body'],
			'attachments' => $this->attachmentNames($document, $data),
			'replyTo' => $company->getEmail(),
			'mailServer' => $this->mailServerStatus($userId),
		];
	}

	/**
	 * Whether e-mail can be sent, for the hint in the send dialogs.
	 *
	 * @return ?array{state: string, canConfigure: bool, settingsUrl: ?string}
	 */
	public function mailServerStatus(string $userId): ?array {
		return $this->mailServer?->forUser($userId);
	}

	/**
	 * @param array<string, mixed> $input to, cc (comma separated), subject, body, copyToCompany
	 */
	public function send(string $userId, int $companyId, int $id, array $input): Document {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$to = $this->addresses($v, 'to', $input['to'] ?? null, true);
		$cc = $this->addresses($v, 'cc', $input['cc'] ?? null, false);
		$subject = $v->string('subject', true, 255);
		$body = $v->string('body', true, 20000);
		$copy = $v->bool('copyToCompany', false);
		$v->throwIfInvalid();

		$document = $this->sendable($companyId, $id);
		if ($document->getType() === 'quote' && $document->getStatus() === 'draft') {
			// A quote gets its number when it is sent
			$document = $this->documentService->setQuoteStatus($userId, $companyId, $id, 'sent');
		}
		$company = $this->companies->find($companyId);
		$attachments = $this->attachments($userId, $companyId, $document);

		$this->deliver($company, $to, $cc, (string)$subject, (string)$body, $copy, $attachments, $id);

		return $this->atomic(function () use ($userId, $companyId, $id, $to, $cc, $subject, $attachments, $copy): Document {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $id);
			$document->setSentAt($this->time->getTime());
			$document->setSentTo(mb_substr(implode(', ', $to), 0, 255));
			$this->documents->update($document);
			$this->audit->record($companyId, $userId, 'document', $id, 'send', [
				'to' => $to,
				'cc' => $cc,
				'bcc_company' => $copy,
				'subject' => $subject,
				'attachments' => array_map(static fn (array $a): array => [
					'name' => $a['name'], 'sha256' => hash('sha256', $a['content']),
				], $attachments),
			]);
			return $document;
		}, $this->db);
	}

	/**
	 * Sends one e-mail in the name of the company (also used for reminders).
	 *
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 * @throws FinalizationException reason "mail"
	 */
	public function deliver(Company $company, array $to, array $cc, string $subject, string $body, bool $copyToCompany, array $attachments, int $documentId): void {
		$message = $this->mailer->createMessage();
		$message->setFrom([Util::getDefaultEmailAddress('noreply') => $company->getName()]);
		if ($company->getEmail() !== null && $company->getEmail() !== '') {
			$message->setReplyTo([$company->getEmail() => $company->getName()]);
			if ($copyToCompany) {
				$message->setBcc([$company->getEmail()]);
			}
		}
		$message->setTo($to);
		if ($cc !== []) {
			$message->setCc($cc);
		}
		$message->setSubject($subject);
		$message->setPlainBody($body);
		foreach ($attachments as $a) {
			$message->attach($this->mailer->createAttachment($a['content'], $a['name'], $a['mime']));
		}

		try {
			$failed = $this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->error('Sending document by e-mail failed', ['exception' => $e, 'documentId' => $documentId]);
			$state = $this->mailServer?->state() ?? MailServerStatus::OK;
			if (MailServerStatus::blocks($state)) {
				throw new FinalizationException('mail_not_configured', 'The e-mail could not be sent: no mail server is set up in Nextcloud yet. An administrator can set it up under Administration settings > Basic settings > Email server.');
			}
			throw new FinalizationException('mail', 'The e-mail could not be sent. Please check the mail server settings of Nextcloud (Administration settings > Basic settings > Email server).');
		}
		if ($failed !== []) {
			throw new FinalizationException('mail', 'The e-mail could not be delivered to: ' . implode(', ', $failed));
		}
	}

	/**
	 * Parses and validates recipient lists (comma or semicolon separated).
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 * @throws \OCA\Faktura\Exception\ValidationException
	 */
	public function recipients(mixed $to, mixed $cc): array {
		$v = new Validator(['to' => $to, 'cc' => $cc]);
		$result = [$this->addresses($v, 'to', $to, true), $this->addresses($v, 'cc', $cc, false)];
		$v->throwIfInvalid();
		return $result;
	}

	private function sendable(int $companyId, int $id): Document {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $id);
		if ($document->getType() !== 'quote' && $document->getStatus() !== 'final') {
			throw new FinalizationException('not_final', 'Only finalized invoices and credit notes can be sent.');
		}
		return $document;
	}

	private function invoiceData(Document $document, Company $company): InvoiceData {
		if ($document->getStatus() === 'final') {
			return $this->dataFactory->fromDocument($document);
		}
		$customer = null;
		if ($document->getCustomerId() !== null) {
			try {
				$customer = $this->customers->findInCompany($company->getId(), $document->getCustomerId());
			} catch (DoesNotExistException) {
			}
		}
		// A draft quote gets its number only when it is sent
		return $this->dataFactory->fromDraft($document, $company, $customer, '');
	}

	private function isXrechnung(Document $document, InvoiceData $data): bool {
		return $document->getStatus() === 'final' && ($data->buyer['kind'] ?? null) === 'public';
	}

	/** @return list<string> */
	private function attachmentNames(Document $document, InvoiceData $data): array {
		$base = DocumentExportService::fileBase($data->number !== '' ? $data->number : PdfTexts::texts($data->language)[$data->type] ?? 'document');
		$names = [$base . '.pdf'];
		if ($this->isXrechnung($document, $data)) {
			$names[] = $base . '-xrechnung.xml';
		}
		return $names;
	}

	/**
	 * Finalized documents: the archived PDF (with embedded ZUGFeRD XML) and,
	 * for public sector buyers, the separate XRechnung file. Quotes: a PDF
	 * rendered from current data.
	 *
	 * @return list<array{name: string, content: string, mime: string}>
	 */
	private function attachments(string $userId, int $companyId, Document $document): array {
		if ($document->getStatus() !== 'final') {
			$rendered = $this->preview->pdf($userId, $companyId, (int)$document->getId());
			return [['name' => $rendered['filename'], 'content' => $rendered['pdf'], 'mime' => 'application/pdf']];
		}
		$files = $this->export->export($companyId, (int)$document->getId(), $userId);
		$list = [['name' => $files['pdf']->getName(), 'content' => $files['pdf']->getContent(), 'mime' => 'application/pdf']];
		if (str_ends_with($files['xml']->getName(), '-xrechnung.xml')) {
			$list[] = ['name' => $files['xml']->getName(), 'content' => $files['xml']->getContent(), 'mime' => 'application/xml'];
		}
		return $list;
	}

	/** @return list<string> */
	private function addresses(Validator $v, string $field, mixed $value, bool $required): array {
		if (is_array($value)) {
			$value = implode(',', array_filter($value, 'is_string'));
		}
		$list = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string)$value) ?: [])));
		if ($list === []) {
			if ($required) {
				$v->addError($field, 'Required');
			}
			return [];
		}
		if (count($list) > self::MAX_RECIPIENTS) {
			$v->addError($field, sprintf('At most %d recipients', self::MAX_RECIPIENTS));
			return [];
		}
		foreach ($list as $address) {
			if (!$this->mailer->validateMailAddress($address)) {
				$v->addError($field, 'Invalid e-mail address');
				return [];
			}
		}
		return array_values(array_unique($list));
	}
}
