<?php

declare(strict_types=1);

namespace Stapleport\Billing;

use PDO;
use Stapleport\Collect\Market;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Collect.php';

final class Checkout
{
    public const ERROR = '<p>Collect could not verify this invoice. Do not send funds. Reopen the payment method or contact the merchant if you have already paid.</p>';

    public function __construct(
        private PDO $db,
        private Collect $collect,
        private string $treasury,
        private int $gateway,
    ) {
        $this->treasury = strtolower(trim($treasury));
        if ($gateway <= 0 || !Collect::valid_treasury($this->treasury)) {
            throw new RuntimeException('Invalid gateway settings.');
        }
        try {
            $db->query('SELECT invoice_id FROM stapleport_collect WHERE 1 = 0');
            return;
        } catch (\PDOException $error) {
            if ($db->inTransaction() || !in_array($error->getCode(), ['42S02', 'HY000'], true)) {
                throw $error;
            }
        }
        $db->exec('CREATE TABLE IF NOT EXISTS stapleport_collect (
            invoice_id BIGINT PRIMARY KEY, gateway_id BIGINT NOT NULL, channel CHAR(32) NOT NULL UNIQUE,
            binding CHAR(64) NOT NULL, terms TEXT, order_id VARCHAR(40) UNIQUE,
            state VARCHAR(16) NOT NULL, checked BIGINT NOT NULL, expires BIGINT
        )');
    }

    public static function bill(int $id, int $owner, string $currency, mixed $value, string $identity): array
    {
        if ($id < 1 || $owner < 1 || !in_array($currency, ['USD', 'USDT', 'USDC', 'ETH', 'BNB'], true)
            || !is_numeric($value) || !is_finite((float) $value) || $value <= 0 || $value > 9999999999.99
            || round($value * 100) < 1 || abs($value * 100 - round($value * 100)) > 0.00001 || $identity === '') {
            throw new RuntimeException('A positive supported invoice with at most two decimals is required.');
        }
        $amount = number_format((float) $value, 2, '.', '');
        return compact('id', 'owner', 'currency', 'amount', 'identity');
    }

