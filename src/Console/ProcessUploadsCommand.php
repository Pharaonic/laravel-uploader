<?php

declare(strict_types=1);

namespace Pharaonic\Laravel\Uploader\Console;

use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Pharaonic\Laravel\Uploader\Jobs\ProcessUpload;
use Pharaonic\Laravel\Uploader\Models\Upload;
use Pharaonic\Laravel\Uploader\Processing\MediaProcessor;
use Pharaonic\Laravel\Uploader\Support\Messages;
use Pharaonic\Laravel\Uploader\Support\Resolve;

class ProcessUploadsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'uploader:process
        {--status=pending,failed,processing : Comma-separated statuses to queue again (pending, failed, and processing left by a worker that died)}
        {--apply : Queue the uploads; without it the command only lists them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Queue media processing again for uploads that are pending, failed or abandoned';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $option = $this->option('status');
        $statuses = array_values(array_filter(array_map('trim', explode(',', is_string($option) ? $option : ''))));
        $unknown = array_diff($statuses, [Upload::STATUS_PENDING, Upload::STATUS_FAILED, Upload::STATUS_PROCESSING]);

        if ($statuses === [] || $unknown !== []) {
            $this->error(Messages::get('command_status'));

            return 1;
        }

        $stale = Date::now()->subSeconds(Resolve::make(MediaProcessor::class)->staleAfter());

        $ids = $this->query($statuses, $stale)
            ->whereNotNull('processing')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $ids = array_values(array_map('intval', array_filter($ids, 'is_numeric')));

        if ($ids === []) {
            $this->info(Messages::get('command_none'));

            return 0;
        }

        if (! $this->option('apply')) {
            $this->info(Messages::get('command_would_queue', ['count' => count($ids), 'ids' => implode(', ', $ids)]));
            $this->line(Messages::get('command_apply'));

            return 0;
        }

        $dispatcher = Resolve::make(Dispatcher::class);

        $queued = 0;

        foreach ($ids as $id) {
            // Skip an upload that a worker claimed or finished meanwhile.
            if ($this->query($statuses, $stale)->whereKey($id)->update(['status' => Upload::STATUS_PENDING]) > 0) {
                $dispatcher->dispatch(new ProcessUpload($id));
                $queued++;
            }
        }

        $this->info(Messages::get('command_queued', ['count' => $queued]));

        return 0;
    }

    /**
     * Uploads in the given statuses; `processing` ones only once they are stale.
     *
     * @param  array<int, string>  $statuses
     * @return Builder<Upload>
     */
    private function query(array $statuses, DateTimeInterface $stale): Builder
    {
        return Upload::query()->where(function (Builder $query) use ($statuses, $stale) {
            $query->whereIn('status', array_values(array_diff($statuses, [Upload::STATUS_PROCESSING])));

            if (in_array(Upload::STATUS_PROCESSING, $statuses, true)) {
                $query->orWhere(function (Builder $query) use ($stale) {
                    $query->where('status', Upload::STATUS_PROCESSING)->where('updated_at', '<=', $stale);
                });
            }
        });
    }
}
