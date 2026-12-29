<?php
declare(strict_types=1);

namespace JH\Routes;

use FastRoute\DataGenerator\MarkBased as MarkBasedDataGenerator;
use FastRoute\Dispatcher as DS;
use FastRoute\Dispatcher\MarkBased as MarkBasedDispatcher;
use FastRoute\RouteCollector;
use JH\Common\Config;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Misc\Misc;
use JH\Network\Network;
use JH\Security\RateLimiter;
use JH\Theme\View;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * @phpstan-type RateLimitMeta array{max:int,window:int,scope:string,ajax:bool,postOnly:bool}
 * @phpstan-type FeatureFlagMeta array{flag:string,ajax:bool,messageKey:string}
 * @phpstan-type GuardMeta array{
 *     rateLimit:list<RateLimitMeta>,
 *     feature:list<FeatureFlagMeta>,
 *     login:list<bool>,
 *     ajaxCsrf:bool,
 *     permission:list<array{permission:string,ajax:bool}>
 * }
 * @phpstan-type HandlerMeta array{
 *     class:class-string,
 *     action:string,
 *     static:bool,
 *     params:list<array{0:string,1:string|null}>,
 *     guards:GuardMeta
 * }
 */
class Load
{
    public static string $root = '';
    /**
     * Route cache base path.
     * - `''` (default): resolves to `Config::folder() . '/cache/router/routes.cache'`.
     * - `null`: disables file caching.
     */
    public static ?string $cacheFile = '';
    public static bool $debug = false;

    private static ?DS $dispatcher = null;
    private static ?string $dispatcherKey = null;
    private static ?string $resolvedRevision = null;
    private static ?string $resolvedRevisionPath = null;
    /** @var array<string,string>|null name => route pattern */
    private static ?array $namedRoutes = null;
    /** @var array<string,HandlerMeta>|null */
    private static ?array $handlerMeta = null;
    private static ?string $metaLoadedPath = null;

    private static function resolvedCacheFile(): ?string
    {
        if (self::$cacheFile === null) {
            return null;
        }
        if (self::$cacheFile === '') {
            return Config::folder() . '/cache/router/routes.cache';
        }
        return self::$cacheFile;
    }

