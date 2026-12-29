<?php
declare(strict_types=1);

/**
 * CLI-only script to resize and re-encode animated WebP emojis in public_html/static/emoji/.
 *
 * Usage:
 *   php bin/optimize_emojis.php [--size=48] [--min-delay-ms=60] [--quality=68] [--alpha-quality=75] [--method=4] [--force]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!extension_loaded('imagick')) {
    fwrite(STDERR, "Imagick extension is required.\n");
    exit(1);
}

$maxSize = 48;
$minDelayMs = 60;
$quality = 68;
$alphaQuality = 75;
$method = 4;
$force = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif (str_starts_with($arg, '--size=')) {
        $maxSize = max(16, min(256, (int) substr($arg, 7)));
    } elseif (str_starts_with($arg, '--min-delay-ms=')) {
        $minDelayMs = max(10, min(500, (int) substr($arg, 15)));
    } elseif (str_starts_with($arg, '--quality=')) {
        $quality = max(1, min(100, (int) substr($arg, 10)));
    } elseif (str_starts_with($arg, '--alpha-quality=')) {
        $alphaQuality = max(1, min(100, (int) substr($arg, 16)));
    } elseif (str_starts_with($arg, '--method=')) {
        $method = max(0, min(6, (int) substr($arg, 9)));
    }
}

$root = dirname(__DIR__);
$emojiDir = $root . '/public_html/static/emoji';
$files = glob($emojiDir . '/*.webp') ?: [];
sort($files, SORT_NATURAL | SORT_FLAG_CASE);

if ($files === []) {
    echo "No .webp files found in {$emojiDir}\n";
    exit(0);
}

$totalBefore = 0;
$totalAfter = 0;
$processed = 0;
$skipped = 0;
$failed = 0;
$tStart = microtime(true);

foreach ($files as $file) {
    $name = basename($file);
    $origSize = (int) filesize($file);
    $totalBefore += $origSize;

    $im = null;
    $coalesced = null;
    $out = null;
    $opt = null;
    $check = null;
    $frames = [];
    $kept = [];

    try {
        $im = new Imagick($file);
        $im->setFirstIterator();
        $origIterations = $im->getImageIterations();
        $origFrames = $im->getNumberImages();
        $origW = $im->getImageWidth();
        $origH = $im->getImageHeight();

        if (!$force && $origW <= $maxSize && $origH <= $maxSize) {
            $totalAfter += $origSize;
            $skipped++;
            echo sprintf("SKIP  %-16s %dx%d %3df %7d B (already <= %dpx)\n", $name, $origW, $origH, $origFrames, $origSize, $maxSize);
            continue;
        }

        $coalesced = $im->coalesceImages();
        foreach ($coalesced as $fr) {
            $f = $fr->getImage();
            $tps = max(1, $f->getImageTicksPerSecond());
            $ms = (int) round(($f->getImageDelay() / $tps) * 1000);
            $frames[] = ['im' => $f, 'ms' => max(10, $ms)];
        }

        $acc = 0;
        foreach ($frames as $idx => $item) {
            if ($idx === 0 || $acc >= $minDelayMs) {
                $kept[] = $item;
                $acc = $item['ms'];
            } else {
                $kept[count($kept) - 1]['ms'] += $item['ms'];
                $acc += $item['ms'];
                $item['im']->destroy();
            }
        }
        $frames = [];

        $out = new Imagick();
        $newW = 0;
        $newH = 0;
        foreach ($kept as $k) {
            /** @var Imagick $f */
            $f = $k['im'];
            $f->resizeImage($maxSize, $maxSize, Imagick::FILTER_LANCZOS, 1, true);
            $newW = $f->getImageWidth();
            $newH = $f->getImageHeight();
            $f->setImagePage($newW, $newH, 0, 0);
            $f->stripImage();
            $f->setImageTicksPerSecond(100);
            $f->setImageDelay(max(1, (int) round($k['ms'] / 10)));
            $f->setImageDispose(Imagick::DISPOSE_BACKGROUND);
            $out->addImage($f);
            $f->destroy();
        }
        $kept = [];

        $useOpt = false;
        if ($out->getNumberImages() > 1) {
            try {
                $opt = $out->optimizeImageLayers();
                $useOpt = true;
            } catch (Throwable) {
                $opt = $out;
            }
        } else {
            $opt = $out;
        }

        $opt->setFirstIterator();
        $opt->setImageIterations($origIterations);
        $opt->setFormat('webp');
        $opt->setImageCompressionQuality($quality);
        $opt->setOption('webp:lossless', 'false');
        $opt->setOption('webp:method', (string) $method);
        $opt->setOption('webp:alpha-quality', (string) $alphaQuality);
        foreach ($opt as $fr) {
            $fr->setImageFormat('webp');
            $fr->setImageCompressionQuality($quality);
            $fr->setOption('webp:lossless', 'false');
            $fr->setOption('webp:method', (string) $method);
            $fr->setOption('webp:alpha-quality', (string) $alphaQuality);
        }

        $blob = $opt->getImagesBlob();
        $newSize = strlen($blob);

        if ($newSize === 0 || $newSize >= $origSize) {
            $totalAfter += $origSize;
            $failed++;
            fwrite(STDERR, sprintf("KEEP  %-16s new size (%d B) did not improve over original (%d B)\n", $name, $newSize, $origSize));
            continue;
        }

        $check = new Imagick();
        $check->readImageBlob($blob);
        $checkFrames = $check->getNumberImages();
        if ($checkFrames < 1) {
            $totalAfter += $origSize;
            $failed++;
            fwrite(STDERR, sprintf("FAIL  %-16s verification decode returned 0 frames\n", $name));
            continue;
        }

        $tmp = tempnam($emojiDir, 'emj_');
        if ($tmp === false || file_put_contents($tmp, $blob, LOCK_EX) !== $newSize || !@rename($tmp, $file)) {
            if ($tmp !== false && is_file($tmp)) {
                @unlink($tmp);
            }
            $totalAfter += $origSize;
            $failed++;
            fwrite(STDERR, sprintf("FAIL  %-16s atomic write failed\n", $name));
            continue;
        }

        $totalAfter += $newSize;
        $processed++;
        $pct = (1 - $newSize / max(1, $origSize)) * 100;
        echo sprintf(
            "OK    %-16s %3dx%-3d->%2dx%-2d  %3df->%2df  %7d B -> %6d B (-%4.1f%%)\n",
            $name,
            $origW,
            $origH,
            $newW,
            $newH,
            $origFrames,
            $checkFrames,
            $origSize,
            $newSize,
            $pct
        );

        if (!$useOpt) {
            $opt = null;
        }
    } catch (Throwable $e) {
        $totalAfter += $origSize;
        $failed++;
        fwrite(STDERR, sprintf("FAIL  %-16s %s\n", $name, $e->getMessage()));
    } finally {
        foreach ($frames as $item) {
            if ($item['im'] instanceof Imagick) {
                $item['im']->clear();
                $item['im']->destroy();
            }
        }
        foreach ($kept as $item) {
            if ($item['im'] instanceof Imagick) {
                $item['im']->clear();
                $item['im']->destroy();
            }
        }
        foreach ([$check, $opt, $out, $coalesced, $im] as $obj) {
            if ($obj instanceof Imagick) {
                $obj->clear();
                $obj->destroy();
            }
        }
    }
}

$elapsed = microtime(true) - $tStart;
$savedPct = $totalBefore > 0 ? (1 - $totalAfter / $totalBefore) * 100 : 0.0;
echo sprintf(
    "\nSummary: %d optimized, %d skipped, %d failed | %.2f MB -> %.2f MB (-%.1f%%) in %.1fs\n",
    $processed,
    $skipped,
    $failed,
    $totalBefore / 1048576,
    $totalAfter / 1048576,
    $savedPct,
    $elapsed
);

exit($failed > 0 ? 1 : 0);
