<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcp
{
    /**
     * Allow only requests holding the configured MCP bearer token.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.mcp.token');
        $header = (string) $request->header('Authorization', '');
        $provided = preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches) ? $matches[1] : '';

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('mcp: rejected request', ['ip' => $request->ip()]);

            return response()->json([
                'jsonrpc' => '2.0',
                'error' => [
                    'code' => -32001,
                    'message' => 'Unauthorized.',
                ],
                'id' => null,
            ], 401);
        }

        // Who called what, never the arguments: they may hold whole files or customer data.
        if ($request->input('method') === 'tools/call') {
            Log::info('mcp: tool call', [
                'tool' => $request->input('params.name'),
                'product_id' => $request->input('params.arguments.product_id'),
                'ip' => $request->ip(),
            ]);
        }

        return $next($request);
    }
}
