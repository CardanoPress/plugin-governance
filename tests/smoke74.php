<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * PHP 7.4 smoke check: Governance 2.0 needs PHP 8.2, yet a PHP 7.4 site can still load its files,
 * through an in-place update that skipped WordPress's PHP check, or through another CardanoPress
 * plugin's autoloader. Run it on PHP 7.4: php tests/smoke74.php
 *
 * Plain PHP, without WordPress or PHPUnit: the few WordPress functions the plugin file calls are
 * stubbed below. It prints one line per check (PASS, FAIL or SKIP) and exits non-zero when any check
 * fails, when PHP reports an error, or when the script dies before its last check.
 *
 * @package ThemePlate
 */

$root = dirname(__DIR__);
$failed = false;
/** @var bool $finished set by the last line; the shutdown hook reads it through the reference */
$finished = false;
$errors = [];
/** @var array<string, string[]> $actions hook name => callbacks registered through the add_action() stub */
$actions = [];
/** @var array<string, array<string, int>> $acceptedArgs hook name => callback => number of args it takes */
$acceptedArgs = [];
/** @var array<int, array<string, mixed>> $scheduled actions queued through the as_schedule_single_action() stub */
$scheduled = [];

// Fatal and parse errors never reach a catch block in this script; report them on the way out.
register_shutdown_function(static function () use (&$finished): void {
    if ($finished) {
        return;
    }

    $error = error_get_last();

    echo 'FAIL fatal: ', null === $error
        ? 'the script stopped before its last check'
        : $error['message'] . ' in ' . $error['file'] . ':' . $error['line'], PHP_EOL;

    exit(1);
});

set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$errors): bool {
    $errors[] = $message . ' in ' . $file . ':' . $line;

    return true;
});

$check = static function (string $name, callable $run) use (&$failed): void {
    try {
        $detail = $run();
        echo 'PASS ', $name, ': ', $detail, PHP_EOL;
    } catch (Throwable $error) {
        $failed = true;
        echo 'FAIL ', $name, ': ', get_class($error), ': ', $error->getMessage(), PHP_EOL;
    }
};

/** @param string[] $files */
$relative = static function (array $files) use ($root): array {
    return array_map(static function (string $file) use ($root): string {
        return substr($file, strlen($root) + 1);
    }, array_values($files));
};

define('ABSPATH', $root . '/');
define('HOUR_IN_SECONDS', 3600);

function add_action(string $hook, string $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    $GLOBALS['actions'][$hook][] = $callback;
    $GLOBALS['acceptedArgs'][$hook][$callback] = $acceptedArgs;

    return true;
}

/** @param array<string, int> $args */
function as_schedule_single_action(int $timestamp, string $hook, array $args, string $group): int
{
    $GLOBALS['scheduled'][] = compact('timestamp', 'hook', 'args', 'group');

    return count($GLOBALS['scheduled']);
}

function __(string $text, string $domain): string
{
    return $text;
}

function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function current_user_can(string $capability): bool
{
    return 'activate_plugins' === $capability;
}

function is_network_admin(): bool
{
    return false;
}

if (version_compare(PHP_VERSION, '8.2', '>=')) {
    echo 'SKIP bail: PHP ', PHP_VERSION, ' loads the plugin; run this on PHP 7.4', PHP_EOL;
} else {
    $check('bail', static function () use ($root, $relative): string {
        $before = get_included_files();
        $returned = require $root . '/cardanopress-governance.php';
        $loaded = $relative(array_diff(get_included_files(), $before));

        // A bare return hands the require back null; running to the end would give 1.
        if (null !== $returned) {
            throw new RuntimeException('cardanopress-governance.php did not return early');
        }

        $others = array_diff($loaded, ['cardanopress-governance.php']);

        if (['cardanopress-governance.php'] !== $loaded) {
            throw new RuntimeException('it also loaded ' . implode(', ', $others));
        }

        if (function_exists('cpGovernance')) {
            throw new RuntimeException('cpGovernance() exists, so templates could call into an unloaded plugin');
        }

        foreach (['admin_notices', 'network_admin_notices'] as $hook) {
            if (['cpGovernanceRequiresPhp'] !== ($GLOBALS['actions'][$hook] ?? [])) {
                throw new RuntimeException('the PHP notice is not on ' . $hook);
            }
        }

        foreach (['cp_governance_snapshot_wallets', 'cp_governance_snapshot_wallet'] as $hook) {
            if (['cpGovernanceSnapshotWaits'] !== ($GLOBALS['actions'][$hook] ?? [])) {
                throw new RuntimeException('due snapshots are not held back on ' . $hook);
            }
        }

        return 'cardanopress-governance.php returned early and registered only its notice and snapshot hold-back';
    });

    $check('notice', static function (): string {
        ob_start();
        cpGovernanceRequiresPhp();
        $notice = (string) ob_get_clean();

        foreach (['needs PHP 8.2 or higher', 'runs PHP ' . PHP_VERSION, 'Governance 1.11.5'] as $expected) {
            if (false === strpos($notice, $expected)) {
                throw new RuntimeException('the notice does not say "' . $expected . '": ' . $notice);
            }
        }

        return strip_tags($notice);
    });

    $check('snapshot hold-back', static function (): string {
        $due = [
            'cp_governance_snapshot_wallets' => ['proposalPostId' => 12],
            'cp_governance_snapshot_wallet' => ['proposalPostId' => 12, 'userId' => 34],
        ];

        foreach ($due as $hook => $args) {
            $GLOBALS['scheduled'] = [];
            $from = time() + HOUR_IN_SECONDS;

            // As Action Scheduler runs a due action: each callback gets as many of its args as it accepts.
            foreach ($GLOBALS['actions'][$hook] as $callback) {
                $callback(...array_slice(array_values($args), 0, $GLOBALS['acceptedArgs'][$hook][$callback]));
            }

            $queued = $GLOBALS['scheduled'];

            if (1 !== count($queued)) {
                throw new RuntimeException($hook . ' queued ' . count($queued) . ' actions, not 1');
            }

            $expected = ['hook' => $hook, 'args' => $args, 'group' => 'cardanopress-governance'];
            $actual = array_intersect_key($queued[0], $expected);

            if ($expected !== $actual) {
                throw new RuntimeException(
                    $hook . ' queued ' . json_encode($actual) . ', not ' . json_encode($expected)
                );
            }

            if ($queued[0]['timestamp'] < $from || $queued[0]['timestamp'] > time() + HOUR_IN_SECONDS) {
                throw new RuntimeException($hook . ' queued for ' . $queued[0]['timestamp'] . ', not an hour on');
            }
        }

        return 'each due snapshot action is queued again an hour later with the same hook, args and group';
    });
}

