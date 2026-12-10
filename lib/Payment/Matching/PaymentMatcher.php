<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Matching;

use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankTransaction;

/**
 * Suggests which open invoices (or correction documents) a bank transaction
 * pays, with a confidence score from 0 to 100.
 *
 * Signals and weights (sum capped at 100):
 *
 * | Signal                                              | Points |
 * |-----------------------------------------------------|--------|
 * | full document number in remittance / references     | 50     |
 * | only the numeric part of the number (prefix missing) | 35     |
 * | amount equals open amount                           | 35     |
 * | amount lower than open amount (partial payment)     | 10     |
 * | payer IBAN known for this customer                  | 25     |
 * | payer name matches customer (similarity >= 0.9)     | 20     |
 * | payer name similar (similarity >= 0.7)              | 10     |
 *
 * A result is AUTO only if the best proposal reaches the auto threshold, is
 * not a partial payment, and no other proposal comes within AMBIGUITY_GAP
 * points; otherwise the user has to confirm (CONFIRM). Proposals below the
 * suggestion threshold are dropped.
 *
 * The matcher is a pure function of its inputs; booking the payment and
 * changing the document status is up to the caller.
 */
final class PaymentMatcher {
	public const AMBIGUITY_GAP = 10;
	/** Maximum number of invoices considered for one combined payment. */
	public const MAX_COMBINED = 6;

	private const SEP = '[\s\-_\/.:#]*';

	public function __construct(
		private readonly int $autoThreshold = 80,
		private readonly int $suggestThreshold = 30,
	) {
	}

	/**
	 * @param list<OpenItem> $openItems
	 */
	public function match(BankTransaction $tx, array $openItems): MatchResult {
		if ($tx->amount->isZero()) {
			return new MatchResult($tx, MatchResult::NONE, []);
		}
		$incoming = $tx->isIncoming();
		$paid = $incoming ? $tx->amount : $tx->amount->negated();
		$text = implode(' ', array_filter([$tx->remittanceInfo, $tx->creditorReference, $tx->endToEndId]));

		$proposals = [];
		$numberHits = [];
		foreach ($openItems as $item) {
			if ($item->expectsIncoming() !== $incoming || $item->openAmount->getCurrency() !== $paid->getCurrency()) {
				continue;
			}
			$score = 0;
			$reasons = [];

			$number = $this->numberMatch($item->documentNumber, $text);
			if ($number === 'full') {
				$score += 50;
				$reasons[] = 'number';
				$numberHits[] = $item;
			} elseif ($number === 'digits') {
				$score += 35;
				$reasons[] = 'number_digits';
				$numberHits[] = $item;
			}

			$cmp = $paid->compareTo($item->openAmount);
			if ($cmp === 0) {
				$score += 35;
				$reasons[] = 'amount_exact';
			} elseif ($cmp < 0) {
				$score += 10;
				$reasons[] = 'amount_partial';
			} else {
				$reasons[] = 'amount_over';
			}

			[$partyScore, $partyReasons] = $this->partyScore($tx, $item);
			$score += $partyScore;
			$reasons = array_merge($reasons, $partyReasons);

			// Amount alone (e.g. two customers with a 100 EUR invoice) is no evidence.
			if ($reasons === ['amount_exact'] || $reasons === ['amount_partial'] || $reasons === ['amount_over']) {
				$score = min($score, $this->suggestThreshold);
			}

			$allocated = $cmp <= 0 ? $paid : $item->openAmount;
			$proposals[] = new MatchProposal([new Allocation($item, $allocated)], min(100, $score), $reasons);
		}

		$combined = $this->combinedProposal($tx, $paid, $numberHits);
		if ($combined !== null) {
			$proposals[] = $combined;
		}

		$proposals = array_values(array_filter($proposals, fn (MatchProposal $p) => $p->score >= $this->suggestThreshold));
		usort($proposals, static fn (MatchProposal $a, MatchProposal $b) => $b->score <=> $a->score);

		if ($proposals === []) {
			return new MatchResult($tx, MatchResult::NONE, []);
		}
		return new MatchResult($tx, $this->status($proposals), $proposals);
	}

	/** @param non-empty-list<MatchProposal> $proposals */
	private function status(array $proposals): string {
		$best = $proposals[0];
		if ($best->score < $this->autoThreshold) {
			return MatchResult::CONFIRM;
		}
		if (in_array('amount_partial', $best->reasons, true) || in_array('amount_over', $best->reasons, true)) {
			return MatchResult::CONFIRM;
		}
		$second = $proposals[1] ?? null;
		if ($second !== null && $best->score - $second->score < self::AMBIGUITY_GAP) {
			return MatchResult::CONFIRM;
		}
		return MatchResult::AUTO;
	}

