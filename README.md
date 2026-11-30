# ApkXchange: USDC on Stellar

Stellar Buildathon 2026, Ghana.

I'm William Apelekey, founder of ApkXchange. We run a gift card and wallet app in Ghana. Our customers buy and sell gift cards, keep a cedi wallet and cash out to Mobile Money.

For this buildathon we added USDC on Stellar to the app as an on-ramp and off-ramp between cedis and dollars. It runs on Stellar testnet with Circle's testnet USDC, inside our real app and backend.

## On-ramp: cedis to USDC

A customer turns their cedi balance into USDC and sends it to their own Stellar wallet. They top up the cedi balance with Mobile Money, as they already do today.

Before anything moves, we check the address: the account has to exist, hold a USDC trustline and be authorised. Then we convert the cedis at the day's rate, sign the payment, submit it and confirm it on Horizon.

## Off-ramp: spend USDC

A customer pays for a gift card with USDC from any Stellar wallet. The app shows the amount, our address, a memo for the order and a QR code. We find the payment on Horizon by memo, asset and amount, mark the order paid and deliver the code.

## For freelancers

Freelancers paid by clients abroad need a way to turn dollars into cedis without a trader in the middle. That's our next step: receive USDC on Stellar into the ApkXchange wallet and withdraw cedis to Mobile Money. The wallet, the conversion and the Mobile Money payouts already run in the app. Accepting the Stellar deposit is what's left.

## Proven on testnet

The two from 30 November are the ones in the demo video.

| Date | Flow | Amount | Transaction |
|---|---|---|---|
| 30 Nov | Off-ramp: $10 gift card paid in USDC (memo `APK-49384-KFBU`), code delivered | 11.00 USDC | [`1c1697a6…3db3cc`](https://stellar.expert/explorer/testnet/tx/1c1697a6db6a2a40ddd7a9e72fa0c1deb96b80a9e4de6bdb7a5ab76d293db3cc) |
| 30 Nov | On-ramp: ₵30 turned into USDC and sent to the customer's wallet | 2.50 USDC | [`60132d2d…578fd2`](https://stellar.expert/explorer/testnet/tx/60132d2d0e32d768e490df0ab978fd3eed875673aa181eaeffa1956c99578fd2) |
| 24 Nov | Off-ramp: gift card paid in USDC (memo `APK-49336-VNCM`) | 7.50 USDC | [`8e677538…7cd5`](https://stellar.expert/explorer/testnet/tx/8e67753887edf87426b2b0be4770bcbc4c0d29c70335ff3d601ad1464a847cd5) |
| 24 Nov | USDC withdrawal to the customer's wallet | 2.00 USDC | [`155c7cb4…5fe0`](https://stellar.expert/explorer/testnet/tx/155c7cb49a4030c3a80d8dcae02ed9912d809844fc4544938019e86e653a5fe0) |

Testnet accounts:
- Receiving: [`GDHTIEIF…NAUIU`](https://stellar.expert/explorer/testnet/account/GDHTIEIF7O5CDSKTKXRTNLMZ6PYDYFVWQCIBAIV3BFHOD5QT5ZLNAUIU)
- Payout: [`GA2DP432…CVARW3`](https://stellar.expert/explorer/testnet/account/GA2DP432D2YHIC2TJQBTY5H6SGGSACB3KVBCGIASUF5WGVOEYSCVARW3)

## Demo video

_(link added at submission)_

## What we use from Stellar

- USDC (Circle) as a Stellar asset. Testnet issuer `GBBD47IF…LLFLA5`.
- Trustline and authorisation checks before we send.
- Memos: one per order for payments in, and optional on payouts for exchange deposits.
- SEP-7 `web+stellar:pay` links for the QR code and the "Open in Stellar Wallet" button.
- Horizon to find payments, check accounts, submit transactions and confirm them.
- Transactions built and signed in PHP. We wrote the XDR encoding ourselves and sign with libsodium (ed25519), with no SDK. The output matches `@stellar/stellar-sdk` 13.3.0 byte for byte on the test vectors in `StellarUsdcPayoutTest`.

## How it works

```
On-ramp
  App ──POST /api/wallet/stellar/cash-out (PIN + 2FA)──▶ StellarWalletController
      └─ check the address (exists, trustline, authorised) before converting
      └─ cedis → USDC at the day's rate, then a USDC withdrawal on network STELLAR
  wallet:process-withdrawals ──▶ StellarUsdcWithdrawalProcessor
      └─ StellarUsdcPayout: next sequence, 120 s time bound, sign, submit
      └─ confirm on Horizon: from, to, issuer, amount and memo must match
      └─ on a timeout, look the hash up; never send again while it could still land

Off-ramp
  App ──POST /api/stellar/payment/{order}──▶ StellarPaymentController
      └─ StellarUsdcPayIn: USDC quote, memo APK-{order}-{code}
  Customer wallet ──USDC + memo──▶ our receiving account
  stellar:match-payments (every minute) and the app's own polling
      └─ Horizon /accounts/{receiving}/payments?join=transactions
      └─ match memo, asset and amount; refuse reused hashes; flag underpayments
      └─ order paid, code delivered
```

## What's in this repo

The Stellar part of our codebase (Laravel backend and Flutter app). The rest of the platform (wallet ledger, orders, KYC, Mobile Money) stays private.

```
backend/
  config/stellar.php                                  switches, Horizon, USDC issuer, accounts
  config/crypto_networks.stellar-excerpt.php          Stellar as a USDC network in our registry
  routes/stellar.php                                  API routes
  app/Services/Stellar/StellarTransaction.php         XDR payment builder and ed25519 signing
  app/Services/Stellar/StellarUsdcPayIn.php           quote, memo, Horizon matching
  app/Services/Stellar/StellarUsdcPayout.php          recipient checks, send, confirm
  app/Services/Withdrawals/Processors/StellarUsdcWithdrawalProcessor.php
  app/Http/Controllers/Api/StellarPaymentController.php
  app/Http/Controllers/Api/StellarWalletController.php
  app/Console/Commands/MatchStellarPayments.php
  tests/Feature/StellarUsdcPayInTest.php
  tests/Feature/StellarUsdcPayoutTest.php
  tests/Feature/StellarWithdrawalFlowTest.php
app/
  lib/stellar_screens.dart                            Pay with USDC screen, cash-out sheet, API calls
```

The tests run inside our full backend: 17 Stellar tests, all passing. The secret seed in the tests is a dummy value, not a real account.

## Safety

- Testnet only. Every switch starts off (`STELLAR_PAYIN_ENABLED`, `STELLAR_PAYOUT_ENABLED`, `CRYPTO_USDC_STELLAR_WITHDRAWALS`).
- The signing key lives only in the server's settings. It's never logged, and it's wiped from memory after signing.
- We check the address before converting any cedis, so a bad address never leaves a customer holding USDC they can't send.
- Stellar payouts go through the same controls as every ApkXchange withdrawal: wallet PIN, 2FA, admin approval, limits and an emergency halt.
- A memo longer than Stellar's 28 bytes is refused, never cut short.

## What's next

1. Freelancer cash-out: USDC on Stellar into the wallet, cedis out to Mobile Money.
2. Mainnet USDC, with production signing and reconciliation.
3. Escrow on Stellar for P2P trades.
4. More African corridors, with local mobile money on each side.

## Team

William Apelekey, founder. Jefferey Ashitey, CTO.
