<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Services\UploadStorage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permanent public images for email bodies (/i/{key}.{ext}). Recipients open
 * mail days later, so these never expire. Only raster types that were sniffed
 * on upload (Upload::PUBLIC_IMAGE_TYPES - never SVG), served with nosniff and
 * a long immutable cache so Cloudflare and mail proxies keep them.
 */
class PublicImageController extends Controller
{
    public function show(UploadStorage $uploads, string $key, string $ext): Response
    {
        $upload = Upload::where('public_key', $key)->where('kind', 'image')->where('status', 'ready')->first();

        if (! $upload || (Upload::PUBLIC_IMAGE_TYPES[$upload->content_type] ?? null) !== $ext) {
            abort(404);
        }

        $bytes = rescue(fn () => $uploads->disk($upload->storage)->get($upload->storage_key), null, false);
        if (! is_string($bytes)) {
            abort(404);
        }

        return response($bytes, 200, [
            'Content-Type' => $upload->content_type,
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'ETag' => '"'.$upload->sha256.'"',
        ]);
    }
}
