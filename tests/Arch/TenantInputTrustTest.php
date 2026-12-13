<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

/**
 * Architecture Guardrail: Untrusted Tenant Input Resolution (ADR-104 / DEC-001)
 *
 * `tenant_id` and `store_id` MUST always originate from the authenticated TenantContext — never from
 * a request payload, Livewire property array, or job argument. Accepting them from input is a
 * cross-tenant isolation vector whenever a global scope is legitimately bypassed.
 *
 * Any intentional exception MUST be documented on the same file with:
 *     // @tenant-input-trust: <registered-reason>
 */
class TenantInputTrustTest extends TestCase
{
    /** @var list<string> */
    private const SCAN_ROOTS = [
        'app/Modules/*/Services',
        'app/Modules/*/Application',
    ];

    /**
     * @var list<string>
     */
    private const UNTRUSTED_PATTERNS = [
        '/\$data\s*\[\s*[\'"]tenant_id[\'"]\s*\]/',
        '/\$data\s*\[\s*[\'"]store_id[\'"]\s*\]/',
        '/\$request\s*->\s*input\s*\(\s*[\'"]tenant_id[\'"]\s*\)/',
        '/\$request\s*->\s*input\s*\(\s*[\'"]store_id[\'"]\s*\)/',
        '/\$request\s*->\s*(get|post)\s*\(\s*[\'"]tenant_id[\'"]\s*\)/',
        '/\$input\s*\[\s*[\'"]tenant_id[\'"]\s*\]/',
        '/\$input\s*\[\s*[\'"]store_id[\'"]\s*\]/',
    ];

    public function test_services_resolve_tenant_and_store_from_tenant_context_only(): void
    {
        $basePath = dirname(__DIR__, 2);
        $violations = [];

        foreach (self::SCAN_ROOTS as $pattern) {
            foreach (glob($basePath.'/'.$pattern) ?: [] as $dir) {
                if (! is_dir($dir)) {
                    continue;
                }

                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));

                /** @var \SplFileInfo $file */
                foreach ($iterator as $file) {
                    if (! $file->isFile() || $file->getExtension() !== 'php') {
                        continue;
                    }

                    $content = (string) file_get_contents($file->getRealPath());
                    if (str_contains($content, '@tenant-input-trust:')) {
                        continue;
                    }

                    $relPath = str_replace($basePath.'/', '', $file->getRealPath());

                    foreach (self::UNTRUSTED_PATTERNS as $regex) {
                        if (preg_match_all($regex, $content, $matches, PREG_OFFSET_CAPTURE)) {
                            foreach ($matches[0] as $match) {
                                $line = substr_count(substr($content, 0, (int) $match[1]), "\n") + 1;
                                $violations[] = "{$relPath}:{$line} uses untrusted input '{$match[0]}'. Resolve it from TenantContext instead.";
                            }
                        }
                    }
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Untrusted tenant/store input consumption detected (ADR-104):\n".implode("\n", array_unique($violations))
        );
    }
}
