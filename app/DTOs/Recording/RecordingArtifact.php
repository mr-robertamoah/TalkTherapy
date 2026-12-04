<?php

namespace App\DTOs\Recording;

// SCRUM-490 (TT-3.4c): where a finished recording's file can be had, for the copy-in (TT-3.4f). Exactly one of:
// - a download URL to fetch (Daily's short-lived signed access link -- use it as returned, never store, log or show it
//   to a browser);
// - a key already on one of our disks (a provider writing straight to our bucket, TT-3.4h);
// - a local file (the fake provider's bundled silent clip).
final class RecordingArtifact
{
    private function __construct(
        public readonly ?string $downloadUrl = null,
        public readonly ?string $disk = null,
        public readonly ?string $path = null,
        public readonly ?string $localFile = null,
    ) {}

    public static function download(string $url): self
    {
        return new self(downloadUrl: $url);
    }

    public static function onDisk(string $disk, string $path): self
    {
        return new self(disk: $disk, path: $path);
    }

    public static function localFile(string $absolutePath): self
    {
        return new self(localFile: $absolutePath);
    }
}
