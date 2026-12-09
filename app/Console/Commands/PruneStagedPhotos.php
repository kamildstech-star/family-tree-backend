<?php

namespace App\Console\Commands;

use App\Family\Photos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PruneStagedPhotos extends Command
{
    protected $signature = 'family:prune-photos';

    protected $description = 'Remove expired, unattached photo uploads after rechecking attachment state';

    public function handle(): int
    {
        $cutoff = now()->subHours(config('family.orphan_photo_hours'));
        $count = 0;
        DB::table('media')->whereNull('person_id')->where('created_at', '<', $cutoff)
            ->chunkById(100, function ($rows) use ($cutoff, &$count) {
                foreach ($rows as $candidate) {
                    $count += (int) DB::transaction(function () use ($candidate, $cutoff) {
                        $row = DB::table('media')->where('id', $candidate->id)->whereNull('person_id')
                            ->where('created_at', '<', $cutoff)->lockForUpdate()->first();
                        if (! $row) {
                            return false;
                        }
                        Photos::discard($row);

                        return true;
                    }, 3);
                }
            });
        $this->info("Removed $count expired staged photos.");

        return self::SUCCESS;
    }
}