    private function binding(array $bill): string
    {
        $data = [$bill, $this->gateway, $this->treasury, $this->collect->chain];
        if (!$this->collect->test && $this->collect->market->key !== Market::DEFAULT_KEY) {
            $data[] = $this->collect->market->binding();
        }
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function query(string $sql, array $values): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    private function row(array $bill): array
    {
        $row = $this->query('SELECT * FROM stapleport_collect WHERE invoice_id = ?', [$bill['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$row || !hash_equals($this->binding($bill), $row['binding'])) {
            throw new RuntimeException('Invoice or gateway changed. Manual review required.');
        }
        return $row;
    }

    public function open(array $bill, callable $post): string
    {
        if (!$this->collect->test && !$this->collect->market->accepts($bill['currency'], true)) {
            throw new RuntimeException('Invoice currency does not match the configured asset.');
        }
        $insert = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $this->query("$insert INTO stapleport_collect (invoice_id, gateway_id, channel, binding, state, checked)
            VALUES (?, ?, ?, ?, 'new', 0)", [$bill['id'], $this->gateway, bin2hex(random_bytes(16)), $this->binding($bill)]);
        $row = $this->row($bill);
        if ($row['state'] === 'new') {
            $terms = $this->collect->create($this->treasury, $row['channel'], $bill['amount']);
            $this->query("UPDATE stapleport_collect SET terms = ?, order_id = ?, expires = ?, state = 'pending', checked = ?
                WHERE invoice_id = ? AND channel = ? AND state = 'new'",
                [json_encode($terms, JSON_THROW_ON_ERROR), $terms['id'], $terms['expires'], time(), $bill['id'], $row['channel']]);
        } else {
            $this->refresh($bill, $post);
        }
        $row = $this->row($bill);
        return $this->render($row['state'], json_decode($row['terms'], true, 32, JSON_THROW_ON_ERROR));
    }

    public function scan(callable $load, callable $post): int
    {
        $rows = $this->query("SELECT invoice_id FROM stapleport_collect WHERE gateway_id = ?
            AND state IN ('pending','confirming') AND checked <= ? ORDER BY checked, invoice_id LIMIT 25",
            [$this->gateway, time() - 15])->fetchAll(PDO::FETCH_COLUMN);
        $errors = 0;
        foreach ($rows as $id) {
            try {
                $this->refresh($load((int) $id), $post);
            } catch (Throwable) {
                $this->query("UPDATE stapleport_collect SET checked = ?, state = CASE WHEN expires <= ? THEN 'review' ELSE state END
                    WHERE invoice_id = ? AND state IN ('pending','confirming')",
                    [time(), time(), $id]);
                error_log('Collect could not verify invoice #' . (int) $id . '. Check invoice status, settings, API and RPC.');
                $errors++;
            }
        }
        return $errors;
    }

    private function refresh(array $bill, callable $post): void
    {
        $row = $this->row($bill);
        $id = $bill['id'];
        if (!in_array($row['state'], ['pending', 'confirming'], true) || time() - (int) $row['checked'] < 15) {
            return;
        }
        $terms = json_decode($row['terms'], true, 32, JSON_THROW_ON_ERROR);
        if ($terms['channel'] !== $row['channel'] || $terms['id'] !== $row['order_id']
            || $terms['amount'] !== $bill['amount'] || $terms['treasury'] !== $this->treasury) {
            throw new RuntimeException('Order mismatch.');
        }
        $state = $this->collect->check($terms);
        if ($state === 'paid' && ($this->collect->test || $terms['chain'] !== $this->collect->chain || time() >= $terms['expires'])) {
            $state = 'review';
        }
        $changed = $this->query("UPDATE stapleport_collect SET state = ?, checked = ?
            WHERE invoice_id = ? AND channel = ? AND checked = ? AND state = ?",
            [$state === 'paid' ? 'posting' : $state, time(), $id, $row['channel'], $row['checked'], $row['state']]);
        if ($state !== 'paid' || $changed->rowCount() !== 1) {
            return;
        }
        $result = 'review';
        try {
            $post($bill, 'collect-' . $this->collect->chain . '-' . $terms['id'], $terms['expires']);
            $result = 'paid';
        } finally {
            $this->query("UPDATE stapleport_collect SET state = ? WHERE invoice_id = ? AND state = 'posting'", [$result, $id]);
        }
    }

    private function render(string $state, array $terms): string
    {
        $test = $this->collect->test;
        $heading = $test ? 'SP testnet · 78756 · Simulation only' : htmlspecialchars($this->collect->market->label());
        $message = match ($state) {
            'paid' => 'Payment confirmed. Reload your invoice.',
            'simulated' => 'Test transfer confirmed. This invoice stays unpaid. No service will be delivered.',
            'posting', 'confirming' => 'Transfer detected. Do not send again. Reopen this payment method to check confirmation.',
            'expired' => 'This address has expired. Do not send funds. Contact the merchant.',
            'pending' => $terms['expires'] > time() ? null : 'Payment window closed. Contact the merchant.',
            default => 'Manual review required. Do not send funds. Contact the merchant.',
        };
        $html = '<section><h3>' . $heading . '</h3><p>Collect order ' . htmlspecialchars($terms['id']) . '</p>';
        if ($message !== null) {
            return $html . '<p>' . $message . '</p></section>';
        }
        $asset = $test ? 'test USDSP' : htmlspecialchars($this->collect->market->symbol);
        $note = $test
            ? 'No real payment or delivery. <a href="https://collect.stapleport.com/?env=test#/decentralized/quick" target="_blank" rel="noopener noreferrer">Open the faucet</a>, select chain 78756, connect your test wallet and claim USDSP.'
            : 'Pay network fees separately in ' . htmlspecialchars($this->collect->market->native)
                . ($this->collect->market->token === Market::ZERO ? '.' : '. Token contract: <code>'
                . htmlspecialchars($this->collect->market->token) . '</code>. USD invoices use 1:1 pricing.');
        return $html . '<p>' . $note . '</p><p>Send exactly <strong>' . htmlspecialchars($terms['amount']) . ' ' . $asset
            . '</strong> once to</p><code style="overflow-wrap:anywhere">' . htmlspecialchars($terms['wallet'])
            . '</code><p>Confirmation required before ' . gmdate('Y-m-d H:i:s', $terms['expires'])
            . ' UTC. Allow time for finality. After sending, reopen this payment method to check. Never pay twice.</p></section>';
    }
}
