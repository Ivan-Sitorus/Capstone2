<?php

namespace App\Services;

use App\Enums\DataminingRunStatus;
use App\Exceptions\QueryTooLargeException;
use App\Jobs\RunDataMiningJob;
use App\Models\DataminingRun;
use App\Support\DataminingCacheKey;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use App\Support\Feature;
use App\Support\LimitGuard;
use App\Support\QueryGuard;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Pintu masuk pembuatan run data mining: validasi batas, cache, dispatch job,
 * dan kontrak HTTP stateless ke service Python.
 *
 * Transaction: no (create run + cache + queue / HTTP execute).
 * Side effects: datamining_runs, cache data mining, queued RunDataMiningJob.
 * Caller: Filament DataminingRunAction; RunDataMiningJob.
 *
 * P4-05 contract: Python is stateless compute. Laravel reads and bounds the
 * dataset, sends it inside the request body, and persists the returned payload
 * v2 itself. No DB credentials or adapters are sent to Python.
 */
class DataMiningRunner
{
    /**
     * Tipe yang memakai pipeline Prophet di sisi Python.
     *
     * @var list<string>
     */
    public const PROPHET_TYPES = ['prediction', 'prediction-bahan-baku'];

    /**
     * Tipe yang memakai batas rentang training, bukan forecast.
     *
     * @var list<string>
     */
    public const TRAINING_TYPES = ['clustering', 'clustering-bahan-baku', 'association'];

    /**
     * Versi bentuk dataset yang dikirim ke Python.
     */
    public const DATASET_SCHEMA_VERSION = 1;

    /**
     * Batas baris dataset per request. Laravel berhenti membaca (cursor)
     * begitu batas ini tercapai supaya service Python tidak menerima dataset
     * tak terbatas.
     */
    public const MAX_DATASET_ROWS = 20_000;

    public function __construct(private readonly DataMiningFingerprint $fingerprints) {}

    /**
     * Header autentikasi service Python. Kosong bila secret belum diisi;
     * service Python akan menolak permintaan tanpa header tersebut.
     *
     * @return array<string, string>
     */
    public static function authHeaders(): array
    {
        $key = (string) config('datamining.api_key', '');

        return $key === '' ? [] : ['X-API-Key' => $key];
    }

    public function dispatch(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): DataminingRun {
        $selection ??= DataminingSelection::none();

        $this->assertAllowed($type, $dateFrom, $dateTo);

        $run = DataminingRun::create([
            'type' => $type,
            'status' => DataminingRunStatus::Running->value,
            'parameters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                ...$selection->toArray(),
            ],
        ]);

        // Fingerprint dihitung sekali dan dipakai ulang oleh job, sehingga key
        // cache lokal dan key yang dikembalikan Python selalu identik.
        $cacheKey = $this->cacheKeyObject($type, $dateFrom, $dateTo, $selection);

        $cached = Cache::get($cacheKey->toString());

        if (is_array($cached)) {
            // Cache lama bisa berisi payload v1. Hanya payload v2 yang
            // diadopsi; bentuk lain dibuang tanpa fallback dan run tetap
            // dikirim ke pipeline.
            $canonical = DataminingPayload::parse($cached, $type);

            if ($canonical !== null) {
                $run->forceFill([
                    'status' => DataminingRunStatus::Completed->value,
                    'payload' => $canonical,
                    'error' => null,
                ])->save();

                return $run->refresh();
            }

            Cache::forget($cacheKey->toString());
        }

        RunDataMiningJob::dispatch(
            $run->id,
            $cacheKey->toString(),
            $cacheKey->fingerprint,
            $cacheKey->codeVersion,
        );

