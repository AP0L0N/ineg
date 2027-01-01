<?php
/**
 * Upgrade-state guard for the ineg.si Craft 3.9.15 -> 4 -> 5 upgrade. Run it after every step.
 *
 * `craft up` can move a plugin's schemaVersion in the `plugins` table and leave `version` behind.
 * Craft then refuses to boot the next major ("You need to be on at least ..."), so this script reads
 * and repairs the table over PDO, without bootstrapping Craft. Only the final checks start Craft,
 * each in a child process.
 *
 * Must keep working on PHP 8.0 and with the Craft 3, 4 and 5 checkouts.
 */

const USAGE = <<<'TXT'
Usage: php scripts/check-upgrade-state.php [--next=<step>] [--root=<path>] [--fix] [--no-boot] [--help]

  --next=<step>    Next upgrade step: a commit (short or full SHA), "head", "final" (default)
                   or "none" (alias of "final"). A SHA that is not listed below but matches the
                   current HEAD of the project root counts as "head".
                   These steps require minimum stored plugin versions:
                     4929900 (Craft 4.18.10)  navigation 1.4.24, super-table 2.7.1
                     47c8de3 (Craft 5.12.10)  navigation 1.4.24, super-table 2.7.1, redactor 3.0.0
                   These steps have no minimums:
                     02f9828, 97ac740, 1e69029, 12b9de1, 9db2777, 7f940c5, 3b80451, 2d97b83
                     4ebb5da, efe5141, 4f4c960, c1a909b (feature/craft5-upgrade only)
                     head, final, none
  --root=<path>    Project root, must contain the craft file. Default: the parent directory
                   of this script's directory.
  --fix            Raise a stale plugins.version to the installed version, only where the
                   stored schemaVersion equals the installed one. Changes nothing else.
  --no-boot        Skip the checks that start Craft (project-config/diff and queue/run).
                   Without this option, queue/run executes any waiting queue jobs.
  --help           Show this text.

Exit codes: 0 = CHECK OK, 1 = CHECK FAILED, 2 = wrong usage.

TXT;

// Next step => minimum stored versions it needs (the plugins' own minVersionRequired)
const STEPS = [
    '4929900' => ['navigation' => '1.4.24', 'super-table' => '2.7.1'],
    '47c8de3' => ['navigation' => '1.4.24', 'super-table' => '2.7.1', 'redactor' => '3.0.0'],
    '02f9828' => [],
    '97ac740' => [],
    '1e69029' => [],
    '12b9de1' => [],
    '9db2777' => [],
    '7f940c5' => [],
    '3b80451' => [],
    '2d97b83' => [],
    // Only on feature/craft5-upgrade, the steps above are on feature/craft5-upgrade-deploy
    '4ebb5da' => [],
    'efe5141' => [],
    '4f4c960' => [],
    'c1a909b' => [],
];

const DB_VARS = [
    'DB_DSN', 'DB_DRIVER', 'DB_SERVER', 'DB_PORT', 'DB_USER', 'DB_PASSWORD', 'DB_DATABASE', 'DB_TABLE_PREFIX',
];

const ENVIRONMENT_VARS = ['CRAFT_ENVIRONMENT', 'ENVIRONMENT'];

const MUTEX_HELD = 'craft up did not run (mutex held); wait and rerun craft up';

function usageError(string $message): void
{
    fwrite(STDERR, $message . "\n\n" . USAGE);
    exit(2);
}

