<?php
declare(strict_types=1);
namespace JH\Cache;
use \JH\Common\Config;
/**
 * JH Cache Module for JH Soft
 * Supports Memcached, Redis(+4.0), Disk
 * Will fallback to disk if either redis/memcache failed to construct,you can check if changed to disk using checkType()
 * Memcached/Redis is  recommended for great experience or expect more load time.
 */
class Cache
{

    private static float $redisFailedAt = 0.0;
    private const REDIS_RETRY_COOLDOWN = 15.0;

    public ?object $obj = null;
    public ?string $error = null;
    protected array $siteconfig;
    public bool $typeStatus;
    public string $type,$prefix,$cachedir;
    /** @var array<string, mixed> Bounded per-request L1 memoization */
    private array $localMemo = [];
    private const int MAX_LOCAL_MEMO = 512;

    /** Hot, small, read-heavy keys mirrored into APCu L1 (web SAPI only) for sub-50us lookups. */
    private const array APCU_HOT_PREFIXES = [
        'blocks_v4_',
        'nav_categories',
        'all_categories_tree_v1',
        'languages_list',
        'faq_index_v1',
        'censor_v2',
        'ban_ranges',
        'language_map',
        'site_config',
    ];

    private function isApcuEligible(string $key): bool
    {
        if (\PHP_SAPI === 'cli' || !\function_exists('apcu_enabled') || !apcu_enabled()) {
            return false;
        }
        foreach (self::APCU_HOT_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function apcuKey(string $key): string
    {
        return 'jh_' . $this->prefix . $key;
    }

    public function clearMemoryCache(): void
    {
        $this->localMemo = [];
    }

    private function memoSet(string $key, mixed $val): void
    {
        if (\count($this->localMemo) >= self::MAX_LOCAL_MEMO && !\array_key_exists($key, $this->localMemo)) {
            $first = array_key_first($this->localMemo);
            if ($first !== null) {
                unset($this->localMemo[$first]);
            }
        }
        $this->localMemo[$key] = $val;
    }

    public function __construct (?array $option=null)
    {
        $this->siteconfig = Config::siteConfig();
        $cacheType = $this->siteconfig["cache_type"] ?? 'disk';//disk,memcached,redis
        $this->type = strtolower(trim($cacheType));
        $configuredDir = $this->siteconfig["cache_dir"] ?? '/cache';
        $this->cachedir = rtrim(Config::folder(), '/\\') . '/' . ltrim($configuredDir, '/\\');
        $hasPrefix = $this->siteconfig['CACHE_PREFIX'] ?? false;
        $prefixName = $this->siteconfig['CACHE_PREFIX_NAME'] ?? '';
        $this->prefix = $hasPrefix && $prefixName !== '' ? $prefixName . "_" : "";
        switch ($this->type) {
            case "memcached":
                if (class_exists('Memcached')){
                    $this->obj = new \Memcached();
                    $host = $this->siteconfig["cache_memcached_host"] ?? '127.0.0.1';
                    $port = $this->siteconfig["cache_memcached_port"] ?? 11211;
                    @$this->obj->addServer($host, (int)$port);
                    $stat = $this->obj->getVersion();
                    $ok = \is_array($stat) && !\in_array('255.255.255', $stat, true);
                    if ($ok) {
                        $this->typeStatus = true;
                    } else {
                        $this->type = 'disk';
                        $this->error = 'Memcached server unreachable (DISK CACHE ACTIVE)';
                        $this->typeStatus = false;
                    }
                }else{
                    $this->type = "disk";
                    $this->error =  "Memcached extension does not excist (DISK CACHE ACTIVE)";
                    $this->typeStatus = false;
                }
                break;
            case "redis":
                if (self::$redisFailedAt > 0.0 && (microtime(true) - self::$redisFailedAt) < self::REDIS_RETRY_COOLDOWN) {
                    $this->type = 'disk';
                    $this->typeStatus = false;
                    $this->error = 'Redis in reconnect cooldown (DISK CACHE ACTIVE)';
                    break;
                }
                if (class_exists('Redis')) {
                    try {
                        $this->obj = new \Redis();
                        $host = trim((string) ($this->siteconfig['cache_redis_host'] ?? '127.0.0.1'));
                        $port = (int) ($this->siteconfig['cache_redis_port'] ?? 6379);
                        $isSocket = str_starts_with($host, '/') || str_starts_with($host, 'unix://');
                        if ($isSocket) {
                            $socketPath = str_starts_with($host, 'unix://') ? substr($host, 7) : $host;
                            $port = 0;
                            $timeout = 0.3;
                            $persistId = 'jh_sock_' . substr(md5($socketPath), 0, 12);
                            $connected = $this->obj->pconnect($socketPath, $port, $timeout, $persistId);
                        } else {
                            $timeout = ($host === '127.0.0.1' || $host === 'localhost') ? 0.3 : 0.5;
                            $connected = $this->obj->pconnect($host, $port, $timeout, 'jh_' . $host . '_' . $port);
                        }
                        if (!$connected) {
                            throw new \RedisException('pconnect() returned false');
                        }
                        $this->obj->setOption(\Redis::OPT_READ_TIMEOUT, 1.0);
                        if (!empty($this->siteconfig['cache_redis_pass'])) {
                            $this->obj->auth($this->siteconfig['cache_redis_pass']);
                        }
                        self::$redisFailedAt = 0.0;
                        $this->typeStatus = true;
                    } catch (\RedisException $ex) {
                        self::$redisFailedAt = microtime(true);
                        $this->obj = null;
                        $this->error = "Connection failed to redis (DISK CACHE ACTIVE): {$ex->getMessage()}";
                        $this->type = 'disk';
                        $this->typeStatus = false;
                    }
                } else {
                    $this->type = "disk";
                    $this->error =  "Redis extension does not excist (DISK CACHE ACTIVE)";
                    $this->typeStatus = false;
                }
                break;
            default:
                $this->type = "disk";
                $this->typeStatus = true;
        }
    }
    /**
     * serverStatus to check cache engine stats
     * @return mixed
     */
    public function serverStatus():mixed
    {
        switch ($this->type) {
            case "memcached":
                $r = $this->obj->getStats();
                break;
            case "redis":
                $r = $stx = $this->obj->ping();
                break;
            default:
                $r = "using disk cache";
        }
        return $r;
    }

private function keyPath(string $key): string
{
    return $this->cachedir . '/' . $this->prefix . hash('sha256', $key) . '.cache';
}
    /**
     * checkError can be used to log error during construction
     * @return string
     */
public function checkError(): ?string
{
    return $this->error;
}
    /**
     * checkType will return true if the selected cache type is working fine.
     * @return bool false if the cache is fallback to disk
     */
    public function checkType():bool
    {
        return $this->typeStatus;
    }
    /**
     * isCached will check if the cache is running on Memcached or Redis(true)
     * @return bool false for disk
     */
    public function isCached():bool
    {
        return ($this->type=="memcached" || $this->type=="redis")?$this->checkType():false;
    }
    /**
     * set will add data to cache
     * @param string $key
     * @param mixed $val
     * @param int $expire
     * @return bool
     */
    public function set(string $key,mixed $val,int $expire = 0):bool
    {
        $ok = false;
        switch ($this->type) {
            case "memcached":
                $ok = (bool) $this->obj->set($this->prefix.$key, $val, $expire);
                break;
            case "redis":
                if ($expire > 0) {
                    $ok = (bool) $this->obj->set($this->prefix.$key, $this->encodeRedis($val), ['ex' => $expire]);
                } else {
                    $ok = (bool) $this->obj->set($this->prefix.$key, $this->encodeRedis($val));
                }
                break;
            case "disk":
                $cacheFile = $this->keyPath($key);
                $targetDir = dirname($cacheFile);
                if (!is_dir($targetDir)) {
                    if (!@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
                        return false;
                    }
                }
                $payload = ['expires_at' => ($expire > 0) ? (time() + $expire) : 0,'data' => $val];
                $tmpFile = @tempnam($targetDir, 'tmp_');
                if ($tmpFile === false) {
                    return false;
                }
                if (@file_put_contents($tmpFile, $this->encodeRedis($payload)) === false) {
                    @unlink($tmpFile);
                    return false;
                }
                if (@rename($tmpFile, $cacheFile)) {
                    $ok = true;
                    break;
                }
                @unlink($tmpFile);
                return false;
            default:
                return false;
        }
        if ($ok) {
            $this->memoSet($key, $val);
            if ($this->isApcuEligible($key)) {
                $apcuTtl = min(60, $expire > 0 ? $expire : 60);
                @apcu_store($this->apcuKey($key), $val, $apcuTtl);
            }
        }
        return $ok;
    }
    /**
     * check cache engine status
     * @return array{directory: string, driver: string, status: string, writeable: bool|array{driver: string, error: string, status: string}|array{driver: string, result_code: mixed, result_message: mixed, status: string}|array{driver: string, status: string}}
     */
    public function status(): mixed
    {
        $extFlags = [
            'igbinary' => \function_exists('igbinary_serialize'),
            'apcu'     => \function_exists('apcu_enabled') && apcu_enabled(),
            'zstd'     => \function_exists('zstd_compress') && \function_exists('zstd_uncompress'),
        ];
        switch ($this->type) {
        case "memcached":
            //Returns Memcached's native result integer code (e.g., 0 for Memcached::RES_SUCCESS)
            return $extFlags + [
                'status' => 'ONLINE',
                'driver' => 'memcached',
                'result_code' => $this->obj->getResultCode(),
                'result_message' => $this->obj->getResultMessage()
            ];

        case "redis":
            try {
                //Ping returns a string status: "+PONG" on success
                $ping = $this->obj->ping();
                return $extFlags + [
                    'status' => $ping === 'PONG' || $ping === true ? 'ONLINE' : 'OFFLINE',
                    'driver' => 'redis'
                ];
            } catch (\Throwable $th) {
                return $extFlags + [
                    'status' => 'OFFLINE',
                    'driver' => 'redis',
                    'error' => $th->getMessage()
                ];
            }
        case "disk":
            return $extFlags + [
                'status' => 'ONLINE',
                'driver' => 'disk',
                'directory' => $this->cachedir,
                'writeable' => is_writable($this->cachedir)
            ];
        default:
            return $extFlags + [
                'status' => 'No cache running',
                'driver' => $this->type
            ];
        }
    }
    /**
     * delete will remove data from cache
     * @param string $key
     * @return bool
     */
    public function delete(string $key):bool
    {
        unset($this->localMemo[$key]);
        if ($this->isApcuEligible($key)) {
            @apcu_delete($this->apcuKey($key));
        }
        $nvar = $this->prefix . $key;
        switch ($this->type) {
        case "memcached":
            return (bool) $this->obj->delete($nvar);
        case "redis":
            return (bool) $this->obj->unlink($nvar);
        case "disk":
            $cacheFile = $this->keyPath($key);
            if (file_exists($cacheFile)) {
                return @unlink($cacheFile);
            }
            return false;
        default:
            return false;
        }
    }

    /**
     * redisObj for adding guest records
     * @return bool|object false if redis is offline or using different cache
     */
    public function redisObj():object|bool
    {
        return ($this->type=="redis")?(($this->checkType())?$this->obj:false):false;
    }
    /**
     * get will fetch data using key from cache
     * @param string $key
     * @return mixed
     */
    public function get(string $key):mixed
    {
        if (\array_key_exists($key, $this->localMemo)) {
            return $this->localMemo[$key];
        }
        if ($this->isApcuEligible($key)) {
            $hit = false;
            $apcuVal = @apcu_fetch($this->apcuKey($key), $hit);
            if ($hit && $apcuVal !== false) {
                $this->memoSet($key, $apcuVal);
                return $apcuVal;
            }
        }
        $val = false;
        switch ($this->type) {
            case "memcached":
                $res = $this->obj->get($this->prefix.$key);
                $val = $res === false ? false : $res;
                break;
            case "redis":
                $res = $this->obj->get($this->prefix.$key);
                $val = is_string($res) ? $this->decodeRedis($res) : $res;
                break;
            case "disk":
                $file = $this->keyPath($key);

                if (!file_exists($file)) {
                    return false;
                }
                $content = @file_get_contents($file);
                if ($content === false) {
                    return false;
                }
                $payload = $this->decodeRedis($content);
                if (!\is_array($payload) || !isset($payload['expires_at'])) {
                    return false;
                }
                if ($payload['expires_at'] > 0 && time() > $payload['expires_at']) {
                    @unlink($file);
                    return false;
                }
                $val = $payload['data'];
                break;
            default:
                return false;
        }
        if ($val !== false) {
            $this->memoSet($key, $val);
            if ($this->isApcuEligible($key)) {
                @apcu_store($this->apcuKey($key), $val, 60);
            }
        }
        return $val;
    }
    private function encodeRedis(mixed $val): string
    {
        $encoded = '';
        if (\function_exists('igbinary_serialize')) {
            $bin = @igbinary_serialize($val);
            if (\is_string($bin)) {
                $encoded = 'igb:' . $bin;
            }
        }
        if ($encoded === '') {
            $encoded = serialize($val);
        }
        if (\strlen($encoded) > 4096 && \function_exists('zstd_compress')) {
            $compressed = @zstd_compress($encoded, 3);
            if (\is_string($compressed) && \strlen($compressed) < \strlen($encoded)) {
                return 'zst:' . $compressed;
            }
        }
        return $encoded;
    }

    private function decodeRedis(string $raw): mixed
    {
        if (str_starts_with($raw, 'zst:')) {
            if (!\function_exists('zstd_uncompress')) {
                return false;
            }
            $decompressed = @zstd_uncompress(substr($raw, 4));
            if (!\is_string($decompressed)) {
                return false;
            }
            $raw = $decompressed;
        }
        if (str_starts_with($raw, 'igb:') && \function_exists('igbinary_unserialize')) {
            return @igbinary_unserialize(substr($raw, 4));
        }
        return @unserialize($raw, ['allowed_classes' => false]);
    }

    /**
     * Delete multiple cache keys in a single round-trip where supported.
     * @param list<string> $keys
     */
    public function deleteMany(array $keys): int
    {
        $clean = array_values(array_unique(array_filter(
            array_map(static fn($k): string => \is_string($k) ? $k : '', $keys),
            static fn(string $k): bool => $k !== ''
        )));
        if ($clean === []) {
            return 0;
        }
        foreach ($clean as $k) {
            unset($this->localMemo[$k]);
            if ($this->isApcuEligible($k)) {
                @apcu_delete($this->apcuKey($k));
            }
        }
        $prefixed = array_map(fn(string $k): string => $this->prefix . $k, $clean);
        switch ($this->type) {
            case 'redis':
                try {
                    return (int) $this->obj->unlink($prefixed);
                } catch (\Throwable) {
                    return 0;
                }
            case 'memcached':
                if (method_exists($this->obj, 'deleteMulti')) {
                    $this->obj->deleteMulti($prefixed);
                    return \count($clean);
                }
                $deleted = 0;
                foreach ($clean as $k) {
                    if ($this->delete($k)) {
                        $deleted++;
                    }
                }
                return $deleted;
            case 'disk':
                $deleted = 0;
                foreach ($clean as $k) {
                    if ($this->delete($k)) {
                        $deleted++;
                    }
                }
                return $deleted;
            default:
                return 0;
        }
    }

    /**
     * reset method deletes the cache key directly
     * @param string $key
     * @return void
     */
    public function reset(string $key): void
    {
        $this->delete($key);
    }
    /**
     * Tag-aware remember wrapper backed by symfony/cache.
     * @param list<string> $tags
     * @param callable():mixed $compute
     */
    public function rememberTagged(string $key, array $tags, int $ttl, callable $compute): mixed
    {
        return TaggedCache::remember($key, $tags, $ttl, $compute);
    }

    /**
     * Invalidate all entries associated with any of the given tags.
     * @param list<string> $tags
     */
    public function invalidateTags(array $tags): bool
    {
        return TaggedCache::invalidateTags($tags);
    }

    /**
     * flush will clear the whole cached data and key
     * @return bool
     */
    public function flush():bool
    {
        $this->localMemo = [];
        if (\PHP_SAPI !== 'cli' && \function_exists('apcu_enabled') && apcu_enabled()) {
            @apcu_clear_cache();
        }
        TaggedCache::clear();
        switch ($this->type) {
        case "memcached":
            return $this->obj->flush();
        case "redis":
            if ($this->prefix === '') {
                return (bool) $this->obj->flushDB(); // only the selected DB, not the whole server
            }
            $it = null;
            $ok = true;
            while ($keys = $this->obj->scan($it, $this->prefix . '*', 500)) {
                $ok = $this->obj->unlink($keys) !== false && $ok;
            }
            return $ok;
        case "disk":
            if (!is_dir($this->cachedir)) {
                return false;
            }
            $success = true;
            $files = glob($this->cachedir . "/*");
            if ($files === false) {
                return false;
            }
            foreach ($files as $file) {
                if (is_file($file)) {
                    $filename = basename($file);
                    if ($this->prefix !== '') {
                        if (str_starts_with($filename, $this->prefix) && str_ends_with($filename, '.cache')) {
                            if (!@unlink($file)) {
                                $success = false;
                            }
                        }
                    } else {
                        if (str_ends_with($filename, '.cache')) {
                            if (!@unlink($file)) {
                                $success = false;
                            }
                        }
                    }
                }
            }
            return $success;
        default:
            return false;
        }
    }

}
