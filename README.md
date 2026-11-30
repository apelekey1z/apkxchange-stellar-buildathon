# ApkXchange: USDC on Stellar

**Stellar Buildathon 2026 (Ghana)**

ApkXchange is a gift-card and stablecoin trading app based in Ghana. Customers buy and sell gift cards, keep a cedi (GHS) wallet, and cash out to Mobile Money.

For the buildathon, we added **USDC on Stellar** to the real ApkXchange app and backend, in both directions:

1. **Pay with USDC on Stellar:** a customer pays for a gift-card order from any Stellar wallet. The app shows the amount, our receiving address, a unique order memo and a SEP-7 pay link or QR code. The backend finds the payment on Horizon by memo, asset and amount, marks the order paid, and delivers the card.
2. **Get paid in USDC on Stellar:** a customer withdraws USDC from their ApkXchange wallet to their own Stellar address, or turns cedis into USDC and sends it out in one step. Before any money moves, the backend checks the address: the account must exist, hold a USDC trustline and be authorised. It then signs and submits a Stellar payment and confirms it on Horizon independently.

Cedis stay the second layer. GHS converts to USDC at the app's live rate, so a Ghanaian customer can move between Mobile Money, cedis and dollars on Stellar inside one app.

> Everything here runs on **Stellar testnet** with Circle's testnet USDC. It sits behind switches and is off on our production servers.

## Proven on testnet

These ran end to end through the real app and our test backend. The two from 30 November are the ones in the demo video.

