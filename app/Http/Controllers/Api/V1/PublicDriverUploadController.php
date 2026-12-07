<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicDriverUploadController extends Controller
{
    public const CATEGORIES = [
        'profileImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp'], 'max_kb' => 3072],
        'carImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp'], 'max_kb' => 4096],
        'driverLicenseImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 'max_kb' => 5120],
        'libreImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 'max_kb' => 5120],
        'nationalIdFrontImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 'max_kb' => 5120],
        'nationalIdBackImage' => ['mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'], 'max_kb' => 5120],
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string', 'in:' . implode(',', array_keys(self::CATEGORIES))],
            'upload_token' => ['required', 'string', 'min:16', 'max:128'],
            'file' => ['required', 'file'],
        ]);

        $rule = self::CATEGORIES[$data['category']];
        $request->validate([
            'file' => ['file', 'max:' . $rule['max_kb'], 'mimes:' . implode(',', $rule['mimes'])],
        ]);

        $file = $request->file('file');
        $mime = strtolower((string) $file->getMimeType());
        $ext = strtolower((string) $file->getClientOriginalExtension());

        $this->assertMimeMatchesCategory($data['category'], $mime, $ext);

        $uuid = (string) Str::uuid();
        $safeExt = $ext ?: $file->guessExtension() ?: 'bin';
        $path = $file->storeAs('temp/driver-uploads/' . date('Y/m/d'), $uuid . '.' . $safeExt, 'local');

        $upload = DriverUpload::create([
            'upload_uuid' => $uuid,
            'upload_token_hash' => hash('sha256', $data['upload_token']),
            'category' => $data['category'],
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $mime,
            'file_size' => $file->getSize() ?: 0,
            'disk' => 'local',
            'path' => $path,
            'expires_at' => now()->addDay(),
        ]);

        return response()->json([
            'ok' => true,
            'upload' => [
                'id' => $upload->upload_uuid,
                'category' => $upload->category,
                'originalName' => $upload->original_name,
                'mimeType' => $upload->mime_type,
                'size' => $upload->file_size,
                'expiresAt' => $upload->expires_at?->toISOString(),
            ],
        ], 201);
    }

    private function assertMimeMatchesCategory(string $category, string $mime, string $ext): void
    {
        $isPdf = $mime === 'application/pdf' || $ext === 'pdf';
        $isImage = str_starts_with($mime, 'image/');
        if ($category === 'profileImage' || $category === 'carImage') {
            if (!$isImage) abort(422, 'This file must be an image.');
        } else {
            if (!$isImage && !$isPdf) abort(422, 'File must be an image or PDF.');
        }
    }
}
