<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mail;

use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\PdfTexts;

/**
 * Suggested subject and body for sending a document, in the document's
 * language. The user can edit both before sending.
 */
final class MailTexts {
	private const TEXTS = [
		'de' => [
			'subject' => '%s von %s',
			'greeting' => 'Sehr geehrte Damen und Herren,',
			'invoice' => 'anbei erhalten Sie unsere Rechnung%s vom %s über %s.',
			'invoice_due' => 'Bitte überweisen Sie den Betrag bis %s.',
			'credit_note' => 'anbei erhalten Sie unsere Rechnungskorrektur%s vom %s über %s.',
			'credit_note_ref' => 'Sie bezieht sich auf die Rechnung %s.',
			'quote' => 'anbei erhalten Sie unser Angebot%s vom %s über %s.',
			'einvoice' => 'Die Rechnung ist eine elektronische Rechnung: Die strukturierten Daten (%s) sind in der PDF-Datei enthalten bzw. beigefügt.',
			'questions' => 'Bei Fragen stehen wir Ihnen gerne zur Verfügung.',
			'closing' => 'Mit freundlichen Grüßen',
		],
		'en' => [
			'subject' => '%s from %s',
			'greeting' => 'Dear Sir or Madam,',
			'invoice' => 'please find attached our invoice%s of %s for %s.',
			'invoice_due' => 'Please transfer the amount by %s.',
			'credit_note' => 'please find attached our credit note%s of %s for %s.',
			'credit_note_ref' => 'It refers to invoice %s.',
			'quote' => 'please find attached our quote%s of %s for %s.',
			'einvoice' => 'This is an electronic invoice: the structured data (%s) is embedded in the PDF file or attached.',
			'questions' => 'Please do not hesitate to contact us if you have any questions.',
			'closing' => 'Kind regards',
		],
	];

	/** @return array{subject: string, body: string} */
	public static function suggest(InvoiceData $d, bool $xrechnung = false): array {
		$language = $d->language === 'en' ? 'en' : 'de';
		$t = self::TEXTS[$language];
		$titles = PdfTexts::texts($language);
		$f = new Formatter($language);
		$seller = (string)($d->seller['name'] ?? '');

		$type = in_array($d->type, ['invoice', 'credit_note', 'quote'], true) ? $d->type : 'invoice';
		// Draft quotes have no number yet; it is assigned when they are sent
		$number = $d->number !== '' ? ' ' . $d->number : '';
		$paragraph = sprintf($t[$type], $number, $f->date($d->issueDate), $f->money($d->grossTotal));
		if ($type === 'invoice' && $d->dueDate !== null) {
			$paragraph .= ' ' . sprintf($t['invoice_due'], $f->date($d->dueDate));
		}
		if ($type === 'credit_note' && $d->referencedNumber !== null) {
			$paragraph .= ' ' . sprintf($t['credit_note_ref'], $d->referencedNumber);
		}

		$body = [$t['greeting'], '', $paragraph];
		if ($type !== 'quote') {
			$body[] = '';
			$body[] = sprintf($t['einvoice'], $xrechnung ? 'XRechnung' : 'ZUGFeRD');
		}
		array_push($body, '', $t['questions'], '', $t['closing'], $seller);

		return [
			'subject' => sprintf($t['subject'], $titles[$type] . $number, $seller),
			'body' => implode("\n", $body),
		];
	}
}