| Date | Flow | Amount | Transaction |
|---|---|---|---|
| 30 Nov | Customer pays a $10 gift-card order (memo `APK-49384-KFBU`); code delivered automatically | 11.00 USDC | [`1c1697a6…3db3cc`](https://stellar.expert/explorer/testnet/tx/1c1697a6db6a2a40ddd7a9e72fa0c1deb96b80a9e4de6bdb7a5ab76d293db3cc) |
| 30 Nov | Customer cashes out ₵30 as USDC to their own Stellar wallet | 2.50 USDC | [`60132d2d…578fd2`](https://stellar.expert/explorer/testnet/tx/60132d2d0e32d768e490df0ab978fd3eed875673aa181eaeffa1956c99578fd2) |
| 24 Nov | Customer pays a gift-card order (memo `APK-49336-VNCM`) | 7.50 USDC | [`8e677538…7cd5`](https://stellar.expert/explorer/testnet/tx/8e67753887edf87426b2b0be4770bcbc4c0d29c70335ff3d601ad1464a847cd5) |
| 24 Nov | Customer withdraws USDC to their own Stellar wallet | 2.00 USDC | [`155c7cb4…5fe0`](https://stellar.expert/explorer/testnet/tx/155c7cb49a4030c3a80d8dcae02ed9912d809844fc4544938019e86e653a5fe0) |

Testnet accounts:
- Receiving (pay-in): [`GDHTIEIF…NAUIU`](https://stellar.expert/explorer/testnet/account/GDHTIEIF7O5CDSKTKXRTNLMZ6PYDYFVWQCIBAIV3BFHOD5QT5ZLNAUIU)
- Payout: [`GA2DP432…CVARW3`](https://stellar.expert/explorer/testnet/account/GA2DP432D2YHIC2TJQBTY5H6SGGSACB3KVBCGIASUF5WGVOEYSCVARW3)

## Stellar features used

- **USDC (Circle) as a Stellar asset:** code `USDC`, testnet issuer `GBBD47IF…LLFLA5`.
- **Trustlines:** recipients are checked for a USDC trustline and authorisation before we send.
- **Memos:** each order gets a unique memo for pay-in, and customers can send a memo on withdrawals (for exchange deposits).
- **SEP-7 `web+stellar:pay` links:** the app's QR code and its "Open in Stellar Wallet" button.
- **Horizon:** payment lookup, account and trustline checks, transaction submit, and independent confirmation.
- **Stellar transactions built and signed in PHP:** the XDR encoding is hand-written and signing uses libsodium ed25519, with no SDK dependency. The output is byte-identical to `@stellar/stellar-sdk` 13.3.0 for the test vectors in `StellarUsdcPayoutTest`.

## How it works

```
Pay-in
  App ──POST /api/stellar/payment/{order}──▶ StellarPaymentController
                                             └─ StellarUsdcPayIn: quote USDC, memo APK-{order}-{code}
  Customer wallet ──USDC + memo──▶ Stellar ──▶ receiving account
  stellar:match-payments (every minute) / app polling
      └─ Horizon /accounts/{receiving}/payments?join=transactions
         match memo + asset + amount, refuse reused hashes, flag underpaid → order paid → card delivered

Pay-out
  App ──POST /api/wallet/stellar/cash-out (PIN + 2FA)──▶ StellarWalletController
      └─ check address (exists / trustline / authorised) BEFORE converting
      └─ GHS → USDC at the live rate, then a USDC withdrawal on network STELLAR
  wallet:process-withdrawals ──▶ StellarUsdcWithdrawalProcessor
      └─ StellarUsdcPayout: sequence+1, 120 s time bound, sign, submit
      └─ confirm on Horizon: exact from / to / issuer / amount / memo
      └─ timeout → look the hash up, never re-send while it could still land
```

## Demo video

_(link added at submission)_

## What's in this repo

This is the Stellar part of the ApkXchange codebase (Laravel backend and Flutter app), taken out so it can be read on its own. The rest of the platform (wallet ledger, orders, KYC, Mobile Money and so on) is private.

```
backend/
  config/stellar.php                                  switches, Horizon, USDC issuer, accounts
  config/crypto_networks.stellar-excerpt.php          Stellar as a USDC network in our network registry
  routes/stellar.php                                  API routes
  app/Services/Stellar/StellarTransaction.php         XDR payment builder + ed25519 signing
  app/Services/Stellar/StellarUsdcPayIn.php           quote, memo, Horizon matching
  app/Services/Stellar/StellarUsdcPayout.php          recipient checks, send, confirm
  app/Services/Withdrawals/Processors/StellarUsdcWithdrawalProcessor.php
  app/Http/Controllers/Api/StellarPaymentController.php
  app/Http/Controllers/Api/StellarWalletController.php
  app/Console/Commands/MatchStellarPayments.php
  tests/Feature/StellarUsdcPayInTest.php              pay-in matching, wrong memo, underpaid, reused hash
  tests/Feature/StellarUsdcPayoutTest.php             signing vectors, recipient checks, confirmation
  tests/Feature/StellarWithdrawalFlowTest.php         wallet → withdrawal → payout → refund paths
app/
  lib/stellar_screens.dart                            Flutter: Pay with USDC screen, cash-out sheet, API calls
```

The tests run inside the full ApkXchange backend: 17 Stellar tests (91 assertions), all passing, alongside the rest of the suite. The secret seed in the tests is a fixed dummy value, not a real account.

## Safety choices

- Testnet only, and every switch defaults to off (`STELLAR_PAYIN_ENABLED`, `STELLAR_PAYOUT_ENABLED`, `CRYPTO_USDC_STELLAR_WITHDRAWALS`).
- The payout secret lives only in the server's environment. It's never logged and the key is wiped from memory after signing.
- The address is checked before any cedis are converted, so a bad address never leaves a customer holding unwanted USDC.
- Withdrawals keep the app's existing controls: wallet PIN, 2FA, approvals, limits and the emergency halt.
- A memo longer than Stellar's 28 bytes is refused, never truncated.

## What's next

Mainnet USDC, escrow for P2P trades and batched payouts are a separate, larger piece of work. They aren't part of this buildathon build.

## Team

ApkXchange, Ghana. William Apelekey (founder) and the ApkXchange team.
