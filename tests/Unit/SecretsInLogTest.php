<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit;

use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\EnableBanking\EnableBankingProvider;
use OCA\Faktura\BankSync\ProviderCredentials;
use OCA\Faktura\Controller\InboxController;
use OCA\Faktura\Controller\McpSettingsController;
use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Expense\Ai\ReceiptAiSettings;
use OCA\Faktura\Inbox\Imap\SocketStream;
use OCA\Faktura\Inbox\ImapConnector;
use OCA\Faktura\Inbox\MailboxImporter;
use OCA\Faktura\Inbox\RunResult;
use OCA\Faktura\Mail\CompanyMailer;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Service\BankSyncService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\MailAccountService;
use OCA\Faktura\Tests\Unit\BankSync\JwtTest;
use OCA\Faktura\Tests\Unit\Inbox\TestServer;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\Security\IRemoteHostValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Nextcloud logs an exception with the arguments of all functions on the way,
 * for objects their public properties.
 */
final class SecretsInLogTest extends TestCase {
	private const SECRET = 'geheim-Passwort';
	private string $ignoreArgs;

	protected function setUp(): void {
		$this->ignoreArgs = (string)ini_set('zend.exception_ignore_args', '0');
	}

	protected function tearDown(): void {
		ini_set('zend.exception_ignore_args', $this->ignoreArgs);
	}

