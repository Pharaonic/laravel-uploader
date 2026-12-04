<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Fixtures;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StampMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Protected', 'yes');

        return $response;
    }
}
