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
