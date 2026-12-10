<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Vies\EvatrClient;
use OCA\Faktura\Vies\ViesClient;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Checks a customer's VAT ID on request (never automatically: the check
 * sends both VAT IDs, and for eVatR the customer's name and address, to the
 * authority). German companies checking a foreign EU VAT ID use the BZSt's
 * qualified confirmation (eVatR, § 18e UStG); everyone else uses VIES.
 * The result is stored on the customer and, as evidence, in the audit log.
 */
class VatIdCheckService {
	use TTransactional;

	public function __construct(
		private ViesClient $vies,
		private EvatrClient $evatr,
		private CustomerMapper $customers,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	public function check(string $userId, int $companyId, int $customerId): Customer {
		$this->access->requireEditor($userId, $companyId);
		/** @var Customer $customer */
		$customer = $this->customers->findInCompany($companyId, $customerId);
		$vatId = (string)$customer->getVatId();
		if ($vatId === '') {
			throw new ValidationException(['vatId' => 'Required']);
		}
		$company = $this->companies->find($companyId);
		$requester = $company->getVatId();
		if (self::useEvatr($company->getCountryCode(), $requester, $vatId)) {
			$result = $this->evatr->check((string)$requester, $vatId, [
				'name' => $customer->getName(), 'street' => $customer->getStreet(),
				'postalCode' => $customer->getPostalCode(), 'city' => $customer->getCity(),
			]);
			$result += ['source' => 'evatr', 'name' => null, 'address' => null, 'requesterRejected' => false];
		} else {
			$result = $this->vies->check($vatId, $requester) + ['source' => 'vies'];
		}
		$stored = $result + ['vatId' => $vatId, 'requester' => $requester, 'checkedAt' => $this->time->getTime()];

		return $this->atomic(function () use ($userId, $companyId, $customerId, $stored): Customer {
			/** @var Customer $customer */
			$customer = $this->customers->findInCompany($companyId, $customerId);
			$customer->setViesResult(json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
			$customer = $this->customers->update($customer);
			$this->audit->record($companyId, $userId, 'customer', $customerId, 'vies_check', $stored);
			return $customer;
		}, $this->db);
	}

	/** eVatR confirms foreign EU VAT IDs for holders of a German VAT ID. */
	public static function useEvatr(string $companyCountry, ?string $requester, string $vatId): bool {
		$requester = strtoupper(preg_replace('/\s+/', '', (string)$requester) ?? '');
		$vatId = strtoupper(preg_replace('/\s+/', '', $vatId) ?? '');
		return $companyCountry === 'DE' && str_starts_with($requester, 'DE') && !str_starts_with($vatId, 'DE');
	}
}
