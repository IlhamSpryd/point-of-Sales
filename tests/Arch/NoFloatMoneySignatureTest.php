<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

/**
 * Architecture Guardrail: Financial Precision & Anti-Float Money Policy (DEC-001 / ADR-106)
 *
 * Enforces that monetary values are never represented as `float` anywhere in the domain layer:
 *  - no `float` / `?float` parameter or return type whose name denotes money,
 *  - no public DTO / promoted property typed `float` with a monetary name,
 *  - no `(float)` casting of monetary values inside the Money VO and Order totals calculator.
 *
 * Monetary amounts MUST be exact decimal strings (BCMath) or integer minor units.
 */
class NoFloatMoneySignatureTest extends TestCase
{
    /**
     * Parameter substrings that indicate monetary amounts.
     *
     * @var list<string>
     */
    private const MONETARY_KEYWORDS = [
        'amount',
        'money',
        'price',
        'balance',
        'debit',
        'credit',
        'total',
        'fee',
        'cost',
        'nominal',
        'subtotal',
        'discount',
        'tax',
        'netpay',
        'grosspay',
        'salary',
        'wage',
    ];

    /**
     * Scan roots for monetary float signatures.
     *
     * @var list<string>
     */
    private const SCAN_ROOTS = [
        'app/Modules/*/Services',
        'app/Modules/*/Application',
        'app/Modules/*/Domain/Services',
        'app/Modules/*/DTOs',
    ];

    /**
     * Files that must never cast monetary values through an IEEE-754 float.
     *
     * @var list<string>
     */
    private const NO_FLOAT_CAST_FILES = [
        'app/Platform/Money/Money.php',
        'app/Modules/Sales/Domain/Services/OrderTotalsCalculatorService.php',
    ];

    public function test_domain_layer_does_not_accept_or_return_raw_float_for_monetary_values(): void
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

                    $content = file_get_contents($file->getRealPath());
                    if ($content === false) {
                        continue;
                    }

                    $relPath = str_replace($basePath.'/', '', $file->getRealPath());

                    foreach ($this->extractFloatSignatures($content) as $signature) {
                        if (! $this->isMonetaryName($signature['name'])) {
                            continue;
                        }

                        $violations[] = "{$relPath}:{$signature['line']} {$signature['context']} -> '{$signature['name']}' is float (use decimal string (BCMath) or Money VO).";
                    }
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Raw float monetary signatures detected in domain layer:\n".implode("\n", array_unique($violations))
        );
    }

    public function test_money_value_object_and_totals_calculator_never_cast_money_through_float(): void
    {
        $basePath = dirname(__DIR__, 2);
        $violations = [];

        foreach (self::NO_FLOAT_CAST_FILES as $relativePath) {
            $filePath = $basePath.'/'.$relativePath;
            $this->assertFileExists($filePath);

            $content = (string) file_get_contents($filePath);
            $lines = explode("\n", $content);

            foreach ($lines as $index => $line) {
                if (! preg_match('/\(float\)/', $line)) {
                    continue;
                }

                // A docblock/comment reference to (float) is informational only.
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
                    continue;
                }

                $violations[] = "{$relativePath}:".($index + 1).' -> '.trim($line);
            }
        }

        $this->assertEmpty(
            $violations,
            "IEEE-754 (float) cast detected on monetary paths (ADR-106):\n".implode("\n", $violations)
        );
    }

    /**
     * Extract monetary `float` signatures.
     *
     * A union is permitted ONLY when it does NOT lead with float, e.g. `string|int|float $amount`
     * (the sanctioned BCMath input contract). A signature leading with `float` — `float $totalDiscount`,
     * `?float $priceOverride`, `float|string` — is a violation.
     *
     * @return list<array{name: string, line: int, context: string}>
     */
    private function extractFloatSignatures(string $content): array
    {
        $signatures = [];

        $patterns = [
            '/(?:public|protected)\s+(?:static\s+)?function\s+([A-Za-z0-9_]+)\s*\(([^)]*)\)/m',
            '/function\s+([A-Za-z0-9_]+)\s*\([^)]*\)\s*:\s*(\??float)\b/m',
            '/(?:public|protected|private|readonly)\s+(\??float)\s+\$([A-Za-z0-9_]+)/m',
        ];

        if (preg_match_all($patterns[0], $content, $methodMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($methodMatches as $match) {
                $line = substr_count(substr($content, 0, (int) $match[0][1]), "\n") + 1;

                foreach (explode(',', $match[2][0]) as $param) {
                    if (! preg_match('/^([?A-Za-z0-9_\\|]+)\s+\$([A-Za-z0-9_]+)\s*$/m', trim($param), $typeMatch)) {
                        continue;
                    }

                    if (! $this->isFloatLeadingUnion($typeMatch[1])) {
                        continue;
                    }

                    $signatures[] = [
                        'name' => strtolower($typeMatch[2]),
                        'line' => $line,
                        'context' => 'method '.$match[1][0].'() parameter',
                    ];
                }
            }
        }

        if (preg_match_all($patterns[1], $content, $returnMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($returnMatches as $match) {
                $signatures[] = [
                    'name' => strtolower($match[1][0]),
                    'line' => substr_count(substr($content, 0, (int) $match[0][1]), "\n") + 1,
                    'context' => 'method '.$match[1][0].'() return type',
                ];
            }
        }

        if (preg_match_all($patterns[2], $content, $propertyMatches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($propertyMatches as $match) {
                $signatures[] = [
                    'name' => strtolower($match[2][0]),
                    'line' => substr_count(substr($content, 0, (int) $match[0][1]), "\n") + 1,
                    'context' => 'property $'.$match[2][0],
                ];
            }
        }

        return $signatures;
    }

    /**
     * `float` is forbidden as the FIRST type of a union; `string|int|float` is the BCMath contract.
     */
    private function isFloatLeadingUnion(string $type): bool
    {
        $parts = explode('|', ltrim($type, '?'));

        return strtolower(ltrim($parts[0], '?')) === 'float';
    }

    private function isMonetaryName(string $name): bool
    {
        foreach (self::MONETARY_KEYWORDS as $keyword) {
            if (str_contains($name, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
