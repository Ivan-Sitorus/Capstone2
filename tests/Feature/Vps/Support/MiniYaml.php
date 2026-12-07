<?php

namespace Tests\Feature\Vps\Support;

use RuntimeException;

/**
 * Minimal YAML subset parser used by the P5-07 static configuration tests.
 *
 * Symfony YAML is not installed in this project, and the test suite must not
 * depend on Python or an external YAML binary. This parser intentionally
 * supports only the subset used by docker/monitoring/*.yml:
 *
 *   - block mappings and block sequences;
 *   - inline `- key: scalar` sequence entries followed by sibling keys;
 *   - single/double quoted scalars, booleans, null, integers, and floats;
 *   - flow sequences of scalars (for example `[200]`);
 *   - full-line comments and blank lines.
 *
 * It rejects tabs, ambiguous indentation, and unsupported syntax so a malformed
 * monitoring file fails the test instead of being silently misread.
 */
final class MiniYaml
{
    /**
     * @return array<mixed>
     */
    public static function parse(string $yaml): array
    {
        $lines = [];

        foreach (preg_split('/\R/', $yaml) ?: [] as $number => $raw) {
            if (trim($raw) === '' || preg_match('/^\s*#/', $raw) === 1) {
                continue;
            }

            if (str_contains($raw, "\t")) {
                throw new RuntimeException('YAML tabs are not supported at line '.($number + 1));
            }

            $indent = strlen($raw) - strlen(ltrim($raw, ' '));

            if ($indent % 2 !== 0) {
                throw new RuntimeException('YAML indentation must use even spaces at line '.($number + 1));
            }

            $lines[] = [
                'indent' => $indent,
                'text' => rtrim(substr($raw, $indent)),
                'line' => $number + 1,
            ];
        }

        if ($lines === []) {
            return [];
        }

        $index = 0;
        $result = self::parseBlock($lines, $index, $lines[0]['indent']);

        if ($index !== count($lines)) {
            throw new RuntimeException('Unparsed YAML content at line '.$lines[$index]['line']);
        }

        if (! is_array($result)) {
            throw new RuntimeException('YAML root must be a mapping or sequence');
        }

        return $result;
    }

    /**
     * @param  array<int, array{indent: int, text: string, line: int}>  $lines
     */
    private static function parseBlock(array $lines, int &$index, int $indent): mixed
    {
        if ($index >= count($lines)) {
            throw new RuntimeException('Unexpected end of YAML');
        }

        $line = $lines[$index];

        if ($line['indent'] !== $indent) {
            throw new RuntimeException('Unexpected indentation at line '.$line['line']);
        }

        if ($line['text'] === '-' || str_starts_with($line['text'], '- ')) {
            return self::parseSequence($lines, $index, $indent);
        }

        return self::parseMapping($lines, $index, $indent);
    }

    /**
     * @param  array<int, array{indent: int, text: string, line: int}>  $lines
     * @return array<string, mixed>
     */
    private static function parseMapping(array $lines, int &$index, int $indent): array
    {
        $mapping = [];

        while ($index < count($lines)) {
            $line = $lines[$index];

            if ($line['indent'] < $indent) {
                break;
            }

            if ($line['indent'] > $indent) {
                throw new RuntimeException('Unexpected nested mapping at line '.$line['line']);
            }

            if ($line['text'] === '-' || str_starts_with($line['text'], '- ')) {
                break;
            }

            if (preg_match('/^([A-Za-z0-9_][A-Za-z0-9_.\/-]*):(?:\s+(.*))?$/', $line['text'], $matches) !== 1) {
                throw new RuntimeException('Unsupported YAML mapping at line '.$line['line']);
            }

            $key = $matches[1];
            $rawValue = $matches[2] ?? '';
            $index++;

            if ($rawValue === '') {
                if ($index < count($lines) && $lines[$index]['indent'] > $indent) {
                    $mapping[$key] = self::parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $mapping[$key] = null;
                }

                continue;
            }

            $mapping[$key] = self::parseScalar($rawValue);
        }

        return $mapping;
    }

