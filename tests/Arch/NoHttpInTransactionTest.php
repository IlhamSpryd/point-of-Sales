<?php

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\TestCase;

/**
 * Architecture Guardrail: No Gateway / External I/O Calls Inside DB Transactions (ADR-107 / ADR-108)
 *
 * Eventual effects (payment gateway calls, outbound HTTP, synchronous cross-module GL posting)
 * must NEVER execute inside a DB::transaction closure. Doing so extends row-lock lifetime and
 * turns a downstream outage into a failed checkout / payroll. Effects belong in an outbox,
 * a queued job, or a DB::afterCommit() callback.
 */
class NoHttpInTransactionTest extends TestCase
{
    /**
     * Entry points whose bodies may legitimately *enqueue* external work.
     * The enqueue call itself is allowed; only a *direct* invocation is forbidden.
     *
     * @var list<string>
     */
    private const FORBIDDEN_CALLS = [
        'Http::',
        'createSnapToken',
        'requestMidtransSnapToken',
        'verifiedCallback',
        'postAccrualJournal',
        'curl_exec',
        'curl_init',
    ];

    /** @var list<string> */
    private const SCAN_ROOTS = [
        'app/Modules/*/Application',
        'app/Modules/*/Services',
        'app/Livewire',
    ];

    public function test_no_external_io_inside_db_transactions(): void
    {
        $basePath = dirname(__DIR__, 2);
        $violations = [];

        foreach ($this->phpFiles($basePath) as $filePath) {
            $content = (string) file_get_contents($filePath);
            $relPath = str_replace($basePath.'/', '', $filePath);

            // Deferral callbacks (DB::afterCommit / queue dispatch closures) execute AFTER commit and
            // are the sanctioned home for gateway I/O. Remove them before scanning the transaction body
            // so only *synchronous* in-transaction calls are flagged.
            $synchronousBody = $this->stripDeferredCallbacks($content);

            foreach ($this->transactionBodies($synchronousBody) as $body) {
                foreach (self::FORBIDDEN_CALLS as $needle) {
                    if (! str_contains($body['code'], $needle)) {
                        continue;
                    }

                    $callOffset = strpos($body['code'], $needle);
                    $line = $body['startLine'] + substr_count(substr($body['code'], 0, (int) $callOffset), "\n");

                    if (preg_match('/(dispatch|afterCommit|::dispatch)\s*\(/', $this->surroundingStatement($body['code'], (int) $callOffset))) {
                        continue;
                    }

                    $violations[] = "{$relPath}:{$line} -> '{$needle}' invoked directly inside DB::transaction.";
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "External I/O or synchronous cross-module posting executed inside a DB transaction (ADR-107):\n".implode("\n", $violations)
        );
    }

    /**
     * Blank out `DB::afterCommit(...)` and `->dispatch(...)`/`X::dispatch(...)` argument bodies so that
     * deferred gateway calls are not attributed to the surrounding synchronous transaction.
     */
    private function stripDeferredCallbacks(string $content): string
    {
        $patterns = [
            '/DB::afterCommit\s*\(/',
            '/::dispatch\s*\(/',
            '/->dispatch\s*\(/',
        ];

        foreach ($patterns as $pattern) {
            $offset = 0;

            while (true) {
                if (preg_match($pattern, $content, $match, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                    break;
                }

                $start = (int) $match[0][1];
                $body = $this->balancedBody($content, $start);

                if ($body === null) {
                    break;
                }

                $content = substr($content, 0, $start).str_repeat(' ', strlen($body)).substr($content, $start + strlen($body));
                $offset = $start + strlen($body);
            }
        }

        return $content;
    }

    public function test_checkout_order_handler_has_no_http_or_gateway_calls_in_db_transaction(): void
    {
        $basePath = dirname(__DIR__, 2);
        $filePath = $basePath.'/app/Modules/Sales/Application/Handlers/CheckoutOrderHandler.php';
        $this->assertFileExists($filePath);

        $content = (string) file_get_contents($filePath);

        $this->assertDoesNotMatchRegularExpression(
            '/\bHttp::/',
            $content,
            'CheckoutOrderHandler must not make direct Http:: calls inside transaction blocks.'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/\bPaymentGatewayInterface\b/',
            $content,
            'CheckoutOrderHandler must not call PaymentGatewayInterface directly. Gateway calls belong in OnlinePaymentAndWebhookHandler outside DB locks.'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/\b(curl_exec|curl_init)\b/',
            $content,
            'CheckoutOrderHandler must not execute cURL calls.'
        );
    }

    public function test_payroll_approval_dispatches_async_gl_job(): void
    {
        $basePath = dirname(__DIR__, 2);
        $filePath = $basePath.'/app/Livewire/Workforce/PayrollBatchManager.php';
        $this->assertFileExists($filePath);

        $content = (string) file_get_contents($filePath);

        // The payroll approval MUST NOT perform synchronous GL posting...
        $this->assertDoesNotMatchRegularExpression(
            '/postAccrualJournal\s*\(/',
            $content,
            'PayrollBatchManager must not call postAccrualJournal() synchronously. GL posting must be queued (ADR-107).'
        );

        // ...it must dispatch the asynchronous posting job instead.
        $this->assertMatchesRegularExpression(
            '/PostPayrollToGeneralLedgerJob\s*::dispatch\s*\(/',
            $content,
            'PayrollBatchManager must dispatch PostPayrollToGeneralLedgerJob after the DB transaction commits.'
        );
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $basePath): array
    {
        $files = [];

        foreach (self::SCAN_ROOTS as $pattern) {
            $dirs = glob($basePath.'/'.$pattern, GLOB_ONLYDIR) ?: [];

            foreach ($dirs as $dir) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
                /** @var \SplFileInfo $file */
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $files[] = $file->getRealPath();
                    }
                }
            }
        }

        return $files;
    }

    /**
     * Extract the body of each DB::transaction(...) call with its source offset.
     *
     * @return list<array{code: string, startLine: int}>
     */
    private function transactionBodies(string $content): array
    {
        $bodies = [];
        $offset = 0;

        while (($position = strpos($content, 'DB::transaction', $offset)) !== false) {
            $body = $this->balancedBody($content, $position);

            if ($body !== null) {
                $bodies[] = [
                    'code' => $body,
                    'startLine' => substr_count(substr($content, 0, $position), "\n") + 1,
                ];
                $offset = $position + strlen($body);
            } else {
                $offset = $position + strlen('DB::transaction');
            }
        }

        return $bodies;
    }

    /**
     * Read the parenthesised argument list (balanced) starting at the first '(' after the call name.
     */
    private function balancedBody(string $content, int $callPosition): ?string
    {
        $open = strpos($content, '(', $callPosition);
        if ($open === false) {
            return null;
        }

        $depth = 0;
        $length = strlen($content);

        for ($i = $open; $i < $length; $i++) {
            $char = $content[$i];

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;

                if ($depth === 0) {
                    return substr($content, $open, $i - $open + 1);
                }
            }
        }

        return null;
    }

    private function surroundingStatement(string $body, int $offset): string
    {
        $start = max(0, $offset - 120);

        return substr($body, $start, 240);
    }
}