/** Returns the full SHA of HEAD in $root, or null if git cannot tell. */
function gitHead(string $root): ?string
{
    $process = @proc_open(
        ['git', 'rev-parse', 'HEAD'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        return null;
    }
    $output = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    return proc_close($process) === 0 && preg_match('/^[0-9a-f]{40}$/', $output) ? $output : null;
}

/** Resolves --next to a key of STEPS, or to "head" or "final" (these have no minimums). */
function resolveStep(string $next, string $root): string
{
    $next = strtolower($next);
    if ($next === 'head' || $next === 'final') {
        return $next;
    }
    if ($next === 'none') {
        return 'final';
    }
    if (preg_match('/^[0-9a-f]{4,40}$/', $next)) {
        foreach (array_keys(STEPS) as $sha) {
            // PHP turns the all-digit key 4929900 into an int
            $sha = (string)$sha;
            if (str_starts_with($next, $sha) || str_starts_with($sha, $next)) {
                return $sha;
            }
        }
        $head = gitHead($root);
        if ($head !== null && (str_starts_with($head, $next) || str_starts_with($next, $head))) {
            return 'head';
        }
    }
    // A typo must not silently skip the minimums
    usageError("Unknown --next value \"$next\". Known: " . implode(', ', array_keys(STEPS))
        . ', head, final, none, or the SHA of the current HEAD.');
    return 'final';
}

/** Reads the named variables from .env content with phpdotenv's quoting and comment rules. */
function parseEnv(string $content, array $names): array
{
    $env = [];
    foreach (preg_split('/\R/', $content) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)
            || !in_array($m[1], $names, true)) {
            continue;
        }
        $value = $m[2];
        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"\s*(?:#.*)?$/', $value, $q)) {
            $value = preg_replace('/\\\\(["\\\\$])/', '$1', $q[1]);
        } elseif (preg_match("/^'([^']*)'\\s*(?:#.*)?$/", $value, $q)) {
            $value = $q[1];
        } else {
            $value = rtrim(explode('#', $value, 2)[0]);
        }
        $env[$m[1]] = $value;
    }
    return $env;
}

/** Reads the DB_* variables from .env with phpdotenv's quoting and comment rules. */
function readDbEnv(string $file): array
{
    $content = is_file($file) ? @file_get_contents($file) : false;
    if ($content === false) {
        throw new RuntimeException("cannot read $file");
    }
    $env = parseEnv($content, DB_VARS);
    // Real environment variables win over .env in Craft, so a difference means two different databases
    foreach (DB_VARS as $name) {
        $real = getenv($name);
        if ($real !== false && $real !== ($env[$name] ?? '')) {
            throw new RuntimeException("$name is set in the environment and differs from .env, Craft would not use the .env value");
        }
    }
    return $env;
}

