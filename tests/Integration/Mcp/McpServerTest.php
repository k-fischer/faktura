<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Mcp;

use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Tool calls through the MCP server against the real services and database. */
final class McpServerTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_customers',
		'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];

	private McpServer $server;
	private McpSettings $settings;
	/** @var list<int> */
	private array $companyIds = [];
	private int $id = 0;

	protected function setUp(): void {
		$this->server = Server::get(McpServer::class);
		$this->settings = Server::get(McpSettings::class);
		$this->settings->save(true, McpSettings::defaultGroups());
	}

	protected function tearDown(): void {
		$this->settings->save(true, McpSettings::defaultGroups());
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	private function company(): array {
		$company = Server::get(CompanyService::class)->create('mcp-alice', [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'email' => 'office@muster.test',
			'iban' => 'AT611904300234573201', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		]);
		$this->companyIds[] = $company->getId();
		$customer = Server::get(CustomerService::class)->create('mcp-alice', $company->getId(), [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Ring 2', 'postalCode' => '8010', 'city' => 'Graz',
		]);
		return [$company->getId(), $customer->getId()];
	}

	/** @return array{0: bool, 1: mixed} isError and decoded JSON */
	private function call(string $user, string $tool, array $arguments = []): array {
		$response = $this->server->handle(['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => 'tools/call',
			'params' => ['name' => $tool, 'arguments' => $arguments]], $user)['body'];
		self::assertArrayHasKey('result', $response, json_encode($response));
		return [$response['result']['isError'], json_decode($response['result']['content'][0]['text'], true)];
	}

	public function testDraftWorkflow(): void {
		[$companyId, $customerId] = $this->company();
		[$error, $draft] = $this->call('mcp-alice', 'create_document_draft', [
			'companyId' => $companyId, 'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Programmierung', 'quantity' => 12.5, 'unitCode' => 'HUR', 'unitPrice' => '95']],
		]);
		self::assertFalse($error, json_encode($draft));
		self::assertSame('draft', $draft['status']);
		self::assertSame(118750, $draft['netTotal']);
		self::assertSame('12.5', $draft['lines'][0]['quantity']);

		[$error, $updated] = $this->call('mcp-alice', 'update_document_draft', ['companyId' => $companyId, 'id' => $draft['id'], 'title' => 'Dezember']);
		self::assertFalse($error);
		self::assertSame('Dezember', $updated['title']);
		self::assertCount(1, $updated['lines'], 'lines stay when not given');

		[$error, $list] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, 'query' => 'beispiel']);
		self::assertFalse($error);
		self::assertSame([$draft['id']], array_column($list, 'id'));
		self::assertSame('Beispiel GmbH', $list[0]['customerName']);

		[$error, $check] = $this->call('mcp-alice', 'check_document', ['companyId' => $companyId, 'id' => $draft['id']]);
		self::assertFalse($error, json_encode($check));
	}

	public function testOtherUsersSeeNothingAndDisabledGroupsAreRefused(): void {
		[$companyId] = $this->company();
		[$error, $result] = $this->call('mcp-bob', 'list_customers', ['companyId' => $companyId]);
		self::assertTrue($error);
		self::assertSame('forbidden', $result['error']);

		$response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
			'params' => ['name' => 'finalize_document', 'arguments' => ['companyId' => $companyId, 'id' => 1]]], 'mcp-alice')['body'];
		self::assertSame(-32602, $response['error']['code']);

		$this->settings->save(true, ['read', 'drafts', 'master_data']);
		[$error, $customer] = $this->call('mcp-alice', 'create_customer', ['companyId' => $companyId, 'name' => 'Neu AG', 'countryCode' => 'DE']);
		self::assertFalse($error, json_encode($customer));
		self::assertSame('Neu AG', $customer['name']);
	}
}
