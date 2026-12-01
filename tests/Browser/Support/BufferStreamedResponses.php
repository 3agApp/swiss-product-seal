<?php

namespace Tests\Browser\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hand Pest's test server every file whole, byte for byte.
 *
 * The server buffers a streamed response itself and trims the whitespace
 * off both ends of what it gets. A PDF ends in a line break, so the body
 * comes out a byte short of the length its headers announce, and the
 * browser throws the whole download away as a network error. Buffered
 * here first, the response reaches the server as a plain string, which it
 * sends untouched. A real web server streams the file as it is, so the
 * application itself is unchanged.
 */
class BufferStreamedResponses
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse) {
            return $response;
        }

        ob_start();

        try {
            $response->sendContent();
        } finally {
            $content = (string) ob_get_clean();
        }

        $buffered = new Response($content, $response->getStatusCode(), $response->headers->all());
        $buffered->headers->set('Content-Length', (string) strlen($content));

        return $buffered;
    }
}
