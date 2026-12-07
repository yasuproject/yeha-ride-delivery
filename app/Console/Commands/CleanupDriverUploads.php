<?php

namespace App\Console\Commands;

use App\Models\DriverUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanupDriverUploads extends Command
{
    protected $signature = 'uploads:cleanup-driver-temp {--hours=24 : Delete expired/abandoned uploads older than this many hours}';
    protected $description = 'Delete expired or abandoned temporary driver uploads';

    public function handle(): int
    {
        $hours = (int) $this->option('hours');
        $cutoff = now()->subHours(max(1, $hours));

        $uploads = DriverUpload::query()
            ->where(function ($q) use ($cutoff) {
                $q->where('expires_at', '<', now())
                  ->orWhere(function ($q2) use ($cutoff) {
                      $q2->whereNull('used_at')->where('created_at', '<', $cutoff);
                  });
            })
            ->limit(500)
            ->get();

        $deleted = 0;
        foreach ($uploads as $upload) {
            if ($upload->path && Storage::disk($upload->disk)->exists($upload->path)) {
                Storage::disk($upload->disk)->delete($upload->path);
            }
            $upload->delete();
            $deleted++;
        }

        $this->info("Deleted {$deleted} temporary driver uploads.");
        return self::SUCCESS;
    }
}
