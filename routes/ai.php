<?php

use App\Http\Middleware\AuthenticateKlokToken;
use App\Mcp\Servers\KlokServer;
use Laravel\Mcp\Facades\Mcp;

// Klok, the owner's PC assistant, keeps the farm's accounts here over MCP (Streamable HTTP,
// JSON-RPC): reads the books and makes entries the way the app's own forms do. No session or
// cookies: every request carries a Klok token (php artisan klok:token). Loaded by laravel/mcp.
Mcp::web('/mcp', KlokServer::class)->middleware(AuthenticateKlokToken::class)->name('mcp');
