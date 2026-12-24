<?php

use App\Mcp\NomeatServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp', NomeatServer::class)->middleware(['auth:sanctum', 'throttle:300,1']);