/*
 * Other CardanoPress plugins load the classes and files in Governance's bundle through their own Jetpack
 * autoloader, which reads the manifests under the plugin root's vendor/ and requires the files they list.
 */
$classmap = require $root . '/vendor/composer/jetpack_autoload_classmap.php';
$filemap = require $root . '/vendor/composer/jetpack_autoload_filemap.php';

spl_autoload_register(static function (string $class) use ($classmap): void {
    if (isset($classmap[$class])) {
        require $classmap[$class]['path'];
    }
});

$check('bundled files', static function () use ($filemap, $relative): string {
    $before = get_included_files();

    // Other plugins' autoloaders require every file in these manifests, even while Governance stops early.
    foreach ($filemap as $file) {
        require_once $file['path'];
    }

    $expected = [
        'dependencies/vendor/cardanopress/framework/dependencies/compatibility.php',
        'dependencies/vendor/cardanopress/framework/dependencies/Psr/Log/LoggerInterface.php',
        'dependencies/vendor/cardanopress/framework/dependencies/Symfony/Polyfill/Php80/bootstrap.php',
        'dependencies/compatibility.php',
    ];
    $loaded = $relative(array_diff(get_included_files(), $before));
    $unexpected = array_diff($loaded, $expected);

    if ([] !== $unexpected) {
        throw new RuntimeException('also loaded ' . implode(', ', $unexpected));
    }

    return count($loaded) . ' files, none from src/Chain/';
});

$check('plugin classes', static function () use ($root, $classmap): string {
    $classes = [];
    $src = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

    foreach ($src as $file) {
        if ('php' === $file->getExtension() && 'index.php' !== $file->getFilename()) {
            $path = substr($file->getPathname(), strlen($root . '/src/'), -4);
            $classes[] = 'PBWebDev\CardanoPress\Governance\\' . str_replace('/', '\\', $path);
        }
    }

    // The bundle's classmap is all the autoloader knows: a class missing from it never loads on a site.
    $unmapped = array_diff($classes, array_keys($classmap));

    if ([] !== $unmapped) {
        throw new RuntimeException('not in the bundled classmap: ' . implode(', ', $unmapped));
    }

    foreach ($classes as $class) {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            throw new RuntimeException($class . ' did not load');
        }
    }

    $chain = array_filter(get_included_files(), static function (string $file): bool {
        return false !== strpos($file, '/src/Chain/');
    });

    if ([] !== $chain) {
        throw new RuntimeException('loaded ' . implode(', ', $chain));
    }

    return count($classes) . ' classes loaded, none from src/Chain/';
});

$check('syntax', static function () use ($root): string {
    $skipped = ['.cache', '.git', 'dependencies', 'node_modules', 'vendor'];
    $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator(
        $directory,
        static function (SplFileInfo $file) use ($root, $skipped): bool {
            return ! ($file->isDir() && $root === $file->getPath() && in_array($file->getFilename(), $skipped, true));
        }
    );
    $count = 0;

    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if ('php' !== $file->getExtension()) {
            continue;
        }

        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $status);

        if (0 !== $status) {
            throw new RuntimeException(implode(' ', $output));
        }

        $count++;
    }

    return $count . ' files parse on PHP ' . PHP_VERSION;
});

foreach ($errors as $error) {
    $failed = true;
    echo 'FAIL php error: ', $error, PHP_EOL;
}

$finished = true;

exit($failed ? 1 : 0);
