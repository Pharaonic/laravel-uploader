## The File Route

Files on the disk named `local` are not reachable from the web, so the package registers a route that streams them:

```text no-copy no-line-numbers
GET /file/{hash}   name: uploader.file
```

The extension in the URL is optional when `extensional` is on: `/file/{hash}.pdf` and `/file/{hash}` serve the same file. An unknown hash, or a file missing from the disk, returns 404.

```php
route('uploader.file', $upload->hash); // "https://example.com/file/Xb3..."
```

### Request and response

```text title="Request" no-copy no-line-numbers
GET /file/Xb3...q9.pdf HTTP/1.1
Host: example.com
```

```text title="Response" no-copy no-line-numbers
HTTP/1.1 200 OK
Content-Type: application/pdf
Content-Disposition: inline; filename=report.pdf
X-Content-Type-Options: nosniff

%PDF-1.7 ...
```

A type that can run script, such as `image/svg+xml` or `text/html`, gets `Content-Disposition: attachment; filename=...` instead. An unknown hash, or a file missing from the disk, returns `404 Not Found` with Laravel's normal error response; the message (`File Not Found.`) is translated.

### Response headers

| Header | Value |
| --- | --- |
| `Content-Type` | The MIME type detected when the file was uploaded. |
| `Content-Disposition` | `inline` for images, audio, video, PDF and plain text; `attachment` for everything else, including SVG and HTML. |
| `X-Content-Type-Options` | `nosniff` |

The route runs no middleware group, so it starts no session and sets no cookies.

:::warning Access
Anyone holding a local file's URL can open it. The hash has 67 random characters, so the URL cannot be guessed, but it works like a share link. For files that need access control, use a private S3 disk with temporary URLs, or a controller of your own.
:::

### Your own controller

Point the `controller` option at an invokable controller to change how files are served. Middleware registered in its constructor runs on the route:

```php title="app/Http/Controllers/ProtectedFileController.php"
namespace App\Http\Controllers;

use Pharaonic\Laravel\Uploader\Http\Controllers\UploadController;

class ProtectedFileController extends Controller
{
    public function __construct()
    {
        $this->middleware(['web', 'auth']);
    }

    public function __invoke(string $hash)
    {
        return (new UploadController)($hash);
    }
}
```

```php title="config/pharaonic/uploader.php"
'controller' => \App\Http\Controllers\ProtectedFileController::class,
```