function connect(array $env): PDO
{
    $dsn = $env['DB_DSN'] ?? '';
    if ($dsn === '') {
        $driver = $env['DB_DRIVER'] ?? '';
        if ($driver !== '' && $driver !== 'mysql') {
            throw new RuntimeException("unsupported DB_DRIVER \"$driver\", only mysql is supported");
        }
        if (($env['DB_DATABASE'] ?? '') === '') {
            throw new RuntimeException('DB_DATABASE is missing in .env');
        }
        $server = ($env['DB_SERVER'] ?? '') ?: 'localhost';
        if ($server[0] === '/') {
            $dsn = "mysql:unix_socket=$server";
        } else {
            $dsn = "mysql:host=$server";
            if (($env['DB_PORT'] ?? '') !== '') {
                $dsn .= ";port={$env['DB_PORT']}";
            }
        }
        $dsn .= ";dbname={$env['DB_DATABASE']}";
    } elseif (!str_starts_with($dsn, 'mysql:')) {
        throw new RuntimeException('unsupported DB_DSN, only mysql: is supported');
    }
    echo 'Database: ', preg_replace('/(password|user)=[^;]*/i', '$1=***', $dsn), "\n";

    return new PDO($dsn, $env['DB_USER'] ?? '', $env['DB_PASSWORD'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
}

/** Returns handle => ['version' => string, 'schemaVersion' => ?string] of the plugins in vendor/. */
function installedPlugins(string $root): array
{
    $plugins = [];
    $manifest = "$root/vendor/craftcms/plugins.php";

    if (is_file($manifest)) {
        // Generated by craftcms/plugin-installer: a plain array, no Craft code
        $packages = require $manifest;
        if (!is_array($packages)) {
            throw new RuntimeException("$manifest does not return an array");
        }
        foreach ($packages as $p) {
            $dirs = [];
            foreach ($p['aliases'] ?? [] as $alias => $dir) {
                $dirs[str_replace('/', '\\', ltrim($alias, '@')) . '\\'] = $dir;
            }
            $plugins[$p['handle']] = [
                'version' => (string)($p['version'] ?? ''),
                // Craft lets a value in the manifest override the class property
                'schemaVersion' => $p['schemaVersion'] ?? classSchemaVersion($p['class'] ?? '', $dirs),
            ];
        }
        return $plugins;
    }

    $manifest = "$root/vendor/composer/installed.json";
    $json = is_file($manifest) ? json_decode((string)file_get_contents($manifest), true) : null;
    if (!is_array($json)) {
        throw new RuntimeException('neither vendor/craftcms/plugins.php nor vendor/composer/installed.json is readable');
    }
    foreach ($json['packages'] ?? $json as $p) {
        $extra = $p['extra'] ?? [];
        if (($p['type'] ?? '') !== 'craft-plugin' || empty($extra['handle'])) {
            continue;
        }
        $base = isset($p['install-path']) ? "$root/vendor/composer/{$p['install-path']}" : "$root/vendor/{$p['name']}";
        $dirs = [];
        $class = $extra['class'] ?? '';
        foreach ($p['autoload']['psr-4'] ?? [] as $namespace => $paths) {
            $dirs[$namespace] = $base . '/' . ((array)$paths)[0];
            // Same default as the plugin installer: a class named Plugin in the autoload root
            if ($class === '' && is_file(rtrim($dirs[$namespace], '/') . '/Plugin.php')) {
                $class = $namespace . 'Plugin';
            }
        }
        $plugins[$extra['handle']] = [
            'version' => (string)($extra['version'] ?? preg_replace('/^v(?=\d)/', '', $p['version'] ?? '')),
            'schemaVersion' => $extra['schemaVersion'] ?? classSchemaVersion($class, $dirs),
        ];
    }
    return $plugins;
}

/** Parses the schemaVersion property out of a plugin class file, without loading the class. */
function classSchemaVersion(string $class, array $dirs): ?string
{
    foreach ($dirs as $namespace => $dir) {
        if (!str_starts_with($class, $namespace)) {
            continue;
        }
        $file = rtrim($dir, '/') . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
        if (is_file($file) && preg_match(
            '/^[ \t]*public\s+(?:\??\w+\s+)?\$schemaVersion\s*=\s*([\'"])([^\'"]+)\1\s*;/m',
            (string)file_get_contents($file),
            $m
        )) {
            return $m[2];
        }
    }
    return null;
}

/** Is the stored version older than the installed one? Dev versions cannot be compared. */
function isStale(string $stored, string $installed): bool
{
    return preg_match('/^\d/', $stored) && preg_match('/^\d/', $installed) && version_compare($stored, $installed, '<');
}

function fetchRows(PDO $pdo, string $table): array
{
    $rows = [];
    foreach ($pdo->query("SELECT handle, version, schemaVersion FROM $table ORDER BY handle") as $row) {
        $rows[$row['handle']] = $row;
    }
    return $rows;
}

function printTable(array $rows, array $installed): void
{
    $lines = [['handle', 'stored version', 'stored schema', 'installed version', 'installed schema']];
    foreach ($rows as $handle => $row) {
        $plugin = $installed[$handle] ?? null;
        $lines[] = [
            (string)$handle,
            (string)$row['version'],
            (string)$row['schemaVersion'],
            $plugin ? $plugin['version'] : '-',
            $plugin ? ($plugin['schemaVersion'] ?? 'unknown') : '-',
        ];
    }
    $widths = [];
    foreach (array_keys($lines[0]) as $i) {
        $widths[$i] = max(array_map('strlen', array_column($lines, $i)));
    }
    array_splice($lines, 1, 0, [array_map(fn(int $w): string => str_repeat('-', $w), $widths)]);
    echo "\n";
    foreach ($lines as $line) {
        echo rtrim(implode('  ', array_map('str_pad', $line, $widths))), "\n";
    }
    echo "\n";
}

/** Major version of the installed craftcms/cms, or null. Its own composer.json has no version, Composer's record does. */
function craftMajor(string $root): ?int
{
    $manifest = "$root/vendor/composer/installed.json";
    $json = is_file($manifest) ? json_decode((string)file_get_contents($manifest), true) : null;
    if (!is_array($json)) {
        return null;
    }
    foreach ($json['packages'] ?? $json as $p) {
        if (($p['name'] ?? '') === 'craftcms/cms') {
            return preg_match('/^v?(\d+)\./', $p['version'] ?? '', $m) ? (int)$m[1] : null;
        }
    }
    return null;
}

/** Does this project-config/diff output mean that nothing is pending? */
function isCleanDiff(string $output, ?int $craftMajor): bool
{
    if ($craftMajor === 3) {
        // On Craft 3 only added and removed lines count, context lines alone are not a change
        return trim($output) !== '' && !preg_match('/^\s*[+-]/m', $output);
    }
    return str_contains($output, 'No pending project config YAML changes');
}

/** Runs `php craft ...` in the project root. Returns [exit code, combined output]. */
function craft(string $root, array $args): array
{
    echo '$ php craft ', implode(' ', $args), "\n";
    $process = proc_open(
        array_merge([PHP_BINARY, 'craft'], $args),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        return [-1, 'could not start ' . PHP_BINARY];
    }
    $output = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
}

/** The app id Craft would use: a literal 'id' in config/app.php or app.console.php, else CraftCMS. */
function craftAppId(string $root): string
{
    $id = 'CraftCMS';
    foreach (['app.php', 'app.console.php'] as $name) {
        $file = "$root/config/$name";
        $content = is_file($file) ? (string)@file_get_contents($file) : '';
        if (preg_match('/^\s*([\'"])id\1\s*=>\s*([\'"])([^\'"\\\\]+)\2\s*,?\s*$/m', $content, $m)) {
            $id = $m[3];
        }
    }
    return $id;
}

/** Environment names Craft may use: CRAFT_ENVIRONMENT, then ENVIRONMENT, the real environment winning over .env. */
function craftEnvironments(string $root): array
{
    $content = is_file("$root/.env") ? (string)@file_get_contents("$root/.env") : '';
    $dotenv = parseEnv($content, ENVIRONMENT_VARS);
    $environments = [];
    foreach (ENVIRONMENT_VARS as $name) {
        $real = getenv($name);
        $value = $real !== false ? $real : ($dotenv[$name] ?? '');
        if ($value !== '') {
            $environments[] = $value;
        }
    }
    return array_values(array_unique($environments));
}

/**
 * Is the MySQL mutex of the isolated `craft up` command held by some connection? Returns null if
 * the check does not apply (Craft 3 has no isolated commands, or the server is not MySQL/MariaDB).
 * The lock name is SUBSTRING(CONCAT(keyPrefix, SHA1('isolated-command:up/index')), 1, 64), with
 * keyPrefix = Craft::$app->getEnvId(). As the prefix is not certain, several candidates are tried.
 */
function upMutexHeld(PDO $pdo, string $root, ?int $craftMajor): ?bool
{
    if ($craftMajor !== null && $craftMajor < 4) {
        return null;
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        return null;
    }
    $prefixes = [];
    foreach (array_unique([craftAppId($root), 'CraftCMS', 'craft']) as $id) {
        foreach (craftEnvironments($root) as $environment) {
            $prefixes[] = "$id--$environment";
        }
        $prefixes[] = $id;
    }
    $hash = sha1('isolated-command:up/index');
    $query = $pdo->prepare('SELECT IS_USED_LOCK(SUBSTRING(CONCAT(?, ?), 1, 64)) AS holder');
    foreach (array_unique($prefixes) as $prefix) {
        $query->execute([$prefix, $hash]);
        $holder = $query->fetchColumn();
        $query->closeCursor();
        if ($holder !== null) {
            return true;
        }
    }
    // yii's MysqlMutex default prefix, in case keyPrefix is not set
    $query = $pdo->prepare('SELECT IS_USED_LOCK(SUBSTRING(CONCAT(DATABASE(), ?), 1, 64)) AS holder');
    $query->execute([$hash]);
    return $query->fetchColumn() !== null;
}

/** Finds AppleDouble files and directories (names starting with "._") under $dir, not descending into matches. */
function findAppleDouble(string $dir): array
{
    $found = [];
    $names = @scandir($dir);
    if ($names === false) {
        return $found;
    }
    foreach ($names as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = "$dir/$name";
        if (str_starts_with($name, '._')) {
            $found[] = $path;
        } elseif (is_dir($path) && !is_link($path)) {
            array_push($found, ...findAppleDouble($path));
        }
    }
    return $found;
}

/**
 * Moves the AppleDouble entries aside and back. Never deletes them. restore() runs at the latest
 * on shutdown, so exit() or a fatal error in between still puts them back.
 */
final class AppleDoubleAside
{
    /** @var array<string, string> original path => temporary path */
    private array $moved = [];
    private ?string $tmpDir = null;

    /** @param string[] $paths */
    public function __construct(private array $paths, private string $root)
    {
        register_shutdown_function(function (): void {
            if ($this->moved) {
                $error = $this->restore();
                if ($error !== null) {
                    fwrite(STDERR, "ERROR: $error\n");
                }
            }
        });
    }

    /** Returns null on success, else an error message (anything already moved is put back). */
    public function moveAway(): ?string
    {
        // rename() cannot move a directory to another file system, so fall back to the root's parent
        $errors = [];
        foreach (array_unique([sys_get_temp_dir(), dirname($this->root)]) as $base) {
            $dir = rtrim($base, '/') . '/check-upgrade-state-' . bin2hex(random_bytes(6));
            if (!@mkdir($dir, 0700)) {
                $errors[] = "cannot create $dir";
                continue;
            }
            $this->tmpDir = $dir;
            $failed = null;
            foreach (array_values($this->paths) as $i => $path) {
                $target = "$dir/$i-" . basename($path);
                if (!@rename($path, $target)) {
                    $failed = "cannot move $path to $target";
                    break;
                }
                $this->moved[$path] = $target;
            }
            if ($failed === null) {
                return null;
            }
            $errors[] = $failed;
            $error = $this->restore();
            if ($error !== null) {
                return implode('; ', $errors) . "; $error";
            }
        }
        return implode('; ', $errors);
    }

    /** Puts everything back. Returns null on success, else an error message naming what is left where. */
    public function restore(): ?string
    {
        $errors = [];
        foreach ($this->moved as $path => $target) {
            if (file_exists($path) || is_link($path)) {
                $errors[] = "cannot restore $path, it exists again (the original is at $target)";
            } elseif (!@rename($target, $path)) {
                $errors[] = "cannot restore $path from $target";
            } else {
                unset($this->moved[$path]);
            }
        }
        if (!$this->moved && $this->tmpDir !== null) {
            @rmdir($this->tmpDir);
            $this->tmpDir = null;
        }
        return $errors ? 'AppleDouble restore failed: ' . implode('; ', $errors) : null;
    }
}

function printDiff(string $output): void
{
    $lines = explode("\n", rtrim($output));
    printLines(array_slice($lines, 0, 40));
    if (count($lines) > 40) {
        echo '  ... ', count($lines) - 40, " more lines\n";
    }
}

function addFailure(array &$failures, string $failure): void
{
    if (!in_array($failure, $failures, true)) {
        $failures[] = $failure;
    }
}

function printLines(array $lines): void
{
    echo '  ', implode("\n  ", $lines), "\n";
}

function finish(array $failures): void
{
    echo "\n", $failures ? 'CHECK FAILED: ' . implode('; ', $failures) : 'CHECK OK', "\n";
    exit($failures ? 1 : 0);
}

// --- Arguments ---

$next = 'final';
$root = null;
$fix = false;
$boot = true;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        echo USAGE;
        exit(0);
    } elseif ($arg === '--fix') {
        $fix = true;
    } elseif ($arg === '--no-boot') {
        $boot = false;
    } elseif (str_starts_with($arg, '--next=')) {
        $next = substr($arg, strlen('--next='));
    } elseif (str_starts_with($arg, '--root=')) {
        $root = substr($arg, strlen('--root='));
        $real = $root === '' ? false : realpath($root);
        if ($real === false || !is_dir($real) || !is_file("$real/craft")) {
            usageError("--root=$root is not a project root with a craft file.");
        }
        $root = rtrim($real, '/') ?: '/';
    } else {
        usageError("Unknown argument \"$arg\".");
    }
}
$root ??= dirname(__DIR__);
$step = resolveStep($next, $root);
$failures = [];

