<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\Common\Config;
use JH\Common\Storage;
use JH\Language;
use League\Flysystem\FilesystemOperator;

/**
 * Stores .torrent files gzip-compressed on disk.
 * Failures now throw \RuntimeException (and also set $error), so callers can react.
 * Not run. Check that the web server cannot serve the storage folder directly.
 */
class FileHandler
{
    /** Refuse to decompress more than this (zip-bomb guard). Real .torrent files are far smaller. */
    private const int MAX_TORRENT_BYTES = 33554432; // 32 MB

    private string $storageDir;
    private FilesystemOperator $fs;
    public bool $status = false;
    public string $error = '';

    public function __construct()
    {
        $config = Config::siteConfig();
        // exactly one trailing slash, whatever the config contains
        $this->storageDir = rtrim(Config::folder() . $config['IMPORT_LOC'] . $config['TORRENT_LOC'], '/\\') . '/';
        $this->fs = Storage::torrents();
    }

    private function fail(string $key): never
    {
        $this->error = Language::service()->trans($key, [], 'torrent');
        throw new \RuntimeException($this->error);
    }

    /**
     * Full path of a file inside the storage folder. Only plain file names are accepted,
     * so a name that came from user input can't point somewhere else ("../../x").
     */
    private function path(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) || str_contains($name, '..')) {
            $this->fail('file.not.found');
        }
        return $this->storageDir . $name;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->storageDir) && !mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
            $this->fail('file.not.found');
        }
    }

    /** Write a file in one piece via Flysystem Storage abstraction. */
    private function writeAtomic(string $path, string $contents): void
    {
        $this->ensureDir();
        $relative = basename($path);
        try {
            $this->fs->write($relative, $contents);
        } catch (\Throwable) {
            $this->fail('file.not.found');
        }
    }

    /**
     * Compress a .torrent file and store it as .gz
     */
    public function compress(string $torrentPath): string
    {
        if (!is_file($torrentPath)) {
            $this->fail('file.not.found');
        }

        $data = file_get_contents($torrentPath);
        if ($data === false) {
            $this->fail('file.not.found');
        }

        $compressed = gzencode($data, 9);
        if ($compressed === false) {
            $this->fail('file.decode.failed');
        }

        $path = $this->path(basename($torrentPath) . '.gz');
        $this->writeAtomic($path, $compressed);

        return $path;
    }

    /**
     * Decompress a stored .torrent.gz file and return the torrent data
     */
    public function decompress(string $compressedPath): string
    {
        if (!is_file($compressedPath)) {
            $this->fail('file.not.found');
        }

        $compressed = file_get_contents($compressedPath);
        if ($compressed === false) {
            $this->fail('file.not.found');
        }

        $data = gzdecode($compressed, self::MAX_TORRENT_BYTES);
        if ($data === false) {
            $this->fail('file.decode.failed');
        }

        return $data;
    }

    /**
     * Send torrent to browser for download.
     * Pass the plain (unescaped) name, not an HTML-escaped one.
     */
    public function download(string $compressedPath, string $downloadName): void
    {
        try {
            $torrentData = $this->decompress($compressedPath);
        } catch (\RuntimeException) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo $this->error;
            exit;
        }

        // ASCII fallback plus the real UTF-8 name, and no quote can end the filename early
        $ascii = trim(preg_replace('/[^A-Za-z0-9._ -]+/', '_', $downloadName), ' .') ?: 'file.torrent';
        $utf8  = rawurlencode($downloadName);

        header('Content-Type: application/x-bittorrent');
        header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''{$utf8}");
        header('Content-Length: ' . \strlen($torrentData));
        header('X-Content-Type-Options: nosniff');
        echo $torrentData;
        exit;
    }

    public function delete(int|string $name): void
    {
        $file = $this->path("{$name}.torrent.gz");
        $relative = basename($file);

        try {
            if (!$this->fs->fileExists($relative)) {
                $this->error = Language::service()->trans('file.not.found', [], 'torrent');
                return;
            }
            $this->fs->delete($relative);
        } catch (\Throwable) {
            @unlink($file);
        }
    }

    /**
     * Store raw torrent data compressed. Throws when the file could not be written.
     * $name example: "42.torrent" -> 42.torrent.gz
     */
    public function storeRaw(string $torrentData, string $name): string
    {
        $compressed = gzencode($torrentData, 9);
        if ($compressed === false) {
            $this->fail('file.decode.failed');
        }

        $path = $this->path($name . '.gz');
        $this->writeAtomic($path, $compressed);

        return $path;
    }

    /**
     * Load raw torrent data from compressed storage
     */
    public function loadRaw(string $name): string
    {
        $relative = basename($this->path($name . '.gz'));
        try {
            if ($this->fs->fileExists($relative)) {
                $compressed = $this->fs->read($relative);
                $data = gzdecode($compressed, self::MAX_TORRENT_BYTES);
                if ($data === false) {
                    $this->fail('file.decode.failed');
                }
                return $data;
            }
        } catch (\RuntimeException $e) {
            throw $e;
        } catch (\Throwable) {
        }
        return $this->decompress($this->path($name . '.gz'));
    }
}
