<?php

declare(strict_types=1);

use Stapleport\Billing\Checkout;
use Stapleport\Billing\Collect;

require_once __DIR__ . '/lib/Checkout.php';

final class Payment_Adapter_Stapleportcollect
{
    private Pimple\Container $di;

    public function __construct(private array $config)
    {
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public static function getConfig(): array
    {
        return [
            'can_load_in_iframe' => true,
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'Accept a configured EVM asset. USD invoices use 1:1 stablecoin pricing. Test mode uses USDSP on SP 78756 and leaves invoices unpaid.',
            'form' => [
                'market' => ['text', ['label' => 'Live chain ID and asset (default 56:USDT, e.g. 56:USDC)', 'required' => false]],
                'treasury' => ['text', ['label' => 'Your public EVM treasury address', 'required' => true]],
            ],
        ];
    }

    private function checkout(): Checkout
    {
        $test = match ($this->config['test_mode'] ?? null) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => throw new RuntimeException('Select test or live mode.'),
        };
        return new Checkout($this->di['pdo'], new Collect($test, trim((string) ($this->config['market'] ?? '')) ?: '56:USDT'), (string) ($this->config['treasury'] ?? ''), (int) $this->config['gateway_id']);
    }

    private function bill(int $id): array
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $id);
        $service = $this->di['mod_service']('Invoice');
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID || !$invoice->approved || $service->isInvoiceTypeDeposit($invoice)) {
            throw new RuntimeException('An approved, unpaid service invoice is required.');
        }
        return Checkout::bill($id, (int) $invoice->client_id, $invoice->currency, $service->getTotalWithTax($invoice), (string) $invoice->hash);
    }

    public function getHtml(FOSSBilling\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        try {
            return $subscription ? Checkout::ERROR : $this->checkout()->open($this->bill($invoice_id), $this->post(...));
        } catch (Throwable) {
            return Checkout::ERROR;
        }
    }

    private function post(array $bill, string $reference, int $expires): void
    {
        $db = $this->di['db'];
        $pdo = $this->di['pdo'];
        $id = $bill['id'];
        $gateway = (int) $this->config['gateway_id'];
        $lock = 'fb:credit_payment:client:' . $bill['owner'];
        $conn = $this->di['dbal'];
        if ((int) $conn->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
            throw new RuntimeException('Payment lock unavailable.');
        }
        try {
            $db->transaction(function () use ($pdo, $db, $gateway, $id, $reference, $bill, $expires) {
                $query = $pdo->prepare('SELECT status FROM invoice WHERE id = ? FOR UPDATE');
                $query->execute([$id]);
                if ($query->fetchColumn() !== Model_Invoice::STATUS_UNPAID || $this->config['test_mode']
                    || $this->bill($id) !== $bill || time() >= $expires
                    || $db->findOne('Transaction', 'gateway_id = ? AND txn_id = ?', [$gateway, $reference])) {
                    throw new RuntimeException('Payment needs review.');
                }
                $query->closeCursor();
                $invoice = $db->getExistingModelById('Invoice', $id);
                $invoice->gateway_id = $gateway;
                $tx = $db->dispense('Transaction');
                $tx->invoice_id = $id;
                $tx->gateway_id = $gateway;
                $tx->txn_id = $reference;
                $tx->txn_status = 'confirmed';
                $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
                $tx->status = Model_Transaction::STATUS_PROCESSED;
                $tx->amount = $bill['amount'];
                $tx->currency = $bill['currency'];
                $tx->created_at = $tx->updated_at = date('Y-m-d H:i:s');
                $db->store($tx);
                if (!$this->di['mod_service']('Invoice')->markAsPaid($invoice, false, false, true)) {
                    throw new RuntimeException('Could not mark invoice paid.');
                }
            });
        } finally {
            $conn->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        $this->di['events_manager']->fire(['event' => 'onAfterAdminInvoicePaymentReceived', 'params' => ['id' => $id]]);
    }

    public function scan(): int
    {
        return $this->checkout()->scan($this->bill(...), $this->post(...));
    }

    public function isIpnValid(array $data): bool
    {
        return false;
    }

    public function processTransaction(FOSSBilling\Api\Proxy $api_admin, int $id, array $data, int $gateway_id): never
    {
        throw new Payment_Exception('Collect does not accept payment callbacks.');
    }
}
