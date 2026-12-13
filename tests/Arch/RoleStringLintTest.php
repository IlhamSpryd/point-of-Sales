<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

class RoleStringLintTest extends TestCase
{
    public function test_routes_use_abilities_instead_of_role_strings(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        foreach (glob($root.'/routes/*.php') ?: [] as $file) {
            foreach (token_get_all(file_get_contents($file)) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && str_starts_with(substr($token[1], 1), 'role:')) {
                    $violations[] = basename($file).':'.$token[2];
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function test_modules_and_livewire_do_not_call_has_role_directly(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];
        foreach (Finder::create()->files()->name('*.php')->in([$root.'/app/Modules', $root.'/app/Livewire']) as $file) {
            $previous = null;
            foreach (token_get_all($file->getContents()) as $token) {
                if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if (is_array($token) && $token[0] === T_STRING && strcasecmp($token[1], 'hasRole') === 0
                    && in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                    $violations[] = substr($file->getPathname(), strlen($root) + 1).':'.$token[2];
                }
                $previous = is_array($token) ? $token[0] : null;
            }
        }

        self::assertSame([], $violations);
    }
}
