<?php

namespace App\Services\Ota\Contracts;

/**
 * Stores OTA release files in a bucket.
 *
 * Every method throws a RuntimeException when the storage gives no clear
 * answer, so a publish never continues after an unknown result.
 */
interface OtaStorageUploader
{
    /**
     * Determine whether an object key is already in the bucket.
     */
    public function exists(string $key): bool;

    /**
     * Upload a local file to an object key.
     */
    public function putFile(string $key, string $filePath, string $contentType, string $cacheControl): void;

    /**
     * Upload a string to an object key.
     */
    public function putString(string $key, string $contents, string $contentType, string $cacheControl): void;
}
