<?php

namespace App\Console\Commands;

use App\Services\Logistics\Track17Client;
use Illuminate\Console\Command;

class TrackShipment extends Command
{
    protected $signature = 'logistics:track {number : Tracking number} {--carrier= : 17TRACK numeric carrier code} {--register : Register an unknown tracking number, consuming provider quota}';

    protected $description = 'Query shipment tracking through 17TRACK and print safe JSON evidence';

    public function handle(Track17Client $client): int
    {
        $carrier = $this->option('carrier');
        if ($carrier !== null && (! ctype_digit((string) $carrier) || (int) $carrier < 1)) {
            $this->error('--carrier must be a positive numeric 17TRACK carrier code.');

            return self::INVALID;
        }
        $result = $client->lookup((string) $this->argument('number'), $carrier === null ? null : (int) $carrier, (bool) $this->option('register'));
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return in_array($result['status'], ['found', 'not_found', 'pending'], true) ? self::SUCCESS : self::FAILURE;
    }
}
