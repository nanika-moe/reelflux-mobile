<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Contracts\Console\Kernel;
use Native\Mobile\Commands\BuildIosAppCommand;
use Native\Mobile\Concerns\PlatformFileOperations;
use Native\Mobile\Concerns\RunsAndroid;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../vendor/autoload.php';

$options = getopt('', ['platform:']);
$platform = is_array($options) && is_string($options['platform'] ?? null)
    ? strtolower(trim($options['platform']))
    : '';

if (! in_array($platform, ['ios', 'android'], true)) {
    fwrite(STDERR, "Usage: php scripts/prepare-native.php --platform=ios|android\n");
    exit(1);
}

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($platform === 'ios') {
    $command = new BuildIosAppCommand;
    $command->setLaravel($app);

    $input = new ArrayInput([
        '--release' => true,
        '--fresh' => true,
        '--no-tty' => true,
    ], $command->getDefinition());
    $output = new OutputStyle($input, new ConsoleOutput);

    $configureCommand = Closure::bind(function () use ($input, $output): void {
        $this->input = $input;
        $this->output = $output;
        $this->components = new Factory($output);
    }, $command, Command::class);
    $configureCommand();

    $prepareIos = Closure::bind(function (): bool {
        $this->basePath = base_path('nativephp/ios');
        $this->logPath = base_path('nativephp/ios-build.log');
        $this->containerPath = $this->basePath.'/NativePHP/';
        $this->appPath = $this->basePath.'/laravel/';
        $this->xcodeProjectPath = $this->basePath.'/NativePHP.xcodeproj';
        $this->target = null;
        $this->verbose = true;
        $this->buildNumber = (int) config('nativephp.version_code', 1);

        if (! is_dir($this->basePath)) {
            $this->error("No iOS project found at [{$this->basePath}]. Run `php artisan native:install ios` first.");

            return false;
        }

        file_put_contents($this->logPath, '');

        $this->bundleLaravelApp();

        return $this->configureXcodeProject();
    }, $command, BuildIosAppCommand::class);

    exit($prepareIos() ? 0 : 1);
}

$command = new class extends Command
{
    use PlatformFileOperations, RunsAndroid;

    protected $signature = 'reelflux:prepare-android {--no-tty}';

    protected string $buildType = 'release';

    public function prepareRelease(): bool
    {
        $this->androidLogPath = base_path($this->androidLogPath);
        file_put_contents($this->androidLogPath, '');

        if (! is_dir(base_path('nativephp/android'))) {
            $this->error('No Android project found at [nativephp/android]. Run `php artisan native:install android` first.');

            return false;
        }

        if (! $this->validateBuildEnvironment()) {
            return false;
        }

        $this->prepareAndroidBuild(
            cleanCache: true,
            excludeDevDependencies: true,
            reuseUnchanged: false,
        );

        return $this->compileAndroidPlugins();
    }
};

$command->setLaravel($app);

$input = new ArrayInput(['--no-tty' => true], $command->getDefinition());
$output = new OutputStyle($input, new ConsoleOutput);

$configureCommand = Closure::bind(function () use ($input, $output): void {
    $this->input = $input;
    $this->output = $output;
    $this->components = new Factory($output);
}, $command, Command::class);
$configureCommand();

exit($command->prepareRelease() ? 0 : 1);
