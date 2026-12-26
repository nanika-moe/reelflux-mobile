<?php

namespace App\Console\Commands;

use App\Services\Ota\ShellFingerprintCalculator;
use Illuminate\Console\Command;

class OtaFingerprintCommand extends Command
{
    protected $signature = 'ota:fingerprint
                            {--json : Output as JSON}';

    protected $description = 'Show the native shell fingerprint that OTA releases are published for';

    public function handle(ShellFingerprintCalculator $calculator): int
    {
        $shell = $calculator->describe();

        if ($this->option('json')) {
            $this->line(json_encode($shell, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Shell fingerprint', $shell['fingerprint']);
        $this->components->twoColumnDetail('Algorithm', $shell['algorithm']);
        $this->components->twoColumnDetail($shell['core']['name'], $shell['core']['version']);
        $this->components->twoColumnDetail('Bundled PHP', $shell['php']['version'].($shell['php']['icu'] ? ' (ICU)' : ''));

        $this->table(['Plugin', 'Registered', 'Native files', 'Hash'], array_map(
            fn (array $plugin): array => [
                $plugin['name'],
                $plugin['registered'] ? 'yes' : 'no',
                $plugin['files'],
                $plugin['hash'],
            ],
            $shell['plugins'],
        ));

        return self::SUCCESS;
    }
}
