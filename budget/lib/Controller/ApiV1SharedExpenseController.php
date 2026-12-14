<?php

declare(strict_types=1);

namespace OCA\Budget\Controller;

use OCA\Budget\AppInfo\Application;
use OCA\Budget\Db\Contact;
use OCA\Budget\Db\ExpenseShare;
use OCA\Budget\Service\GranularShareService;
use OCA\Budget\Service\SharedExpenseService;
use OCA\Budget\Traits\ApiErrorHandlerTrait;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The existing shared-expense split workflow, exposed to public API clients.
 */
class ApiV1SharedExpenseController extends OCSController {
	use ApiErrorHandlerTrait;

	private string $userId;

	public function __construct(
		IRequest $request,
		private SharedExpenseService $service,
		private GranularShareService $granularShareService,
		private IL10N $l,
		?string $userId,
		LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
		$this->setLogger($logger);
		$this->userId = $userId ?? '';
	}

	/**
	 * List the caller's existing contacts, which are the recipients of splits.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function contacts(): DataResponse {
		try {
			return new DataResponse(array_map(
				static fn (Contact $contact) => $contact->jsonSerialize(),
				$this->service->getContacts($this->userId)
			));
		} catch (\Exception $e) {
			return $this->handleError($e, $this->l->t('Failed to retrieve contacts'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Get the caller's settled and open splits for one transaction.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function transactionShares(int $id): DataResponse {
		try {
			return new DataResponse(array_map(
				static fn (ExpenseShare $share) => $share->jsonSerialize(),
				$this->service->getSharesByTransaction($id, $this->userId)
			));
		} catch (\Exception $e) {
			return $this->handleError($e, $this->l->t('Failed to retrieve shares'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	/**
	 * Replace the open splits for one transaction. Settled splits are retained.
	 *
	 * @param array<array{contactId: int, amount: float|int|string}> $splits
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	public function setTransactionShares(int $id, array $splits = [], ?string $notes = null): DataResponse {
		try {
			$shares = $this->service->setTransactionShares(
				$this->userId,
				$id,
				$splits,
				$notes,
				$this->granularShareService->getVisibleAccountIds($this->userId)
			);
			return new DataResponse(array_map(
				static fn (ExpenseShare $share) => $share->jsonSerialize(),
				$shares
			));
		} catch (\InvalidArgumentException $e) {
			$message = match ($e->getCode()) {
				SharedExpenseService::SPLIT_ERR_DUPLICATE => $this->l->t('Each person can only be in a split once'),
				SharedExpenseService::SPLIT_ERR_SETTLED => $this->l->t('A split that has been settled cannot be changed'),
				SharedExpenseService::SPLIT_ERR_AMOUNT => $this->l->t('Every split needs an amount'),
				SharedExpenseService::SPLIT_ERR_OVER_TOTAL => $this->l->t('The splits add up to more than the transaction'),
				default => $this->l->t('Failed to save the split'),
			};
			return new DataResponse(['error' => $message], Http::STATUS_BAD_REQUEST);
		} catch (DoesNotExistException $e) {
			return new DataResponse(
				['error' => $this->l->t('Transaction or contact not found')],
				Http::STATUS_NOT_FOUND
			);
		} catch (\Exception $e) {
			return $this->handleError($e, $this->l->t('Failed to save the split'), Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
