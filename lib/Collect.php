<?php
declare(strict_types=1);
namespace Stapleport\Billing;

use RuntimeException;
use Stapleport\Collect\Market;

require_once __DIR__ . '/Market.php';

final class Collect
{
    private const API = 'https://api.stapleport.com/v1/';
    private const MAX = '115792089237316195423570985008687907853269984665640564039457584007913129639935';

    public readonly Market $market;
    public readonly int $chain;

    public function __construct(public readonly bool $test, string $key = Market::DEFAULT_KEY)
    {
        $this->market = $test ? Market::simulation() : Market::resolve($key);
        $this->chain = $this->market->chain;
    }

    private static function ensure(bool $ok): void
    {
        if (!$ok) {
            throw new RuntimeException('Collect verification unavailable or inconsistent.');
        }
    }

    public static function valid_treasury(string $address): bool
    {
        return preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) === 1
            && !in_array(strtolower($address), [Market::ZERO, Market::simulation()->hub,
                ...array_column(Market::available(), 'token'), ...array_column(Market::available(), 'hub')], true);
    }

    private function request(string $url, ?array $body = null): array
    {
        $data = $this->http($url, $body);
        self::ensure(is_array($data) && ($url === $this->market->rpc || ($data['success'] ?? null) === true));
        return $data;
    }

    private function http(string $url, ?array $body): array
    {
        $handle = curl_init($url);
        $buffer = '';
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_USERAGENT => 'Stapleport-Collect-Billing/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        self::ensure(curl_exec($handle) === true && in_array(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), [200, 201], true));
        return json_decode($buffer, true, 32, JSON_THROW_ON_ERROR);
    }

    private function rpc(array $calls): array
    {
        $query = [];
        foreach ($calls as $id => [$method, $params]) {
            $query[] = ['id' => $id, 'method' => $method, 'params' => $params, 'jsonrpc' => '2.0'];
        }
        $items = $this->request($this->market->rpc, $query);
        self::ensure(array_is_list($items) && count($items) === count($calls));
        $results = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            self::ensure(is_int($id) && isset($calls[$id]) && !isset($results[$id])
                && ($item['jsonrpc'] ?? '') === '2.0' && !isset($item['error']) && isset($item['result']));
            $results[$id] = $item['result'];
        }
        return $results;
    }

    private static function compare(string $a, string $b): int
    {
        return (strlen($a) <=> strlen($b)) ?: strcmp($a, $b);
    }

    private static function integer(mixed $value): string
    {
        self::ensure(is_string($value) && preg_match('/^(0|[1-9][0-9]{0,77})$/D', $value)
            && self::compare($value, self::MAX) < 0);
        return $value;
    }

    private function due(string $amount): string
    {
        self::ensure(preg_match('/^(0|[1-9][0-9]{0,59})(?:\.([0-9]{1,18}))?$/D', $amount, $parts) === 1);
        self::ensure(strlen($parts[2] ?? '') <= $this->market->decimals);
        return self::integer(ltrim($parts[1] . str_pad($parts[2] ?? '', $this->market->decimals, '0'), '0'));
    }

    private static function add(string $a, string $b, int $factor = 1): string
    {
        $result = '';
        $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
            $carry += ($i >= 0 ? (int) $a[$i] * $factor : 0) + ($j >= 0 ? (int) $b[$j] : 0);
            $result = ($carry % 10) . $result;
            $carry = intdiv($carry, 10);
        }
        return $result;
    }

    private static function decode(string $hex): string
    {
        $number = '0';
        foreach (str_split($hex) as $digit) {
            $number = self::add($number, (string) hexdec($digit), 16);
        }
        return self::integer($number);
    }

    private static function word(string $hex): string
    {
        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    private function deployment(): void
    {
        $list = $this->request(self::API . 'chains?project=imputations');
        $found = 0;
        self::ensure(is_array($list['chains'] ?? null));
        foreach ($list['chains'] as $chain) {
            if (($chain['chain_id'] ?? null) === $this->chain) {
                self::ensure(($chain['source'] ?? '') === 'builtin' && ($chain['status'] ?? '') === 'active'
                    && strtolower($chain['contracts']['Imputations'] ?? '') === $this->market->hub);
                if ($this->market->token === Market::ZERO && $this->market->chain !== 78756) {
                    self::ensure(($chain['native_symbol'] ?? null) === $this->market->native
                        && ($chain['native_decimals'] ?? null) === $this->market->decimals);
                }
                $found++;
            }
        }
        self::ensure($found === 1);
    }

    private function snapshot(string $treasury, string $channel, array $saved = []): array
    {
        self::ensure(self::valid_treasury($treasury) && preg_match('/^[0-9a-f]{32}$/D', $channel));
        $this->deployment();
        $calls = [
            ['eth_chainId', []],
            ['web3_sha3', ['0x' . bin2hex($channel)]],
            ['eth_getBlockByNumber', ['finalized', false]],
        ];
        if ($saved) {
            self::ensure(preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $saved['block'] ?? '') === 1);
            $calls[] = ['eth_getBlockByNumber', [$saved['block'], false]];
        }
        $head = $this->rpc($calls);
        [$chain, $path, $header] = $head;
        $block = $header['number'] ?? '';
        $hash = $header['hash'] ?? '';
        self::ensure($chain === '0x' . dechex($this->chain) && preg_match('/^0x[a-f0-9]{64}$/D', $path)
            && preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $block)
            && preg_match('/^0x[a-f0-9]{64}$/D', $hash)
            && preg_match('/^0x[1-9a-f][0-9a-f]{0,11}$/D', $header['timestamp'] ?? ''));
        $timestamp = hexdec(substr($header['timestamp'], 2));
        self::ensure(($this->test || $timestamp >= time() - ($this->chain === 56 ? 90 : 1800)) && $timestamp <= time() + 15);
        if ($saved) {
            self::ensure(($head[3]['number'] ?? '') === $saved['block']
                && ($head[3]['hash'] ?? '') === ($saved['hash'] ?? null)
                && hexdec($block) >= hexdec($saved['block']));
        }

        $owner = self::word(strtolower(substr($treasury, 2)));
        $asset = self::word(substr($this->market->token, 2));
        $key = substr($path, 2);
        $one = self::word('1');
        $offset = self::word('20');
        $pair = self::word('40');
        $input = $owner . $pair . $one . $offset . $asset . $pair . $one . $key;
        $call = static fn(string $to, string $data) => ['eth_call', [compact('to', 'data'), $block]];
        $calls = [
            ['eth_getCode', [$this->market->hub, $block]],
            $call($this->market->hub, '0xe51a9fea'),
            $call($this->market->hub, '0xe79bd9dd' . $owner . $key),
            $call($this->market->hub, '0x25b9516b' . $input),
        ];
        if ($this->market->token !== Market::ZERO) {
            $calls[] = ['eth_getCode', [$this->market->token, $block]];
            $calls[] = $call($this->market->token, '0x313ce567');
        }
        $results = $this->rpc($calls);
        [$hubCode, $version, $account, $output] = $results;
        if ($this->market->token !== Market::ZERO) {
            self::ensure($results[5] === '0x' . self::word(dechex($this->market->decimals)));
        }
        foreach ($this->market->token === Market::ZERO ? [$hubCode] : [$hubCode, $results[4]] as $code) {
            self::ensure(preg_match('/^0x[0-9a-f]+$/D', $code) && strlen($code) % 2 === 0);
        }
        self::ensure($version === '0x' . $one
            && preg_match('/^0x0{24}[0-9a-f]{40}$/D', $account)
            && preg_match('/^0x[0-9a-f]{768}$/D', $output));
        $wallet = '0x' . substr($account, -40);
        self::ensure(self::valid_treasury($wallet) && strtolower($treasury) !== $wallet);
        $words = str_split(substr($output, 2), 64);
        self::ensure(array_slice($words, 0, 4) === [$offset, $one, $offset, $pair]
            && array_slice($words, 5, 4) === [$one, $key, $asset, substr($account, 2)]
            && $words[4] === $words[11]);
        $received = self::decode($words[11]);
        self::ensure(self::add(self::decode($words[9]), self::decode($words[10])) === $received);
        [$after] = $this->rpc([['eth_getBlockByNumber', [$block, false]]]);
        self::ensure(($after['hash'] ?? '') === $hash && ($after['number'] ?? '') === $block);
        return compact('path', 'wallet', 'received', 'block', 'hash', 'timestamp');
    }

    private function verify(array $order, string $treasury, string $channel, string $amount, array $snap): array
    {
        $id = $order['id'] ?? '';
        $created = $order['created_at']['ms'] ?? null;
        $expiry = $order['expires_at']['ms'] ?? null;
        self::ensure(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{4,40}$/D', $id)
            && ($order['channel'] ?? '') === $channel && ($order['kind'] ?? '') === 'order'
            && ($order['chain_id'] ?? null) === $this->chain && strtolower($order['treasury'] ?? '') === strtolower($treasury)
            && ($order['path'] ?? '') === $snap['path'] && strtolower($order['wallet_address'] ?? '') === $snap['wallet']
            && strtolower($order['token']['address'] ?? '') === $this->market->token
            && ($order['token']['decimals'] ?? null) === $this->market->decimals
            && ($order['token']['is_native'] ?? null) === ($this->market->token === Market::ZERO)
            && ($order['token']['symbol'] ?? null) === $this->market->symbol
            && ($order['expect_amount'] ?? null) === $this->due($amount)
            && is_int($created) && is_int($expiry) && $created > 0 && $expiry > $created && $expiry - $created <= 1800000 && $created <= (time() + 15) * 1000);
        $expires = intdiv($expiry, 1000);
        $baseline = self::integer($order['received_base'] ?? null);
        self::integer(self::add($baseline, $this->due($amount)));
        return compact('id', 'channel', 'treasury', 'amount', 'expires', 'baseline', 'created', 'expiry')
            + $this->market->binding() + ['wallet' => $snap['wallet'], 'path' => $snap['path']];
    }

    public function create(string $treasury, string $channel, string $amount): array
    {
        $this->due($amount);
        $snap = $this->snapshot($treasury, $channel);
        $data = $this->request(self::API . 'orders', [
            'kind' => 'order', 'chain_id' => $this->chain, 'token' => $this->market->token,
            'treasury' => $treasury, 'channel' => $channel, 'expect_amount' => $amount,
        ]);
        $order = $data['order'] ?? [];
        $invoice = $this->verify($order, $treasury, $channel, $amount, $snap);
        self::ensure(($order['status'] ?? '') === 'pending' && $invoice['expires'] > time()
            && $invoice['baseline'] === $snap['received']);
        return $invoice + ['block' => $snap['block'], 'hash' => $snap['hash']];
    }

    public function check(array $invoice): string
    {
        if (!array_key_exists('market', $invoice) && ($this->test || $this->market->key === Market::DEFAULT_KEY)) {
            $invoice += $this->market->binding();
        }
        foreach ($this->market->binding() as $field => $value) {
            self::ensure(($invoice[$field] ?? null) === $value);
        }
        $id = $invoice['id'] ?? '';
        self::ensure(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{4,40}$/D', $id) === 1);
        $order = $this->request(self::API . 'orders/' . $id)['order'] ?? [];
        $snap = $this->snapshot($invoice['treasury'] ?? '', $invoice['channel'] ?? '', $invoice);
        $terms = $this->verify($order, $invoice['treasury'], $invoice['channel'], $invoice['amount'] ?? '', $snap);
        foreach ($terms as $field => $value) {
            self::ensure(($invoice[$field] ?? null) === $value);
        }
        $status = $order['status'] ?? '';
        self::ensure(in_array($status, ['pending', 'funded', 'executed', 'expired'], true));
        $baseline = $terms['baseline'];
        $target = self::add($baseline, $this->due($terms['amount']));
        $received = $snap['received'];
        $late = max(time(), $snap['timestamp']) >= $terms['expires'];
        if ($status === 'expired' && !isset($order['live_received'])) {
            self::ensure($late);
            return $received === $baseline ? 'expired' : 'review';
        }
        $live = self::integer($order['live_received'] ?? null);
        foreach ([$received, $live] as $total) {
            if (self::compare($total, $baseline) < 0 || self::compare($total, $target) > 0) {
                return 'review';
            }
        }
        if ($late || $status === 'expired') {
            return $late && $received === $baseline && $live === $baseline ? 'expired' : 'review';
        }
        if ($live === $target && $received === $target) {
            self::ensure(hexdec($snap['block']) > hexdec($invoice['block']) && ($snap['timestamp'] + 1) * 1000 >= $invoice['created']);
            return $this->test ? 'simulated' : 'paid';
        }
        return $live === $baseline && $received === $baseline ? 'pending' : 'confirming';
    }
}
