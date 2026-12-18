<?php

declare(strict_types=1);

namespace Stapleport\Collect;

use RuntimeException;

final class Market
{
    public const DEFAULT_KEY = '56:USDT';
    public const ZERO = '0x0000000000000000000000000000000000000000';

    private function __construct(
        public readonly string $key,
        public readonly int $chain,
        public readonly string $name,
        public readonly string $native,
        public readonly string $symbol,
        public readonly string $token,
        public readonly int $decimals,
        public readonly string $hub,
        public readonly string $rpc,
    ) {}

    public static function available(): array
    {
        static $map = null;
        if ($map !== null) {
            return $map;
        }
        $result = [];
        $markets = json_decode(file_get_contents(__DIR__ . '/collect-markets.json'), true, 16, JSON_THROW_ON_ERROR);
        foreach ($markets as $chain => $market) {
            $constant = 'STAPLEPORT_COLLECT_HUB_' . $chain;
            $hub = $chain === 56 ? '0x16c171e909c29d86267150f004bdd26a6b0d2743'
                : (defined($constant) ? constant($constant) : null);
            if (!is_string($hub) || !preg_match('/^0x[a-fA-F0-9]{40}$/D', $hub) || $hub === self::ZERO) {
                continue;
            }
            $rpc = match ($chain) {
                56 => 'https://bsc-dataseed.bnbchain.org',
                8453 => 'https://base-rpc.publicnode.com',
                default => $market['rpc'],
            };
            $tokens = $market['tokens'];
            $tokens[] = ['address' => self::ZERO, 'symbol' => $market['native'], 'decimals' => 18];
            foreach ($tokens as $token) {
                $key = $chain . ':' . $token['symbol'];
                if (strtolower($hub) === strtolower($token['address'])) {
                    throw new RuntimeException('Invalid Collect deployment.');
                }
                $result[$key] = new self($key, $chain, $market['name'], $market['native'], $token['symbol'],
                    strtolower($token['address']), $token['decimals'], strtolower($hub), $rpc);
            }
        }
        return $map = $result;
    }

    public static function resolve(string $key = self::DEFAULT_KEY): self
    {
        return self::available()[$key] ?? throw new RuntimeException('Unsupported or unconfigured Collect market.');
    }

    public static function simulation(): self
    {
        return new self('78756:USDSP', 78756, 'SP Testnet', 'USDSP', 'USDSP', self::ZERO, 18,
            '0xc8e7104416d30bd58782d373ec59b4d4066fc8f1', 'https://rpc-test.stapleport.com');
    }

    public function accepts(string $currency, bool $parity): bool
    {
        return $currency === $this->symbol
            || ($currency === 'USD' && $parity && in_array($this->symbol, ['USDC', 'USDT'], true));
    }

    public function binding(): array
    {
        return ['market' => $this->key, 'chain' => $this->chain, 'token' => $this->token,
            'decimals' => $this->decimals, 'symbol' => $this->symbol, 'hub' => $this->hub];
    }

    public function label(): string
    {
        return $this->name . ' · ' . $this->chain . ' · ' . $this->symbol . ($this->chain === 56 && $this->token !== self::ZERO ? ' (BEP-20)' : '');
    }
}
