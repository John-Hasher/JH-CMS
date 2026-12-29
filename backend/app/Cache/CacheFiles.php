<?php
declare(strict_types=1);
namespace JH\Cache;
use JH\Cache\Cache;

class CacheFiles extends Cache
{
    public object|bool $cacheEngine;
    private mixed $pdo;
    public int $dataexpire = 2592000;
    private array $itable = ["categories"=>"id"];
    private array $table  = ["countries","censor","categories"];

    public function __construct()
    {
        $cache = new Cache();
        $this->cacheEngine = ($cache->isCached())?$cache:false;
        $this->pdo = new \JH\DB\Dbexec();

    }

    public function refreshAll($s=""):string|bool
    {
        return $this->loadTables(true, (string) $s);
    }

    public function doAll($s=""):string|bool
    {
        return $this->loadTables(false, (string) $s);
    }

    private function loadTables(bool $overwrite, string $s = ''): string|bool
    {
        if (!$this->cacheEngine) {
            return false;
        }
        $r = '';
        $rs1 = false;
        $rs2 = false;

        $fetched = [];
        if (\is_array($this->itable)) {
            foreach ($this->itable as $k => $id) {
                $rows = $this->pdo->run("SELECT * FROM $k", null, 'ALL');
                if (!\is_array($rows)) {
                    continue;
                }
                $fetched[$k] = $rows;
                foreach ($rows as $res) {
                    $key = "{$k}_{$res[$id]}";
                    if (!$overwrite && $this->cacheEngine->get($key)) {
                        $r .= "data of table $k with id " . $res[$id] . " already excist on memcached</br>";
                        continue;
                    }
                    if ($this->cacheEngine->Set($key, $res, $this->dataexpire)) {
                        $r .= "data of table {$k} with id " . $res[$id] . " added on memcached</br>";
                        $rs1 = true;
                    }
                }
            }
        }

        if (\is_array($this->table)) {
            foreach ($this->table as $t) {
                $rows = $fetched[$t] ?? $this->pdo->run("SELECT * FROM $t", null, 'ALL');
                if (!\is_array($rows)) {
                    continue;
                }
                if ($overwrite) {
                    $this->cacheEngine->Delete($t);
                } elseif ($this->cacheEngine->get($t)) {
                    $r .= "data of table $t already excist on memcached</br>";
                    continue;
                }
                if ($this->cacheEngine->Set($t, $rows, $this->dataexpire)) {
                    $r .= "data of table $t  added on memcached</br>";
                    $rs2 = true;
                }
            }
        }

        if ($overwrite && $s === '') {
            return $rs1 && $rs2;
        }
        return $s === '' ? ($overwrite ? false : '') : $r . ($overwrite ? 'end</br>' : 'end');
    }


}
