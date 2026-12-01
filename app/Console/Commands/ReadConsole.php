<?php

namespace App\Console\Commands;

use App\Services\ConsoleNew\ConsoleNewConnections;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ReadConsole extends Command
{
    protected $signature = 'console:read
        {resource=connections : connections, orders, order, work-orders, priority-orders, customer-contacts, customer-contact, customer-contact-histories, order-modifications, order-modification, order-modification-histories}
        {--connection= : Explicit terminal key, such as seawave or mydorris}
        {--site= : Resolve a terminal by site key or domain}
        {--order-no= : Order number for detail or filtering}
        {--id= : Communication/modification record ID}
        {--site-id= : Console site ID to disambiguate communication/modification order numbers}
        {--page=1 : Page number}
        {--page-size=20 : Page size, 1 to 100}
        {--archive : Include soft-deleted communication records}
        {--output= : Save raw result under storage/app/private; stdout only reports metadata}';

    protected $description = 'Read a selected Console terminal for investigation; never sends messages or executes business writes';

    public function handle(ConsoleNewConnections $consoles): int
    {
        try {
            $resource = (string) $this->argument('resource');
            if ($resource === 'connections') {
                $this->line(json_encode(array_map(fn ($key) => [
                    ...$consoles->connection($key)->source(),
                    'configured' => $consoles->connection($key)->isConfigured(),
                    'sites' => array_keys(array_filter(config('console.sites', []), fn ($value) => $value === $key)),
                ], array_keys($consoles->definitions())), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }
            $page = filter_var($this->option('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $pageSize = filter_var($this->option('page-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            if ($page === false || $pageSize === false) {
                throw new \RuntimeException('page must be positive and page-size must be between 1 and 100.');
            }
            // Validate the output before making a remote request.
            $output = trim((string) $this->option('output'));
            $path = null;
            if ($output !== '') {
                if (! preg_match('/\A[a-zA-Z0-9_-]+\.json\z/', $output)) {
                    throw new \RuntimeException('--output must be a simple .json filename; results are stored privately.');
                }
                $directory = storage_path('app/private/console-research');
                File::ensureDirectoryExists($directory, 0700);
                if (! chmod($directory, 0700)) {
                    throw new \RuntimeException('Cannot secure the private output directory.');
                }
                $path = $directory.'/'.$output;
                if (file_exists($path) || is_link($path)) {
                    throw new \RuntimeException('Output already exists; choose a new filename.');
                }
            }
            $key = trim((string) $this->option('connection'));
            $site = trim((string) $this->option('site'));
            $number = trim((string) $this->option('order-no'));
            $client = $key !== '' ? $consoles->connection($key) : $consoles->forContext($site, $number);
            $contextKey = $consoles->contextConnectionKey($site, $number);
            if ($key !== '' && $contextKey !== null && $contextKey !== $key) {
                throw new \RuntimeException('Explicit connection conflicts with the site/order routing.');
            }
            $query = in_array($resource, ['order', 'customer-contact', 'order-modification'], true)
                ? [] : ['page' => $page, 'page_size' => $pageSize];
            if (filled($this->option('site-id'))) {
                $siteId = filter_var($this->option('site-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($siteId === false || ! in_array($resource, ['customer-contacts', 'order-modifications'], true)) {
                    throw new \RuntimeException('--site-id must be positive and applies only to customer-contacts or order-modifications.');
                }
                $query['sid'] = $siteId;
            }
            if ($number !== '' && $resource !== 'order') {
                $query[in_array($resource, ['customer-contacts', 'order-modifications'], true) ? 'number' : 'order_no'] = $number;
            }
            if ($this->option('archive')) {
                if ($resource !== 'customer-contacts') {
                    throw new \RuntimeException('--archive applies only to customer-contacts.');
                }
                $query['archive'] = true;
            }
            $identifier = $resource === 'order' ? $number : trim((string) $this->option('id'));
            $result = $client->read($resource, $query, $identifier);
            $result['captured_at'] = now()->toIso8601String();
            if ($path !== null) {
                $handle = fopen($path, 'x');
                if ($handle === false) {
                    throw new \RuntimeException('Cannot create private output file.');
                }
                try {
                    if (! chmod($path, 0600)) {
                        throw new \RuntimeException('Cannot secure the private output file.');
                    }
                    $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($handle, $json) !== strlen($json)) {
                        throw new \RuntimeException('Cannot write the complete private output file.');
                    }
                } finally {
                    fclose($handle);
                }
            }
            $this->line(json_encode([
                'console' => $result['console'], 'resource' => $resource,
                'request_id' => $result['request_id'], 'captured_at' => $result['captured_at'],
                'response_hash' => $result['response_hash'],
                'pagination' => $result['data']['pagination'] ?? null,
                'items_count' => isset($result['data']['items']) ? count($result['data']['items']) : null,
                'data_keys' => array_keys($result['data']), 'private_output' => $path,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
