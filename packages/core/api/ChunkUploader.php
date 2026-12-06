<?php

declare(strict_types=1);

namespace FluxFiles;

use Aws\S3\S3Client;

class ChunkUploader
{
    private const CHUNK_SIZE = 5 * 1024 * 1024; // 5MB

    /** @var DiskManager */
    private $diskManager;

    public function __construct(DiskManager $diskManager)
    {
        $this->diskManager = $diskManager;
    }

    /**
     * @param array<string,string> $metadata S3 object metadata the finished object is born
     *        with (the owner header — see FileManager::chunkInitMetadata()); it is set here
     *        because a >5 GiB object can never be rewritten by a self-copy afterwards.
     */
    public function initiate(string $disk, string $key, array $metadata = []): array
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        $result = $client->createMultipartUpload([
            'Bucket' => $bucket,
            'Key'    => $key,
        ] + FileManager::s3TypeHeaders($key) + ($metadata !== [] ? ['Metadata' => $metadata] : []));

        return [
            'upload_id'  => $result['UploadId'],
            'key'        => $key,
            'chunk_size' => self::CHUNK_SIZE,
        ];
    }

    /**
     * @param int|null $declaredSize the file size the client declared at init. When given,
     *        the part number must fit it (ceil(size / CHUNK_SIZE)), and once parts exist
     *        their total may not exceed it by more than one chunk: a presigned part PUT
     *        cannot bind its own size (S3 never signs content-length), so this is the
     *        check that stops a client parking unbounded bytes in an unfinished upload
     *        that quota never sees. Over the limit, the upload is aborted (bytes freed).
     */
    public function presignPart(string $disk, string $key, string $uploadId, int $partNumber, int $ttl = 3600, ?int $declaredSize = null): array
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        if ($partNumber < 1 || $partNumber > 10000) {
            throw new ApiException('Invalid part number', 400, 'invalid_parts');
        }
        if ($declaredSize !== null) {
            if ($declaredSize <= 0 || $partNumber > (int) ceil($declaredSize / self::CHUNK_SIZE)) {
                throw new ApiException('Part number exceeds the declared size', 400, 'invalid_parts');
            }
            if ($partNumber > 1 && $this->uploadedBytes($client, $bucket, $key, $uploadId) > $declaredSize + self::CHUNK_SIZE) {
                $this->abort($disk, $key, $uploadId);
                throw new ApiException('Uploaded parts exceed the declared size', 413, 'upload_too_large', ['max' => $declaredSize . ' B']);
            }
        }

        $cmd = $client->getCommand('UploadPart', [
            'Bucket'     => $bucket,
            'Key'        => $key,
            'UploadId'   => $uploadId,
            'PartNumber' => $partNumber,
        ]);

        $request = $client->createPresignedRequest($cmd, "+{$ttl} seconds");

        return [
            'url'         => (string) $request->getUri(),
            'part_number' => $partNumber,
            'expires_at'  => time() + $ttl,
        ];
    }

    public function complete(string $disk, string $key, string $uploadId, array $parts, ?callable $validate = null, bool $overwrite = true): array
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        $multipartUpload = [];
        $previous = 0;
        foreach ($parts as $part) {
            if (!is_array($part) || !isset($part['PartNumber'], $part['ETag'])
                || filter_var($part['PartNumber'], FILTER_VALIDATE_INT) === false
                || (int) $part['PartNumber'] <= $previous || (int) $part['PartNumber'] > 10000
                || !is_string($part['ETag']) || $part['ETag'] === '') {
                throw new ApiException('Invalid multipart parts', 400, 'invalid_parts');
            }
            $previous = (int) $part['PartNumber'];
            $multipartUpload[] = [
                'PartNumber' => (int) $part['PartNumber'],
                'ETag'       => $part['ETag'],
            ];
        }
        if ($multipartUpload === []) {
            throw new ApiException('Multipart parts are required', 400, 'invalid_parts');
        }

        // Bind the real size to the exact part numbers AND ETags being completed.
        // S3 rejects completion if a part changes after this check. Validate before
        // replacing a live key: deleting a rejected object afterwards loses its old bytes.
        $uploaded = [];
        $marker = 0;
        do {
            $page = $client->listParts([
                'Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId,
                'PartNumberMarker' => $marker,
            ]);
            foreach ($page['Parts'] ?? [] as $part) {
                $uploaded[(int) $part['PartNumber']] = $part;
            }
            $truncated = (bool) ($page['IsTruncated'] ?? false);
            $next = (int) ($page['NextPartNumberMarker'] ?? 0);
            if ($truncated && $next <= $marker) {
                throw new ApiException('Invalid multipart listing', 502, 'invalid_parts');
            }
            $marker = $next;
        } while ($truncated);

        $size = 0;
        foreach ($multipartUpload as $part) {
            $stored = $uploaded[$part['PartNumber']] ?? null;
            if ($stored === null || !isset($stored['Size'], $stored['ETag'])
                || trim((string) $stored['ETag'], '"') !== trim($part['ETag'], '"')
                || (int) $stored['Size'] < 0) {
                throw new ApiException('Multipart part is missing or changed', 409, 'invalid_parts');
            }
            $size += (int) $stored['Size'];
        }
        if ($validate !== null) {
            try {
                $validate($size);
            } catch (\Throwable $e) {
                // A refused upload must not leave its parts in the bucket: unfinished
                // multipart bytes are billed but invisible to listings and quota.
                try {
                    $this->abort($disk, $key, $uploadId);
                } catch (\Throwable $ignored) {
                    // best effort; the original refusal is what the client needs
                }
                throw $e;
            }
        }

        $args = [
            'Bucket'          => $bucket,
            'Key'             => $key,
            'UploadId'        => $uploadId,
            'MultipartUpload' => ['Parts' => $multipartUpload],
        ];
        if (!$overwrite) {
            $args['IfNoneMatch'] = '*';
        }
        try {
            $result = $client->completeMultipartUpload($args);
        } catch (\Aws\S3\Exception\S3Exception $e) {
            if (in_array($e->getStatusCode(), [409, 412], true)) {
                throw new ApiException('Destination changed during upload; retry the upload', 409, 'name_conflict');
            }
            throw $e;
        }

        return [
            'key'      => $key,
            'location' => $result['Location'] ?? '',
            'size'     => $size,
        ];
    }

    /** Total bytes already stored in an unfinished multipart upload. */
    private function uploadedBytes($client, string $bucket, string $key, string $uploadId): int
    {
        $total = 0;
        $marker = 0;
        do {
            $page = $client->listParts([
                'Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId,
                'PartNumberMarker' => $marker,
            ]);
            foreach ($page['Parts'] ?? [] as $part) {
                $total += (int) ($part['Size'] ?? 0);
            }
            $truncated = (bool) ($page['IsTruncated'] ?? false);
            $next = (int) ($page['NextPartNumberMarker'] ?? 0);
            if ($truncated && $next <= $marker) {
                break;
            }
            $marker = $next;
        } while ($truncated);
        return $total;
    }

    public function abort(string $disk, string $key, string $uploadId): array
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        try {
            $client->abortMultipartUpload([
                'Bucket'   => $bucket,
                'Key'      => $key,
                'UploadId' => $uploadId,
            ]);
        } catch (\Aws\S3\Exception\S3Exception $e) {
            // Already gone: core aborts a refused upload itself (complete() or an
            // over-size part), so a client's own abort afterwards is a no-op.
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
        }

        return ['aborted' => true];
    }

    /**
     * Delete an object explicitly. Upload policy failures must NOT call this:
     * validate them before completion so an existing destination remains intact.
     */
    public function deleteObject(string $disk, string $key): array
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        $client->deleteObject([
            'Bucket' => $bucket,
            'Key'    => $key,
        ]);

        return ['deleted' => true];
    }
}
