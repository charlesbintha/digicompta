<?php

namespace App\Support;

class Totp
{
    public static function secret(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < 32; $i++) {
            $secret .= $alphabet[random_int(0, 31)];
        }

        return $secret;
    }

    /** RFC 6238: SHA-1, 30-second time step, six digits. */
    public static function code(string $secret, int $counter, int $digits = 6): string
    {
        $bits = '';
        foreach (str_split($secret) as $character) {
            $index = strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $character);
            if ($index === false) {
                throw new \InvalidArgumentException('Invalid TOTP secret');
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $key .= chr(bindec($byte));
            }
        }
        $hash = hash_hmac('sha1', pack('N2', intdiv($counter, 4294967296), $counter & 0xFFFFFFFF), $key, true);
        $offset = ord($hash[19]) & 15;
        $number = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($number % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function counter(string $secret, string $code, ?int $last = null): ?int
    {
        if (! preg_match('/^\d{6}$/D', $code)) {
            return null;
        }
        $current = intdiv(now()->timestamp, 30);
        foreach ([$current, $current - 1, $current + 1] as $counter) {
            if ($counter > ($last ?? -1) && hash_equals(self::code($secret, $counter), $code)) {
                return $counter;
            }
        }

        return null;
    }
}
