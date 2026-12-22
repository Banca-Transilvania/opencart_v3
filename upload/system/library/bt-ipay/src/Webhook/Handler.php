<?php
namespace BtIpay\Opencart\Webhook;

use BtIpay\Opencart\Language;
use BtIpay\Opencart\Sdk\Client;
use BtIpay\Opencart\Sdk\Config;
use BtIpay\Opencart\Order\Message;
use BtIpay\Opencart\Order\StatusService;
use BTransilvania\Api\Model\IPayStatuses;

class Handler
{

	private \stdClass $payload;

	/** @var \ModelExtensionPaymentBtIpay */
	protected $paymentModel;

	protected Client $client;

	protected StatusService $statusService;

	protected Config $config;

	protected string $lang;

	/** @var \Log|null */
	protected $logger;

	public function __construct(\stdClass $jwt, $paymentModel, string $lang, ?Client $client = null, ?\Log $logger = null)
	{
		$this->config = new Config($paymentModel, $lang);
		$this->payload = $this->getPayload($jwt);
		$this->paymentModel = $paymentModel;
		$this->client = $client ?? new Client($this->config);
		$this->lang = $lang;
		$this->logger = $logger;
	}


	public function handle()
	{
		$ipayId = $this->getIpayId();
		if ($ipayId === null) {
			throw new \Exception('Cannot find payment id');
		}

		$paymentStatus = $this->getPaymentStatus();
		if ($paymentStatus === null) {
			throw new \Exception('Cannot find payment status');
		}

		$payment = $this->getPaymentByiPayId();

		if ($payment === null) {
			throw new \Exception('Could not find payment data in the database');
		}

		if (!isset($payment['order_id'])) {
			throw new \Exception('Cannot determine order id');
		}

		$isLoy = ($payment['loy_id'] ?? '') === $ipayId;
		$amounts = [];
		if (StatusService::isAccepted($paymentStatus) && !$this->hasFailed()) {
			try {
				$amounts = $this->getAmounts($ipayId, $paymentStatus, $isLoy);
			} catch (\Throwable $e) {
				$this->logEnrichmentFailure($ipayId, $e);
			}
		}

		$statusService = $this->getStatusService((int) $payment['order_id']);
		$statusService->withOrderLock(function () use ($statusService, $paymentStatus, $isLoy, $amounts) {
			$payment = $this->getPaymentByiPayId();
			if ($payment === null) {
				throw new \RuntimeException('Could not find payment');
			}

			$current = $isLoy ? $payment['loy_status'] : $payment['status'];
			if ($paymentStatus === StatusService::STATUS_APPROVED && $current === StatusService::STATUS_DEPOSITED) {
				return;
			}

			if (StatusService::isAccepted($paymentStatus) && $this->hasFailed()) {
				$paymentStatus = StatusService::STATUS_DECLINED;
			}
			if ($paymentStatus === StatusService::STATUS_REFUNDED && !$this->addRefund($payment)) {
				$paymentStatus = StatusService::STATUS_PARTIALLY_REFUNDED;
			}

			$rowId = $payment['ipay_id'];
			if ($isLoy) {
				if (isset($amounts['amount'])) {
					$this->paymentModel->updateLoyStatusAndAmount($rowId, $paymentStatus, $amounts['amount']);
				} else {
					$this->paymentModel->updateLoyStatus($rowId, $paymentStatus);
				}
				$this->addLoyStatus($paymentStatus, $statusService);
			} else {
				$this->paymentModel->updatePayment($rowId, ['status' => $paymentStatus] + $amounts);
			}

			$combinedStatus = $this->getCombinedOrderStatus($this->getPaymentByiPayId());
			$statusService->update(
				$combinedStatus,
				new Message('updated_status_via_callback', [$combinedStatus]),
				$this->getCombinedOrderStatus($payment)
			);
		});
	}

