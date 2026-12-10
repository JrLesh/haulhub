<?php

namespace App\Support\Documents;

use RuntimeException;

final class ClamAvClient
{
    public function scan(string $bytes): string
    {
        $host = config('haulhub_scanner.host');
        $port = config('haulhub_scanner.port');
        if (config('haulhub_scanner.enabled') !== true || !is_string($host)
            || !preg_match('/\A[a-zA-Z0-9.-]{1,253}\z/D', $host) || !is_int($port) || $port < 1 || $port > 65535
            || strlen($bytes) < 1 || strlen($bytes) > DocumentIntegrity::MAX_BYTES) {
            throw new RuntimeException('Scanner disabled or invalid configuration.');
        }
        // clamd TCP has no authentication or encryption. Only connect to a trusted private endpoint.
        $socket = @stream_socket_client('tcp://'.$host.':'.$port, $errno, $error, 3);
        if ($socket === false) throw new RuntimeException('Scanner unavailable.');
        $deadline = microtime(true) + 45;
        try {
            $this->write($socket, "zINSTREAM\0", $deadline);
            foreach (str_split($bytes, 65536) as $chunk) {
                $this->write($socket, pack('N', strlen($chunk)).$chunk, $deadline);
            }
            $this->write($socket, pack('N', 0), $deadline);
            $reply = '';
            while (strlen($reply) < 4096 && !str_contains($reply, "\0")) {
                $this->timeout($socket, $deadline);
                $part = @fread($socket, 4096 - strlen($reply));
                if ($part === false || $part === '' || stream_get_meta_data($socket)['timed_out']) {
                    throw new RuntimeException('Scanner reply incomplete.');
                }
                $reply .= $part;
            }
            return self::parseReply($reply);
        } finally { fclose($socket); }
    }

    private function timeout($socket, float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) throw new RuntimeException('Scanner deadline exceeded.');
        stream_set_timeout($socket, (int)$remaining, (int)(($remaining - (int)$remaining) * 1000000));
    }

    private function write($socket, string $data, float $deadline): void
    {
        while ($data !== '') {
            $this->timeout($socket, $deadline);
            $n = @fwrite($socket, $data);
            if ($n === false || $n === 0 || stream_get_meta_data($socket)['timed_out']) {
                throw new RuntimeException('Scanner write failed.');
            }
            $data = substr($data, $n);
        }
    }

    /** Local clamd VERSION reports the loaded database date in the daemon's timezone (UTC in our container). */
    public function signatureAgeSeconds(): int
    {
        $port = config('haulhub_scanner.port');
        if (config('haulhub_scanner.enabled') !== true || config('haulhub_scanner.host') !== '127.0.0.1'
            || !is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Local scanner unavailable.');
        }
        $socket = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 3);
        if ($socket === false) throw new RuntimeException('Scanner unavailable.');
        $deadline = microtime(true) + 5;
        try {
            $this->write($socket, "zVERSION\0", $deadline);
            $reply = '';
            while (strlen($reply) < 512 && !str_contains($reply, "\0")) {
                $this->timeout($socket, $deadline);
                $part = @fread($socket, 512 - strlen($reply));
                if ($part === false || $part === '' || stream_get_meta_data($socket)['timed_out']) {
                    throw new RuntimeException('Scanner version reply incomplete.');
                }
                $reply .= $part;
            }
            return self::parseSignatureAge($reply, time());
        } finally { fclose($socket); }
    }

    public static function parseSignatureAge(string $reply, int $now): int
    {
        if (!preg_match('/\AClamAV [0-9][A-Za-z0-9.+-]{0,63}\/[0-9]{1,12}\/([A-Z][a-z]{2} [A-Z][a-z]{2} {1,2}[0-9]{1,2} [0-9]{2}:[0-9]{2}:[0-9]{2} [0-9]{4})\x00\z/D', $reply, $m)) {
            throw new RuntimeException('Unrecognised scanner version reply.');
        }
        $date = preg_replace('/ +/', ' ', $m[1]);
        $parsed = \DateTimeImmutable::createFromFormat('!D M j H:i:s Y', $date, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if (!$parsed || ($errors !== false && ($errors['warning_count'] || $errors['error_count']))
            || $parsed->format('D M j H:i:s Y') !== $date || $parsed->getTimestamp() > $now + 300) {
            throw new RuntimeException('Invalid scanner database timestamp.');
        }
        return max(0, $now - $parsed->getTimestamp());
    }

    public const MAX_SIGNATURE_AGE = 172800;

    public static function parseReply(string $reply): string
    {
        if ($reply === "stream: OK\0") return 'clean';
        if (preg_match('/\Astream: [A-Za-z0-9_.-]{1,240} FOUND\x00\z/D', $reply)) return 'rejected';
        throw new RuntimeException('Scanner returned an error or unrecognised reply.');
    }

    public function selfTest(): void
    {
        // The standard non-malicious EICAR test signature is assembled in memory only.
        $test = 'X5O!P%@AP[4'.'\\PZX54(P^)7CC)7}'.'$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
        if ($this->scan('HaulHub harmless scanner connectivity check') !== 'clean'
            || $this->scan($test) !== 'rejected') throw new RuntimeException('Scanner self-test failed.');
    }
}
