<?php

namespace App\Support\Documents;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

final class DocumentIntegrity
{
    public const MIME_TYPES = ['application/pdf', 'image/jpeg', 'image/png'];
    public const MAX_BYTES = 10485760;

    public static function inspect(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        abort_unless($file->isValid() && $path !== false && is_file($path), 422);
        $size = @filesize($path);
        abort_unless(is_int($size) && $size > 0 && $size <= self::MAX_BYTES, 422);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        abort_unless(in_array($mime, self::MIME_TYPES, true), 422);
        $sha = @hash_file('sha256', $path);
        abort_unless(is_string($sha), 422);
        return [$sha, $mime, $size];
    }

    public static function complianceKey(object $doc): bool
    {
        return Str::isUuid($doc->owner_org_id) && Str::isUuid($doc->id)
            && $doc->storage_key === $doc->owner_org_id.'/'.$doc->id;
    }

    public static function matches(FilesystemAdapter $disk, string $key, string $sha, int $size): bool
    {
        if ($size < 1 || $size > self::MAX_BYTES || !$disk->exists($key)) return false;
        $path = $disk->path($key);
        clearstatcache(true, $path);
        if (!is_file($path) || @filesize($path) !== $size) return false;
        $actual = @hash_file('sha256', $path);
        return is_string($actual) && hash_equals($sha, $actual);
    }

    public static function stored(FilesystemAdapter $disk, object $doc): bool
    {
        return in_array($doc->mime_type, self::MIME_TYPES, true)
            && self::matches($disk, $doc->storage_key, $doc->sha256, (int)$doc->size_bytes);
    }
}
