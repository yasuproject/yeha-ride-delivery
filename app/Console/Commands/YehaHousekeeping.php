<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class YehaHousekeeping extends Command
{
    protected $signature = 'yeha:housekeeping {--days=30 : Delete old logs/temp files older than N days}';
    protected $description = 'Clean old logs/temp files and stale records to reduce storage/DB load';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $deletedFiles = 0;

        foreach ([storage_path('logs'), storage_path('framework/cache/data')] as $dir) {
            if (!File::isDirectory($dir)) continue;
            foreach (File::files($dir) as $file) {
                if ($file->getMTime() < $cutoff->getTimestamp() && preg_match('/\.log$|\.json$/', $file->getFilename())) {
                    @File::delete($file->getPathname());
                    $deletedFiles++;
                }
            }
        }

        // Old expired tokens/sessions/notifications (safe cleanup)
        $tables = [
            ['personal_access_tokens', 'expires_at'],
            ['sessions', 'last_activity'], // last_activity is unix timestamp in some setups; guard below
        ];
        foreach ($tables as [$table, $col]) {
            if (!DB::getSchemaBuilder()->hasTable($table)) continue;
            try {
                if ($table === 'sessions') {
                    DB::table($table)->where('last_activity', '<', $cutoff->getTimestamp())->delete();
                } else {
                    DB::table($table)->whereNotNull($col)->where($col, '<', $cutoff)->delete();
                }
            } catch (\Throwable $e) { $this->warn($table.': '.$e->getMessage()); }
        }

        if (DB::getSchemaBuilder()->hasTable('notifications')) {
            try {
                DB::table('notifications')->whereNull('read_at')->where('created_at', '<', now()->subDays(60))->delete();
            } catch (\Throwable $e) { $this->warn('notifications: '.$e->getMessage()); }
        }

        $this->info("Housekeeping done. deleted_files={$deletedFiles} cutoff={$cutoff->toDateTimeString()}");
        return self::SUCCESS;
    }
}
