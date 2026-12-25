<?php
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- engine code runs outside WordPress, where WP_Filesystem is not available.
namespace Dosya\Backup\Support;

/** The files that keep a web server from serving a folder of ours, which on many hosts lies inside the web root. */
final class WebDeny
{
    public const FILES = [
        'index.php' => "<?php\n// Silence is golden.\n",
        '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
        'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
    ];

    public static function write(string $dir): void
    {
        foreach (self::FILES as $name => $body) {
            if (!is_file($dir . '/' . $name)) {
                file_put_contents($dir . '/' . $name, $body);
            }
        }
    }
}
