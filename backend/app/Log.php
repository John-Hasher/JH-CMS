<?php
declare(strict_types=1);
namespace JH;

use JH\Common\Config;
use Monolog\Logger;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Throwable;
use SplFileObject;

class Log
{
    private static ?self $shared = null;
    private static bool $sentryChecked = false;
    private static bool $sentryReady = false;
    private array $channels = [];
    private string $basePath;
    private int $defaultMaxFiles;
    private Level $defaultLevel;

    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public function __construct(int $defaultMaxFiles = 7, Level $defaultLevel = Level::Debug)
    {
        $basePath = Config::folder() . Config::siteConfig()['LOG_LOC'];
        $this->basePath = rtrim($basePath, '/');
        $this->defaultMaxFiles = $defaultMaxFiles;
        $this->defaultLevel = $defaultLevel;

        if (!is_dir($this->basePath)) {
            mkdir($this->basePath, 0755, true);
        }
    }

    /**
     * Initializes Sentry SDK once when SENTRY_DSN env var or Config sentry_dsn is configured.
     */
    public static function ensureSentryInitialized(): bool
    {
        if (self::$sentryChecked) {
            return self::$sentryReady;
        }
        self::$sentryChecked = true;
        try {
            $dsn = trim((string) ($_ENV['SENTRY_DSN'] ?? (getenv('SENTRY_DSN') !== false ? getenv('SENTRY_DSN') : (Config::siteConfig()['sentry_dsn'] ?? ''))));
            if ($dsn === '' || !function_exists('\\Sentry\\init') || !class_exists(\Sentry\ClientBuilder::class)) {
                return self::$sentryReady = false;
            }
            \Sentry\init([
                'dsn'         => $dsn,
                'environment' => defined('APP_DEBUG') && APP_DEBUG ? 'development' : 'production',
            ]);
            return self::$sentryReady = true;
        } catch (\Throwable) {
            return self::$sentryReady = false;
        }
    }

    /**
     * Register global error and exception handlers explicitly.
     */
    public function registerErrorHandlers(): void
    {
        self::ensureSentryInitialized();

        set_error_handler(function (int $severity, string $message, string $file, int $line) {
            $this->error('php', "PHP Error: {$message}", [
                'severity' => $severity,
                'file'     => $file,
                'line'     => $line
            ]);
            return false;
        });

        set_exception_handler(function (Throwable $e) {
            $this->error('php', "Uncaught Throwable: " . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            if (self::$sentryReady && function_exists('\\Sentry\\captureException')) {
                try {
                    \Sentry\captureException($e);
                } catch (\Throwable) {
                }
            }
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                http_response_code(500);
            }
        });
    }

    public function get(string $channel): Logger
    {
        if (isset($this->channels[$channel])) {
            return $this->channels[$channel];
        }

        $channelDir = "{$this->basePath}/{$channel}";
        if (!is_dir($channelDir)) {
            mkdir($channelDir, 0755, true);
        }

        $logFile = "{$channelDir}/{$channel}.log";
        $logger  = new Logger($channel);

        $handler = new RotatingFileHandler(
            $logFile,
            $this->defaultMaxFiles,
            $this->defaultLevel
        );

        $formatter = new LineFormatter(
            "[%datetime%] %level_name%: %message% %context%\n",
            "Y-m-d H:i:s"
        );

        $handler->setFormatter($formatter);
        $logger->pushHandler($handler);

        if (self::ensureSentryInitialized() && function_exists('\\Sentry\\captureMessage')) {
            $logger->pushHandler(new class(Level::Error, true) extends AbstractProcessingHandler {
                protected function write(LogRecord $record): void
                {
                    try {
                        $ctx = $record->context;
                        \Sentry\withScope(static function (\Sentry\State\Scope $scope) use ($record, $ctx): void {
                            $scope->setTag('channel', $record->channel);
                            if ($ctx !== []) {
                                $scope->setExtras($ctx);
                            }
                            if (($ctx['exception'] ?? null) instanceof \Throwable) {
                                \Sentry\captureException($ctx['exception']);
                            } else {
                                $sev = $record->level->value >= Level::Critical->value
                                    ? \Sentry\Severity::fatal()
                                    : \Sentry\Severity::error();
                                \Sentry\captureMessage($record->message, $sev);
                            }
                        });
                    } catch (\Throwable) {
                    }
                }
            });
        }

        return $this->channels[$channel] = $logger;
    }

    public function info(string $channel, string $message, array $context = []): void
    {
        $this->get($channel)->log(Level::Info, $message, $context);
    }

    public function warning(string $channel, string $message, array $context = []): void
    {
        $this->get($channel)->log(Level::Warning, $message, $context);
    }

