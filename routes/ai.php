<?php

use App\Http\Middleware\AuthenticateMcp;
use App\Mcp\Servers\StoreServer;
use Laravel\Mcp\Facades\Mcp;

// Remote Streamable HTTP endpoint; send Authorization: Bearer <MCP_TOKEN>.
Mcp::web('/mcp', StoreServer::class)->middleware(AuthenticateMcp::class);

// Local stdio server for AI clients on the same machine: php artisan mcp:start store
Mcp::local('store', StoreServer::class);
