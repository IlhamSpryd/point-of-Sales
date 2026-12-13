<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

/**
 * Architecture Guardrail: Cross-Module FQCN Reference & Tier Dependency Direction (ADR-101 / ADR-102 / ADR-111)
 *
 * Enforces that a bounded context only references other bounded contexts through:
 *  - `Contracts\` (public read/write interfaces), or
 *  - `Domain\Events\` (versioned domain events), or
 *  - an explicit `dependsOn` / `allowedDependencies` manifest allowlist, or
 *  - a strictly downstream tier (target tier < actor tier).
 *
 * Detection is performed against the FULL FILE CONTENT (not only `use` statements) so that inline
 * fully-qualified class references such as `\App\Modules\Sales\Models\CustomerInvoice::allStores()`
 * cannot silently bypass module boundaries (GAP-003).
 */
class DependencyDirectionTest extends TestCase
{
    private const FORBIDDEN_MODULE_REFERENCES = [
        'Finance' => 'Sales',
        'Customers' => 'Sales',
    ];

    /**
     * Allowlisted full-content references that are architecturally sanctioned but semantically
     * upstream-only (e.g. a Tier 1 entity exposes an inverse `hasMany` used solely by its own tier's
     * presentation layer). Each entry documents WHY the reference exists; new entries require review.
     *
     * @var array<string, string>
     */
    private const TIER_UPSTREAM_ALLOWLIST = [
        'app/Modules/Organization/Models/Device.php' => 'POS device owns shift history (Sales writes, Organization reads its own tier-1 aggregate).',
        'app/Modules/Organization/Models/Store.php' => 'Store aggregate owns catalog assortment + sales counters for its own reporting surface.',
        'app/Modules/Organization/Models/User.php' => 'Cashier identity owns shift/order history used by Organization profile.',
        'app/Modules/Organization/Models/OperationalUnit.php' => 'Operational unit owns its sales counters.',
        'app/Modules/Organization/Models/Approval.php' => 'Approval ledger references the approved Sales document type.',
        'app/Modules/Organization/Controllers/StoreSwitchController.php' => 'Cross-store pivot uses executive dashboard aggregate (read-only, ADR-104 owner scope).',
        'app/Modules/Catalog/Models/Product.php' => 'Product aggregate exposes sales counters for assortment reporting.',
        'app/Modules/Catalog/Models/ProductVariant.php' => 'Variant aggregate exposes sales counters for assortment reporting.',
    ];

