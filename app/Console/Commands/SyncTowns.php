<?php

namespace App\Console\Commands;

use App\Models\Town;
use App\Services\Mart\MartClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncTowns extends Command
{
    protected $signature = 'mart:sync-towns';

    protected $description = 'Refresh delivery towns and fees (Mart "city" = district, "state" = town)';

    public function handle(MartClient $mart): int
    {
        Log::channel('mart')->info('towns: started');
        $rows = [];

        foreach ($mart->getPatiently('states')['data']['cities'] as $district) {
            foreach ($district['states'] as $town) {
                $rows[] = [
                    'id' => $town['id'],
                    'district_id' => $district['id'],
                    'district_name' => trim($district['name']),
                    'name' => trim($town['name']),
                    'fees' => json_encode($town['delivery']['fees'] ?? []),
                    'available' => (bool) ($town['delivery']['available'] ?? false),
                ];
            }
        }

        if (! $rows) {
            $this->error('Mart returned no towns; nothing changed.');
            Log::channel('mart')->error('towns: Mart returned none, nothing changed');

            return self::FAILURE;
        }

        Town::upsert($rows, ['id']);
        $gone = Town::whereNotIn('id', array_column($rows, 'id'))->where('available', true)->update(['available' => false]);
        Log::channel('mart')->info('towns: finished', [
            'read' => count($rows), 'deliverable' => Town::where('available', true)->count(), 'dropped' => $gone,
        ]);
        $this->info('Synced '.count($rows).' towns.');

        return self::SUCCESS;
    }
}
