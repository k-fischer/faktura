<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\BankSync;

use OCA\Faktura\BankSync\EnableBanking\TransactionMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TransactionMapperTest extends TestCase {
	/** @return array<string, mixed> */
	public static function incoming(): array {
		return [
			'entry_reference' => '2026121312345',
			'transaction_id' => 'tx-session-1',
			'transaction_amount' => ['currency' => 'EUR', 'amount' => '1190.00'],
			'credit_debit_indicator' => 'CRDT',
			'status' => 'BOOK',
			'booking_date' => '2026-12-12',
			'value_date' => '2026-12-12',
			'debtor' => ['name' => 'Muster GmbH'],
			'debtor_account' => ['iban' => 'DE89 3704 0044 0532 0130 00'],
			'debtor_agent' => ['bic_fi' => 'cobadeffxxx'],
			'creditor' => ['name' => 'Studio Lindner'],
			'creditor_account' => ['iban' => 'AT611904300234573201'],
			'remittance_information' => ['RE-2026-0012', '  Danke  '],
		];
	}

	public function testIncomingPayment(): void {
		$tx = TransactionMapper::map(self::incoming(), 'AT611904300234573201');
		self::assertNotNull($tx);
		self::assertSame(119000, $tx->amount->getMinor());
		self::assertSame('EUR', $tx->amount->getCurrency());
		self::assertSame('2026-12-12', $tx->bookingDate);
		self::assertSame('Muster GmbH', $tx->counterpartyName);
		self::assertSame('DE89370400440532013000', $tx->counterpartyIban);
		self::assertSame('COBADEFFXXX', $tx->counterpartyBic);
		self::assertSame('RE-2026-0012 Danke', $tx->remittanceInfo);
		self::assertSame('2026121312345', $tx->bankReference);
		self::assertSame('enablebanking', $tx->source);
		self::assertSame('AT611904300234573201', $tx->accountIban);
	}

	public function testOutgoingPaymentIsNegativeAndNamesTheCreditor(): void {
		$data = self::incoming();
		$data['credit_debit_indicator'] = 'DBIT';
		$data['transaction_amount']['amount'] = '49.9';
		$tx = TransactionMapper::map($data, null);
		self::assertSame(-4990, $tx?->amount->getMinor());
		self::assertSame('Studio Lindner', $tx->counterpartyName);
		self::assertSame('AT611904300234573201', $tx->counterpartyIban);
	}

	public function testPendingAndCancelledAreLeftOut(): void {
		foreach (['PDNG', 'CNCL', 'RJCT', 'HOLD'] as $status) {
			self::assertNull(TransactionMapper::map(['status' => $status] + self::incoming(), null), $status);
		}
	}

	public function testFingerprintIsStableAcrossSessionsAndFallsBackToContent(): void {
		$a = self::incoming();
		$b = self::incoming();
		$b['transaction_id'] = 'tx-session-2'; // transaction_id changes with every session
		self::assertSame(TransactionMapper::map($a, null)?->fingerprint(), TransactionMapper::map($b, null)?->fingerprint());

		unset($a['entry_reference'], $b['entry_reference']);
		$fa = TransactionMapper::map($a, null)?->fingerprint();
		self::assertSame($fa, TransactionMapper::map($b, null)?->fingerprint());
		$b['transaction_amount']['amount'] = '1190.01';
		self::assertNotSame($fa, TransactionMapper::map($b, null)?->fingerprint());
	}

	public function testMissingDateIsAnError(): void {
		$data = self::incoming();
		unset($data['booking_date'], $data['value_date']);
		$this->expectException(\InvalidArgumentException::class);
		TransactionMapper::map($data, null);
	}

	/** @return list<array{string, int}> */
	public static function amounts(): array {
		return [['12.30', 1230], ['12.3', 1230], ['12', 1200], ['0.01', 1], ['-5.50', -550], ['+7.05', 705], ['1234567.89', 123456789], ['12.345', 1235], ['12.300', 1230], ['0.004', 0]];
	}

	#[DataProvider('amounts')]
	public function testAmountToCents(string $amount, int $cents): void {
		self::assertSame($cents, TransactionMapper::cents($amount));
	}

	public function testInvalidAmount(): void {
		foreach (['', '12,30', '1.234,56', 'abc', '1e5'] as $amount) {
			try {
				TransactionMapper::cents($amount);
				self::fail('no error for ' . $amount);
			} catch (\InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}
}
