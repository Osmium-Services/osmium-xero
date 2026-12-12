<?php

declare(strict_types=1);

namespace Osmium\Services\Xero\Models;

/**
 * Xero configuration.
 *
 * File-based config (app/config/services/xero.json.php), matching the
 * Stripe/PayPal/Analytics convention. The client secret is a secret: the
 * settings page never echoes it back, and a blank submission keeps the
 * stored value.
 */
class XeroConfig
{
    /** @var ?\stdClass */
    private static ?object $config = null;
    private static string $configPath = 'app/config/services/xero.json.php';

    /** @return \stdClass */
    public static function get(): object
    {
        $cachedConfig = self::$config;
        $configLoaded = $cachedConfig !== null;
        if ($configLoaded) return $cachedConfig;

        $configExists = \file_exists(self::$configPath);
        if (!$configExists) {
            self::$config = self::defaults();
            return self::$config;
        }

        $content = \file_get_contents(self::$configPath) ?: '';
        $jsonStart = \strpos(haystack: $content, needle: '{');

        $noJsonFound = $jsonStart === false;
        if ($noJsonFound) {
            self::$config = self::defaults();
            return self::$config;
        }

        $decoded = \json_decode(\substr(string: $content, offset: $jsonStart));
        $stored = (array) ($decoded->xero ?? []);

        self::$config = (object) ($stored + (array) self::defaults());

        return self::$config;
    }

    /** @param array<string, mixed> $values */
    public static function save(array $values): void
    {
        $dir = \dirname(self::$configPath);
        $dirExists = \is_dir($dir);
        if (!$dirExists) \mkdir(directory: $dir, permissions: 0755, recursive: true);

        $json = \json_encode(
            value: ['xero' => $values],
            flags: JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        \file_put_contents(self::$configPath, "<?php exit(); ?>\n" . $json . "\n");
        self::clearCache();
    }

    public static function clearCache(): void
    {
        self::$config = null;
    }

    public static function buildService(\Osmium\Core\Library\OsmiumPDO $database): XeroService
    {
        $config = self::get();

        return new XeroService(
            clientId: (string) $config->clientId,
            clientSecret: (string) $config->clientSecret,
            redirectUri: (string) $config->redirectUri,
            database: $database,
        );
    }

    /** @return \stdClass */
    private static function defaults(): object
    {
        return (object) [
            'clientId' => '',
            'clientSecret' => '',
            'redirectUri' => '',
            'salesAccountCode' => '200',
            'allowedTenantName' => '',
        ];
    }
}
