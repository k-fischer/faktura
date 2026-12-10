<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Matching;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Payment\Matching\MatchResult;
use OCA\Faktura\Payment\Matching\OpenItem;
use OCA\Faktura\Payment\Matching\PaymentMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentMatcherTest extends TestCase {
	private static function tx(string $amount, string $text = '', ?string $name = null, ?string $iban = null): BankTransaction {
		return new BankTransaction('2026-12-09', Money::of($amount), counterpartyName: $name, counterpartyIban: $iban, remittanceInfo: $text);
	}

	private static function invoice(int $id, string $number, string $open, string $name = 'Müller & Söhne GmbH', array $ibans = []): OpenItem {
		return new OpenItem($id, $number, Money::of($open), customerNames: [$name], customerIbans: $ibans);
	}

	public function testNumberAndAmountMatchAutomatically(): void {
		$result = (new PaymentMatcher())->match(
			self::tx('1200.00', 'Rechnung RE-2026-0012 Danke'),
			[self::invoice(1, 'RE-2026-0011', '1200.00'), self::invoice(2, 'RE-2026-0012', '1200.00')],
		);
		self::assertSame(MatchResult::AUTO, $result->status);
		self::assertSame([2], $result->best()?->documentIds());
		self::assertSame(85, $result->best()?->score);
		self::assertTrue($result->best()?->allocations[0]->settlesItem());
	}

	public static function numberSpellingProvider(): array {
		return [
			'spaces' => ['RE 2026 0012', 'number'],
			'no separators lower case' => ['re20260012', 'number'],
			'slashes' => ['RE/2026/0012', 'number'],
			'longer number' => ['RE-2026-00123', null],
			'other prefix counts only as digits' => ['XRE-2026-0012', 'number_digits'],
			'digits only' => ['Zahlung 2026-0012', 'number_digits'],
			'other number' => ['RE-2026-0013', null],
		];
	}

	#[DataProvider('numberSpellingProvider')]
	public function testRecognisesNumberSpellings(string $text, ?string $expected): void {
		$result = (new PaymentMatcher())->match(self::tx('5.00', $text), [self::invoice(1, 'RE-2026-0012', '1200.00', 'Niemand')]);
		$reasons = $result->best()?->reasons ?? [];
		$found = array_values(array_intersect($reasons, ['number', 'number_digits']));
		self::assertSame($expected === null ? [] : [$expected], $found);
	}

	public function testPartialPaymentNeedsConfirmation(): void {
		$result = (new PaymentMatcher())->match(
			self::tx('500.00', 'RE-2026-0012', 'Mueller und Soehne', 'AT02 2050 3021 0102 3600'),
			[self::invoice(1, 'RE-2026-0012', '1200.00', ibans: ['AT022050302101023600'])],
		);
		self::assertSame(MatchResult::CONFIRM, $result->status);
		self::assertContains('amount_partial', $result->best()?->reasons ?? []);
		self::assertContains('iban', $result->best()?->reasons ?? []);
		self::assertContains('name', $result->best()?->reasons ?? []);
		self::assertSame(50000, $result->best()?->allocations[0]->amount->getMinor());
	}

	public function testAmountAndPartyWithoutNumber(): void {
		$result = (new PaymentMatcher())->match(
			self::tx('1200.00', 'Danke', 'MUELLER UND SOEHNE GMBH', 'AT022050302101023600'),
			[self::invoice(1, 'RE-2026-0012', '1200.00', ibans: ['AT022050302101023600'])],
		);
		self::assertSame(80, $result->best()?->score);
		self::assertSame(MatchResult::AUTO, $result->status);
	}

	public function testSameCustomerTwoEqualInvoicesIsAmbiguous(): void {
		$result = (new PaymentMatcher())->match(
			self::tx('1200.00', 'Danke', 'Müller & Söhne GmbH', 'AT022050302101023600'),
			[
				self::invoice(1, 'RE-2026-0012', '1200.00', ibans: ['AT022050302101023600']),
				self::invoice(2, 'RE-2026-0015', '1200.00', ibans: ['AT022050302101023600']),
			],
		);
		self::assertSame(MatchResult::CONFIRM, $result->status);
		self::assertCount(2, $result->proposals);
	}

	public function testAmountAloneIsOnlyAWeakSuggestion(): void {
		$result = (new PaymentMatcher())->match(self::tx('99.00', 'Danke', 'Unbekannt'), [self::invoice(1, 'RE-2026-0012', '99.00')]);
		self::assertSame(MatchResult::CONFIRM, $result->status);
		self::assertSame(30, $result->best()?->score);
	}

	public function testNothingMatches(): void {
		$result = (new PaymentMatcher())->match(self::tx('12.34', 'Miete', 'Vermieter'), [self::invoice(1, 'RE-2026-0012', '99.00')]);
		self::assertSame(MatchResult::NONE, $result->status);
		self::assertNull($result->best());
	}

	public function testOneTransferForTwoInvoices(): void {
		$result = (new PaymentMatcher())->match(
			self::tx('350.50', 'RE-2026-0003 und RE-2026-0004'),
			[self::invoice(3, 'RE-2026-0003', '300.00'), self::invoice(4, 'RE-2026-0004', '50.50'), self::invoice(5, 'RE-2026-0005', '350.50')],
		);
		self::assertSame(MatchResult::AUTO, $result->status);
		self::assertSame([3, 4], $result->best()?->documentIds());
		self::assertContains('combined', $result->best()?->reasons ?? []);
	}

	public function testOutgoingTransactionMatchesCreditNoteOnly(): void {
		$creditNote = new OpenItem(7, 'RK-2026-0001', Money::of('100.00'), OpenItem::TYPE_CREDIT_NOTE, ['Müller']);
		$invoice = self::invoice(8, 'RE-2026-0001', '100.00');
		$result = (new PaymentMatcher())->match(self::tx('-100.00', 'Gutschrift RK-2026-0001'), [$invoice, $creditNote]);
		self::assertSame(MatchResult::AUTO, $result->status);
		self::assertSame([7], $result->best()?->documentIds());
		self::assertSame(10000, $result->best()?->allocations[0]->amount->getMinor());

		$incoming = (new PaymentMatcher())->match(self::tx('100.00', 'RK-2026-0001'), [$creditNote]);
		self::assertSame(MatchResult::NONE, $incoming->status);
	}

	public function testIgnoresOtherCurrencies(): void {
		$result = (new PaymentMatcher())->match(
			new BankTransaction('2026-12-09', Money::of('10.00', 'CHF'), remittanceInfo: 'RE-2026-0012'),
			[self::invoice(1, 'RE-2026-0012', '10.00')],
		);
		self::assertSame(MatchResult::NONE, $result->status);
	}

	public function testOverpaymentNeedsConfirmationAndAllocatesOpenAmount(): void {
		$result = (new PaymentMatcher())->match(self::tx('130.00', 'RE-2026-0012', 'Müller GmbH'), [self::invoice(1, 'RE-2026-0012', '120.00', 'Müller')]);
		self::assertSame(MatchResult::CONFIRM, $result->status);
		self::assertSame(12000, $result->best()?->allocations[0]->amount->getMinor());
	}

	public static function nameProvider(): array {
		return [
			['Müller & Söhne GmbH', 'MUELLER UND SOEHNE', 1.0],
			['Max Mustermann', 'Mustermann, Max', 1.0],
			['Mag. Eva Huber e.U.', 'Eva Huber', 1.0],
			['Huber', 'Eva Huber', 0.9],
			['Alpha OG', 'Beta KG', 0.0],
		];
	}

	#[DataProvider('nameProvider')]
	public function testNameSimilarity(string $a, string $b, float $min): void {
		$sim = PaymentMatcher::nameSimilarity($a, $b);
		if ($min === 0.0) {
			self::assertLessThan(0.7, $sim);
		} else {
			self::assertGreaterThanOrEqual($min, $sim);
		}
	}
}
