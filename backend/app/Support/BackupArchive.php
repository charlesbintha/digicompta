<?php

namespace App\Support;

class BackupArchive
{
    public static function key(string $file): string
    {
        $key = trim((string) @file_get_contents($file));
        if (! preg_match('/^[0-9a-f]{64}$/D', $key)) {
            throw new \RuntimeException('Clé de sauvegarde invalide : fichier contenant 64 caractères hexadécimaux.');
        }

        return hex2bin($key);
    }

    public static function encrypt(string $source, string $target, string $key): void
    {
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        chmod($target, 0600);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        fwrite($output, 'DIGIBAK1'.$header);
        try {
            while (! feof($input)) {
                $chunk = fread($input, 65536);
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                fwrite($output, pack('N', strlen($cipher)).$cipher);
            }
            $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            fwrite($output, pack('N', strlen($final)).$final);
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    public static function decrypt(string $source, string $target, string $key): void
    {
        $input = fopen($source, 'rb');
        $output = fopen($target, 'xb');
        chmod($target, 0600);
        $finished = false;
        try {
            if (fread($input, 8) !== 'DIGIBAK1') {
                throw new \RuntimeException('Format de sauvegarde invalide.');
            }
            $header = fread($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            while (! feof($input)) {
                $size = fread($input, 4);
                if (strlen($size) !== 4) {
                    break;
                }
                $length = unpack('N', $size)[1];
                if ($length < 17 || $length > 65553) {
                    throw new \RuntimeException('Sauvegarde corrompue.');
                }
                $cipher = fread($input, $length);
                if (strlen($cipher) !== $length) {
                    throw new \RuntimeException('Sauvegarde tronquée.');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher);
                if ($result === false) {
                    throw new \RuntimeException('Clé incorrecte ou sauvegarde altérée.');
                }
                [$plain, $tag] = $result;
                fwrite($output, $plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $finished = fread($input, 1) === '';
                    break;
                }
            }
            if (! $finished) {
                throw new \RuntimeException('Sauvegarde incomplète.');
            }
        } finally {
            fclose($input);
            fclose($output);
            if (! $finished) {
                @unlink($target);
            }
        }
    }

    public static function privateDirectory(string $directory): string
    {
        if (! str_starts_with($directory, DIRECTORY_SEPARATOR)) {
            throw new \RuntimeException('Utilisez un chemin absolu hors de la racine publique.');
        }
        $ancestor = $directory;
        while (! file_exists($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $public = realpath(public_path());
        $resolved = realpath($ancestor);
        if (preg_match('~(^|/)public_html(/|$)~', $resolved) || ($public && ($resolved === $public || str_starts_with($resolved.'/', $public.'/')))) {
            throw new \RuntimeException('Le stockage public est interdit pour les sauvegardes.');
        }
        if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
            throw new \RuntimeException('Impossible de créer le répertoire privé.');
        }

        return realpath($directory);
    }
}
