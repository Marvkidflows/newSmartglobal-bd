<?php
// LOCATION: app/Services/Applicant/Storage/CloudinaryPrivateStore.php

namespace App\Services\Applicant\Storage;

class CloudinaryPrivateStore implements DocumentStore
{
    public function __construct(private CloudinaryRawClient $client, private string $folder) {}

    public function driver(): string { return 'cloudinary'; }
    private function id(string $key): string { return trim($this->folder, '/') . '/' . ltrim($key, '/'); }

    public function put(string $realPath, string $key): void { $this->client->upload($realPath, $this->id($key)); }
    public function get(string $key): string { return $this->client->download($this->id($key)); }
    public function exists(string $key): bool { return $this->client->exists($this->id($key)); }
    public function delete(string $key): void { $this->client->delete($this->id($key)); }
}