if (function_exists('pcntl_async_signals')) {
    // exit() runs the shutdown functions, so Ctrl-C still puts moved AppleDouble entries back
    pcntl_async_signals(true);
    foreach ([SIGINT => 130, SIGTERM => 143] as $signal => $status) {
        pcntl_signal($signal, function () use ($status): void {
            exit($status);
        });
    }
}

// --- Stored plugin versions, without Craft ---

try {
    $installed = installedPlugins($root);
    $env = readDbEnv("$root/.env");
    $pdo = connect($env);
    // Craft adds the underscore to the prefix when it is missing
    $prefix = $env['DB_TABLE_PREFIX'] ?? '';
    if ($prefix !== '' && !str_ends_with($prefix, '_')) {
        $prefix .= '_';
    }
    $table = '`' . str_replace('`', '``', $prefix . 'plugins') . '`';

    $rows = fetchRows($pdo, $table);
    printTable($rows, $installed);

    $changed = false;
    foreach ($rows as $handle => $row) {
        $plugin = $installed[$handle] ?? null;
        if (!$plugin) {
            continue;
        }
        $old = (string)$row['version'];
        $schema = (string)$row['schemaVersion'];
        $schemaMatches = $plugin['schemaVersion'] !== null && $schema === (string)$plugin['schemaVersion'];
        if (!$schemaMatches) {
            echo "WARNING: $handle schemaVersion $schema does not match installed ",
                $plugin['schemaVersion'] ?? 'unknown', "\n";
        }
        if (!isStale($old, $plugin['version'])) {
            continue;
        }
        if (!$schemaMatches) {
            echo "WARNING: $handle version $old is stale (installed {$plugin['version']}), ",
                "not fixable because schemaVersion does not match\n";
        } elseif (!$fix) {
            echo "WARNING: $handle version $old is stale (installed {$plugin['version']}), --fix can repair it\n";
        } else {
            // Repeating the values that were read makes this a no-op if the row changed meanwhile
            $update = $pdo->prepare("UPDATE $table SET version = ? WHERE handle = ? AND version = ? AND schemaVersion = ?");
            $update->execute([$plugin['version'], $handle, $old, $schema]);
            if ($update->rowCount() === 1) {
                echo "fixed $handle version $old -> {$plugin['version']} (schemaVersion $schema matches installed)\n";
                $changed = true;
            } else {
                $failures[] = "could not fix $handle, its row changed meanwhile";
            }
        }
    }
    if ($changed) {
        $rows = fetchRows($pdo, $table);
    }

    // An isolated `craft up` exits 0 without doing anything while another connection holds its mutex
    try {
        $held = upMutexHeld($pdo, $root, craftMajor($root));
        if ($held === true) {
            addFailure($failures, MUTEX_HELD);
        } elseif ($held === false) {
            echo "ok: craft up mutex not held\n";
        }
    } catch (Throwable $e) {
        echo 'WARNING: could not check the craft up mutex: ', $e->getMessage(), "\n";
    }
    $pdo = null;
} catch (Throwable $e) {
    // Nothing below is meaningful without the table
    finish(['plugin versions could not be checked: ' . $e->getMessage()]);
}

