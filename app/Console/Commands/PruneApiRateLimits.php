<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneApiRateLimits extends Command
{
    protected $signature = 'api-rate-limits:prune {--limit=5000}';

    protected $description = 'Remove expired shared API login rate-limit cache entries';

    public function handle(): int
    {
        $limit = max(1, min((int) $this->option('limit'), 5000));
        $expiredKeys = DB::table('api_rate_limits')
            ->where('expiration', '<=', now()->timestamp)
            ->orderBy('expiration')
            ->limit($limit)
            ->pluck('key');

        if ($expiredKeys->isEmpty()) {
            $this->info('No expired API rate-limit entries to prune.');

            return self::SUCCESS;
        }

        $deleted = DB::table('api_rate_limits')->whereIn('key', $expiredKeys)->delete();
        $this->info("Pruned {$deleted} expired API rate-limit entries.");

        return self::SUCCESS;
    }
}
