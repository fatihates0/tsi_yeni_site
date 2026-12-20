<?php

namespace App\Http\Middleware;

use App\Models\GatewayServer;
use App\Services\GatewaySignatureService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyGatewaySignature
{
    public function __construct(
        private readonly GatewaySignatureService $signature,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $gatewayUuid = trim((string) $request->header('X-Gateway-Id', ''));
        $timestamp = trim((string) $request->header('X-Timestamp', ''));
        $nonce = trim((string) $request->header('X-Nonce', ''));
        $signature = trim((string) $request->header('X-Signature', ''));

        if ($gatewayUuid === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return response()->json([
                'error' => 'Missing required gateway signature headers.',
            ], 401);
        }

        $gateway = GatewayServer::where('uuid', $gatewayUuid)->first();
        if (! $gateway || empty($gateway->api_secret)) {
            return response()->json([
                'error' => 'Unknown or unregistered gateway server.',
            ], 401);
        }

        $result = $this->signature->verify(
            gatewayUuid: $gatewayUuid,
            apiSecret: (string) $gateway->api_secret,
            method: $request->method(),
            path: '/'.$request->path(),
            timestamp: $timestamp,
            nonce: $nonce,
            signature: $signature,
            rawBody: (string) $request->getContent(),
        );

        if (! $result['valid']) {
            return response()->json([
                'error' => $result['error'] ?? 'Invalid gateway signature.',
            ], 401);
        }

        $request->attributes->set('gateway_server', $gateway);

        return $next($request);
    }
}
