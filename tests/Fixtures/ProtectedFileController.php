<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Tests\Fixtures;

use Illuminate\Routing\Controller;
use Pharaonic\Laravel\Uploader\Http\Controllers\UploadController;
use Symfony\Component\HttpFoundation\Response;

/**
 * The custom controller from the "Your own controller" docs, with a test middleware.
 */
class ProtectedFileController extends Controller
{
    public function __construct()
    {
        $this->middleware(StampMiddleware::class);
    }

    public function __invoke(string $hash): Response
    {
        return (new UploadController)($hash);
    }
}
