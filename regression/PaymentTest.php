<?php
use BTransilvania\Api\Model\Response\ResponseModel;
use BtIpay\Opencart\Webhook\Handler;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

class Bank
{
    public static $lookup;
    public static $action;

    public function getOrderStatusExtended(array $data): ResponseModel
    {
        return (self::$lookup)($data['orderId']);
    }

    public function deposit(array $data): ResponseModel
    {
        return (self::$action)('capture');
    }

    public function reverse(array $data): ResponseModel
    {
        return (self::$action)('cancel');
    }

    public function refund(array $data): ResponseModel
    {
        return (self::$action)('refund');
    }
}

class_alias(Bank::class, BTransilvania\Api\IPayClient::class);

class PaymentStore extends ModelExtensionPaymentBtIpay
{
    public array $payment = [
        'order_id' => 42, 'ipay_id' => 'card', 'status' => 'CREATED',
        'amount' => 0, 'loy_id' => '', 'loy_status' => ''
    ];
    public array $settings = [
        'statusCreated' => '1', 'statusApproved' => '2', 'statusDeposited' => '15',
        'statusDeclined' => '10', 'authKey' => 'test', 'authPassword' => 'test'
    ];
    public array $history = [];
    public int $orderStatus = 1;
    public bool $locked = false;
    public bool $failWrite = false;
    public bool $lockAvailable = true;

    public function createCard(array $cardData)
    {
        throw new RuntimeException('Card storage unavailable');
    }

    public function getConfig(string $code)
    {
        return $this->settings[$code] ?? null;
    }

    public function getPaymentByiPayId(string $ipayId): ?array
    {
        return in_array($ipayId, ['card', $this->payment['loy_id']], true) ? $this->payment : null;
    }

    public function updatePayment(string $ipayId, array $data)
    {
        if ($this->failWrite) {
            throw new RuntimeException('Write failed');
        }
        $this->payment = array_merge($this->payment, $data);
    }

    public function getOrder(int $orderId)
    {
        return ['order_status_id' => $this->orderStatus];
    }

    public function addOrderHistory($order_id, $order_status_id, $comment = '')
    {
        $this->history[] = $this->orderStatus = $order_status_id;
    }

    public function lockOrder(int $orderId): bool
    {
        if ($this->locked) {
            throw new LogicException('Order already locked');
        }
        return $this->locked = $this->lockAvailable;
    }

    public function unlockOrder(int $orderId): void
    {
        $this->locked = false;
    }
}

/** The admin model methods that capture, cancel and refund need. */
class AdminPaymentStore extends PaymentStore
{
    public array $refunds = [];

    public function getPaymentByOrderId(int $orderId): ?array
    {
        return $this->payment;
    }

    public function addRefunds(int $orderId, array $refunds, $ipayIds = [])
    {
        if ($refunds) {
            $kept = array_filter($this->refunds, fn($refund) => !in_array($refund['ipay_id'], (array) $ipayIds, true));
            $this->refunds = array_merge($kept, $refunds);
        }
    }

    public function formatCurrency(float $amount)
    {
        return (string) $amount;
    }
}

final class PaymentTest extends TestCase
{
    private PaymentStore $store;
    private Bt_Ipay $ipay;

    protected function setUp(): void
    {
        $this->store = new PaymentStore();
        $this->ipay = new Bt_Ipay();
        Log::$entries = [];
        Bank::$lookup = fn() => $this->details('DEPOSITED');
    }

    private function details(string $status, array $extra = []): ResponseModel
    {
        $response = new ResponseModel();
        $response->fromArray($extra + [
            'amount' => 10000,
            'paymentAmountInfo' => (object) ['paymentState' => $status, 'depositedAmount' => 7500]
        ]);
        return $response;
    }

    private function receiveCallback(string $operation, int $result = 1, string $ipayId = 'card'): void
    {
        $jwt = (object) ['payload' => (object) [
            'mdOrder' => $ipayId, 'operation' => $operation, 'status' => $result
        ]];
        (new Handler($jwt, $this->store, 'en-gb'))->handle();
    }

    private function finish(): void
    {
        $this->ipay->finishPayment($this->store, 'card', 'en-gb');
    }

