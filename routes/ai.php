<?php

use App\Http\Middleware\NumberChats;
use App\Mcp\NomeatServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', NomeatServer::class)->middleware([NumberChats::class, 'auth:sanctum', 'throttle:300,1']);