// --- Minimum versions for the next step ---

$minimums = STEPS[$step] ?? [];
if (!$minimums) {
    echo 'No minimum versions for next step ', $step, "\n";
}
foreach ($minimums as $handle => $minimum) {
    if (!isset($rows[$handle])) {
        $failures[] = "$handle has no row in the plugins table, $step needs >= $minimum";
    } elseif (version_compare((string)$rows[$handle]['version'], $minimum, '<')) {
        $failures[] = "$handle stored version {$rows[$handle]['version']} is below $minimum, needed for $step";
    } else {
        echo "ok: $handle {$rows[$handle]['version']} >= $minimum, needed for $step\n";
    }
}

// --- Craft itself ---

if ($boot) {
    echo "\n";
    $major = craftMajor($root);
    [$code, $output] = craft($root, ['project-config/diff', '--color=0']);
    if (str_contains($output, 'command is already running')) {
        addFailure($failures, MUTEX_HELD);
    }
    // The command exits 0 even when there is a diff
    if ($code === 0 && isCleanDiff($output, $major)) {
        echo "ok: no pending project config YAML changes\n";
    } else {
        $diffFailure = $code === 0 ? 'project-config/diff reports pending changes' : "project-config/diff exited with code $code";
        $appleDouble = $code === 0 && is_dir("$root/config/project") ? findAppleDouble("$root/config/project") : [];
        if ($appleDouble) {
            // A stray macOS AppleDouble entry (config/project/._YmH at 9ccc607) makes Craft 3 report a diff
            echo "AppleDouble entries in config/project, rerunning the diff without them:\n";
            printLines($appleDouble);
            $aside = new AppleDoubleAside($appleDouble, $root);
            $moveError = $aside->moveAway();
            if ($moveError !== null) {
                $failures[] = $diffFailure;
                $failures[] = "could not move AppleDouble entries aside: $moveError";
                printDiff($output);
            } else {
                try {
                    [$code2, $output2] = craft($root, ['project-config/diff', '--color=0']);
                } finally {
                    $restoreError = $aside->restore();
                }
                if (str_contains($output2, 'command is already running')) {
                    addFailure($failures, MUTEX_HELD);
                }
                if ($code2 === 0 && isCleanDiff($output2, $major)) {
                    echo 'WARNING: the pending project config diff comes only from the AppleDouble entries ',
                        implode(', ', $appleDouble), ", ignored (4929900 removes them)\n";
                } else {
                    $failures[] = $code2 === 0 ? 'project-config/diff reports pending changes' : "project-config/diff exited with code $code2";
                    echo "Diff without the AppleDouble entries:\n";
                    printDiff($output2);
                }
                if ($restoreError !== null) {
                    $failures[] = $restoreError;
                }
            }
        } else {
            $failures[] = $diffFailure;
            printDiff($output);
        }
    }

    [$code, $output] = craft($root, ['queue/run', '--isolate=0']);
    if (str_contains($output, 'command is already running')) {
        addFailure($failures, MUTEX_HELD);
    }
    $tooOld = str_contains($output, 'You need to be on at least');
    if ($code === 0 && !$tooOld) {
        echo "ok: queue/run\n";
    } else {
        $failures[] = $tooOld ? 'queue/run: a stored plugin version is too old for Craft to boot' : "queue/run exited with code $code";
        printLines(array_slice(explode("\n", rtrim($output)), -40));
    }
}

finish($failures);
