<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Ensures every HTTP request carries an X-Request-ID correlation header
 * for end-to-end tracing across Caddy, PHP-FPM, and the ML microservice.
 */
class RequestIdFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $incoming = trim((string) $request->getHeaderLine('X-Request-ID'));
        // Sanitize incoming header (allow alphanumeric, hyphen, underscore, up to 64 chars)
        if ($incoming === '' || ! preg_match('/^[A-Za-z0-9_-]{4,64}$/', $incoming)) {
            $incoming = bin2hex(random_bytes(8));
        }

        $_SERVER['HTTP_X_REQUEST_ID'] = $incoming;
        $request->setHeader('X-Request-ID', $incoming);

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $reqId = $_SERVER['HTTP_X_REQUEST_ID'] ?? trim((string) $request->getHeaderLine('X-Request-ID'));
        if ($reqId !== '') {
            $response->setHeader('X-Request-ID', $reqId);
        }

        return $response;
    }
}