    public function testCallbackCompletingDuringReturnKeepsCapturedAmountAndOrder(): void
    {
        Bank::$lookup = function () {
            Bank::$lookup = fn() => $this->details('DEPOSITED');
            $this->receiveCallback('DEPOSITED');
            return $this->details('APPROVED');
        };
        $this->finish();

        self::assertSame('DEPOSITED', $this->store->payment['status']);
        self::assertSame(75.0, $this->store->payment['amount']);
        self::assertSame([15], $this->store->history);
        self::assertFalse($this->store->locked);
    }

    public function testLateApprovalCannotUndoReturnWhileCallbackFetchesDetails(): void
    {
        Bank::$lookup = function () {
            Bank::$lookup = fn() => $this->details('DEPOSITED');
            $this->finish();
            return $this->details('APPROVED');
        };
        $this->receiveCallback('APPROVED');

        self::assertSame('DEPOSITED', $this->store->payment['status']);
        self::assertSame([15], $this->store->history);
    }

    public function testLockTimeoutLeavesPaymentAndOrderUnchanged(): void
    {
        $this->store->lockAvailable = false;
        try {
            $this->receiveCallback('DEPOSITED');
            self::fail('A callback without a lock must be retried');
        } catch (RuntimeException $error) {
            self::assertSame('CREATED', $this->store->payment['status']);
            self::assertSame([], $this->store->history);
        }
    }

    public function testConfirmedPaymentSurvivesBankTimeoutAndMissingDetails(): void
    {
        $this->receiveCallback('DEPOSITED');
        Bank::$lookup = static function () {
            throw new RuntimeException('Bank timeout');
        };
        $this->finish();
        Bank::$lookup = fn() => $this->details('UNKNOWN');
        $this->finish();

        self::assertSame([15], $this->store->history);
        self::assertSame(75.0, $this->store->payment['amount']);
        self::assertNotEmpty(Log::$entries);
    }

