<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Money;

use InvalidArgumentException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;

/**
 * Computes the VAT breakdown of a document following EN 16931:
 *
 *  1. every line net amount is rounded to cents first (BT-131),
 *  2. line nets are summed per VAT category + rate (BT-116),
 *  3. VAT is calculated once per group on that sum and rounded (BT-117).
 *
 * VAT is never calculated per line and then summed, because that produces
 * cent differences that the KoSIT validator rejects (BR-CO-17).
 */
final class VatBreakdown {
	/** @var array<string, array{category: string, rate: string, base: Money}> */
	private array $groups = [];

	public function __construct(
		private readonly string $currency = 'EUR',
	) {
	}

	/**
	 * @param string $category UNCL 5305 code (S, Z, E, AE, K, G, O)
	 * @param string $rate VAT rate in percent as decimal string, e.g. "20" or "4.9"
	 */
	public function addLine(string $category, string $rate, Money $lineNet): self {
		if ($lineNet->getCurrency() !== $this->currency) {
			throw new InvalidArgumentException('Line currency differs from document currency');
		}
		$rate = (string)BigDecimal::of($rate)->strippedOfTrailingZeros();
		$key = $category . '|' . $rate;
		if (!isset($this->groups[$key])) {
			$this->groups[$key] = ['category' => $category, 'rate' => $rate, 'base' => Money::zero($this->currency)];
		}
		$this->groups[$key]['base'] = $this->groups[$key]['base']->plus($lineNet);
		return $this;
	}

	/**
	 * @return list<array{category: string, rate: string, base: Money, tax: Money}>
	 */
	public function getGroups(): array {
		$result = [];
		foreach ($this->groups as $group) {
			$group['tax'] = $group['base']->percentage($group['rate']);
			$result[] = $group;
		}
		return $result;
	}

	public function getNetTotal(): Money {
		$sum = Money::zero($this->currency);
		foreach ($this->groups as $group) {
			$sum = $sum->plus($group['base']);
		}
		return $sum;
	}

	public function getTaxTotal(): Money {
		$sum = Money::zero($this->currency);
		foreach ($this->getGroups() as $group) {
			$sum = $sum->plus($group['tax']);
		}
		return $sum;
	}

	public function getGrossTotal(): Money {
		return $this->getNetTotal()->plus($this->getTaxTotal());
	}
}
