<?php

namespace Cosmii02\ModpackManager\Services;

use App\Models\Server;

/** The status request a Minecraft client sends to fill its server list. */
class MinecraftPing
{
    private const TIMEOUT_SECONDS = 5;

    private const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

    /** @return int|null players online, or null when the server gave no valid answer */
    public function playersOnline(Server $server): ?int
    {
        $allocation = $server->allocation;
        if (!$allocation) {
            return null;
        }

        $host = in_array($allocation->ip, ['127.0.0.1', '0.0.0.0', '::1', '::'], true)
            ? (string) config('packmaster.loopback_address', '127.0.0.1')
            : $allocation->ip;
        $status = $this->status($host, (int) $allocation->port);

        return isset($status['players']['online']) ? (int) $status['players']['online'] : null;
    }

    /** @return array<string, mixed>|null */
    public function status(string $host, int $port): ?array
    {
        $address = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_client("tcp://{$address}:{$port}", $code, $error, self::TIMEOUT_SECONDS);
        if (!$socket) {
            return null;
        }

        try {
            stream_set_timeout($socket, self::TIMEOUT_SECONDS);

            // Protocol version -1 asks for the status without claiming a client version.
            $handshake = "\x00\xff\xff\xff\xff\x0f" . $this->varInt(strlen($host)) . $host . pack('n', $port) . "\x01";
            fwrite($socket, $this->varInt(strlen($handshake)) . $handshake . "\x01\x00");

            $this->readVarInt($socket);
            if ($this->readVarInt($socket) !== 0) {
                return null;
            }
            $length = $this->readVarInt($socket);
            if ($length === null || $length > self::MAX_RESPONSE_BYTES) {
                return null;
            }

            $status = json_decode((string) stream_get_contents($socket, $length), true);

            return is_array($status) ? $status : null;
        } finally {
            fclose($socket);
        }
    }

    private function varInt(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr($value ? $byte | 0x80 : $byte);
        } while ($value);

        return $bytes;
    }

    /** @param resource $socket */
    private function readVarInt($socket): ?int
    {
        $value = 0;
        for ($shift = 0; $shift < 35; $shift += 7) {
            $byte = fread($socket, 1);
            if ($byte === false || $byte === '') {
                return null;
            }
            $value |= (ord($byte) & 0x7F) << $shift;
            if (!(ord($byte) & 0x80)) {
                return $value;
            }
        }

        return null;
    }
}
