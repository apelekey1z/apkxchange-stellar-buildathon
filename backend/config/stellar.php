<?php

/*
 * USDC on Stellar (Stellar Buildathon, Nov 2026). Testnet only for now.
 *
 * Pay-in: customers pay for gift cards in USDC with an order memo; the
 * payment is found on Horizon by memo + asset + amount.
 * Pay-out: sell payouts / withdrawals sent as USDC to a Stellar address.
 *
 * Everything is off unless switched on. Mainnet, escrow (Trustless Work) and
 * the Stellar Disbursement Platform are SCF #46 work, not this.
 */

return [
    'network' => env('STELLAR_NETWORK', 'testnet'),

    'horizon_url' => env('STELLAR_HORIZON_URL', 'https://horizon-testnet.stellar.org'),

    'explorer_tx_url' => env('STELLAR_EXPLORER_TX_URL', 'https://stellar.expert/explorer/testnet/tx/'),

    // Circle's testnet USDC issuer by default.
    'usdc' => [
        'code' => 'USDC',
        'issuer' => env('STELLAR_USDC_ISSUER', 'GBBD47IF6LWK7P7MDEVSCWR7DPUWV3NY3DTQEVFL4NAT4AQH3ZLLFLA5'),
    ],

    'payin' => [
        'enabled' => (bool) env('STELLAR_PAYIN_ENABLED', false),
        // ApkXchange's receiving account (public key only).
        'account' => env('STELLAR_RECEIVING_ACCOUNT'),
        'memo_prefix' => env('STELLAR_PAYIN_MEMO_PREFIX', 'APK'),
        // How long the quoted USDC amount is shown as valid.
        'quote_minutes' => (int) env('STELLAR_PAYIN_QUOTE_MINUTES', 30),
        // Payments to look back through on each check.
        'lookback' => 200,
    ],

    'payout' => [
        'enabled' => (bool) env('STELLAR_PAYOUT_ENABLED', false),
        // Testnet payout account secret (S...). Server .env only; never logged.
        'secret' => env('STELLAR_PAYOUT_SECRET'),
        // Highest fee per transaction, in stroops (100 = the minimum).
        'max_fee' => (int) env('STELLAR_PAYOUT_MAX_FEE', 1000),
    ],
];