    public static function clearCache(): void
    {
        $cacheBase = self::resolvedCacheFile();
        self::$dispatcher = null;
        self::$dispatcherKey = null;
        self::$resolvedRevision = null;
        self::$resolvedRevisionPath = null;
        self::$namedRoutes = null;
        self::$handlerMeta = null;
        self::$metaLoadedPath = null;

        if ($cacheBase !== null) {
            foreach (glob($cacheBase . '*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Discovers all controller classes (Controllers/*Controller.php + legacy Controller).
     * @return list<class-string>
     */
    public static function controllerClasses(): array
    {
        $classes = [];
        foreach (glob(__DIR__ . '/Controllers/*Controller.php') ?: [] as $file) {
            $class = __NAMESPACE__ . '\\Controllers\\' . basename($file, '.php');
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }
        sort($classes);
        if (class_exists(Controller::class)) {
            $classes[] = Controller::class;
        }
        return $classes;
    }

    /**
     * Compiles static reflection metadata (signature, types, and guard attributes) for one handler.
     * @param ReflectionClass<object> $cls
     * @return HandlerMeta
     */
    private static function compileHandlerMeta(ReflectionClass $cls, ReflectionMethod $ref): array
    {
        $params = [];
        foreach ($ref->getParameters() as $param) {
            $type = $param->getType();
            $builtin = ($type instanceof \ReflectionNamedType && $type->isBuiltin()) ? $type->getName() : null;
            $params[] = [$param->getName(), $builtin];
        }

        $rateLimits = [];
        $features = [];
        $logins = [];
        $ajaxCsrf = false;
        $permissions = [];

        foreach ([$cls, $ref] as $t) {
            foreach ($t->getAttributes(RateLimit::class) as $attr) {
                /** @var RateLimit $rl */
                $rl = $attr->newInstance();
                $rateLimits[] = [
                    'max' => $rl->max,
                    'window' => $rl->window,
                    'scope' => $rl->scope,
                    'ajax' => $rl->ajax,
                    'postOnly' => $rl->postOnly,
                ];
            }
            foreach ($t->getAttributes(FeatureFlag::class) as $attr) {
                /** @var FeatureFlag $flag */
                $flag = $attr->newInstance();
                $features[] = [
                    'flag' => $flag->flag,
                    'ajax' => $flag->ajax,
                    'messageKey' => $flag->messageKey,
                ];
            }
            foreach ($t->getAttributes(RequireLogin::class) as $attr) {
                /** @var RequireLogin $login */
                $login = $attr->newInstance();
                $logins[] = $login->ajax;
            }
            if ($t->getAttributes(VerifyAjaxCsrf::class) !== []) {
                $ajaxCsrf = true;
            }
            foreach ($t->getAttributes(RequirePermission::class) as $attr) {
                /** @var RequirePermission $perm */
                $perm = $attr->newInstance();
                $permissions[] = [
                    'permission' => $perm->permission,
                    'ajax' => $perm->ajax,
                ];
            }
        }

        return [
            'class' => $cls->getName(),
            'action' => $ref->getName(),
            'static' => $ref->isStatic(),
            'params' => $params,
            'guards' => [
                'rateLimit' => $rateLimits,
                'feature' => $features,
                'login' => $logins,
                'ajaxCsrf' => $ajaxCsrf,
                'permission' => $permissions,
            ],
        ];
    }

    /**
     * @return list<array{0:list<string>,1:string,2:string}>
     */
    public static function loadAttributeRoutes(): array
    {
        $routes = [];
        $named = [];
        $handlers = [];

        foreach (self::controllerClasses() as $controllerClass) {
            $reflection = new ReflectionClass($controllerClass);
            $groupAttr = $reflection->getAttributes(RouteGroup::class)[0] ?? null;
            /** @var RouteGroup|null $classGroup */
            $classGroup = $groupAttr?->newInstance();
            $classPrefix = $classGroup !== null ? rtrim($classGroup->prefix, '/') : '';
            $namePrefix = $classGroup !== null ? $classGroup->namePrefix : '';

            // Public methods only, so an attribute on a helper can't expose it
            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $routeAttrs = $method->getAttributes(Route::class);
                if ($routeAttrs === []) {
                    continue;
                }
                $handlerKey = $controllerClass . '@' . $method->getName();
                $handlers[$handlerKey] ??= self::compileHandlerMeta($reflection, $method);

                foreach ($routeAttrs as $attr) {
                    /** @var Route $route */
                    $route = $attr->newInstance();
                    $methods = \is_array($route->methods) ? $route->methods : [$route->methods];
                    $methodGroup = $route->group !== null ? rtrim($route->group, '/') : '';
                    $fullPath = $classPrefix . $methodGroup . $route->path;
                    if ($fullPath === '') {
                        $fullPath = '/';
                    }
                    $routes[] = [
                        $methods,
                        $fullPath,
                        $handlerKey,
                    ];
                    if ($route->name !== null && $route->name !== '') {
                        $named[$namePrefix . $route->name] = $fullPath;
                    }
                }
            }
        }

        self::$namedRoutes = $named;
        self::$handlerMeta = $handlers;
        self::$metaLoadedPath = null;
        return $routes;
    }

    private static function loadMetaFromCache(): void
    {
        $cacheBase = self::resolvedCacheFile();
        if (!self::$debug && $cacheBase !== null) {
            $metaFile = $cacheBase . '.' . self::cacheRevision() . '.meta.php';
            if (self::$metaLoadedPath === $metaFile && self::$namedRoutes !== null && self::$handlerMeta !== null) {
                return;
            }
            if (is_file($metaFile)) {
                $loaded = @include $metaFile;
                if (\is_array($loaded) && \is_array($loaded['named'] ?? null) && \is_array($loaded['handlers'] ?? null)) {
                    self::$namedRoutes = $loaded['named'];
                    self::$handlerMeta = $loaded['handlers'];
                    self::$metaLoadedPath = $metaFile;
                    return;
                }
            }
        }

        self::loadAttributeRoutes();
    }

    /**
     * Generates a URL from a named route, substituting {param} placeholders and stripping unused optional [...] segments.
     * @param array<string,scalar> $params
     * @param array<string,scalar> $query
     */
    public static function url(string $name, array $params = [], array $query = []): string
    {
        if (self::$namedRoutes === null) {
            self::loadMetaFromCache();
        }
        $pattern = self::$namedRoutes[$name] ?? null;
        if ($pattern === null) {
            throw new \InvalidArgumentException("Unknown route name: {$name}");
        }

        // Substitute provided parameters inside optional [...] segments first, removing optional blocks whose params were omitted
        $resolved = $pattern;
        $maxPass = 6;
        while ($maxPass-- > 0 && preg_match('/\[([^\[\]]+)\]/', $resolved)) {
            $resolved = (string) preg_replace_callback('/\[([^\[\]]+)\]/', static function (array $m) use ($params): string {
                $segment = $m[1];
                if (!preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)(?::[^}]+)?\}/', $segment, $vars)) {
                    return '';
                }
                foreach ($vars[1] as $var) {
                    if (!isset($params[$var]) || $params[$var] === '') {
                        return '';
                    }
                }
                return $segment;
            }, $resolved);
        }

        $resolved = (string) preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)(?::[^}]+)?\}/', static function (array $m) use ($params, $name): string {
            $var = $m[1];
            if (!array_key_exists($var, $params)) {
                throw new \InvalidArgumentException("Missing parameter '{$var}' for route '{$name}'");
            }
            return rawurlencode((string) $params[$var]);
        }, $resolved);

        $base = rtrim((string) (Config::siteConfig()['SUBFOLDER'] ?? ''), '/');
        $url = ($base !== '' ? '/' . ltrim($base, '/') : '') . $resolved;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return $url;
    }

    public static function expandRoutes(array $routes): array
    {
        $expanded = [];
        foreach ($routes as [$methods, $path, $handler]) {
            foreach ($methods as $method) {
                $expanded[] = [strtoupper($method), $path, $handler];
            }
        }
        return $expanded;
    }

    /** Hash over controller + router file mtimes for zero-reflection warm route caching. */
    private static function cacheRevision(): string
    {
        $cacheBase = self::resolvedCacheFile();
        if (!self::$debug && self::$resolvedRevision !== null && self::$resolvedRevisionPath === $cacheBase) {
            return self::$resolvedRevision;
        }
        if (!self::$debug && $cacheBase !== null) {
            $manifestFile = $cacheBase . '.manifest.php';
            if (is_file($manifestFile)) {
                $rev = @include $manifestFile;
                if (\is_string($rev) && $rev !== '' && is_file($cacheBase . '.' . $rev)) {
                    self::$resolvedRevisionPath = $cacheBase;
                    return self::$resolvedRevision = $rev;
                }
            }
        }
        $stamps = [(string) @filemtime(__FILE__), (string) @filemtime(__DIR__ . '/Controller.php')];
        foreach (glob(__DIR__ . '/Controllers/*Controller.php') ?: [] as $file) {
            $stamps[] = basename($file) . ':' . (int) @filemtime($file);
        }
        $rev = substr(hash('xxh3', implode('|', $stamps)), 0, 16);
        if (!self::$debug) {
            self::$resolvedRevision = $rev;
            self::$resolvedRevisionPath = $cacheBase;
        }
        return $rev;
    }

    private static function atomicWritePhp(string $path, mixed $data): void
    {
        \JH\Cache\PhpFileCache::write($path, $data, 'rt_');
    }

    public static function buildDispatcher(): DS
    {
        $cacheBase = self::resolvedCacheFile();
        $memoKey = ($cacheBase ?? 'null') . '|' . (self::$debug ? '1' : '0');
        if (self::$dispatcher !== null && self::$dispatcherKey === $memoKey) {
            return self::$dispatcher;
        }

        $build = static function (RouteCollector $r): void {
            foreach (self::loadAttributeRoutes() as [$methods, $path, $handler]) {
                foreach ($methods as $method) {
                    $r->addRoute(strtoupper($method), $path, $handler);
                }
            }
        };

        $options = [
            'dataGenerator' => MarkBasedDataGenerator::class,
            'dispatcher'    => MarkBasedDispatcher::class,
        ];

        if ($cacheBase === null || self::$debug) {
            $dispatcher = \FastRoute\simpleDispatcher($build, $options);
            self::$dispatcher = $dispatcher;
            self::$dispatcherKey = $memoKey;
            return $dispatcher;
        }

        $cacheDir = \dirname($cacheBase);
        if ($cacheDir !== '' && $cacheDir !== '.' && !is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }

        $rev = self::cacheRevision();
        $cacheFile = $cacheBase . '.' . $rev;
        $metaFile = $cacheFile . '.meta.php';
        $manifestFile = $cacheBase . '.manifest.php';
        $isCold = !is_file($cacheFile);

        $dispatcher = \FastRoute\cachedDispatcher($build, $options + [
            'cacheFile'     => $cacheFile,
            'cacheDisabled' => false,
        ]);

        if (!is_file($metaFile)) {
            if (self::$handlerMeta === null || self::$namedRoutes === null) {
                self::loadAttributeRoutes();
            }
            self::atomicWritePhp($metaFile, [
                'named' => self::$namedRoutes ?? [],
                'handlers' => self::$handlerMeta ?? [],
            ]);
            self::$metaLoadedPath = $metaFile;
        }

        if ($isCold || !is_file($manifestFile)) {
            self::atomicWritePhp($manifestFile, $rev);
        }

        // Prune older route cache revisions and legacy .named.php files
        if ($isCold) {
            foreach (glob($cacheBase . '.*') ?: [] as $oldFile) {
                if ($oldFile !== $cacheFile && $oldFile !== $metaFile && $oldFile !== $manifestFile && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }
        }

        self::$dispatcher = $dispatcher;
        self::$dispatcherKey = $memoKey;
        return $dispatcher;
    }

    public static function error(int $code): never
    {
        foreach ([$code, 404] as $name) {
            if (View::$templates !== '' && is_file(View::$templates . "/error/{$name}.latte")) {
                Http::send(new Response(View::render("error/{$name}.latte", ['code' => $code]), $code));
            }
        }

        $body = Language::service()->trans($code === 405 ? 'method.not.allowed' : 'not.found', [], 'error');
        Http::send(new Response($body, $code, ['Content-Type' => 'text/plain; charset=utf-8']));
    }

    /**
     * Resolves precompiled handler metadata without runtime reflection on warm requests.
     * @return HandlerMeta|null
     */
    private static function handlerMetaFor(string $handlerKey): ?array
    {
        if (self::$handlerMeta === null) {
            self::loadMetaFromCache();
        }
        if (isset(self::$handlerMeta[$handlerKey])) {
            return self::$handlerMeta[$handlerKey];
        }

        if (!str_contains($handlerKey, '@')) {
            return null;
        }
        [$class, $action] = explode('@', $handlerKey, 2);
        if (!class_exists($class) || !method_exists($class, $action)) {
            return null;
        }
        $meta = self::compileHandlerMeta(new ReflectionClass($class), new ReflectionMethod($class, $action));
        self::$handlerMeta[$handlerKey] = $meta;
        return $meta;
    }

    /**
     * Enforces precompiled guard attributes in exact declarative order.
     * @param GuardMeta $guards
     */
    private static function enforceCompiledGuards(string $handlerKey, array $guards): void
    {
        foreach ($guards['rateLimit'] as $rl) {
            if ($rl['postOnly'] && strtoupper(Http::method()) !== 'POST') {
                continue;
            }
            if ($rl['scope'] === 'user') {
                $uid = (int) (Http::getSession('CURUSER')['id'] ?? 0);
                $identifier = $uid > 0 ? 'u:' . $uid : ('ip:' . (Network::getIP() ?: 'unknown'));
            } else {
                $identifier = 'ip:' . (Network::getIP() ?: 'unknown');
            }
            $limit = RateLimiter::hit($handlerKey, $rl['max'], $rl['window'], $identifier);
            if (!$limit['allowed']) {
                $msg = 'Too many requests. Please try again later.';
                $headers = ['Retry-After' => (string) $limit['retryAfter']];
                if ($rl['ajax'] || Http::isAjax()) {
                    Http::json(['status' => '0', 'error' => $msg], 429, $headers);
                }
                Http::response($msg, 429, $headers + ['Content-Type' => 'text/plain; charset=utf-8']);
            }
        }

        foreach ($guards['feature'] as $flag) {
            if (!Config::featureEnabled($flag['flag'])) {
                $msg = $flag['messageKey'] !== ''
                    ? Language::service()->trans($flag['messageKey'], [], 'common')
                    : Language::service()->trans('access.denied', [], 'error');
                if ($flag['ajax']) {
                    Http::json(['status' => '0', 'error' => $msg], 403);
                }
                Misc::showError(null, $msg, false);
            }
        }

        foreach ($guards['login'] as $ajax) {
            Init::loggedIn($ajax);
        }

        if ($guards['ajaxCsrf']) {
            Init::verifyAjaxCsrf();
        }

        foreach ($guards['permission'] as $perm) {
            if (!permission($perm['permission'])) {
                if ($perm['ajax']) {
                    Http::json(['status' => '0', 'error' => Language::service()->trans('access.denied', [], 'error')], 403);
                }
                Misc::showError();
            }
        }
    }

    public static function dispatch(): void
    {
        $dispatcher = self::buildDispatcher();
        $request = Http::request();
        $verb = strtoupper($request->getMethod());
        // Keep %2F encoded during route matching so slashes inside parameters (e.g. /search/AC%2FDC/) don't split segments
        $uri = $request->getPathInfo() ?: '/';

        $route = $dispatcher->dispatch($verb, $uri);

        // HEAD falls back to the GET route
        if ($verb === 'HEAD' && $route[0] !== DS::FOUND) {
            $route = $dispatcher->dispatch('GET', $uri);
        }

        // Trailing-slash normalization on GET/HEAD: /polls -> 301 /polls/ when the canonical route has a trailing slash
        if ($route[0] === DS::NOT_FOUND && ($verb === 'GET' || $verb === 'HEAD') && !str_ends_with($uri, '/')) {
            if ($dispatcher->dispatch('GET', $uri . '/')[0] === DS::FOUND) {
                $qs = $request->getQueryString();
                $target = $request->getBaseUrl() . $uri . '/' . ($qs !== null && $qs !== '' ? '?' . $qs : '');
                Http::send(new RedirectResponse($target, 301));
            }
        }

        switch ($route[0]) {
            case DS::FOUND:
                $handlerKey = (string) $route[1];
                $meta = self::handlerMetaFor($handlerKey);
                if ($meta === null) {
                    self::error(404);
                }
                $class = $meta['class'];
                $action = $meta['action'];
                if (!class_exists($class) || !method_exists($class, $action)) {
                    self::error(404);
                }

                self::enforceCompiledGuards($handlerKey, $meta['guards']);

                // Decode URL-encoded path parameters (%20, %2F, UTF-8) after route matching
                // and coerce scalar types when target parameters declare int/float/bool.
                $rawParams = $route[2];
                $args = [];
                foreach ($meta['params'] as [$pName, $builtin]) {
                    if (!array_key_exists($pName, $rawParams)) {
                        continue;
                    }
                    $val = \is_string($rawParams[$pName]) ? rawurldecode($rawParams[$pName]) : $rawParams[$pName];
                    if ($builtin !== null) {
                        $val = match ($builtin) {
                            'int' => (int) $val,
                            'float' => (float) $val,
                            'bool' => filter_var($val, FILTER_VALIDATE_BOOL),
                            default => $val,
                        };
                    }
                    $args[$pName] = $val;
                }

                $result = $meta['static']
                    ? $class::$action(...$args)
                    : (new $class())->$action(...$args);
                if ($result instanceof Response) {
                    Http::send($result);
                }
                return;

            case DS::METHOD_NOT_ALLOWED:
                Http::send(new Response(
                    Language::service()->trans('method.not.allowed', [], 'error'),
                    405,
                    [
                        'Allow' => implode(', ', $route[1]),
                        'Content-Type' => 'text/plain; charset=utf-8',
                    ]
                ));

            default:
                self::error(404);
        }
    }
}
