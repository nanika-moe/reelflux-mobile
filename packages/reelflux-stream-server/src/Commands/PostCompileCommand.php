<?php

namespace Reelflux\StreamServer\Commands;

use Native\Mobile\Plugins\Commands\NativePluginHookCommand;

class PostCompileCommand extends NativePluginHookCommand
{
    protected $signature = 'reelflux:stream-server:post-compile';

    protected $description = 'Allow 127.0.0.1 loopback cleartext stream playback in Android network_security_config.xml';

    public function handle(): int
    {
        if (! $this->isAndroid()) {
            return self::SUCCESS;
        }

        $buildPath = rtrim($this->buildPath(), '/');
        if ($buildPath === '') {
            return self::SUCCESS;
        }

        $xmlPath = $buildPath.'/app/src/main/res/xml/network_security_config.xml';
        if (! is_file($xmlPath)) {
            return self::SUCCESS;
        }

        $xml = file_get_contents($xmlPath);
        if ($xml === false) {
            return self::SUCCESS;
        }

        $patched = self::patchNetworkSecurityConfig($xml);
        if ($patched !== $xml) {
            file_put_contents($xmlPath, $patched);
        }

        return self::SUCCESS;
    }

    public static function patchNetworkSecurityConfig(string $xml): string
    {
        if (str_contains($xml, '>127.0.0.1</domain>')) {
            return $xml;
        }

        $domainBlock = <<<'XML'
    <domain-config cleartextTrafficPermitted="true">
        <domain includeSubdomains="false">127.0.0.1</domain>
        <domain includeSubdomains="false">localhost</domain>
    </domain-config>
</network-security-config>
XML;

        return preg_replace('/<\/network-security-config>/', $domainBlock, $xml, 1) ?? $xml;
    }
}
