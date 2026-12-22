<?php
class ModelExtensionPaymentBtIpay extends Model
{

	public const CARD_STATUS_ENABLED = "enabled";
	public const CARD_STATUS_DISABLED = "disabled";
	public const CONFIG_KEY = "payment_bt_ipay";
	public function getMethod($address, $total)
	{


		if ($this->getConfig('enabled') === "1") {
			return array(
				'code' => 'bt_ipay',
				'title' => $this->getConfig('title'),
				'terms' => '',
				'sort_order' => $this->config->get('sort_order')
			);
		}
	}

	/**
	 * Get config value,
	 * If no custom config is present for this store use the value from store = 0
	 *
	 * @param string $code
	 *
	 * @return mixed
	 */
	public function getConfig(string $code)
	{
		$storeId = $this->config->get('config_store_id');

		$this->load->model('setting/setting');

		$useMasterConfig = $this->model_setting_setting->getSettingValue(self::CONFIG_KEY . "_customStoreConfig", $storeId) !== "1";

		if ($useMasterConfig && $storeId != 0) {
			$storeId = 0;
		}
		return $this->model_setting_setting->getSettingValue(
			self::CONFIG_KEY . "_" . $code,
			$storeId
		);
	}

	public function isCofEnabled(): bool
	{
		return $this->getConfig("cofEnabled") === "1";
	}

	public function isAuthorize(): bool
	{
		return $this->getConfig('paymentFlow') === 'authorize';
	}

	
	/**
	 * Save a card, or refresh the stored one when its ipay_id is already known.
	 */
	public function createCard(array $cardData)
	{
		if (!isset($cardData['customer_id'], $cardData['ipay_id'], $cardData['expiration'], $cardData['cardholderName'], $cardData['pan'])) {
			throw new InvalidArgumentException('Incomplete card details');
		}

		$customerId = (int) $cardData['customer_id'];
		$ipayId = $this->db->escape($cardData['ipay_id']);
		$expiration = $this->db->escape($cardData['expiration']);
		$name = $this->db->escape($cardData['cardholderName']);
		$pan = $this->db->escape($cardData['pan']);

		$this->db->query(
			"INSERT INTO `" . DB_PREFIX . "bt_ipay_cards`
				(`customer_id`, `ipay_id`, `expiration`, `cardholderName`, `pan`, `status`, `created_at`)
			 VALUES (" . $customerId . ", '" . $ipayId . "', '" . $expiration . "', '" . $name . "', '" . $pan . "', '" . self::CARD_STATUS_ENABLED . "', NOW())
			 ON DUPLICATE KEY UPDATE
				`expiration` = IF(`customer_id` = " . $customerId . ", '" . $expiration . "', `expiration`),
				`cardholderName` = IF(`customer_id` = " . $customerId . ", '" . $name . "', `cardholderName`),
				`pan` = IF(`customer_id` = " . $customerId . ", '" . $pan . "', `pan`)"
		);
	}

	public function deleteCardById(int $id, int $customerId): bool
	{
		return $this->db->query("DELETE FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" . $this->db->escape($id) . "' AND `customer_id` = '" . $customerId . "'");
	}

	public function cardExists(string $ipayCardId): bool
	{
		$qry = $this->db->query("SELECT `id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `ipay_id` = '" .  $this->db->escape($ipayCardId) . "'");

		return $qry->num_rows > 0;
		
	}

	public function getPartialRefundStatus(): int
    {
        $qry = $this->db->query(
            "SELECT `order_status_id` FROM `" . DB_PREFIX . "order_status` WHERE `name` = 'Partially Refunded'"
        );

        if ($qry->num_rows === 0 || !isset($qry->row["order_status_id"])) {
            return 2;
        }

        return intval($qry->row["order_status_id"]);
    }

	public function getCustomerCards(int $customerId):array 
	{
		$qry = $this->db->query("SELECT `id`, `expiration`, `cardholderName`, `pan`, `status` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `customer_id` = '" .  $this->db->escape($customerId) . "'");

		if ($qry->num_rows > 0) {
			return $qry->rows;
		}
		return [];
	}

	public function getEnabledCustomerCards(int $customerId):array 
	{
		$qry = $this->db->query("SELECT `id`, `expiration`, `cardholderName`, `pan`, `status` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `customer_id` = '" .  $this->db->escape($customerId) . "' AND `status` = 'enabled'");

		if ($qry->num_rows > 0) {
			return $qry->rows;
		}
		return [];
	}

	public function getCardById(int $cardId, int $customerId): array
	{
		$qry = $this->db->query("SELECT `ipay_id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" .  $this->db->escape($cardId) . "' AND `customer_id` = '" . $customerId . "' AND `status` = 'enabled'");

		if ($qry->num_rows > 0) {
			return $qry->row;
		}
		return [];
	}

	public function saveCardStatus(int $cardId, int $customerId, bool $enable): bool
	{
		$status = $enable ? 'enabled': 'disabled';
		return $this->db->query("UPDATE `" . DB_PREFIX . "bt_ipay_cards` SET `status` = '" .  $this->db->escape($status) . "' WHERE `id` = '" . $this->db->escape($cardId) . "' AND `customer_id` = '" .  $this->db->escape($customerId) . "'");
	}


	public function getCardIpayId(int $id, int $customerId): ?string
	{
		$qry = $this->db->query("SELECT `ipay_id` FROM `" . DB_PREFIX . "bt_ipay_cards` WHERE `id` = '" . $id . "' AND `customer_id` = '" . $customerId . "' LIMIT 1");

		if ($qry->num_rows && isset($qry->row["ipay_id"]) && is_string($qry->row["ipay_id"])) {
			return $qry->row["ipay_id"];
		}
		return null;
	}


