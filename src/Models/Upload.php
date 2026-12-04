<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Pharaonic\Laravel\Uploader\Concerns\HasUrls;
use Pharaonic\Laravel\Uploader\Concerns\HasVisibility;

/**
 * @property int $id
 * @property int|null $thumbnail_id
 * @property int|null $original_id
 * @property string $hash
 * @property string $name
 * @property string $path
 * @property int $size
 * @property string $extension
 * @property string $mime
 * @property string $disk
 * @property string|null $visibility
 * @property string|null $status
 * @property array<string, mixed>|null $processing
 * @property array<string, mixed>|null $metadata
 * @property-read string $url
 * @property-read string $temporaryUrl
 * @property-read \Illuminate\Support\Carbon|null $created_at
 * @property-read \Illuminate\Support\Carbon|null $updated_at
 * @property-read Upload|null $thumbnail
 * @property-read Upload|null $original
 */
class Upload extends Model
{
    use HasUrls;
    use HasVisibility;

    /**
     * Processing was requested and waits for its turn (queued media).
     */
    public const STATUS_PENDING = 'pending';

    /**
     * Processing is running.
     */
    public const STATUS_PROCESSING = 'processing';

    /**
     * Processing finished; the stored file is the processed one.
     */
    public const STATUS_COMPLETED = 'completed';

    /**
     * Processing failed; the stored file is still the original.
     */
    public const STATUS_FAILED = 'failed';

    /**
     * Processing was requested but not applied, such as resizing an animated image.
     */
    public const STATUS_SKIPPED = 'skipped';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'thumbnail_id',
        'hash',
        'name',
        'path',
        'size',
        'extension',
        'mime',
        'disk',
        'visibility',
        'original_id',
        'status',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'size' => 'integer',
        'processing' => 'array',
        'metadata' => 'array',
    ];

    /**
     * Delete the upload with its thumbnail and original records in one transaction.
     * The files are deleted once the outermost transaction commits.
     *
     * @return bool|null
     */
    public function delete()
    {
        $deleted = $this->getConnection()->transaction(fn () => parent::delete());

        return is_bool($deleted) ? $deleted : null;
    }

    /**
     * Get readable size.
     *
     * @return string|null
     */
    public function size(bool $decimal = true)
    {
        return readable_file_size($this->size, $decimal);
    }

    /**
     * Getting Thumbnail Object
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<static, $this>
     */
    public function thumbnail()
    {
        return $this->hasOne(static::class, 'id', 'thumbnail_id');
    }

    /**
     * Getting the original file, kept by preserveOriginal() when the file was processed.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<static, $this>
     */
    public function original()
    {
        return $this->hasOne(static::class, 'id', 'original_id');
    }

    /**
     * Get the file URL or other information based on the target.
     *
     * @return string|array<mixed>
     */
    public function info(string $target = 'url', bool $isTemporary = false, ?int $expire = null)
    {
        $url = $isTemporary ? $this->temporaryUrl($expire) : $this->url;

        if ($target == 'url') {
            return $url;
        }

        $content = $this->extension === 'svg' ? Storage::disk($this->disk)->get($this->path) : null;
        $thumbnail = $this->relationLoaded('thumbnail') && $this->thumbnail
            ? $this->thumbnail->info($target, $isTemporary, $expire)
            : null;

        return $this->only('id', 'name', 'extension', 'mime') + [
            'size' => $this->size(),
            'url' => $url,
            'content' => $content,
            'thumbnail' => $thumbnail,
        ];
    }
}
