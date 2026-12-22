<?php
namespace BtIpay\Opencart\Payment;

use BtIpay\Opencart\Sdk\Client;
use BtIpay\Opencart\Order\Message;
use BtIpay\Opencart\Sdk\DetailResponse;
use BtIpay\Opencart\Order\StatusService;
use BTransilvania\Api\Model\IPayStatuses;
use BtIpay\Opencart\Card\Encrypt;

class ReturnHandler
{
    /** @var \ModelExtensionPaymentBtIpay */
    protected $paymentModel;

    protected string $ipayId;

    protected StatusService $statusService;

    protected \Log $logger;

    public function __construct(
        $paymentModel,
        StatusService $statusService,
        string $ipayId,
        \Log $logger
    ) {
        $this->paymentModel = $paymentModel;
        $this->statusService = $statusService;
        $this->ipayId = $ipayId;
        $this->logger = $logger;
    }


    public function handle(Client $client): void
    {
        try {
            $response = $client->getPayment($this->ipayId);
        } catch (\Throwable $th) {
            $this->logger->write((string) $th);
            $response = null;
        }

        $status = $this->statusService->withOrderLock(function () use ($response) {
            $payment = $this->paymentModel->getPaymentByiPayId($this->ipayId);
            if ($payment === null || $payment['ipay_id'] !== $this->ipayId) {
                throw new \RuntimeException('Could not find payment');
            }
            $storedStatus = $payment['status'];
            if ($response === null) {
                if (StatusService::isAccepted($storedStatus)) {
                    return $storedStatus;
                }
                throw new \RuntimeException('Payment status unavailable');
            }

            if (!$this->isIntermediate($storedStatus)) {
                if (StatusService::isAccepted($storedStatus) && !$this->isIntermediate($response->getStatus())) {
                    return $response->getStatus();
                }
                return $storedStatus;
            }

            $this->updatePayment($response);
            $message = StatusService::isAccepted($response->getStatus())
                ? new Message("successful_created_payment", [$this->ipayId])
                : new Message("received_payment_with_error", [$response->getCustomerError()]);
            $this->statusService->update($response->getStatus(), $message, $storedStatus);
            return $response->getStatus();
        });

        if (!StatusService::isAccepted($status)) {
            throw new PaymentErrorException($this->getConsumerMessage($response));
        }
        if ($response !== null && StatusService::isAccepted($response->getStatus())) {
            $this->updateCardData($response);
        }
    }

    private function isIntermediate(string $status): bool
    {
        return in_array($status, [StatusService::STATUS_CREATED, IPayStatuses::STATUS_PENDING, 'UNKNOWN'], true);
    }

    private function getConsumerMessage(DetailResponse $response) {
		//if insufficient loy get correct message
		if (
			$response->getStatus() === StatusService::STATUS_REVERSED &&
			$response->getCustomerError() !== null
		) {
			return $this->statusService->translateMessage(new Message('insufficient_funds'));
		}

		return $response->getCustomerError();
	}

    /**
     * A card storage failure must leave the accepted payment intact.
     */
    private function updateCardData(DetailResponse $response)
    {
        try {
            $cardInfo = $response->getCardInfo();
            if (is_array($cardInfo)) {
                $this->paymentModel->createCard(Encrypt::encryptCard($cardInfo));
            }
        } catch (\Throwable $th) {
            $this->logger->write((string) $th);
        }
    }

    private function updatePayment(DetailResponse $response)
    {
        $status = $response->getStatus();
        $captured = $status === StatusService::STATUS_DEPOSITED ? $response->getTotalAvailable() : 0;

        $this->paymentModel->updatePayment(
            $this->ipayId,
            [
                'status' => $status,
                'amount' => $captured > 0 ? $captured : $response->getAmount(),
                'loy_id' => $response->getLoyId(),
                'loy_amount' => $response->getLoyAmount(),
                'loy_status' => ($response->getLoyId() === null || $response->getLoyId() === '') ? '' : ($status === StatusService::STATUS_REVERSED ? StatusService::STATUS_DECLINED : $status),
            ]
        );
    }

}