	public function createPayment(string $ipayId, int $orderId)
	{
		$dataString = implode(",", [
			"'" . $this->db->escape($orderId) . "'",
			"'" . $this->db->escape($ipayId) . "'",
			"'CREATED'"
		]);
		$this->db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_payments` ( `order_id`, `ipay_id`, `status`, `created_at`) VALUES (" . $dataString . ", NOW())");
	}

	public function updatePayment(string $ipayId, array $data )
	{
		$this->db->query("UPDATE `" . DB_PREFIX . "bt_ipay_payments` SET " . $this->formatUpdateValues($data) . " WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "'");
	}


	public function updatePaymentStatus(string $ipayId, string $status)
    {
        $this->updatePayment($ipayId, ["status" => $status]);
    }

    public function updateLoyStatus(string $ipayId, string $status)
    {
        $this->updatePayment($ipayId, ["loy_status" => $status]);
    }

    public function updatePaymentStatusAndAmount(string $ipayId, string $status, float $amount)
    {
        $this->updatePayment($ipayId, ["status" => $status, "amount" => $amount]);
    }

    public function updateLoyStatusAndAmount(string $ipayId, string $status, float $amount)
    {
        $this->updatePayment($ipayId, ["loy_status" => $status, "loy_amount" => $amount]);
    }

	public function getPaymentByiPayId(string $ipayId): ?array
	{
		$qry = $this->db->query("SELECT `order_id`, `ipay_id`, `loy_id`, `status`, `loy_status` FROM `" . DB_PREFIX . "bt_ipay_payments` WHERE `ipay_id` = '" . $this->db->escape($ipayId) . "' OR `loy_id` = '" . $this->db->escape($ipayId) . "' LIMIT 1");

		if ($qry->num_rows && isset($qry->row["order_id"]) && is_scalar($qry->row["order_id"])) {
			return$qry->row;
		}
		return null;
	}

	/**
	 * Replace the stored refunds of the given payment ids.
	 */
	public function addRefunds(int $orderId, array $refunds, array $ipayIds)
    {

        $newRefunds = [];

        $keys = [];
        foreach ($refunds as $refund) {
            $values = array_merge(
                $refund,
                ["order_id" => $orderId]
            );
            $newRefunds[] = "(".$this->formatValuesForInsert($values).")";

            if (count($keys) === 0 ) {
                $keys = array_keys($values);
            }
        }

        $keys = implode(
			",",
			array_map(
				function ($key) {
					return "`" . $key . "`";
				},
				$keys
			)
		);

        if (count($newRefunds) === 0)
        {
            return;
        }

        $this->db->query("DELETE FROM `" . DB_PREFIX . "bt_ipay_refunds` WHERE `ipay_id` IN (" . $this->formatValuesForInsert($ipayIds) . ")");
		
        $dataString = implode("," , $newRefunds);
		$this->db->query("INSERT INTO `" . DB_PREFIX . "bt_ipay_refunds` ( " . $keys . ") VALUES ".$dataString);

    }

	private function formatValuesForInsert(array $data)
    {
        return implode(
			",",
			array_map(function ($field) {
				return "'" . $this->db->escape($field) . "'";
			}, $data)
		);
    }

	/**
	 * Format array values for update
	 *
	 * @param array $values
	 *
	 * @return string
	 */
	private function formatUpdateValues(array $values): string
	{
		$data = [];
		foreach ($values as $key => $value) {
			if (is_string($key)) {
				$data[] = "`".$key."` = '" . $this->db->escape($value) . "'";
			}
		}
		return implode(",",$data);
	}

	public function getOrder(int $orderId)
	{
        $this->load->model('checkout/order');
		return $this->model_checkout_order->getOrder($orderId);
	}

	/**
	 * Take the per-order lock that serializes status changes.
	 *
	 * @return bool False when the lock was not obtained in time
	 */
	public function lockOrder(int $orderId): bool
	{
		$qry = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->getOrderLockName($orderId)) . "', 10) AS `locked`");
		return (int) $qry->row['locked'] === 1;
	}

	public function unlockOrder(int $orderId): void
	{
		$this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->getOrderLockName($orderId)) . "')");
	}

	/**
	 * MySQL locks are server-wide and limited to 64 characters, so hash the shop's database and prefix.
	 */
	private function getOrderLockName(int $orderId): string
	{
		return 'bt_ipay_' . md5(DB_DATABASE . '|' . DB_PREFIX . '|' . $orderId);
	}

	public function addOrderHistory($order_id, $order_status_id, $comment = '')
	{
		$this->load->model('checkout/order');
		return $this->model_checkout_order->addOrderHistory($order_id, $order_status_id, $comment);
	}

	public function getCurrency(): string
	{
		return $this->session->data['currency'];
	}

	public function getOrderTotal(): float
	{
		$this->load->model('checkout/order');
		$totals = $this->model_checkout_order->getOrderTotals($this->session->data['order_id']);

		$totalAmount = 0;

		foreach($totals as $total) {
			if (isset($total['code']) && $total['code'] === 'total') {
				$totalAmount = $total['value'];
			}
		}

		return $this->currency->convert(
			floatval($totalAmount),
			$this->config->get('config_currency'),
			$this->session->data['currency']
		);
	}
}