    public function error(string $channel, string $message, array $context = []): void
    {
        $this->get($channel)->log(Level::Error, $message, $context);
    }

    public function debug(string $channel, string $message, array $context = []): void
    {
        $this->get($channel)->log(Level::Debug, $message, $context);
    }

    /** @return list<string> */
    public function channels(): array
    {
        $channels = [];
        foreach (new \FilesystemIterator($this->basePath, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            if ($entry->isDir() && !$entry->isLink() && preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9._-]*\z/', $name) === 1) {
                $channels[] = $name;
            }
        }
        sort($channels, SORT_STRING);
        return $channels;
    }

    /** @return list<string> */
    public function files(string $channel): array
    {
        if (preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9._-]*\z/', $channel) !== 1) {
            throw new \InvalidArgumentException('Invalid log channel.');
        }
        $channelDir = "{$this->basePath}/{$channel}";
        if (is_link($channelDir)) {
            throw new \InvalidArgumentException('Invalid log channel.');
        }
        if (!is_dir($channelDir)) {
            return [];
        }

        $files = [];
        foreach (new \FilesystemIterator($channelDir, \FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isFile() && !$entry->isLink() && str_ends_with($entry->getFilename(), '.log')) {
                $files[] = $entry->getFilename();
            }
        }
        rsort($files, SORT_STRING);
        return $files;
    }

    /**
     * Read one log file, newest lines first, with bounded pagination.
     */
    public function view(string $channel, ?string $search = null, int $page = 1, int $perPage = 50, ?string $filename = null): array
    {
        if ($perPage < 1) {
            throw new \InvalidArgumentException('Log page size must be positive.');
        }
        $files = $this->files($channel);
        if ($filename !== null && !in_array($filename, $files, true)) {
            throw new \InvalidArgumentException('Invalid log file.');
        }
        if ($files === []) {
            $message = is_dir("{$this->basePath}/{$channel}") ? 'Log file not found.' : 'Log directory not found.';
            return ['total' => 0, 'pages' => 1, 'page' => 1, 'results' => [$message]];
        }

        $file = new SplFileObject("{$this->basePath}/{$channel}/" . ($filename ?? $files[0]), 'r');
        $matches = static function (string $line) use ($search): bool {
            return $line !== '' && ($search === null || $search === '' || mb_stripos($line, $search, 0, 'UTF-8') !== false);
        };

        $total = 0;
        while (!$file->eof()) {
            $line = trim($file->fgets());
            if ($matches($line)) {
                $total++;
            }
        }

        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;
        $start = max(0, $total - $offset - $perPage);
        $end = $total - $offset;
        $results = [];
        $index = 0;
        $file->rewind();
        while (!$file->eof() && $index < $end) {
            $line = trim($file->fgets());
            if ($matches($line)) {
                if ($index >= $start) {
                    $results[] = $line;
                }
                $index++;
            }
        }

        return [
            'total' => $total,
            'pages' => $pages,
            'page' => $page,
            'results' => array_reverse($results),
        ];
    }
/**
 * Log a snapshot/history entry for a post into a single log file.
 *
 * @param int|string $postId   ID of the post
 * @param string     $action   Action performed ('created', 'updated', 'deleted', etc.)
 * @param array      $snapshot Data/changes of the post (e.g., title, content, status)
 * @param int|null   $userId   ID of the user making the edit
 */
public function savePostHistory(int|string $postId, string $action, array $snapshot, ?int $userId = null): void
{
    // Mode A: Single central log file for all posts (logs/post_history/post_history.log)
    $logger = $this->getSingleFileLogger('post_history', "{$this->basePath}/post_history/post_history.log");

    // Mode B (Optional alternative): Unique log file per post (logs/posts/post_123.log)
    // $logger = $this->getSingleFileLogger("post_{$postId}", "{$this->basePath}/posts/post_{$postId}.log");

    $logger->info("Post #{$postId} {$action}", [
        'post_id'   => $postId,
        'action'    => $action,
        'user_id'   => $userId,
        'timestamp' => date('Y-m-d H:i:s'),
        'snapshot'  => $snapshot
    ]);
}

/**
 * Retrieves or creates a Monolog instance tied to a single file (no daily rotation).
 */
private function getSingleFileLogger(string $channel, string $filePath): Logger
{
    if (isset($this->channels[$channel])) {
        return $this->channels[$channel];
    }

    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $logger  = new Logger($channel);
    $handler = new StreamHandler($filePath, $this->defaultLevel);

    $formatter = new LineFormatter(
        "[%datetime%] %level_name%: %message% %context%\n",
        "Y-m-d H:i:s"
    );

    $handler->setFormatter($formatter);
    $logger->pushHandler($handler);

    return $this->channels[$channel] = $logger;
}
}
