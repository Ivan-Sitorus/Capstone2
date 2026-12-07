<?php

namespace Tests\Feature\Storage\Support;

use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Bungkus disk fake dengan pencatat level transaksi untuk setiap operasi.
 */
trait RecordsStorageIo
{
    private function recordingDisk(string $physicalDisk): LocalFilesystemAdapter
    {
        $fake = Storage::fake($physicalDisk);

        $spy = new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends LocalFilesystemAdapter
        {
            /** @var list<array{operation: string, level: int}> */
            public array $operations = [];

            public function put($path, $contents, $options = [])
            {
                $this->record('put');

                return parent::put($path, $contents, $options);
            }

            public function delete($paths)
            {
                $this->record('delete');

                return parent::delete($paths);
            }

            public function exists($path)
            {
                $this->record('exists');

                return parent::exists($path);
            }

            public function temporaryUrl($path, $expiration, array $options = [])
            {
                $this->record('temporaryUrl');

                return 'https://signed.test/'.$path.'?expiration='.$expiration->getTimestamp();
            }

            private function record(string $operation): void
            {
                $this->operations[] = [
                    'operation' => $operation,
                    'level' => DB::transactionLevel(),
                ];
            }
        };

        Storage::set($physicalDisk, $spy);

        return $spy;
    }
}
