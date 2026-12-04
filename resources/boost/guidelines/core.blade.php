## Laravel Uploader (pharaonic/laravel-uploader)

Stores uploaded files on any Laravel disk under a random 67-character hash, records each one as an `Upload` model in the `uploads` table, and gives it the right URL, an optional thumbnail, S3 visibility, and image, video and audio processing. The `uploader-development` skill holds the full API; it is a Boost 2 addition, and Boost 1, the release for Laravel 10, installs this guideline only.

### Conventions

- Validate every file with Laravel's validation rules before calling `upload()`: the package stores whatever it is given.
- Store the upload's `hash` on your own models (a `string` column of 350 characters), and load it again with `uploaded($hash)`, which throws `ModelNotFoundException` (a 404).
- Read the URL with `$upload->url`: the package route for the `local` disk, a temporary URL for private S3 files, and the disk URL otherwise. Never build file URLs yourself.
- Delete files by deleting the model (`$upload->delete()`), never with `Storage`: the file and its thumbnail go once the deletion commits.
- Video and audio processing runs on the queue: `status` is `pending` until a worker finishes, and the stored file stays the original until then.

### Main features

@verbatim
<code-snippet name="Upload a file and keep its hash" lang="php">
$request->validate(['avatar' => 'required|image|max:2048']);

$upload = upload($request->file('avatar'), [
    'disk' => 's3',           // default: the `disk` config option
    'path' => 'avatars',      // under the configured base path
    'visibility' => 'private',
]);

$request->user()->update(['avatar' => $upload->hash]);

uploaded($request->user()->avatar)->url; // temporary URL for a private S3 file
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Process an image while it uploads" lang="php">
use Pharaonic\Laravel\Uploader\Processing\Image;

$upload = upload($request->file('photo'), [
    'processing' => Image::make()->resize(maxWidth: 1920)->convert('webp')->compress(80)->thumbnail(),
]);

$upload->thumbnail->url; // 400 px wide by default (`thumbnail` config option)
</code-snippet>
@endverbatim

@verbatim
<code-snippet name="Transcode a video on the queue" lang="php">
use Pharaonic\Laravel\Uploader\Events\UploadProcessed;
use Pharaonic\Laravel\Uploader\Processing\Video;

$upload = upload($request->file('intro'), [
    'processing' => Video::make()->resize(maxWidth: 1280)->compress(crf: 23)->thumbnail(at: 3),
]);

$upload->status; // "pending"; listen for UploadProcessed to use the result
</code-snippet>
@endverbatim
