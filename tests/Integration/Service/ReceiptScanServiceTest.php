<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Expense\ReceiptTextParser;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\ReceiptScanService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReceiptScanServiceTest extends TestCase {
	private IManager&MockObject $tasks;
	private Folder&MockObject $folder;
	private ReceiptScanService $service;

	protected function setUp(): void {
		$this->tasks = $this->createMock(IManager::class);
		$this->service = $this->service($this->tasks);
	}

	private function service(IManager $tasks): ReceiptScanService {
		$company = new Company();
		$company->setCountryCode('AT');
		$company->setVatId('ATU12345678');
		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('find')->willReturn($company);
		$this->folder = $this->createMock(Folder::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($this->folder);
		return new ReceiptScanService(
			$this->createMock(CompanyAccess::class), $companies, $this->createMock(ExpenseMapper::class), $this->createMock(ExpenseLineMapper::class), new CountryRegistry([new AtCountryModule()]), $root,
			new InboundInvoiceReader(), new ReceiptTextParser(), $tasks, new NullLogger(),
		);
	}

	private function photo(): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1000);
		$file->method('getContent')->willReturn("\xFF\xD8\xFF\xE0 jpeg");
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getId')->willReturn(42);
		$this->folder->method('get')->willReturn($file);
		return $file;
	}

	public function testPhotoWithoutOcrProvider(): void {
		$this->photo();
		$this->tasks->method('getAvailableTaskTypeIds')->willReturn([]);
		$this->tasks->expects($this->never())->method('scheduleTask');
		$this->assertSame(['status' => 'none', 'ocrAvailable' => false], $this->service->scan('alice', 7, '/bon.jpg'));
	}

	public function testPhotoIsSentToOcr(): void {
		$this->photo();
		$this->tasks->method('getAvailableTaskTypeIds')->willReturn(['core:image2text:ocr']);
		$this->tasks->expects($this->once())->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->assertSame(['input' => [42]], $task->getInput());
			$this->assertSame('alice', $task->getUserId());
			$this->assertSame('receipt:7', $task->getCustomId());
			$task->setId(99);
		});
		$this->assertSame(['status' => 'pending', 'taskId' => 99], $this->service->scan('alice', 7, '/bon.jpg'));
	}

	public function testOcrResultIsParsed(): void {
		$task = new Task('core:image2text:ocr', ['input' => [42]], 'faktura', 'alice', 'receipt:7');
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => ["Café Central\nSumme EUR 12,40\n10 %\n02.12.2026"]]);
		$this->tasks->method('getTask')->willReturn($task);
		$result = $this->service->result('alice', 7, 99);
		$this->assertSame('done', $result['status']);
		$this->assertSame('ocr', $result['suggestion']['format'] ?? null);
		$this->assertSame([['amount' => '12.40', 'vatRate' => '10', 'category' => 'other', 'description' => '']], $result['suggestion']['lines'] ?? null);
	}

	public function testForeignTasksAreHidden(): void {
		foreach ([['bob', 'receipt:7', 'faktura'], ['alice', 'receipt:8', 'faktura'], ['alice', 'receipt:7', 'other_app']] as [$user, $custom, $app]) {
			$tasks = $this->createMock(IManager::class);
			$tasks->method('getTask')->willReturn(new Task('core:image2text:ocr', [], $app, $user, $custom));
			try {
				$this->service($tasks)->result('alice', 7, 99);
				$this->fail("Task of $user/$custom/$app was returned");
			} catch (DoesNotExistException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
