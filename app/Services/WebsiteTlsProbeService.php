<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class WebsiteTlsProbeService
{
    public function hasValidCertificate(string $hostname, string $serverIp): bool
    {
        $context = stream_context_create([
            'ssl' => [
                'peer_name' => $hostname,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
            ],
        ]);
        $errorCode = 0;
        $errorMessage = '';
        $socket = @stream_socket_client(
            "ssl://{$serverIp}:443",
            $errorCode,
            $errorMessage,
            5,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            Log::debug('Website SSL certificate is not active yet.', [
                'hostname' => $hostname,
                'error_code' => $errorCode,
                'error' => $errorMessage,
            ]);

            return false;
        }

        fclose($socket);

        return true;
    }
}