        return $run;
    }

    /**
     * Kontrak job: baca dataset bounded, panggil Python, simpan payload v2.
     *
     * Method ini tidak dipanggil dari `dispatch()` karena eksekusi tetap
     * berjalan di queue `datamining`; RunDataMiningJob memanggil `execute()`
     * dengan id run dan cache key yang sudah dimilikinya.
     *
     * @throws RuntimeException saat timeout, koneksi gagal, HTTP gagal, atau
     *                          respons bukan payload v2 yang valid.
     */
    public function execute(
        DataminingRun $run,
        string $cacheKey,
        string $fingerprint = '-',
        string $codeVersion = '3a',
    ): DataminingRun {
        try {
            $parameters = $run->parameters ?? [];

            $selection = DataminingSelection::fromInput(
                $parameters['menu_ids'] ?? [],
                $parameters['ingredient_ids'] ?? [],
                $parameters['horizon_days'] ?? null,
            );

            $dataset = $this->datasetFor(
                $run->type,
                $parameters['date_from'] ?? null,
                $parameters['date_to'] ?? null,
                $selection,
            );

            $body = $this->pipelineRequest(
                $run,
                $dataset,
                $selection,
                $fingerprint,
                $codeVersion,
            );

            $response = Http::timeout($this->pipelineTimeout())
                ->acceptJson()
                ->withHeaders(self::authHeaders())
                ->post(rtrim((string) config('datamining.url'), '/').'/run', $body);

            if ($response->failed()) {
                throw new RuntimeException($this->httpFailureMessage($response));
            }

            $data = $response->json();

            if (! is_array($data) || ($data['status'] ?? null) !== 'ok') {
                $message = is_array($data)
                    ? trim((string) ($data['message'] ?? $data['detail'] ?? ''))
                    : '';

                throw new RuntimeException(
                    $message !== ''
                        ? mb_substr($message, 0, 2000)
                        : 'Service data mining mengembalikan respons yang tidak valid.',
                );
            }

            $payload = DataminingPayload::parse($data['payload'] ?? null, $run->type);

            if ($payload === null) {
                throw new RuntimeException(
                    'Payload data mining v2 tidak valid; hasil tidak disimpan.',
                );
            }

            $run->forceFill([
                'status' => DataminingRunStatus::Completed->value,
                'payload' => $payload,
                'error' => null,
            ])->save();

            $adoptedKey = trim((string) $response->header('X-Datamining-Cache-Key'));

            try {
                Cache::put(
                    $adoptedKey !== '' ? $adoptedKey : $cacheKey,
                    $payload,
                    now()->addSeconds((int) config('datamining.cache_ttl', 3600)),
                );
            } catch (Throwable) {
                // Cache adalah optimasi; kegagalan cache tidak boleh
                // membatalkan run yang payload v2-nya sudah tersimpan.
            }

            return $run->refresh();
        } catch (Throwable $exception) {
            if ($run->status !== DataminingRunStatus::Completed->value) {
                $this->markFailed($run, $this->exceptionMessage($exception));
            }

            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException(
                $this->exceptionMessage($exception),
                0,
                $exception,
            );
        }
    }

    /**
     * Bentuk request HTTP ke service Python. Dataset sudah bounded dan
     * terfilter; tidak ada kredensial/DSN database di body.
     *
     * @param  array{schema_version?: int, rows: list<array<string, mixed>>, total_transactions?: int|null}  $dataset
     * @return array<string, mixed>
     */
    public function pipelineRequest(
        DataminingRun $run,
        array $dataset,
        DataminingSelection $selection,
        string $fingerprint = '-',
        string $codeVersion = '3a',
    ): array {
        $parameters = $run->parameters ?? [];

        return [
            'run_id' => $run->id,
            'type' => $run->type,
            'date_from' => $parameters['date_from'] ?? null,
            'date_to' => $parameters['date_to'] ?? null,
            'menu_ids' => array_values($selection->menuIds),
            'ingredient_ids' => array_values($selection->ingredientIds),
            'horizon_days' => $selection->horizonDays,
            'fingerprint' => $fingerprint,
            'code_version' => $codeVersion,
            'dataset' => $dataset,
        ];
    }

    /**
     * Baca dataset bounded dari database Laravel. Tidak ada koneksi DB di
     * service Python; semua query memakai cursor/chunk dan batas tanggal.
     *
     * @return array{schema_version: int, rows: list<array<string, mixed>>, total_transactions: int}
     */
    public function datasetFor(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): array {
        $selection ??= DataminingSelection::none();
        [$start, $end] = $this->dateBounds($dateFrom, $dateTo);

        $rows = match (true) {
            $type === 'association' => $this->associationDataset($start, $end),
            in_array($type, ['clustering', 'prediction'], true) => $this->orderDataset(
                $start,
                $end,
                $selection->menuIds,
            ),
            in_array($type, ['clustering-bahan-baku', 'prediction-bahan-baku'], true) => $this->ingredientDataset(
                $start,
                $end,
                $selection->ingredientIds,
            ),
            default => throw new QueryTooLargeException(
                "Tipe data mining tidak dikenal: {$type}",
            ),
        };

        return [
            'schema_version' => self::DATASET_SCHEMA_VERSION,
            'rows' => $rows,
            'total_transactions' => $this->countTransactions($start, $end),
        ];
    }

    /**
     * Validasi feature flag, mode degradasi, dan batas rentang sebelum run
     * dibuat. Semua pesan memakai bahasa Indonesia dan membawa status HTTP
     * yang sesuai bila dilempar dari request HTTP.
     */
    public function assertAllowed(string $type, ?string $dateFrom = null, ?string $dateTo = null): void
    {
        if (! Feature::enabled('datamining')) {
            throw new QueryTooLargeException('Fitur data mining sedang dinonaktifkan.', 404);
        }

        if (! LimitGuard::allowsHeavyAnalytics()) {
            throw new QueryTooLargeException(
                'Data mining ditunda sementara karena server berada pada mode '
                .LimitGuard::label().'. Coba lagi saat mode Normal.',
                503,
            );
        }

        $maxDays = in_array($type, self::TRAINING_TYPES, true)
            ? (int) config('limits.datamining_training_max_days')
            : (int) config('limits.datamining_forecast_max_days');

        QueryGuard::assertDateRange($dateFrom, $dateTo, $maxDays);
    }

    public function cacheKey(
        string $type,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?DataminingSelection $selection = null,
    ): string {
        return $this->cacheKeyObject($type, $dateFrom, $dateTo, $selection)->toString();
    }

    /**
     * @return array{0: ?string, 1: ?string} [start inclusive, end exclusive]
     */
    private function dateBounds(?string $dateFrom, ?string $dateTo): array
    {
        $start = $dateFrom !== null && trim($dateFrom) !== ''
            ? substr(trim($dateFrom), 0, 10).' 00:00:00'
            : null;

        $end = null;

        if ($dateTo !== null && trim($dateTo) !== '') {
            $end = (new DateTimeImmutable(substr(trim($dateTo), 0, 10)))
                ->modify('+1 day')
                ->format('Y-m-d').' 00:00:00';
        }

        return [$start, $end];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function orderDataset(?string $start, ?string $end, array $menuIds): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menus as m', 'm.id', '=', 'oi.menu_id')
            ->where('o.status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->when($menuIds !== [], fn ($query) => $query->whereIn('m.id', $menuIds))
            ->selectRaw(
                'DATE(o.created_at) as tanggal, m.name as nama_item, '
                .'SUM(oi.quantity) as jumlah, '
                .'SUM(oi.subtotal - (COALESCE(oi.cost_price, 0) * oi.quantity)) as keuntungan',
            )
            ->groupByRaw('DATE(o.created_at), m.name')
            ->orderByRaw('DATE(o.created_at) ASC, m.name ASC');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Nama Item' => (string) $row->nama_item,
                'Jumlah' => (float) $row->jumlah,
                'Keuntungan' => (float) $row->keuntungan,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.',
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function associationDataset(?string $start, ?string $end): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menus as m', 'm.id', '=', 'oi.menu_id')
            ->where('o.status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->orderBy('oi.id')
            ->selectRaw('DATE(o.created_at) as tanggal, o.order_code as order_id, m.name as nama_item');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Order_id' => (string) $row->order_id,
                'Nama Item' => (string) $row->nama_item,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pesanan pada rentang tanggal tersebut.',
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ingredientDataset(?string $start, ?string $end, array $ingredientIds): array
    {
        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('menu_ingredients as mi', 'mi.menu_id', '=', 'oi.menu_id')
            ->join('ingredients as i', 'i.id', '=', 'mi.ingredient_id')
            ->where('o.status', 'completed')
            ->whereNotNull('mi.ingredient_id')
            ->when($start !== null, fn ($query) => $query->where('o.created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('o.created_at', '<', $end))
            ->when($ingredientIds !== [], fn ($query) => $query->whereIn('i.id', $ingredientIds))
            ->selectRaw(
                'DATE(o.created_at) as tanggal, i.name as bahan_baku, i.unit as unit, '
                .'SUM(oi.quantity * mi.quantity_used) as jumlah_digunakan',
            )
            ->groupByRaw('DATE(o.created_at), i.id, i.name, i.unit')
            ->orderByRaw('DATE(o.created_at) ASC, i.name ASC');

        $rows = $this->rowsFromCursor($query, static function (object $row): array {
            return [
                'Tanggal' => substr((string) $row->tanggal, 0, 10),
                'Bahan_Baku' => (string) $row->bahan_baku,
                'Unit' => (string) $row->unit,
                'Jumlah_Digunakan' => (float) $row->jumlah_digunakan,
            ];
        });

        if ($rows === []) {
            throw new QueryTooLargeException(
                'Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.',
            );
        }

        return $rows;
    }

    /**
     * @param  callable(object): array<string, mixed>  $map
     * @return list<array<string, mixed>>
     */
    private function rowsFromCursor($query, callable $map): array
    {
        $rows = [];

        foreach ($query->cursor() as $row) {
            if (count($rows) >= self::MAX_DATASET_ROWS) {
                throw new QueryTooLargeException(
                    'Dataset data mining melebihi batas '.self::MAX_DATASET_ROWS
                    .' baris; persempit rentang tanggal atau pilihan item.',
                );
            }

            $rows[] = $map($row);
        }

        return $rows;
    }

    private function countTransactions(?string $start, ?string $end): int
    {
        return (int) DB::table('orders')
            ->where('status', 'completed')
            ->when($start !== null, fn ($query) => $query->where('created_at', '>=', $start))
            ->when($end !== null, fn ($query) => $query->where('created_at', '<', $end))
            ->count('id');
    }

    private function pipelineTimeout(): int
    {
        return max(1, (int) config('datamining.timeout', 900));
    }

    private function httpFailureMessage(Response $response): string
    {
        $detail = $response->json('message') ?? $response->json('detail');

        if (is_string($detail) && trim($detail) !== '') {
            return mb_substr(trim($detail), 0, 2000);
        }

        $status = $response->status();

        return match (true) {
            in_array($status, [401, 403], true) => "Service data mining menolak autentikasi (HTTP {$status}).",
            $status >= 500 => "Pipeline data mining gagal di server (HTTP {$status}).",
            default => "Pipeline data mining gagal (HTTP {$status}).",
        };
    }

    private function exceptionMessage(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($exception instanceof ConnectionException) {
            $lower = strtolower($message);
            $timeout = $this->pipelineTimeout();

            if (str_contains($lower, 'timed out')
                || str_contains($lower, 'timeout')
                || str_contains($lower, 'curl error 28')) {
                return "Pipeline data mining melebihi batas waktu {$timeout} detik.";
            }

            return 'Tidak dapat terhubung ke service data mining.';
        }

        return $message !== ''
            ? mb_substr($message, 0, 2000)
            : 'Pipeline data mining gagal tanpa pesan error.';
    }

    private function markFailed(DataminingRun $run, string $message): void
    {
        $run->forceFill([
            'status' => DataminingRunStatus::Failed->value,
            'error' => mb_substr($message, 0, 2000),
        ])->save();
    }

    private function cacheKeyObject(
        string $type,
        ?string $dateFrom,
        ?string $dateTo,
        ?DataminingSelection $selection,
    ): DataminingCacheKey {
        return new DataminingCacheKey(
            $type,
            $dateFrom,
            $dateTo,
            $selection ?? DataminingSelection::none(),
            trim($this->fingerprints->for($type)),
            trim((string) config('datamining.code_version', '3a')) ?: '3a',
        );
    }
}