    /**
     * @param  array<int, array{indent: int, text: string, line: int}>  $lines
     * @return array<int, mixed>
     */
    private static function parseSequence(array $lines, int &$index, int $indent): array
    {
        $items = [];

        while ($index < count($lines)) {
            $line = $lines[$index];

            if ($line['indent'] < $indent) {
                break;
            }

            if ($line['indent'] > $indent) {
                throw new RuntimeException('Unexpected nested sequence at line '.$line['line']);
            }

            if ($line['text'] !== '-' && ! str_starts_with($line['text'], '- ')) {
                break;
            }

            $item = ltrim(substr($line['text'], 1));
            $index++;

            if ($item === '') {
                if ($index < count($lines) && $lines[$index]['indent'] > $indent) {
                    $items[] = self::parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $items[] = null;
                }

                continue;
            }

            if (preg_match('/^([A-Za-z0-9_][A-Za-z0-9_.\/-]*):(?:\s+(.*))?$/', $item, $matches) !== 1) {
                $items[] = self::parseScalar($item);

                continue;
            }

            $mappingIndent = $indent + 2;
            $key = $matches[1];
            $rawValue = $matches[2] ?? '';
            $mapping = [];

            if ($rawValue === '') {
                if ($index < count($lines) && $lines[$index]['indent'] > $mappingIndent) {
                    $mapping[$key] = self::parseBlock($lines, $index, $lines[$index]['indent']);
                } else {
                    $mapping[$key] = null;
                }
            } else {
                $mapping[$key] = self::parseScalar($rawValue);
            }

            if ($index < count($lines) && $lines[$index]['indent'] === $mappingIndent) {
                $mapping = array_merge($mapping, self::parseMapping($lines, $index, $mappingIndent));
            }

            $items[] = $mapping;
        }

        return $items;
    }

    private static function parseScalar(string $raw): mixed
    {
        $raw = trim($raw);

        if ($raw === '') {
            return '';
        }

        if ($raw[0] === '[' && str_ends_with($raw, ']')) {
            $inner = trim(substr($raw, 1, -1));

            if ($inner === '') {
                return [];
            }

            return array_map(
                static fn (string $item): mixed => self::parseScalar(trim($item)),
                self::splitFlowSequence($inner),
            );
        }

        if (($raw[0] === "'" && str_ends_with($raw, "'")) || ($raw[0] === '"' && str_ends_with($raw, '"'))) {
            return self::unquote($raw);
        }

        return match ($raw) {
            'true' => true,
            'false' => false,
            'null', '~' => null,
            default => self::parseNumberOrString($raw),
        };
    }

    private static function parseNumberOrString(string $raw): mixed
    {
        if (preg_match('/^-?\d+$/', $raw) === 1) {
            return (int) $raw;
        }

        if (preg_match('/^-?\d+\.\d+$/', $raw) === 1) {
            return (float) $raw;
        }

        return $raw;
    }

    private static function unquote(string $raw): string
    {
        $quote = $raw[0];
        $inner = substr($raw, 1, -1);

        if ($quote === "'") {
            return str_replace("''", "'", $inner);
        }

        $decoded = json_decode($raw, true);

        return is_string($decoded) ? $decoded : stripcslashes($inner);
    }

    /**
     * @return array<int, string>
     */
    private static function splitFlowSequence(string $inner): array
    {
        $items = [];
        $buffer = '';
        $quote = null;

        for ($position = 0; $position < strlen($inner); $position++) {
            $character = $inner[$position];

            if ($quote !== null) {
                $buffer .= $character;

                if ($character === $quote && ($position === 0 || $inner[$position - 1] !== '\\')) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                $buffer .= $character;

                continue;
            }

            if ($character === ',') {
                $items[] = $buffer;
                $buffer = '';

                continue;
            }

            $buffer .= $character;
        }

        $items[] = $buffer;

        return $items;
    }
}
