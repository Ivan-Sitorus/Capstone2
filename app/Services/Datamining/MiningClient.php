<?php

namespace App\Services\Datamining;

use App\Models\DataminingRun;
use App\Support\DataminingSelection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Kontrak HTTP stateless ke service Python.
 *
 * Laravel membaca dan membatasi dataset, mengirimnya di body request, lalu
 * memvalidasi payload v2 yang dikembalikan. Tidak ada kredensial/DSN database
 * yang dikirim ke Python.
 */
final class MiningClient
{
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
     * Kirim body ke endpoint `/run` dan kembalikan payload mentah + cache key
     * yang diadopsi. Envelope non-ok dan HTTP gagal menjadi RuntimeException.
     *
     * @param  array<string, mixed>  $body
     * @return array{payload: mixed, cache_key: string}
     */
    public function send(array $body): array
    {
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

        return [
            'payload' => $data['payload'] ?? null,
            'cache_key' => trim((string) $response->header('X-Datamining-Cache-Key')),
        ];
    }

    public function exceptionMessage(Throwable $exception): string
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
}
