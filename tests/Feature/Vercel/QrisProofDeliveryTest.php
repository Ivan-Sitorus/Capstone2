<?php

namespace Tests\Feature\Vercel;

use App\Actions\UploadQrisProofAction;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Regresi Vercel untuk pengiriman bukti QRIS:
 * - URL bukti ditandatangani relatif karena request https diteruskan sebagai
 *   http ke container (TRUSTED_PROXIES kosong), sehingga signature absolut
 *   selalu ditolak middleware `signed`;
 * - berkas dibaca dari disk fisik yang sama dengan tempat unggahan menulis
 *   (`private-s3`), bukan disk `private` yang hanya ada di vps/android.
 */
final class QrisProofDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => UserStatus::Active->value,
        ]);
    }

    private function proofOrder(): Order
    {
        return Order::factory()->create([
            'order_type' => 'qr',
            'status' => 'pending',
            'payment_method' => 'qris',
            'payment_proof' => 'qris-proofs/proof.png',
            'qris_status' => 'proof_submitted',
        ]);
    }

    public function test_relative_signed_proof_url_validates_after_the_https_to_http_hop(): void
    {
        config(['profiles.active' => 'vercel']);

        // Simulasi boot profil vercel: URL dipaksa https, tetapi request yang
        // sampai ke container tetap plain http.
        URL::forceScheme('https');
        URL::forceRootUrl('https://example.test');

        Storage::fake('private-s3');
        Storage::disk('private-s3')->put('qris-proofs/proof.png', 'proof-bytes');

        $order = $this->proofOrder();
        $cashier = $this->cashier();

        $url = $order->payment_proof_url;

        $this->assertNotNull($url);
        $this->assertStringNotContainsString('://', $url, 'URL bukti harus relatif, bukan absolut https.');
        $this->assertStringStartsWith(
            '/kasir/pesanan/'.$order->public_id.'/qris/proof?',
            $url,
        );

        // GET relatif memakai koneksi plain http. Middleware `signed:relative`
        // harus memvalidasi path+query lalu meneruskan ke controller, bukan
        // menolak dengan 403 karena skema/host berbeda.
        $response = $this->actingAs($cashier, 'web')->get($url);

        $response->assertOk();
        $this->assertSame('proof-bytes', $response->streamedContent());
    }

    public function test_proof_is_streamed_from_the_configured_profile_disk(): void
    {
        config(['profiles.active' => 'vercel']);

        // Disk lama yang di-hard-code pada controller sengaja diisi konten
        // berbeda: bila controller kembali membaca `private`, isi respons
        // akan salah, bukan sekadar 404.
        Storage::fake('private');
        Storage::fake('private-s3');
        Storage::disk('private')->put('qris-proofs/proof.png', 'wrong-disk');
        Storage::disk('private-s3')->put('qris-proofs/proof.png', 'cloud-proof');

        $order = $this->proofOrder();
        $cashier = $this->cashier();

        $this->assertSame('private-s3', UploadQrisProofAction::disk());

        $url = URL::temporarySignedRoute(
            'kasir.order.qris.proof',
            now()->addMinutes(5),
            ['order' => $order->public_id],
            absolute: false,
        );

        $response = $this->actingAs($cashier, 'web')->get($url);

        $response->assertOk();
        $this->assertSame('cloud-proof', $response->streamedContent());
    }
}