	private function getCombinedOrderStatus(array $payment): string
	{
		$mainStatus = isset($payment['status']) && strlen($payment['status']) ? $payment['status'] : null;
		$loyStatus = isset($payment['loy_status']) && strlen($payment['loy_status']) ? $payment['loy_status'] : null;

		return IPayStatuses::getCombinedStatus($mainStatus, $loyStatus) ?? '';
	}

	private function getPayload(\stdClass $jwt)
	{
		if (
			property_exists($jwt, 'payload') &&
			$jwt->payload instanceof \stdClass
		) {
			return $jwt->payload;
		}
		throw new \Exception('Cannot find jwt payload');
	}

	private function getStatusService(int $orderId): StatusService
	{
		return new StatusService(
			$this->paymentModel,
			$this->config,
			new Language($this->lang),
			$orderId
		);
	}

	private function addLoyStatus(string $paymentStatus, StatusService $statusService)
	{
		$statusService->addMessage(
			new Message('updated_loy_status_via_callback', [$paymentStatus])
		);
	}

	/** Fetch bank details before taking the order lock. */
	private function getAmounts(string $ipayId, string $status, bool $isLoy): array
	{
		$details = $this->client->getPayment($ipayId);
		$amount = $status === StatusService::STATUS_DEPOSITED
			? $details->getTotalAvailable()
			: $details->getAmount();
		if ($amount <= 0) {
			return [];
		}

		$data = ['amount' => $amount];
		$loyId = $details->getLoyId();
		if (!$isLoy && $loyId !== null && $loyId !== '') {
			$data['loy_id'] = $loyId;
			$data['loy_amount'] = $details->getLoyAmount();
			$data['loy_status'] = $this->client->getPayment($loyId)->getStatus();
		}
		return $data;
	}

	/**
	 * Log an amount-enrichment failure without aborting the callback.
	 *
	 * @return void
	 */
	private function logEnrichmentFailure(string $ipayId, \Throwable $e)
	{
		if ($this->logger !== null) {
			$this->logger->write('BT iPay: could not enrich amount for payment ' . $ipayId . ': ' . (string) $e);
		}
	}

	/**
	 * Store the refunds of the card and loyalty parts, each under its own payment id.
	 *
	 * @param array $payment
	 *
	 * @return boolean True when the part this callback is about has no money left
	 */
	private function addRefund(array $payment): bool
	{
		$ipayIds = array_filter([$payment['ipay_id'], $payment['loy_id'] ?? '']);
		$refunds = [];
		$available = 0;

		foreach ($ipayIds as $ipayId) {
			$paymentDetails = $this->client->getPayment($ipayId);
			$refunds = array_merge($refunds, $paymentDetails->getRefunds($ipayId));
			if ($ipayId === $this->getIpayId()) {
				$available = $paymentDetails->getTotalAvailable();
			}
		}
		$this->paymentModel->addRefunds($payment['order_id'], $refunds, $ipayIds);

		return abs($available) < 0.001;
	}

	/**
	 * Get payment id from the jwt
	 *
	 * @return string|null
	 */
	private function getIpayId(): ?string
	{
		if (
			property_exists($this->payload, 'mdOrder') &&
			is_string($this->payload->mdOrder)
		) {
			return $this->payload->mdOrder;
		}
		return null;
	}

	/**
	 * Payment/Authorization request has failed
	 *
	 * @return bool
	 */
	private function hasFailed(): bool
	{
		if (property_exists($this->payload, 'status') && is_scalar($this->payload->status)) {
			return (int) $this->payload->status !== 1;
		}
		return false;
	}


	/**
	 * Get payment status from the jwt
	 *
	 * @return string|null
	 */
	private function getPaymentStatus(): ?string
	{
		if (
			property_exists($this->payload, 'operation') &&
			is_string($this->payload->operation)
		) {
			return strtoupper($this->payload->operation);
		}
		return null;
	}

	private function getPaymentByiPayId(): ?array {
		return $this->paymentModel->getPaymentByiPayId($this->getIpayId());
	}
}
