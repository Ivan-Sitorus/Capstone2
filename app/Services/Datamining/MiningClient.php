<?php

namespace App\Services\Datamining;

use App\Models\DataminingRun;
use App\Profiles\Profile;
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
     * Batas waktu membuka koneksi ke service mining, dalam detik.
     *
     * Binding service Vercel berada di region yang sama dengan `web`
     * (`sin1`) dan health hangat terukur 0,80 s. Lima detik memberi ruang
     * untuk DNS/TLS dan cold start jaringan tanpa membuat permintaan
     * menggantung lama saat host benar-benar tidak dapat dijangkau.
     */
    public const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Batas waktu default pipeline dan hard cap profil Vercel, dalam detik.
     *
     * Pengukuran P6-12: association 1,74 s dan Prophet 3,89 s. Profil Vercel
     * membatasi request sinkron ke 60 detik; profil VPS memakai
     * DATAMINING_TIMEOUT apa adanya (default 900 detik) untuk pipeline
     * Prophet yang lebih panjang. Hard cap yang sama untuk semua profil akan
     * memotong timeout VPS secara diam-diam.
     */
    public const PIPELINE_TIMEOUT_SECONDS = 60;

    /**
     * Satu percobaan awal + paling banyak satu retry saat koneksi gagal.
     */
    private const CONNECTION_ATTEMPTS = 2;

    /**
     * Jeda singkat sebelum retry agar tidak menjadi retry storm.
     */
    private const RETRY_DELAY_MICROSECONDS = 250_000;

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
        $response = $this->postRun($body);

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

    /**
     * Kirim `POST /run` dengan kebijakan timeout/retry eksplisit.
     *
     * Retry hanya berlaku untuk kegagalan koneksi non-timeout (misalnya
     * koneksi ditolak atau DNS gagal), paling banyak satu kali. Timeout tidak
     * di-retry supaya satu request pengguna tidak menunggu 2 x 60 detik, dan
     * respons 4xx/5xx tidak pernah di-retry karena bukan kegagalan koneksi.
     *
     * @param  array<string, mixed>  $body
     */
    private function postRun(array $body): Response
    {
        $url = $this->runUrl();
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                return Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                    ->timeout(self::pipelineTimeoutSeconds())
                    ->acceptJson()
                    ->withHeaders(self::authHeaders())
                    ->post($url, $body);
            } catch (ConnectionException $exception) {
                if ($attempt >= self::CONNECTION_ATTEMPTS || $this->isTimeout($exception)) {
                    throw $exception;
                }

                usleep(self::RETRY_DELAY_MICROSECONDS);
            }
        }
    }

    private function runUrl(): string
    {
        $base = trim((string) config('datamining.url', ''));

        if ($base === '') {
            throw new RuntimeException(
                'DATAMINING_URL belum dikonfigurasi; service data mining tidak dapat dihubungi.',
            );
        }

        return rtrim($base, '/').'/run';
    }

    private function isTimeout(ConnectionException $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'curl error 28');
    }

    public function exceptionMessage(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($exception instanceof ConnectionException) {
            $lower = strtolower($message);
            $timeout = self::pipelineTimeoutSeconds();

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

    /**
     * Batas waktu efektif pipeline untuk profil deployment aktif, dalam detik.
     *
     * Vercel tetap dibatasi 60 detik karena request sinkronnya berjalan di
     * dalam anggaran fungsi platform. VPS (dan profil lain yang kelak
     * mengizinkan run) memakai nilai `datamining.timeout` apa adanya, sehingga
     * DATAMINING_TIMEOUT=900 tidak lagi dipotong menjadi 60 detik oleh client.
     */
    public static function pipelineTimeoutSeconds(): int
    {
        $configured = (int) config('datamining.timeout', self::PIPELINE_TIMEOUT_SECONDS);

        if ($configured <= 0) {
            $configured = self::PIPELINE_TIMEOUT_SECONDS;
        }

        if (Profile::tryFrom((string) config('profiles.active')) === Profile::Vercel) {
            return min(self::PIPELINE_TIMEOUT_SECONDS, $configured);
        }

        return $configured;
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
