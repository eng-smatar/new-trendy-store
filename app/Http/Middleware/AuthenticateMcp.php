<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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
            return response()->json([
                'jsonrpc' => '2.0',
                'error' => [
                    'code' => -32001,
                    'message' => 'Unauthorized.',
                ],
                'id' => null,
            ], 401);
        }

        return $next($request);
    }
}
