<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Payment\Sepa;

use LogicException;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateLifecycle;
use OCA\Faktura\Payment\Sepa\MandateState;
use OCA\Faktura\Payment\Sepa\Scheme;
use OCA\Faktura\Payment\Sepa\SequenceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MandateLifecycleTest extends TestCase {
	public function testExpiryCountsFromSignatureWhenNeverUsed(): void {
		self::assertSame('2029-03-15', MandateLifecycle::expiresOn('2026-03-15', null));
		self::assertFalse(MandateLifecycle::isExpiredOn('2026-03-15', null, '2029-03-14'));
		self::assertTrue(MandateLifecycle::isExpiredOn('2026-03-15', null, '2029-03-15'));
	}

	public function testExpiryCountsFromLastUse(): void {
		self::assertSame('2029-11-01', MandateLifecycle::expiresOn('2020-01-10', '2026-11-01'));
		self::assertFalse(MandateLifecycle::isExpiredOn('2020-01-10', '2026-11-01', '2029-10-31'));
		self::assertTrue(MandateLifecycle::isExpiredOn('2020-01-10', '2026-11-01', '2029-11-01'));
		// Signed long ago but used recently: not expired
		self::assertFalse(MandateLifecycle::isExpiredOn('2020-01-10', '2026-11-01', '2026-12-09'));
	}

	public function testExpiryClampsToEndOfMonth(): void {
		self::assertSame('2027-02-28', MandateLifecycle::expiresOn('2024-02-29', null));
		self::assertSame('2029-11-30', MandateLifecycle::expiresOn('2026-11-30', null));
		self::assertSame('2030-01-31', MandateLifecycle::expiresOn('2027-01-31', null));
	}

	private static function mandate(string $status = MandateState::STATUS_ACTIVE, string $state = MandateState::SEQUENCE_FIRST, ?string $lastUsedOn = null): DirectDebitMandate {
		return new DirectDebitMandate('M-1', '2025-01-15', 'Max Mustermann', 'DE89370400440532013000', null, Scheme::Core, MandateState::TYPE_RECURRING, $state, $lastUsedOn, $status);
	}

	public function testUsability(): void {
		self::assertNull(MandateLifecycle::unusableReason(self::mandate(), '2026-12-15'));
		self::assertStringContainsString('revoked', (string)MandateLifecycle::unusableReason(self::mandate(MandateState::STATUS_REVOKED), '2026-12-15'));
		self::assertStringContainsString('expired', (string)MandateLifecycle::unusableReason(self::mandate(MandateState::STATUS_EXPIRED), '2026-12-15'));
		self::assertStringContainsString('expired', (string)MandateLifecycle::unusableReason(self::mandate(), '2028-01-15'));
		self::assertTrue(MandateLifecycle::isUsableOn(self::mandate(lastUsedOn: '2026-12-01'), '2028-01-15'));
		self::assertStringContainsString('final', (string)MandateLifecycle::unusableReason(self::mandate(state: MandateState::SEQUENCE_FINAL), '2026-12-15'));
		self::assertStringContainsString('signed after', (string)MandateLifecycle::unusableReason(self::mandate(), '2025-01-14'));
	}

	public static function sequenceProvider(): array {
		return [
			'recurring, first' => [MandateState::TYPE_RECURRING, MandateState::SEQUENCE_FIRST, false, SequenceType::First],
			'recurring, first, RCUR allowed since 2016' => [MandateState::TYPE_RECURRING, MandateState::SEQUENCE_FIRST, true, SequenceType::Recurring],
			'recurring, following' => [MandateState::TYPE_RECURRING, MandateState::SEQUENCE_RECURRING, false, SequenceType::Recurring],
			'one-off' => [MandateState::TYPE_ONE_OFF, MandateState::SEQUENCE_FIRST, false, SequenceType::OneOff],
		];
	}

	#[DataProvider('sequenceProvider')]
	public function testNextSequenceType(string $type, string $state, bool $rcurForFirst, SequenceType $expected): void {
		self::assertSame($expected, MandateLifecycle::nextSequenceType($type, $state, $rcurForFirst));
	}

	public function testNoSequenceAfterFinal(): void {
		$this->expectException(LogicException::class);
		MandateLifecycle::nextSequenceType(MandateState::TYPE_ONE_OFF, MandateState::SEQUENCE_FINAL);
	}

	public function testStateAfterCollection(): void {
		self::assertSame(MandateState::SEQUENCE_RECURRING, MandateLifecycle::stateAfterCollection(SequenceType::First));
		self::assertSame(MandateState::SEQUENCE_RECURRING, MandateLifecycle::stateAfterCollection(SequenceType::Recurring));
		self::assertSame(MandateState::SEQUENCE_FINAL, MandateLifecycle::stateAfterCollection(SequenceType::OneOff));
		self::assertSame(MandateState::SEQUENCE_FINAL, MandateLifecycle::stateAfterCollection(SequenceType::Final));
	}

	public function testSequenceTypeMatchesMandateType(): void {
		self::assertTrue(MandateLifecycle::isSequenceTypeAllowed(MandateState::TYPE_ONE_OFF, SequenceType::OneOff));
		self::assertFalse(MandateLifecycle::isSequenceTypeAllowed(MandateState::TYPE_ONE_OFF, SequenceType::Recurring));
		self::assertFalse(MandateLifecycle::isSequenceTypeAllowed(MandateState::TYPE_RECURRING, SequenceType::OneOff));
		self::assertTrue(MandateLifecycle::isSequenceTypeAllowed(MandateState::TYPE_RECURRING, SequenceType::First));
	}
}
