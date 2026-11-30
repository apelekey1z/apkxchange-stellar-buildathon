<?php

namespace App\Services\Stellar;

use InvalidArgumentException;

/**
 * Builds and signs one Stellar payment transaction (Buildathon, Nov 2026).
 *
 * Only what a USDC payout needs: one `payment` operation of a 4-letter
 * credit asset (or XLM), an optional text memo and a time limit. XDR is
 * written by hand and signed with PHP's built-in libsodium (ed25519), so no
 * extra package is required. Output is checked byte-for-byte against the
 * official Stellar JavaScript SDK in the tests.
 */
class StellarTransaction
{
    private const VERSION_ACCOUNT = 6 << 3;   // 'G...'

    private const VERSION_SEED = 18 << 3;     // 'S...'

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * @param  array{code: string, issuer: string}|null  $asset  null = XLM
     * @return array{xdr: string, hash: string}
     */
    public static function payment(
        string $sourceSeed,
        int $sequence,
        string $destination,
        ?array $asset,
        string $amount,
        ?string $memo,
        int $fee,
        string $networkPassphrase,
        int $maxTime,
        int $minTime = 0,
    ): array {
        $seed = self::decode($sourceSeed, self::VERSION_SEED);
        $keypair = sodium_crypto_sign_seed_keypair($seed);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $secretKey = sodium_crypto_sign_secretkey($keypair);

        $tx = self::muxedAccount($publicKey)
            .self::uint32($fee)
            .self::int64($sequence)
            .self::uint32(1).self::uint64($minTime).self::uint64($maxTime) // PRECOND_TIME
            .self::memo($memo)
            .self::uint32(1)                                                // one operation
            .self::uint32(0)                                                // no op source
            .self::uint32(1)                                                // PAYMENT
            .self::muxedAccount(self::decode($destination, self::VERSION_ACCOUNT))
            .self::asset($asset)
            .self::int64(self::stroops($amount))
            .self::uint32(0);                                               // ext v0

        $hash = hash('sha256', hash('sha256', $networkPassphrase, true).self::uint32(2).$tx, true);
        $signature = sodium_crypto_sign_detached($hash, $secretKey);
        sodium_memzero($secretKey);

        $envelope = self::uint32(2)                                         // ENVELOPE_TYPE_TX
            .$tx
            .self::uint32(1)                                                // one signature
            .substr($publicKey, -4)                                         // hint
            .self::opaque($signature);

        return ['xdr' => base64_encode($envelope), 'hash' => bin2hex($hash)];
    }

    public static function publicKeyFromSeed(string $seed): string
    {
        $keypair = sodium_crypto_sign_seed_keypair(self::decode($seed, self::VERSION_SEED));

        return self::encode(sodium_crypto_sign_publickey($keypair), self::VERSION_ACCOUNT);
    }

    public static function isAccountId(string $value): bool
    {
        try {
            self::decode($value, self::VERSION_ACCOUNT);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** "12.5" → 125000000 (7 decimal places), refusing anything finer. */
    public static function stroops(string $amount): int
    {
        if (! preg_match('/^\d{1,12}(\.\d{1,7})?$/', $amount)) {
            throw new InvalidArgumentException('Invalid Stellar amount.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $value = (int) $whole * 10_000_000 + (int) str_pad($fraction, 7, '0');
        if ($value <= 0) {
            throw new InvalidArgumentException('Amount must be above zero.');
        }

        return $value;
    }

    private static function memo(?string $memo): string
    {
        if ($memo === null || $memo === '') {
            return self::uint32(0); // MEMO_NONE
        }
        if (strlen($memo) > 28) {
            throw new InvalidArgumentException('Stellar text memos are at most 28 bytes.');
        }

        return self::uint32(1).self::opaque($memo); // MEMO_TEXT
    }

    private static function asset(?array $asset): string
    {
        if ($asset === null) {
            return self::uint32(0); // ASSET_TYPE_NATIVE
        }
        $code = $asset['code'];
        if (! preg_match('/^[A-Za-z0-9]{1,4}$/', $code)) {
            throw new InvalidArgumentException('Only 1–4 character asset codes are supported.');
        }

        return self::uint32(1)                                  // ASSET_TYPE_CREDIT_ALPHANUM4
            .str_pad($code, 4, "\0")
            .self::uint32(0).self::decode($asset['issuer'], self::VERSION_ACCOUNT);
    }

    private static function muxedAccount(string $publicKey): string
    {
        return self::uint32(0).$publicKey; // KEY_TYPE_ED25519
    }

    private static function opaque(string $bytes): string
    {
        $padding = (4 - strlen($bytes) % 4) % 4;

        return self::uint32(strlen($bytes)).$bytes.str_repeat("\0", $padding);
    }

    private static function uint32(int $value): string
    {
        return pack('N', $value);
    }

    private static function uint64(int $value): string
    {
        return pack('J', $value);
    }

    private static function int64(int $value): string
    {
        return pack('J', $value);
    }

    /** StrKey: base32(version byte + 32-byte key + CRC16-XModem little-endian). */
    private static function decode(string $strKey, int $version): string
    {
        $bits = '';
        foreach (str_split(strtoupper(trim($strKey))) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                throw new InvalidArgumentException('Invalid Stellar key.');
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $byte) {
            $bytes .= chr(bindec($byte));
        }
        if (strlen($bytes) !== 35 || ord($bytes[0]) !== $version) {
            throw new InvalidArgumentException('Invalid Stellar key.');
        }
        $payload = substr($bytes, 0, 33);
        if (substr($bytes, 33, 2) !== pack('v', self::crc16($payload))) {
            throw new InvalidArgumentException('Invalid Stellar key checksum.');
        }

        return substr($payload, 1);
    }

    private static function encode(string $key, int $version): string
    {
        $payload = chr($version).$key;
        $data = $payload.pack('v', self::crc16($payload));
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private static function crc16(string $data): int
    {
        $crc = 0;
        foreach (str_split($data) as $char) {
            $crc ^= ord($char) << 8;
            for ($i = 0; $i < 8; $i++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return $crc;
    }
}
