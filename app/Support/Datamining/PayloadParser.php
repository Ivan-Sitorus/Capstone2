<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Parser/normalizer payload data mining v2.
 *
 * Payload v1/legacy tidak dibaca dan tidak dijadikan fallback. Hasil
 * normalisasi selalu berbentuk kanonis: summary berurutan, chart all_items
 * sudah dipecah, dan batas ukuran sudah ditegakkan.
 */
final class PayloadParser
{
    /**
     * @return array<string, mixed>|null Null bila payload bukan v2 yang valid.
     */
    public static function parse(mixed $payload, ?string $type = null): ?array
    {
        if (! is_array($payload)) {
            return null;
        }

        try {
            return self::normalize($payload, $type);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function isValid(mixed $payload, ?string $type = null): bool
    {
        return self::parse($payload, $type) !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(array $payload, ?string $type = null): array
    {
        JsonSafety::assertSafe($payload, 'payload');

        if ($payload === [] || array_is_list($payload)) {
            throw new InvalidArgumentException('Payload data mining harus berupa objek JSON.');
        }

        $missing = array_values(array_diff(PayloadContract::TOP_LEVEL_KEYS, array_keys($payload)));

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Payload data mining v2 wajib memiliki key: '.implode(', ', $missing).'.',
            );
        }

        $extra = array_values(array_diff(array_keys($payload), PayloadContract::TOP_LEVEL_KEYS));

        if ($extra !== []) {
            throw new InvalidArgumentException(
                'Key top-level payload di luar kontrak v2: '.implode(', ', $extra).'.',
            );
        }

        if (($payload['payload_schema_version'] ?? null) !== PayloadContract::SCHEMA_VERSION) {
            throw new InvalidArgumentException(
                'payload_schema_version harus integer '.PayloadContract::SCHEMA_VERSION.'.',
            );
        }

        $summary = $payload['summary'];
        $tables = $payload['tables'];
        $charts = $payload['charts'];
        $warnings = $payload['warnings'];

        if (! is_array($summary) || array_is_list($summary)) {
            throw new InvalidArgumentException('summary harus berupa objek.');
        }

        SummaryValidator::validate($summary, $type);

        if (! is_array($tables) || ($tables !== [] && array_is_list($tables))) {
            throw new InvalidArgumentException('tables harus berupa objek row-set bernama.');
        }

        TablesValidator::validate($tables);

        if (! is_array($charts) || ($charts !== [] && array_is_list($charts))) {
            throw new InvalidArgumentException('charts harus berupa objek chart spec bernama.');
        }

        $charts = ChartSpecValidator::validate($charts);
        $charts = ChartSpecValidator::splitAllItems($charts);

        foreach ($charts as $name => $spec) {
            ChartSpecValidator::validateSpec($name, $spec, false);
        }

        if (! is_array($warnings) || ! array_is_list($warnings)) {
            throw new InvalidArgumentException('warnings harus berupa daftar string.');
        }

        if (count($warnings) > PayloadContract::MAX_WARNINGS) {
            throw new InvalidArgumentException(
                'warnings maksimal '.PayloadContract::MAX_WARNINGS.' item.',
            );
        }

        foreach ($warnings as $index => $warning) {
            if (! is_string($warning)) {
                throw new InvalidArgumentException("warnings[{$index}] harus string.");
            }
        }

        $orderedSummary = SummaryValidator::ordered($summary);

        $canonicalSections = JsonSafety::encode([
            'summary' => $orderedSummary,
            'tables' => $tables,
            'charts' => $charts,
        ]);

        if (strlen($canonicalSections) >= PayloadContract::MAX_CANONICAL_BYTES) {
            throw new InvalidArgumentException(
                'summary + tables + charts harus < 256 KB ('.strlen($canonicalSections).' byte); '
                .'gunakan bounded summary/tabel atau split chart.',
            );
        }

        $normalized = [
            'payload_schema_version' => PayloadContract::SCHEMA_VERSION,
            'summary' => $orderedSummary,
            'tables' => $tables,
            'charts' => $charts,
            'warnings' => array_values($warnings),
        ];

        if (strlen(JsonSafety::encode($normalized)) >= PayloadContract::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Satu payload data mining harus < 1 MiB.');
        }

        return $normalized;
    }

    public static function canonicalBytes(array $payload): int
    {
        return strlen(JsonSafety::encode([
            'summary' => $payload['summary'] ?? [],
            'tables' => $payload['tables'] ?? [],
            'charts' => $payload['charts'] ?? [],
        ]));
    }

    public static function payloadBytes(array $payload): int
    {
        return strlen(JsonSafety::encode($payload));
    }
}