	/** @param list<string> $functions that have to be in the log, otherwise nothing is proven */
	private static function assertNotLogged(callable $call, array $functions): void {
		$log = '';
		try {
			$call();
		} catch (\Throwable $e) {
			for (; $e !== null; $e = $e->getPrevious()) {
				$log .= $e->getMessage();
				foreach ($e->getTrace() as $frame) {
					$class = $frame['class'] ?? '';
					if (str_starts_with($class, 'OCA\Faktura\\') && !str_starts_with($class, 'OCA\Faktura\Tests\\')) {
						$log .= "\n" . $frame['function'] . ' ' . json_encode($frame['args'] ?? [], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
					}
				}
			}
		}
		foreach ($functions as $function) {
			self::assertStringContainsString("\n" . $function . ' [', $log);
		}
		foreach ([self::SECRET, base64_encode(self::SECRET), base64_encode("\0user\0" . self::SECRET)] as $secret) {
			self::assertStringNotContainsString($secret, $log);
		}
	}

	/** @return array<string, array{class-string, string, array<mixed>}> */
	public static function functions(): array {
		$input = ['password' => self::SECRET];
		$call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_inbox_source', 'arguments' => $input]];
		return [
			'sender account, save' => [MailAccountService::class, 'save', ['u', 1, $input]],
			'sender account, test' => [MailAccountService::class, 'test', ['u', 1, $input]],
			'mailbox, create' => [InboxService::class, 'create', ['u', 1, $input]],
			'mailbox, update' => [InboxService::class, 'update', ['u', 1, 1, $input]],
			'mailbox, apply' => [InboxService::class, 'apply', [self::mailbox(), $input, true]],
			'mailbox, test' => [InboxService::class, 'testMailbox', ['u', 1, [], self::SECRET, null]],
			'mailbox, test in the browser' => [InboxController::class, 'test', [1, [], self::SECRET]],
			'mailbox, check' => [MailboxImporter::class, 'run', [self::mailbox(), [], self::SECRET, [], static fn () => '', new RunResult()]],
			'mailbox, connect' => [ImapConnector::class, 'connect', [['host' => 'x'], self::SECRET]],
			'assistant, message' => [McpServer::class, 'handle', [$call, 'u']],
			'assistant, method' => [McpServer::class, 'dispatch', ['tools/call', $call['params'], 'u', false]],
			'assistant, tool' => [McpServer::class, 'callTool', [$call['params'], 'u']],
			'bank sync' => [BankSyncService::class, 'saveSettings', ['u', 1, ['privateKey' => self::SECRET]]],
			'receipt AI' => [ReceiptAiSettings::class, 'save', ['off', '', self::SECRET]],
			'receipt AI in the browser' => [McpSettingsController::class, 'updateReceiptAi', ['off', '', self::SECRET]],
		];
	}

	private static function mailbox(): InboxSource {
		$source = new InboxSource();
		$source->setType('imap');
		return $source;
	}

	/** @param class-string $class */
	#[DataProvider('functions')]
	public function testArguments(string $class, string $function, array $args): void {
		// Without its services every function fails at the first use of one
		$object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		self::assertNotLogged(static fn () => (new \ReflectionMethod($class, $function))->invokeArgs($object, $args), [$function]);
	}

	private function mailer(): CompanyMailer {
		$hosts = $this->createMock(IRemoteHostValidator::class);
		$hosts->method('isValid')->willReturn(true);
		return new CompanyMailer($hosts, $this->createMock(ITimeFactory::class), $this->createMock(IConfig::class));
	}

	/** @return array<string, mixed> */
	private static function account(int $port): array {
		return ['host' => '127.0.0.1', 'port' => $port, 'security' => 'none', 'verifyCertificate' => true, 'username' => 'user', 'fromAddress' => 'a@example.org', 'fromName' => 'A',
			'saveSent' => true, 'sentFolder' => 'Sent', 'imapHost' => '127.0.0.1', 'imapPort' => $port, 'imapSecurity' => 'none'];
	}

	/** @return array<string, array{string, list<string>}> */
	public static function smtpServers(): array {
		$hello = 'fwrite($c, "220 hi\r\n"); fgets($c); fwrite($c, "250-hi\r\n250 AUTH %s\r\n"); fgets($c); ';
		return [
			'not a mail server' => ['fclose($c);', ['connect', 'smtp', 'send']],
			'login refused' => [sprintf($hello, 'PLAIN') . 'fwrite($c, "535 no\r\n"); fgets($c);', ['expect', 'login']],
			'login refused, other method' => [sprintf($hello, 'LOGIN') . 'fwrite($c, "334 x\r\n"); fgets($c); fwrite($c, "334 x\r\n"); fgets($c); fwrite($c, "535 no\r\n"); fgets($c);', ['expect', 'login']],
			'connection lost' => [sprintf($hello, 'PLAIN') . 'fclose($c);', ['command', 'expect', 'login']],
		];
	}

	/** @param list<string> $functions */
	#[DataProvider('smtpServers')]
	public function testSendingFails(string $server, array $functions): void {
		$server = new TestServer($server);
		$account = self::account($server->port);
		self::assertNotLogged(fn () => $this->mailer()->send($account, self::SECRET, 'A', null, ['b@example.org'], [], [], 'S', 'B', []), $functions);
	}

	/** @return array<string, array{string}> */
	public static function imapServers(): array {
		return [
			'login refused' => ['fwrite($c, "* OK hi\r\n"); fgets($c); fwrite($c, "F1 NO wrong\r\n"); fgets($c);'],
			'connection lost' => ['fwrite($c, "* OK hi\r\n"); fgets($c); fclose($c);'],
		];
	}

	#[DataProvider('imapServers')]
	public function testStoringTheSentMailFails(string $server): void {
		$server = new TestServer($server);
		$store = new \ReflectionMethod(CompanyMailer::class, 'storeSent');
		self::assertNotLogged(fn () => $store->invoke($this->mailer(), self::account($server->port), self::SECRET, 'mail'), ['command', 'login', 'connect', 'imap', 'storeSent']);
	}

	public function testCheckOfTheAccountFails(): void {
		$server = new TestServer('fclose($c);');
		self::assertNotLogged(fn () => $this->mailer()->check(self::account($server->port), self::SECRET), ['connect', 'smtp', 'check']);
	}

	public function testWritingFails(): void {
		$server = new TestServer('fgets($c);');
		$stream = SocketStream::open('127.0.0.1', $server->port, 'none', true, connectionSeconds: -1);
		self::assertNotLogged(static fn () => $stream->write('AUTH PLAIN ' . base64_encode("\0user\0" . self::SECRET)), ['write']);
	}

	public function testRequestToTheBankFails(): void {
		$provider = (new \ReflectionClass(EnableBankingProvider::class))->newInstanceWithoutConstructor();
		self::assertNotLogged(static fn () => $provider->application(new ProviderCredentials('app', self::SECRET)), ['request', 'application']);
	}

	/** The exception of the HTTP client has the request with the token in its trace. */
	public function testTokenOfTheBankIsNotPassedOn(): void {
		$client = $this->createMock(IClient::class);
		$client->method('get')->willThrowException(new \RuntimeException('timeout'));
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		$provider = new EnableBankingProvider($clients, $this->createMock(ITimeFactory::class), $config);
		try {
			$provider->application(new ProviderCredentials('app', JwtTest::key()));
			self::fail('No error');
		} catch (BankSyncException $e) {
			self::assertStringContainsString('timeout', $e->getMessage());
			self::assertNull($e->getPrevious());
		}
	}
}
