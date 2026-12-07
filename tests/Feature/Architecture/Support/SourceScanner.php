<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Token-based source scanner for the layer boundary guards.
 *
 * The scan uses PHP's tokenizer instead of raw regex on file contents so a
 * mention inside a comment, docblock, or string cannot create a false
 * violation. This matters in this repository because several docs and
 * comments intentionally mention `env()`, `DB::`, and `request()`.
 *
 * The scanner is deliberately limited to mechanical checks. It does not try
 * to type-infer receivers; see tests/Feature/Architecture/README.md for the
 * exact limits of every rule.
 */
final class SourceScanner
{
    /** @var list<int> */
    private const IGNORED_TOKEN_IDS = [
        T_WHITESPACE,
        T_COMMENT,
        T_DOC_COMMENT,
        T_OPEN_TAG,
        T_CLOSE_TAG,
        T_INLINE_HTML,
    ];

    /** @var array<string, true> */
    private const WRITE_METHODS = [
        'create' => true,
        'update' => true,
        'delete' => true,
        'destroy' => true,
        'forcedelete' => true,
        'truncate' => true,
        'increment' => true,
        'decrement' => true,
        'save' => true,
        'saveorfail' => true,
        'restore' => true,
        'insert' => true,
        'insertorignore' => true,
        'insertgetid' => true,
        'updateorcreate' => true,
        'firstorcreate' => true,
        'updateorinsert' => true,
        'upsert' => true,
    ];

    /** @var list<string> */
    private const ARITHMETIC_OPERATORS = ['+', '-', '*', '/', '%'];

    private const BUSINESS_IDENTIFIER_PATTERN = '/(?:^|[^A-Za-z0-9_])(unit_?price|price|total_?amount|sub_?total|paid_?amount|remaining_?amount|discount|quantity|qty|stock|amount|cost|profit|revenue|tax)(?:$|[^A-Za-z0-9_])/i';

