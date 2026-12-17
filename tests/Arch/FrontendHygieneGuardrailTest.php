<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Wave 9C — Frontend Hygiene Guardrail Tests
 *
 * Prevents reintroduction of dead Tailwind token scale classes, legacy confirm
 * partials, native onclick="confirm(...)" dialogs, and raw hex classes.
 */
class FrontendHygieneGuardrailTest extends TestCase
{
    private string $viewsDir;

    private string $projectRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectRoot = dirname(__DIR__, 2);
        $this->viewsDir = $this->projectRoot.'/resources/views';
    }

    /**
     * No dead primary/danger numeric scale Tailwind tokens in Blade views.
     *
     * Allowed: bg-primary, text-primary-foreground, bg-destructive, text-destructive.
     * Forbidden: ring-primary-500, text-primary-700, placeholder-primary-400, text-danger-NNN, bg-danger-NNN, etc.
     */
    public function test_no_dead_primary_danger_scale_tokens_in_views(): void
    {
        /** @var list<string> $violations */
        $violations = [];

        $pattern = '/\b(?:ring|border|text|bg|placeholder|from|to|hover:bg|hover:text|focus:ring|focus:border)-(?:primary|danger)-\d+\b/';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match_all($pattern, $content, $allMatches)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                foreach (array_unique($allMatches[0]) as $token) {
                    $violations[] = "{$relative}: {$token}";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Dead primary/danger numeric-scale Tailwind tokens found in Blade views.\n"
            ."Use semantic tokens (bg-destructive, text-destructive, ring-ring, bg-primary, text-primary-foreground) instead:\n"
            .implode("\n", $violations)
        );
    }

    /**
     * No `placeholder-slate-` utility classes in Blade views.
     * Use `placeholder:text-muted-foreground` instead.
     */
    public function test_no_placeholder_slate_in_views(): void
    {
        $violations = [];

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && str_contains($content, 'placeholder-slate-')) {
                $violations[] = str_replace($this->projectRoot.'/', '', $file);
            }
        }

        $this->assertEmpty(
            $violations,
            "placeholder-slate-NNN found. Use `placeholder:text-muted-foreground` instead:\n"
            .implode("\n", $violations)
        );
    }

    /**
     * No native onclick="...confirm(...)" handlers in Blade views.
     * Destructive actions must use <x-erp.confirm-dialog> via confirmSubmit()/confirmDelete() or erp-confirm.
     */
    public function test_no_native_confirm_onclick_in_views(): void
    {
        $violations = [];
        $pattern = '/onclick=["\'][^"\']*\bconfirm\s*\(/i';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match($pattern, $content, $match)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                $violations[] = "{$relative}: {$match[0]}";
            }
        }

        $this->assertEmpty(
            $violations,
            "Native onclick confirm() handlers found. Use ERP confirm dialog (`confirmSubmit()` / `erp-confirm`) instead:\n"
            .implode("\n", $violations)
        );
    }

    /**
     * The legacy sweetalert-confirm-delete partial must remain deleted.
     * All destructive confirmations must route through the ERP confirm dialog.
     */
    public function test_no_sweetalert_confirm_delete_partial(): void
    {
        $partialPath = $this->viewsDir.'/partials/sweetalert-confirm-delete.blade.php';

        $this->assertFileDoesNotExist(
            $partialPath,
            'Dead sweetalert-confirm-delete partial must remain deleted. '
            .'Use confirmDelete() / confirmSubmit() from erp/confirm-dialog instead.'
        );
    }

    /**
     * No hardcoded arbitrary hex color classes in Blade views.
     * e.g. text-[#abc123], bg-[#fff], border-[#333].
     */
    public function test_no_hardcoded_hex_color_classes_in_views(): void
    {
        $violations = [];
        $pattern = '/(text|bg|border|ring|fill|stroke)-\[#[0-9a-fA-F]{3,6}\]/';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match_all($pattern, $content, $allMatches)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                foreach (array_unique($allMatches[0]) as $token) {
                    $violations[] = "{$relative}: {$token}";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Hardcoded hex color classes found in Blade views.\n"
            ."Use design system semantic tokens (bg-background, text-foreground, bg-card, etc.) instead:\n"
            .implode("\n", $violations)
        );
    }

    /**
     * F-07: Prohibit arbitrary CSS variable color/border/ring utilities (e.g. bg-[var(--chrome-surface)]).
     * Use canonical Tailwind v4 semantic utilities (e.g. bg-chrome-surface) instead.
     */
    public function test_no_arbitrary_css_var_color_utilities_in_views(): void
    {
        $violations = [];
        $pattern = '/\b(?:bg|text|border|ring|fill|stroke)-\[var\(--[^\]]+\)\]/';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match_all($pattern, $content, $allMatches)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                foreach (array_unique($allMatches[0]) as $token) {
                    $violations[] = "{$relative}: {$token}";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Arbitrary CSS var() utilities found in Blade views (use semantic theme tokens instead):\n"
            .implode("\n", $violations)
        );
    }

    /**
     * F-07: Prohibit directional/raw gray-zinc-slate border utilities (e.g. border-t-gray-700) in Blade views.
     */
    public function test_no_directional_raw_gray_border_classes_in_views(): void
    {
        $violations = [];
        $pattern = '/\bborder-(?:t|b|l|r)-(?:gray|zinc|slate|neutral|red|blue|green|emerald|amber|indigo|purple)-\d+\b/';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match_all($pattern, $content, $allMatches)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                foreach (array_unique($allMatches[0]) as $token) {
                    $violations[] = "{$relative}: {$token}";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Directional raw palette border classes found in Blade views (use border-t-foreground / border-border instead):\n"
            .implode("\n", $violations)
        );
    }

    /**
     * F-07: Prohibit invalid Tailwind utility `ring-inset-0` in Blade views.
     */
    public function test_no_invalid_ring_inset_zero_in_views(): void
    {
        $violations = [];
        $pattern = '/\bring-inset-0\b/';

        foreach ($this->iterateBladeFiles() as $file) {
            $content = file_get_contents($file);
            if ($content !== false && preg_match_all($pattern, $content, $allMatches)) {
                $relative = str_replace($this->projectRoot.'/', '', $file);
                foreach (array_unique($allMatches[0]) as $token) {
                    $violations[] = "{$relative}: {$token}";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Invalid `ring-inset-0` class found in Blade views (use `focus-visible:ring-inset focus-visible:ring-2 focus-visible:ring-shell-ring`):\n"
            .implode("\n", $violations)
        );
    }

    /**
     * F-06 & F-07: Ensure `@theme inline` in tokens.css has zero duplicate token declarations
     * and app.css contains zero hardcoded hex background/color declarations.
     */
    public function test_tokens_css_has_zero_duplicate_theme_inline_definitions_and_app_css_has_no_hardcoded_hex(): void
    {
        $tokensCss = file_get_contents($this->projectRoot.'/resources/css/tokens.css') ?: '';
        $this->assertNotSame('', $tokensCss);

        $this->assertSame(
            1,
            preg_match('/@theme\s+inline\s*\{(?<body>.*?)\n\}/s', $tokensCss, $themeBlock),
            'tokens.css must declare a single @theme inline block.'
        );

        preg_match_all('/^\s*(--[a-zA-Z0-9_-]+)\s*:/m', $themeBlock['body'], $propMatches);
        $counts = array_count_values($propMatches[1]);
        $duplicates = array_keys(array_filter($counts, static fn (int $c): bool => $c > 1));

        $this->assertSame(
            [],
            $duplicates,
            'Duplicate token declarations found inside @theme inline in resources/css/tokens.css: '.implode(', ', $duplicates)
        );

        $appCss = file_get_contents($this->projectRoot.'/resources/css/app.css') ?: '';
        $appCssNoComments = (string) preg_replace('/\/\*.*?\*\//s', '', $appCss);
        preg_match_all('/#[0-9a-fA-F]{3,8}\b/', $appCssNoComments, $hexMatches);

        $this->assertSame(
            [],
            $hexMatches[0],
            'Hardcoded hex color literals found in resources/css/app.css (use CSS tokens instead): '.implode(', ', $hexMatches[0])
        );
    }

    /**
     * Wave FE-1B: Forbid direct `isTablesEnabled` / `hasEntitlement` invocations inside
     * Blade views so entitlement booleans are resolved server-side and passed as view data.
     */
    public function test_blade_views_do_not_invoke_tables_enabled_or_entitlement_checks_directly(): void
    {
        $violations = [];

        foreach ($this->iterateBladeFiles() as $filePath) {
            $contents = file_get_contents($filePath) ?: '';
            $relative = str_replace($this->projectRoot.'/', '', $filePath);

            if (preg_match('/->\s*(?:isTablesEnabled|hasEntitlement)\b|\b(?:isTablesEnabled|hasEntitlement)\s*\(/i', $contents) === 1) {
                $violations[] = $relative;
            }
        }

        $this->assertEmpty(
            $violations,
            "Direct `isTablesEnabled` or `hasEntitlement` calls are forbidden in Blade views (pass resolved boolean state from Livewire/controllers):\n"
            .implode("\n", $violations)
        );
    }

    // ---------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------

    /**
     * @return \Generator<string>
     */
    private function iterateBladeFiles(): \Generator
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->viewsDir)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                yield $file->getRealPath();
            }
        }
    }
}
