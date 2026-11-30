<?php

// Excerpt from config/crypto_networks.php: the Stellar entries.
// $flag reads a boolean env switch.

// assets.USDC.networks:
                // USDC on Stellar (Buildathon, Nov 2026): testnet payouts only,
                // sent by ApkXchange's own Stellar account, not Cobo.
                'STELLAR' => [
                    'decimals' => 7,
                    'deposits_enabled' => false,
                    'withdrawals_enabled' => $flag('CRYPTO_USDC_STELLAR_WITHDRAWALS'),
                    'minimum_withdrawal' => env('CRYPTO_USDC_STELLAR_MIN_WITHDRAWAL', '1'),
                    'withdrawal_fee' => env('CRYPTO_USDC_STELLAR_WITHDRAWAL_FEE', '0'),
                ],

// chains:
        // Stellar (Buildathon, Nov 2026). Carries USDC only; see config/stellar.php.
        'STELLAR' => [
            'name' => 'Stellar',
            'label' => env('STELLAR_NETWORK', 'testnet') === 'public' ? 'Stellar' : 'Stellar testnet',
            'token_contract' => '',
            'decimals' => 7,
            'address_pattern' => '/^G[A-Z2-7]{55}$/',
            'address_hint' => 'Starts with G, 56 characters',
            'hash_pattern' => '/^[a-f0-9]{64}$/',
            'confirmations' => 1,
            'arrival' => 'About 5 seconds',
            'explorer_tx' => rtrim(env('STELLAR_EXPLORER_TX_URL', 'https://stellar.expert/explorer/testnet/tx/'), '/').'/{hash}',
            'memo_supported' => true,
            'deposits_enabled' => false,
            'withdrawals_enabled' => false,
            'minimum_deposit' => null,
            'minimum_withdrawal' => null,
            'withdrawal_fee' => '0',
        ],