    private readonly string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    /**
     * @return list<string> Paths relative to the repository root, normalized to `/`.
     */
    public function phpFiles(string ...$directories): array
    {
        $files = [];

        foreach ($directories as $directory) {
            $absolute = $this->absolute($directory);

            if (is_file($absolute)) {
                if (strtolower(pathinfo($absolute, PATHINFO_EXTENSION)) === 'php') {
                    $files[] = $this->relative($absolute);
                }

                continue;
            }

            if (! is_dir($absolute)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $files[] = $this->relative($file->getPathname());
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * Global (unqualified/fully-qualified) function calls only.
     *
     * Method calls (`->env(`), static calls (`::env(`), declarations
     * (`function env(`), and instantiations (`new env(`) are not returned.
     *
     * @param  list<string>  $functions
     * @return list<array{line: int, call: string}>
     */
    public function globalCalls(string $path, array $functions): array
    {
        $wanted = array_fill_keys(array_map('strtolower', $functions), true);
        $tokens = $this->tokens($path);
        $calls = [];

        foreach ($tokens as $index => $token) {
            $called = $this->calledFunctionName($token);

            if ($called === null || ! isset($wanted[strtolower($called)])) {
                continue;
            }

            if (($tokens[$index + 1]['text'] ?? null) !== '(') {
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;

            if ($previous !== null && $this->isMemberOrDeclarationContext($previous)) {
                continue;
            }

            $calls[] = [
                'line' => $token['line'],
                'call' => $called,
            ];
        }

        return $calls;
    }

    /**
     * @return list<array{line: int, call: string}>
     */
    public function dbFacadeCalls(string $path): array
    {
        $tokens = $this->tokens($path);
        $calls = [];

        foreach ($tokens as $index => $token) {
            if (! $this->isNameToken($token) || ! $this->isDbClass($token['text'])) {
                continue;
            }

            if (($tokens[$index + 1]['text'] ?? null) !== '::') {
                continue;
            }

            $method = $tokens[$index + 2] ?? null;

            // `DB::class` is a class-string reference, not a database call.
            if ($method === null || $method['id'] === T_CLASS) {
                continue;
            }

            $calls[] = [
                'line' => $token['line'],
                'call' => 'DB::'.$method['text'],
            ];
        }

        return $calls;
    }

    /**
     * Static model/query writes such as `Order::create(...)`.
     *
     * @return list<array{line: int, call: string}>
     */
    public function staticWriteCalls(string $path): array
    {
        $tokens = $this->tokens($path);
        $calls = [];

        foreach ($tokens as $index => $token) {
            if (! $this->isNameToken($token) || ($tokens[$index + 1]['text'] ?? null) !== '::') {
                continue;
            }

            $method = $tokens[$index + 2] ?? null;

            if ($method === null || $method['id'] !== T_STRING || ! isset(self::WRITE_METHODS[strtolower($method['text'])])) {
                continue;
            }

            if (($tokens[$index + 3]['text'] ?? null) !== '(') {
                continue;
            }

            $calls[] = [
                'line' => $token['line'],
                'call' => $token['text'].'::'.$method['text'],
            ];
        }

        return $calls;
    }

    /**
     * Instance writes such as `$record->update([...])` or `$order->save()`.
     *
     * `$this->save()` is excluded because Filament page closures call the
     * page's own `save()` method; it is not a model write. Every other
     * receiver (`$record`, `$this->batch->payments()`, ...) is reported.
     *
     * @return list<array{line: int, call: string}>
     */
    public function instanceWriteCalls(string $path): array
    {
        $tokens = $this->tokens($path);
        $calls = [];

        foreach ($tokens as $index => $token) {
            if ($token['id'] !== T_STRING || ! isset(self::WRITE_METHODS[strtolower($token['text'])])) {
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;

            if ($previous === null || ! in_array($previous['text'], ['->', '?->'], true)) {
                continue;
            }

            if (($tokens[$index + 1]['text'] ?? null) !== '(') {
                continue;
            }

            $receiver = $tokens[$index - 2] ?? null;

            if (strtolower($token['text']) === 'save' && $receiver !== null && $receiver['id'] === T_VARIABLE && $receiver['text'] === '$this') {
                continue;
            }

            $calls[] = [
                'line' => $token['line'],
                'call' => '->'.$token['text'],
            ];
        }

        return $calls;
    }

    /**
     * Transaction openings (`DB::transaction`, `DB::beginTransaction`,
     * `->transaction(`, `->beginTransaction(`).
     *
     * @return list<array{line: int, call: string}>
     */
    public function transactionCalls(string $path): array
    {
        $tokens = $this->tokens($path);
        $calls = [];

        foreach ($tokens as $index => $token) {
            if ($this->isNameToken($token) && $this->isDbClass($token['text'])) {
                $method = $tokens[$index + 2]['text'] ?? null;

                if (($tokens[$index + 1]['text'] ?? null) === '::' && in_array($method, ['transaction', 'beginTransaction'], true)) {
                    $calls[] = [
                        'line' => $token['line'],
                        'call' => 'DB::'.$method,
                    ];
                }

                continue;
            }

            if ($token['id'] !== T_STRING || ! in_array($token['text'], ['transaction', 'beginTransaction'], true)) {
                continue;
            }

            $previous = $tokens[$index - 1] ?? null;

            if ($previous === null || ! in_array($previous['text'], ['->', '?->'], true)) {
                continue;
            }

            if (($tokens[$index + 1]['text'] ?? null) !== '(') {
                continue;
            }

            $calls[] = [
                'line' => $token['line'],
                'call' => '->'.$token['text'],
            ];
        }

        return $calls;
    }

    /**
     * Arithmetic (`+`, `-`, `*`, `/`, `%`) on a line that also references a
     * money/quantity identifier (price, amount, quantity, stock, ...).
     *
     * This is the mechanical proxy for "no business calculations in
     * controllers". It intentionally ignores strings and comments.
     *
     * @return list<array{line: int, call: string}>
     */
    public function businessCalculationCalls(string $path): array
    {
        $tokens = $this->tokens($path);
        $operatorsByLine = [];
        $identifiersByLine = [];

        foreach ($tokens as $token) {
            if ($token['id'] === null && in_array($token['text'], self::ARITHMETIC_OPERATORS, true)) {
                $operatorsByLine[$token['line']][] = $token['text'];

                continue;
            }

            if (! in_array($token['id'], [T_STRING, T_VARIABLE], true)) {
                continue;
            }

            if (preg_match(self::BUSINESS_IDENTIFIER_PATTERN, $token['text']) === 1) {
                $identifiersByLine[$token['line']][] = $token['text'];
            }
        }

        $calls = [];

        foreach ($operatorsByLine as $line => $operators) {
            if (! isset($identifiersByLine[$line])) {
                continue;
            }

            $calls[] = [
                'line' => $line,
                'call' => implode('', array_unique($operators)).' '.implode(', ', array_unique($identifiersByLine[$line])),
            ];
        }

        usort($calls, static fn (array $left, array $right): int => $left['line'] <=> $right['line']);

        return $calls;
    }

    /**
     * @return list<array{line: int, call: string}>
     */
    public function httpGlobalCalls(string $path): array
    {
        return $this->globalCalls($path, ['request', 'session', 'response']);
    }

    /**
     * @return list<array{line: int, call: string}>
     */
    public function envCalls(string $path): array
    {
        return $this->globalCalls($path, ['env']);
    }

    /**
     * @return list<array{id: int|null, text: string, line: int}>
     */
    private function tokens(string $path): array
    {
        $absolute = $this->absolute($path);
        $code = file_get_contents($absolute);

        if ($code === false) {
            throw new \RuntimeException("Unable to read source file: {$absolute}");
        }

        $tokens = [];
        $line = 1;

        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                [$id, $text, $line] = $token;

                if (! in_array($id, self::IGNORED_TOKEN_IDS, true)) {
                    $tokens[] = ['id' => $id, 'text' => $text, 'line' => $line];
                }

                $line += substr_count($text, "\n");

                continue;
            }

            if ($token !== "\n") {
                $tokens[] = ['id' => null, 'text' => $token, 'line' => $line];
            } else {
                $line++;
            }
        }

        return $tokens;
    }

    /**
     * @param  array{id: int|null, text: string, line: int}  $token
     */
    private function calledFunctionName(array $token): ?string
    {
        if ($token['id'] === T_STRING) {
            return $token['text'];
        }

        if (! in_array($token['id'], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
            return null;
        }

        // A fully-qualified call (`\env(...)`) or a namespace-relative call
        // (`namespace\env(...)`) is still a global helper call.
        $parts = explode('\\', trim($token['text'], '\\'));
        $name = end($parts);

        return $name === false ? null : $name;
    }

    /**
     * @param  array{id: int|null, text: string, line: int}  $token
     */
    private function isMemberOrDeclarationContext(array $token): bool
    {
        if (in_array($token['id'], [T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            return true;
        }

        return in_array($token['text'], ['->', '?->', '::', 'new'], true);
    }

    /**
     * @param  array{id: int|null, text: string, line: int}  $token
     */
    private function isNameToken(array $token): bool
    {
        return in_array($token['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true);
    }

    private function isDbClass(string $name): bool
    {
        $parts = explode('\\', ltrim($name, '\\'));

        return strtoupper((string) end($parts)) === 'DB';
    }

    private function absolute(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        if (preg_match('#^[A-Za-z]:/#', $path) === 1 || str_starts_with($path, '/')) {
            return $path;
        }

        return $this->root.'/'.ltrim($path, '/');
    }

    private function relative(string $absolute): string
    {
        $absolute = str_replace('\\', '/', $absolute);

        if (str_starts_with($absolute, $this->root.'/')) {
            return substr($absolute, strlen($this->root) + 1);
        }

        return $absolute;
    }
}
