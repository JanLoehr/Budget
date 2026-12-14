<?php

declare(strict_types=1);

namespace OCA\Budget\Tests\Unit\Controller;

use OCA\Budget\Controller\ApiV1SharedExpenseController;
use OCA\Budget\Db\Contact;
use OCA\Budget\Db\ExpenseShare;
use OCA\Budget\Service\GranularShareService;
use OCA\Budget\Service\SharedExpenseService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiV1SharedExpenseControllerTest extends TestCase {
	private ApiV1SharedExpenseController $controller;
	private SharedExpenseService $service;
	private GranularShareService $granularShareService;

	protected function setUp(): void {
		$request = $this->createMock(IRequest::class);
		$this->service = $this->createMock(SharedExpenseService::class);
		$this->granularShareService = $this->createMock(GranularShareService::class);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn ($text, $parameters = []) => $parameters === []
			? $text
			: vsprintf($text, $parameters));

		$this->controller = new ApiV1SharedExpenseController(
			$request,
			$this->service,
			$this->granularShareService,
			$l,
			'user1',
			$this->createMock(LoggerInterface::class)
		);
	}

	public function testContactsReturnsTheCallersContacts(): void {
		$contact = new Contact();
		$contact->setId(3);
		$contact->setUserId('user1');
		$contact->setName('Alice');
		$this->service->expects($this->once())->method('getContacts')->with('user1')->willReturn([$contact]);

		$response = $this->controller->contacts();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Alice', $response->getData()[0]['name']);
		$this->assertSame(3, $response->getData()[0]['id']);
	}

	public function testTransactionSharesReturnsTheCallersShares(): void {
		$share = new ExpenseShare();
		$share->setId(8);
		$share->setUserId('user1');
		$share->setTransactionId(42);
		$share->setContactId(3);
		$share->setAmount(12.5);
		$this->service->expects($this->once())
			->method('getSharesByTransaction')
			->with(42, 'user1')
			->willReturn([$share]);

		$response = $this->controller->transactionShares(42);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(12.5, $response->getData()[0]['amount']);
	}

	public function testSetTransactionSharesDelegatesTheVisibleAccounts(): void {
		$splits = [['contactId' => 3, 'amount' => '12.50']];
		$share = new ExpenseShare();
		$this->granularShareService->expects($this->once())
			->method('getVisibleAccountIds')
			->with('user1')
			->willReturn([1, 9]);
		$this->service->expects($this->once())
			->method('setTransactionShares')
			->with('user1', 42, $splits, 'Dinner', [1, 9])
			->willReturn([$share]);

		$response = $this->controller->setTransactionShares(42, $splits, 'Dinner');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertCount(1, $response->getData());
	}

	public function testSetTransactionSharesReturnsValidationFailuresAsBadRequest(): void {
		$this->service->method('setTransactionShares')
			->willThrowException(new \InvalidArgumentException('over total', SharedExpenseService::SPLIT_ERR_OVER_TOTAL));

		$response = $this->controller->setTransactionShares(42, [['contactId' => 3, 'amount' => '100']]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('The splits add up to more than the transaction', $response->getData()['error']);
	}

	public function testSetTransactionSharesReturnsMissingRecordsAsNotFound(): void {
		$this->service->method('setTransactionShares')
			->willThrowException(new DoesNotExistException('not found'));

		$response = $this->controller->setTransactionShares(42, []);

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}
}
