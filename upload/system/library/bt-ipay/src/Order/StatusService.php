<?php
namespace BtIpay\Opencart\Order;

use BtIpay\Opencart\Language;
use BtIpay\Opencart\Sdk\Config;
use BtIpay\Opencart\Order\Message;

class StatusService
{
    public const STATUS_DEPOSITED = 'DEPOSITED';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_DECLINED = 'DECLINED';
    public const STATUS_REVERSED = 'REVERSED';
    public const STATUS_PARTIALLY_REFUNDED = 'PARTIALLY_REFUNDED';
    public const STATUS_REFUNDED = 'REFUNDED';
    public const STATUS_CREATED = 'CREATED';
    public const STATUS_VALIDATION_FINISHED = 'VALIDATION_FINISHED';

    protected int $orderId;

    private bool $locked = false;

    /** @var \ModelExtensionPaymentBtIpay */
    protected $paymentModel;

    protected Config $config;

    protected Language $languageService;

    public function __construct(
        $paymentModel,
        Config $config,
        Language $languageService,
        int $orderId
    ) {
        $this->config = $config;
        $this->paymentModel = $paymentModel;
        $this->languageService = $languageService;
        $this->orderId = $orderId;
    }

    /** Returns and callbacks supply the payment state observed under the order lock. */
    public function update(string $paymentStatus, Message $message, ?string $previousPaymentStatus = null): void
    {
        $this->withOrderLock(function () use ($paymentStatus, $message, $previousPaymentStatus) {
            $orderStatus = $this->getOrderStatus($paymentStatus);
            if (!is_scalar($orderStatus)) {
                $this->writeMessage($message);
                return;
            }
            if ($previousPaymentStatus !== null && $this->isRepeated($paymentStatus, (int) $orderStatus, $previousPaymentStatus)) {
                return;
            }
            $this->paymentModel->addOrderHistory(
                $this->orderId,
                (int) $orderStatus,
                $this->translateMessage($message)
            );
        });
    }

    public function addMessage(Message $message): void
    {
        $this->withOrderLock(function () use ($message) {
            $this->writeMessage($message);
        });
    }

    /** Nested history writes share the lock held by the payment handler. */
    public function withOrderLock(callable $change)
    {
        if ($this->locked) {
            return $change();
        }
        if (!$this->paymentModel->lockOrder($this->orderId)) {
            throw new \RuntimeException('Could not lock order ' . $this->orderId);
        }

        $this->locked = true;
        try {
            return $change();
        } finally {
            $this->locked = false;
            $this->paymentModel->unlockOrder($this->orderId);
        }
    }

    public static function isAccepted(string $status): bool
    {
        return in_array($status, [self::STATUS_APPROVED, self::STATUS_DEPOSITED], true);
    }

    private function isRepeated(string $paymentStatus, int $orderStatus, string $previousStatus): bool
    {
        if (!self::isAccepted($paymentStatus)) {
            return false;
        }
        // A shared mapping must still record the first acceptance.
        if ($orderStatus === (int) $this->getOrderStatus(self::STATUS_CREATED) && !self::isAccepted($previousStatus)) {
            return false;
        }
        $order = $this->paymentModel->getOrder($this->orderId);
        return isset($order['order_status_id']) && (int) $order['order_status_id'] === $orderStatus;
    }

    private function writeMessage(Message $message): void
    {
        $order = $this->paymentModel->getOrder($this->orderId);
        if (isset($order['order_status_id'])) {
            $this->paymentModel->addOrderHistory(
                $this->orderId,
                (int) $order['order_status_id'],
                $this->translateMessage($message)
            );
        }
    }

    public function getOrderStatus(string $paymentStatus): ?string
    {
        $mapping = array(
            self::STATUS_DEPOSITED => $this->config->getValue('statusDeposited'),
            self::STATUS_APPROVED => $this->config->getValue('statusApproved'),
            self::STATUS_REVERSED => $this->config->getValue('statusReversed'),
            self::STATUS_DECLINED => $this->config->getValue('statusDeclined'),
            self::STATUS_REFUNDED => $this->config->getValue('statusRefunded'),
            self::STATUS_CREATED => $this->config->getValue('statusCreated'),
            self::STATUS_PARTIALLY_REFUNDED => $this->config->getValue('statusPartiallyRefunded')
        );

        return $mapping[$paymentStatus] ?? null;
    }
    public function translateMessage(Message $message): string
    {
        return $this->languageService->get($message->getMessage(), $message->getParams());
    }

}