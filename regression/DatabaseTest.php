<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class TestDatabase
{
    private PDO $connection;

    public function __construct()
    {
        $this->connection = new PDO(
            getenv('IPAY_TEST_DSN'), getenv('IPAY_TEST_USER'), getenv('IPAY_TEST_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    public function escape($value): string
    {
        return substr($this->connection->quote((string) $value), 1, -1);
    }

    public function query($sql)
    {
        $result = $this->connection->query($sql);
        if (!$result->columnCount()) {
            return true;
        }
        $rows = $result->fetchAll(PDO::FETCH_ASSOC);
        return (object) ['rows' => $rows, 'row' => $rows[0] ?? [], 'num_rows' => count($rows)];
    }
}

final class DatabaseTest extends TestCase
{
    private ModelExtensionPaymentBtIpay $model;

    protected function setUp(): void
    {
        if (!getenv('IPAY_TEST_DSN')) {
            self::markTestSkipped('Set IPAY_TEST_DSN, IPAY_TEST_USER and IPAY_TEST_PASSWORD for MySQL tests.');
        }
        $this->model = new ModelExtensionPaymentBtIpay();
        $this->model->db = new TestDatabase();
    }

    public function testRefreshPreservesDisabledStatusAndOwnership(): void
    {
        $this->model->db->query('CREATE TEMPORARY TABLE ' . DB_PREFIX . 'bt_ipay_cards (
            id INT AUTO_INCREMENT PRIMARY KEY, customer_id BIGINT NOT NULL, ipay_id VARCHAR(255) UNIQUE,
            expiration VARCHAR(255), cardholderName VARCHAR(255), pan VARCHAR(255),
            status VARCHAR(255), created_at TIMESTAMP
        )');
        $card = [
            'ipay_id' => 'binding', 'customer_id' => '42', 'expiration' => 'old',
            'pan' => 'encrypted', 'cardholderName' => 'name'
        ];
        $this->model->createCard($card);
        $id = (int) $this->model->getEnabledCustomerCards(42)[0]['id'];
        $this->model->saveCardStatus($id, 42, false);

        $this->model->createCard(['expiration' => 'new'] + $card);
        self::assertSame([], $this->model->getEnabledCustomerCards(42));
        $this->model->createCard(['customer_id' => '99'] + $card);
        self::assertSame([], $this->model->getCustomerCards(99));
        self::assertSame('new', $this->model->getCustomerCards(42)[0]['expiration']);
        $this->model->createCard(['futureField' => 'ignored'] + ['expiration' => 'new'] + $card);
        $cards = $this->model->getCustomerCards(42);
        self::assertCount(1, $cards);
        self::assertSame($id, (int) $cards[0]['id']);
        self::assertSame('new', $cards[0]['expiration']);
        self::assertSame('disabled', $cards[0]['status']);

        unset($card['pan']);
        $this->expectException(InvalidArgumentException::class);
        $this->model->createCard($card);
    }

    public function testTwoConnectionsSerializeOnlyTheSameOrder(): void
    {
        $other = new ModelExtensionPaymentBtIpay();
        $other->db = new TestDatabase();
        $order = random_int(1, 10000000);
        self::assertTrue($this->model->lockOrder($order));
        try {
            self::assertTrue($other->lockOrder($order + 1));
            $other->unlockOrder($order + 1);
            self::assertFalse($other->lockOrder($order));
        } finally {
            $this->model->unlockOrder($order);
        }
        self::assertTrue($other->lockOrder($order));
        $other->unlockOrder($order);
    }

    public function testRefundsReplaceOnlyTheRowsOfTheSamePayment(): void
    {
        $this->model->db->query('CREATE TEMPORARY TABLE ' . DB_PREFIX . 'bt_ipay_refunds (
            id INT AUTO_INCREMENT PRIMARY KEY, order_id BIGINT, ipay_id VARCHAR(255), amount DECIMAL(15,2)
        )');
        // Version 1.0.5 and older stored loyalty refunds under the card id.
        $this->model->db->query('INSERT INTO ' . DB_PREFIX . "bt_ipay_refunds (order_id, ipay_id, amount)
            VALUES (1, 'other', 10), (2, 'card', 7)");

        $this->model->addRefunds(2, [['ipay_id' => 'loyalty', 'amount' => 9]], ['card', 'loyalty']);

        $rows = $this->model->db->query('SELECT order_id, ipay_id, amount FROM ' . DB_PREFIX . 'bt_ipay_refunds ORDER BY id')->rows;
        self::assertEquals([
            ['order_id' => 1, 'ipay_id' => 'other', 'amount' => '10.00'],
            ['order_id' => 2, 'ipay_id' => 'loyalty', 'amount' => '9.00']
        ], $rows);
    }
}
