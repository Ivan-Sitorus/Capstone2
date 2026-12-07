<?php

namespace App\Support\Datamining;

use InvalidArgumentException;

/**
 * Validator kontrak `tables` payload v2: row-set bernama, daftar baris objek
 * dengan kolom bernama dan nilai skalar/null.
 */
final class TablesValidator
{
    /**
     * @param  array<string, mixed>  $tables
     */
    public static function validate(array $tables): void
    {
        foreach ($tables as $name => $rows) {
            MapName::assert($name, 'tables');

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new InvalidArgumentException("tables.{$name} harus berupa daftar baris.");
            }

            $limit = $name === 'rules' ? PayloadContract::MAX_RULES : PayloadContract::MAX_ROWS_PER_TABLE;

            if (count($rows) > $limit) {
                throw new InvalidArgumentException(
                    "tables.{$name} maksimal {$limit} baris.",
                );
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row) || $row === [] || array_is_list($row)) {
                    throw new InvalidArgumentException(
                        "tables.{$name}[{$index}] harus objek baris dengan kolom bernama.",
                    );
                }

                foreach ($row as $column => $value) {
                    if (! is_string($column) || $column === '') {
                        throw new InvalidArgumentException(
                            "tables.{$name}[{$index}] memiliki kolom tanpa nama.",
                        );
                    }

                    if (! is_scalar($value) && $value !== null) {
                        throw new InvalidArgumentException(
                            "tables.{$name}[{$index}].{$column} harus skalar atau null.",
                        );
                    }
                }
            }
        }
    }
}
