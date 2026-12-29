# Stapleport Collect for FOSSBilling

For FOSSBilling 0.8.9, PHP 8.3+, cURL and MySQL or MariaDB. Back up your database. The plugin creates the table `stapleport_collect` when first used.

1. Install via the extension directory only. Do not combine with the manual gateway. Check for `library/Payment/Adapter/Stapleportcollect/Stapleportcollect.php`.
2. Install Stapleportcollect in Payment Gateways, enable one-time payments and turn on Test mode before enabling the gateway. Enter a public EVM treasury address you control. Never enter a private key or recovery phrase.
3. Run `php library/Payment/Adapter/Stapleportcollect/lib/check.php` every minute as the app user from the application root. Use your scheduler's overlap protection. Monitor nonzero exits and PHP logs. Keep the regular FOSSBilling cron active for service tasks.
4. Use an approved, unpaid service invoice. Deposits and automatic subscriptions are unsupported. After the simulation, turn off Test mode and use a fresh invoice for live payments.

## Payment terms

Use the live market setting to select the network and asset. Existing installations default to `56:USDT`. Other BSC assets include `56:USDC` and `56:BNB`. Positive invoices have at most two decimal places. Pay in the invoice currency, or accept 1 USDC or USDT per billed USD. ETH and BNB invoices require matching currencies. There is no exchange-rate feed.

Base (8453), Arbitrum (42161) and Ethereum (1) are candidate markets for ETH and USDC, plus USDT on Arbitrum and Ethereum. After deployment, define the independently verified hub in the server bootstrap as `STAPLEPORT_COLLECT_HUB_<chainId>` for both web and CLI. Use a key such as `8453:USDC`. Missing deployments or mismatched registry entries block payment. Allow time for finalized confirmation before the deadline. Resolve open invoices before changing settings.

Test mode uses native USDSP on SP testnet 78756. Open the [faucet](https://collect.stapleport.com/?env=test#/decentralized/quick), choose SP testnet 78756, connect a test wallet and claim USDSP. Send the displayed amount from that wallet. Reopen the gateway to check confirmation. Simulated payments always leave the invoice unpaid.

Each invoice has one Collect order. Keep the gateway, treasury, amount and invoice unchanged. Reopening the gateway also checks payment after 15 seconds. The server checks the Collect API and finalized chain independently. Both must show the exact increase over the stored baseline before expiry. Payment confirmation and collection to your treasury are separate steps. Check collection in [Collect](https://collect.stapleport.com/). Automatic collection is subject to eligibility.

## Reconciliation

Monitor `stapleport_collect` by invoice ID. For expired orders, missing confirmations, changed invoices, excess or partial transfers, or rows stuck in `posting` or `review`, suspend further payment attempts. Compare the order, destination, network, asset, amount, baseline and finalized receipts with the billing ledger before manual action. Never ask a buyer to pay twice. Keep this table when updating or removing the gateway. Refunds are manual. Do not configure a browser callback or IPN.

The plugin sends the treasury, amount, asset, chain and random channel to the Collect API. It reads chain data through the selected network's BNB Chain, PublicNode, Arbitrum or Stapleport RPC. Ensure outbound HTTPS access, accurate system time and sufficient API capacity for your traffic. Use separate databases for different applications.

## Support

For help with setup or a test payment, please email [agent@stapleport.com](mailto:agent@stapleport.com) first. For general questions, you can also use `/ask` in [Collect support on Discord](https://discord.gg/R2mCNM9GgT). Keep keys, checkout links and customer details private.

## License

Copyright Stapleport. All rights reserved. You may install and use this plugin free of charge for your own services. Redistribution is prohibited. Network and sweep fees may apply.
