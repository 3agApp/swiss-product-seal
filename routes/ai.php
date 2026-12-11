<?php

use App\Http\Controllers\DocumentUploadController;
use App\Mcp\Servers\DocumentsServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * The MCP server AI clients (Claude, ChatGPT, Cursor and the like) connect
 * to, signed in through OAuth as the person who connected them.
 */
Mcp::oauthRoutes();

Mcp::web('/mcp/documents', DocumentsServer::class)
    ->middleware(['auth:api', 'throttle:mcp']);

/*
 * Where a client sends a file to a link create-document-upload-links handed
 * out. No session and no CSRF token: the link's secret is the credential.
 */
Route::post('/mcp/uploads/{token}', DocumentUploadController::class)
    ->middleware('throttle:mcp-uploads')
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('mcp.document-uploads.store');