    public function test_dependencies_strictly_follow_tier_hierarchy_and_manifest_allowlists(): void
    {
        $basePath = dirname(__DIR__, 2);
        $modulesDir = $basePath.'/app/Modules';
        $this->assertDirectoryExists($modulesDir);

        $manifests = [];
        $modules = array_filter(scandir($modulesDir) ?: [], fn ($item) => ! in_array($item, ['.', '..'], true) && is_dir($modulesDir.'/'.$item));

        foreach ($modules as $module) {
            $manifestFile = "{$modulesDir}/{$module}/module.json";
            if (file_exists($manifestFile)) {
                $manifests[$module] = json_decode((string) file_get_contents($manifestFile), true);
            }
        }

        $violations = [];

        foreach ($modules as $module) {
            $moduleTier = $manifests[$module]['tier'] ?? 99;
            $allowedDeps = $manifests[$module]['dependsOn'] ?? $manifests[$module]['allowedDependencies'] ?? [];

            $modulePath = "{$modulesDir}/{$module}";
            foreach ($this->scanModuleReferences($modulePath) as $reference) {
                $targetModule = $reference['module'];
                $targetPath = $reference['path'];
                $relPath = $reference['file'];

                if ($targetModule === $module || ! isset($manifests[$targetModule])) {
                    continue; // Intra-module import or unknown namespace (app/ or legacy bridge) is out of scope.
                }

                $targetTier = $manifests[$targetModule]['tier'] ?? 99;
                $isContractOrEvent = str_starts_with($targetPath, 'Contracts\\') || str_starts_with($targetPath, 'Domain\\Events\\');
                $isExplicitlyAllowed = in_array($targetModule, $allowedDeps, true);
                $isDownstreamTier = $targetTier < $moduleTier;
                $isAllowlisted = isset(self::TIER_UPSTREAM_ALLOWLIST[$relPath]);

                if (! $isDownstreamTier && ! $isExplicitlyAllowed && ! $isContractOrEvent && ! $isAllowlisted) {
                    $violations[] = sprintf(
                        '[%s (Tier %d)] references [%s (Tier %d)\\%s] in %s',
                        $module,
                        $moduleTier,
                        $targetModule,
                        $targetTier,
                        $targetPath,
                        $relPath
                    );
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Illegal reverse/cyclic cross-module references discovered violating 6-Tier architecture:\n".implode("\n", $violations)
        );
    }

    public function test_cross_module_model_references_are_forbidden(): void
    {
        $basePath = dirname(__DIR__, 2);
        $violations = [];

        foreach (self::FORBIDDEN_MODULE_REFERENCES as $fromModule => $toModule) {
            $moduleDir = "{$basePath}/app/Modules/{$fromModule}";
            $this->assertDirectoryExists($moduleDir);

            foreach ($this->scanModuleReferences($moduleDir) as $reference) {
                if ($reference['module'] !== $toModule) {
                    continue;
                }

                if (str_starts_with($reference['path'], 'Contracts\\') || str_starts_with($reference['path'], 'Domain\\Events\\')) {
                    continue;
                }

                $violations[] = "{$reference['file']} references {$toModule}\\{$reference['path']}".($reference['line'] > 0 ? " (line {$reference['line']})" : '');
            }
        }

        $this->assertEmpty(
            $violations,
            "Cross-module model references detected (ADR-111 decoupling violation; use Contracts/ or Domain\\Events/ instead):\n"
                .implode("\n", array_unique($violations))
        );
    }

    public function test_finance_has_zero_imports_of_sales_models(): void
    {
        $this->assertCrossModuleModelIsolation('Finance', 'Sales', 'Finance');
    }

    public function test_customers_has_zero_imports_of_sales_models(): void
    {
        $this->assertCrossModuleModelIsolation('Customers', 'Sales', 'Customers');
    }

    public function test_sales_has_zero_imports_of_midtrans(): void
    {
        $basePath = dirname(__DIR__, 2);
        $salesDir = $basePath.'/app/Modules/Sales';
        $this->assertDirectoryExists($salesDir);

        $violations = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($salesDir));

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getRealPath());
            if (preg_match_all('/\bMidtrans\\\\[A-Za-z0-9_\\\\]+/', $content, $matches)) {
                $violations[str_replace($basePath.'/', '', $file->getRealPath())] = $matches[0];
            }
        }

        $this->assertEmpty(
            $violations,
            "Sales module illegally imports Midtrans SDK directly (violates ADR-107 anti-corruption layer):\n".json_encode($violations, JSON_PRETTY_PRINT)
        );
    }

    private function assertCrossModuleModelIsolation(string $fromModule, string $toModule, string $label): void
    {
        $basePath = dirname(__DIR__, 2);
        $moduleDir = $basePath.'/app/Modules/'.$fromModule;
        $this->assertDirectoryExists($moduleDir);

        $violations = [];

        foreach ($this->scanModuleReferences($moduleDir) as $reference) {
            if ($reference['module'] !== $toModule) {
                continue;
            }

            if (str_starts_with($reference['path'], 'Contracts\\') || str_starts_with($reference['path'], 'Domain\\Events\\')) {
                continue;
            }

            $violations[$reference['file'].':'.$reference['line']] = $reference['path'];
        }

        $this->assertEmpty(
            $violations,
            "{$label} illegally references {$toModule} internals directly (violates ADR-111 decoupling):\n".json_encode($violations, JSON_PRETTY_PRINT)
        );
    }

    /**
     * Scan every PHP file of a module for full-content cross-module FQCN references.
     *
     * @return list<array{module: string, path: string, file: string, line: int}>
     */
    private function scanModuleReferences(string $moduleDir): array
    {
        $basePath = dirname(__DIR__, 2);
        $references = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($moduleDir));

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getRealPath());
            $relPath = str_replace($basePath.'/', '', $file->getRealPath());

            if (! preg_match_all('/\\\\?App\\\\Modules\\\\([A-Za-z0-9_]+)\\\\([A-Za-z0-9_\\\\]+)/', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }

            foreach ($matches as $match) {
                $offset = $match[0][1];
                $line = substr_count(substr($content, 0, (int) $offset), "\n") + 1;

                $references[] = [
                    'module' => $match[1][0],
                    'path' => $match[2][0],
                    'file' => $relPath,
                    'line' => $line,
                ];
            }
        }

        return $references;
    }
}