	/**
	 * One transfer paying several invoices whose numbers all appear in the
	 * remittance text and whose open amounts add up exactly.
	 *
	 * @param list<OpenItem> $hits
	 */
	private function combinedProposal(BankTransaction $tx, Money $paid, array $hits): ?MatchProposal {
		if (count($hits) < 2 || count($hits) > self::MAX_COMBINED) {
			return null;
		}
		$sum = Money::zero($paid->getCurrency());
		foreach ($hits as $item) {
			$sum = $sum->plus($item->openAmount);
		}
		if (!$sum->equals($paid)) {
			return null;
		}
		$score = 50 + 35;
		$reasons = ['number', 'amount_exact', 'combined'];
		[$partyScore, $partyReasons] = $this->partyScore($tx, $hits[0]);
		$score += $partyScore;
		$reasons = array_merge($reasons, $partyReasons);
		return new MatchProposal(
			array_map(static fn (OpenItem $i) => new Allocation($i, $i->openAmount), $hits),
			min(100, $score),
			$reasons,
		);
	}

	/** @return array{0: int, 1: list<string>} */
	private function partyScore(BankTransaction $tx, OpenItem $item): array {
		$score = 0;
		$reasons = [];
		if ($tx->counterpartyIban !== null) {
			$iban = self::normalizeIban($tx->counterpartyIban);
			foreach ($item->customerIbans as $known) {
				if (self::normalizeIban($known) === $iban) {
					$score += 25;
					$reasons[] = 'iban';
					break;
				}
			}
		}
		if ($tx->counterpartyName !== null) {
			$best = 0.0;
			foreach ($item->customerNames as $name) {
				$best = max($best, self::nameSimilarity($tx->counterpartyName, $name));
			}
			if ($best >= 0.9) {
				$score += 20;
				$reasons[] = 'name';
			} elseif ($best >= 0.7) {
				$score += 10;
				$reasons[] = 'name_similar';
			}
		}
		return [$score, $reasons];
	}

	/**
	 * Finds a document number in free text, tolerating the separators people
	 * and banks add or drop ("RE-2026-0012", "RE 2026 0012", "re20260012").
	 * A longer number containing it ("RE-2026-00123") does not count.
	 *
	 * @return 'full'|'digits'|null
	 */
	private function numberMatch(string $number, string $text): ?string {
		if ($text === '') {
			return null;
		}
		preg_match_all('/[A-Za-z]+|\d+/', $number, $m);
		$chunks = $m[0];
		if ($chunks === []) {
			return null;
		}
		$full = '/(?<![A-Za-z0-9])' . implode(self::SEP, array_map(static fn ($c) => preg_quote($c, '/'), $chunks)) . '(?![0-9])/i';
		if (preg_match($full, $text)) {
			return 'full';
		}
		$digits = array_values(array_filter($chunks, static fn ($c) => ctype_digit($c)));
		// Only meaningful if the prefix was letters and enough digits remain.
		if ($digits !== $chunks && strlen(implode('', $digits)) >= 6) {
			$pattern = '/(?<![A-Za-z0-9])' . implode(self::SEP, $digits) . '(?![0-9])/';
			if (preg_match($pattern, $text)) {
				return 'digits';
			}
		}
		return null;
	}

	private static function normalizeIban(string $iban): string {
		return strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
	}

	/** Similarity 0..1 of two party names, ignoring case, umlaut spelling and legal forms. */
	public static function nameSimilarity(string $a, string $b): float {
		$a = self::normalizeName($a);
		$b = self::normalizeName($b);
		if ($a === '' || $b === '') {
			return 0.0;
		}
		if ($a === $b) {
			return 1.0;
		}
		$ta = explode(' ', $a);
		$tb = explode(' ', $b);
		// "Max Mustermann" vs "Mustermann Max" or "Mustermann, Max e.U."
		sort($ta);
		sort($tb);
		if ($ta === $tb) {
			return 1.0;
		}
		// All words of the shorter name are contained in the longer one.
		[$short, $long] = count($ta) <= count($tb) ? [$ta, $tb] : [$tb, $ta];
		if (array_diff($short, $long) === [] && strlen(implode('', $short)) >= 4) {
			return 0.9;
		}
		similar_text($a, $b, $percent);
		return $percent / 100;
	}

	private static function normalizeName(string $name): string {
		$name = mb_strtolower($name);
		$name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '&' => ' und ', '+' => ' und ']);
		$name = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
		// Legal forms (AT/DE) and filler words carry no identity.
		$noise = ['gmbh', 'co', 'kg', 'og', 'ag', 'eu', 'e', 'u', 'ug', 'haftungsbeschraenkt', 'gbr', 'ohg', 'kgaa', 'se', 'ev', 'v', 'mbh', 'und', 'firma', 'fa', 'herr', 'frau', 'dr', 'mag', 'ing', 'dipl'];
		$words = array_filter(explode(' ', $name), static fn ($w) => $w !== '' && !in_array($w, $noise, true));
		return implode(' ', $words);
	}
}
