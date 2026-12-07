<?php

namespace App\Services;

use App\Support\StorageUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Format;
use Intervention\Image\Laravel\Facades\Image;

/**
 * Konversi gambar menu ke WebP pada disk logis `media`, termasuk penggantian
 * dan penghapusan berkas lama. Berkas lama baru dihapus setelah berkas baru
 * berhasil ditulis.
 *
 * Konversi membutuhkan GD/Imagick sehingga hanya dipanggil pada profil server;
 * profil Android mematikan capability image_upload dan tidak menjalankan
 * konversi ini.
 *
 * Transaction: no.
 * Side effects: disk logis `media` (`menus/*.webp`).
 * Caller: Menu model, MenuForm, AppServiceProvider.
 */
class MenuImageService
{
    public function convertAndStore(UploadedFile $file, ?string $oldPath = null): ?string
    {
        if (! $file->isValid()) {
            return null;
        }

        $disk = Storage::disk(StorageUrl::disk(StorageUrl::MEDIA));

        $image = Image::decode($file);
        $image->scale(width: 800);

        $filename = 'menu_'.time().'_'.uniqid().'.webp';
        $path = 'menus/'.$filename;

        $encoded = $image->encodeUsingFormat(Format::WEBP, quality: 70);
        $binary = base64_decode($encoded->toBase64());
        $disk->put($path, $binary);

        // Hapus berkas lama hanya setelah berkas baru berhasil ditulis. Bila
        // konversi/penulisan gagal, path lama di DB tetap memiliki berkasnya.
        if ($oldPath && $oldPath !== $path && $disk->exists($oldPath)) {
            $disk->delete($oldPath);
        }

        return $path;
    }

    public function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        $disk = Storage::disk(StorageUrl::disk(StorageUrl::MEDIA));

        if ($disk->exists($path)) {
            $disk->delete($path);
        }
    }

    public function getImageUrl(?string $path): ?string
    {
        return StorageUrl::public($path);
    }
}
