<?php

declare(strict_types=1);

namespace Tests\Arch;

use App\Platform\Configuration\TypedConfigRegistry;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class TypedConfigUsageTest extends TestCase
{
    public function test_every_registered_setting_has_an_application_consumer(): void
    {
        $appPath = dirname(__DIR__, 2).'/app';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appPath));
        $applicationReads = [];

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if ($source === false || ! str_contains($source, 'TypedConfigService')) {
                continue;
            }

            preg_match_all('/->get\s*\(\s*[\'"]([a-z][a-z0-9_.]+)[\'"]/', $source, $matches);
            array_push($applicationReads, ...$matches[1]);
        }

        $unusedKeys = array_values(array_diff(array_keys(TypedConfigRegistry::all()), $applicationReads));

        self::assertSame([], $unusedKeys, 'Registered keys need production reads via TypedConfigService.');
    }
}