    public function testUnconfirmedTimeoutNeverReportsSuccess(): void
    {
        Bank::$lookup = static function () {
            throw new RuntimeException('Bank timeout');
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not process payment return');
        $this->finish();
    }

    public function testRetryCanCompleteAnIntermediatePayment(): void
    {
        foreach (['PENDING', 'UNKNOWN'] as $status) {
            $this->store->payment['status'] = $status;
            $this->store->orderStatus = 1;
            $this->finish();
            self::assertSame('DEPOSITED', $this->store->payment['status']);
            self::assertSame(15, $this->store->orderStatus);
        }
    }

    public function testReversedPaymentCannotBeReopenedByStaleSuccess(): void
    {
        $this->store->payment['status'] = 'REVERSED';
        $this->expectException(BtIpay\Opencart\Payment\PaymentErrorException::class);
        $this->finish();
    }

    public function testHistoricalReturnCannotCompleteAnotherCheckout(): void
    {
        $this->receiveCallback('DEPOSITED');
        $controller = new ControllerExtensionPaymentBtIpay();
        $controller->bt_ipay = $this->ipay;
        $controller->model_extension_payment_bt_ipay = $this->store;
        $controller->load = $controller->url = $controller->config = $controller->response = $controller->language = $controller;
        $controller->request = (object) ['get' => ['orderId' => 'card']];

        foreach ([99 => 'checkout/cart', 42 => 'checkout/success'] as $active => $expected) {
            $controller->session = (object) ['data' => ['order_id' => (string) $active]];
            try {
                $controller->finishPayment();
                self::fail('Expected checkout redirect');
            } catch (Redirect $redirect) {
                self::assertSame($expected, $redirect->getMessage());
                self::assertSame(['order_id' => (string) $active], $controller->session->data);
            }
        }
    }

    public function testFirstAcceptanceIsRecordedOnceWhenStatusMappingsMatch(): void
    {
        $this->store->settings['statusDeposited'] = '1';
        $this->receiveCallback('DEPOSITED');
        self::assertSame([1], $this->store->history);
        $this->receiveCallback('DEPOSITED');
        $this->finish();
        self::assertSame([1], $this->store->history);
    }

    public function testReturnFollowedByDuplicateCallbacksWritesHistoryOnce(): void
    {
        $this->finish();
        $this->receiveCallback('DEPOSITED');
        $this->receiveCallback('DEPOSITED');
        self::assertSame([15], $this->store->history);
        self::assertSame(75.0, $this->store->payment['amount']);
    }

    public function testFailedLateApprovalKeepsTheCapturedPayment(): void
    {
        $this->receiveCallback('DEPOSITED');
        $this->receiveCallback('APPROVED', 0);
        self::assertSame('DEPOSITED', $this->store->payment['status']);
        self::assertSame([15], $this->store->history);
    }

    public function testCardSaveErrorIsLoggedAfterSuccessfulPayment(): void
    {
        Bank::$lookup = fn() => $this->details('DEPOSITED', [
            'cardAuthInfo' => (object) [],
            'bindingInfo' => (object) ['bindingId' => 'binding', 'clientId' => '42']
        ]);
        $this->finish();
        self::assertSame([15], $this->store->history);
        self::assertStringContainsString('Card storage unavailable', Log::$entries[0]);
    }

    public function testReturnDoesNotTreatALoyaltyIdAsTheMainPayment(): void
    {
        $this->store->payment['loy_id'] = 'points';
        $this->expectException(RuntimeException::class);
        $this->ipay->finishPayment($this->store, 'points', 'en-gb');
    }

    public function testExplicitReversalIsNotATimeoutFallback(): void
    {
        $this->receiveCallback('APPROVED');
        Bank::$lookup = fn() => $this->details('REVERSED');
        $this->expectException(BtIpay\Opencart\Payment\PaymentErrorException::class);
        $this->finish();
    }

    public function testOrderLockIsReleasedWhenPaymentWriteFails(): void
    {
        $this->store->failWrite = true;
        try {
            $this->finish();
            self::fail('Payment update must fail');
        } catch (RuntimeException $error) {
            self::assertSame('Could not process payment return', $error->getMessage());
        }

        self::assertFalse($this->store->locked);
        $this->store->failWrite = false;
        $this->receiveCallback('DEPOSITED');
        self::assertSame([15], $this->store->history);
    }

    public function testReturnRecordsCapturedAmountBeforeCallback(): void
    {
        $this->finish();
        self::assertSame(75.0, $this->store->payment['amount']);
        self::assertSame([15], $this->store->history);
    }

    public static function adminActions(): array
    {
        return [
            'capture' => ['capture', [75.0], 'APPROVED', 'DEPOSITED', 15],
            'cancel' => ['cancel', [], 'APPROVED', 'REVERSED', 7],
            'refund' => ['refund', [75.0], 'DEPOSITED', 'REFUNDED', 11],
        ];
    }

    /** @dataProvider adminActions */
    public function testAdminActionHoldsTheLockWhileItContactsTheBank(
        string $action, array $amount, string $before, string $after, int $orderStatus
    ): void {
        $store = $this->adminStore($before);
        $calls = [];
        $this->bankAccepts($before, $after, function (string $call) use ($store, &$calls) {
            $calls[] = [$call, $store->locked];
        });

        $result = $this->ipay->$action($store, 'en-gb', 42, ...$amount);

        self::assertFalse($result['error'], $result['message']);
        self::assertSame([[$action, true]], $calls);
        self::assertSame($after, $store->payment['status']);
        self::assertSame($orderStatus, $store->orderStatus);
        self::assertFalse($store->locked);
    }

    /** @dataProvider adminActions */
    public function testAdminActionWithoutTheLockNeverReachesTheBank(
        string $action, array $amount, string $before, string $after
    ): void {
        $store = $this->adminStore($before);
        $store->lockAvailable = false;
        $calls = [];
        $this->bankAccepts($before, $after, function (string $call) use (&$calls) {
            $calls[] = $call;
        });

        $result = $this->ipay->$action($store, 'en-gb', 42, ...$amount);

        self::assertTrue($result['error']);
        self::assertSame([], $calls);
        self::assertSame($before, $store->payment['status']);
        self::assertSame([], $store->history);
    }

    private function adminStore(string $status): AdminPaymentStore
    {
        $store = new AdminPaymentStore();
        $store->payment['status'] = $status;
        $store->settings += ['statusReversed' => '7', 'statusRefunded' => '11', 'statusPartiallyRefunded' => '17'];
        return $store;
    }

    private function bankAccepts(string $before, string $after, callable $onAction): void
    {
        $status = $before;
        Bank::$lookup = function () use (&$status) {
            return $this->details($status, [
                'errorCode' => '0',
                'paymentAmountInfo' => (object) [
                    'paymentState' => $status, 'depositedAmount' => $status === 'DEPOSITED' ? 7500 : 0
                ]
            ]);
        };
        Bank::$action = function (string $call) use (&$status, $after, $onAction) {
            $onAction($call);
            $status = $after;
            $response = new ResponseModel();
            $response->fromArray(['errorCode' => '0']);
            return $response;
        };
    }

    public function testSplitRefundCallbackKeepsTheRefundsOfBothParts(): void
    {
        $this->splitPayment();
        $this->bankHolds(['card' => [7000, 3000], 'loyalty' => [1300, 700]]);

        $this->receiveCallback('REFUNDED', 1, 'loyalty');

        self::assertEquals([
            ['ipay_id' => 'card', 'amount' => 30], ['ipay_id' => 'loyalty', 'amount' => 7]
        ], $this->store->refunds);
        self::assertSame(17, $this->store->orderStatus);
    }

    public function testSplitPaymentIsRefundedOnlyWhenBothPartsAre(): void
    {
        $this->splitPayment();

        $this->bankHolds(['card' => [6000, 4000], 'loyalty' => [2000, 0]]);
        $this->receiveCallback('REFUNDED');
        self::assertSame(17, $this->store->orderStatus);

        $this->bankHolds(['card' => [6000, 4000], 'loyalty' => [0, 2000]]);
        $this->receiveCallback('REFUNDED', 1, 'loyalty');
        self::assertSame('REFUNDED', $this->store->payment['loy_status']);
        self::assertSame(17, $this->store->orderStatus);

        $this->bankHolds(['card' => [0, 10000], 'loyalty' => [0, 2000]]);
        $this->receiveCallback('REFUNDED');
        self::assertSame(11, $this->store->orderStatus);
    }

    public function testFullCardRefundLeavesTheLoyaltyPartOpen(): void
    {
        $this->splitPayment();
        $this->bankHolds(['card' => [0, 10000], 'loyalty' => [2000, 0]]);

        $this->receiveCallback('REFUNDED');

        self::assertSame('REFUNDED', $this->store->payment['status']);
        self::assertSame('DEPOSITED', $this->store->payment['loy_status']);
        self::assertSame(17, $this->store->orderStatus);
    }

    public function testAdminRefundOfTheLoyaltyPartKeepsTheCardPartOpen(): void
    {
        $this->splitPayment();
        $this->bankHolds(['card' => [10000, 3000], 'loyalty' => [2000, 0]]);
        Bank::$action = function () {
            $this->bankHolds(['card' => [10000, 3000], 'loyalty' => [0, 2000]]);
            return $this->details('REFUNDED', ['errorCode' => '0']);
        };

        $result = $this->ipay->refund($this->store, 'en-gb', 42, 20.0);

        self::assertFalse($result['error'], $result['message']);
        self::assertSame('REFUNDED', $this->store->payment['loy_status']);
        self::assertSame('DEPOSITED', $this->store->payment['status']);
        self::assertSame(17, $this->store->orderStatus);
        self::assertEqualsCanonicalizing([
            ['ipay_id' => 'card', 'amount' => 30], ['ipay_id' => 'loyalty', 'amount' => 20]
        ], $this->store->refunds);
    }

    private function splitPayment(): void
    {
        $this->store = $this->adminStore('DEPOSITED');
        $this->store->payment = array_merge($this->store->payment, ['loy_id' => 'loyalty', 'loy_status' => 'DEPOSITED']);
    }

    /** @param array $parts Money left and money refunded, in bani, for each payment id */
    private function bankHolds(array $parts): void
    {
        Bank::$lookup = function (string $ipayId) use ($parts) {
            [$left, $refunded] = $parts[$ipayId];
            return $this->details($left ? 'DEPOSITED' : 'REFUNDED', [
                'errorCode' => '0',
                'paymentAmountInfo' => (object) ['paymentState' => $left ? 'DEPOSITED' : 'REFUNDED', 'depositedAmount' => $left],
                'attributes' => [(object) ['name' => 'loyalties', 'value' => 'points:loyalty']],
                'merchantOrderParams' => [(object) ['name' => 'loyaltyAmount', 'value' => 2000]],
                'refunds' => $refunded ? [(object) ['actionCode' => '0', 'amount' => $refunded]] : []
            ]);
        };
    }
}
