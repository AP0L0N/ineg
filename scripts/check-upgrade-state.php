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
Usage: php scripts/check-upgrade-state.php [--next=<commit>] [--fix] [--no-boot] [--help]

  --next=<commit>  Commit of the next upgrade step (short or full SHA), or "none" (default).
                   These steps require minimum stored plugin versions:
                     4929900 (Craft 4.18.10)  navigation 1.4.24, super-table 2.7.1
                     47c8de3 (Craft 5.12.10)  navigation 1.4.24, super-table 2.7.1, redactor 3.0.0
                   These steps have no minimums:
                     02f9828, 97ac740, 1e69029, 12b9de1, 9db2777, 7f940c5, 3b80451, 2d97b83
                     4ebb5da, efe5141, 4f4c960, c1a909b (feature/craft5-upgrade only)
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

function usageError(string $message): void
{
    fwrite(STDERR, $message . "\n\n" . USAGE);
    exit(2);
}

/** Resolves a short or full SHA to a key of STEPS, or null for "none". */
function resolveStep(string $next): ?string
{
    $next = strtolower($next);
    if ($next === 'none') {
        return null;
    }
    if (preg_match('/^[0-9a-f]{4,40}$/', $next)) {
        foreach (array_keys(STEPS) as $sha) {
            // PHP turns the all-digit key 4929900 into an int
            $sha = (string)$sha;
            if (str_starts_with($next, $sha) || str_starts_with($sha, $next)) {
                return $sha;
            }
        }
    }
    // A typo must not silently skip the minimums
    usageError("Unknown --next value \"$next\". Known: " . implode(', ', array_keys(STEPS)) . ', none.');
    return null;
}

/** Reads the DB_* variables from .env with phpdotenv's quoting and comment rules. */
function readDbEnv(string $file): array
{
    $content = is_file($file) ? @file_get_contents($file) : false;
    if ($content === false) {
        throw new RuntimeException("cannot read $file");
    }
    $env = [];
    foreach (preg_split('/\R/', $content) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)
            || !in_array($m[1], DB_VARS, true)) {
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

$next = 'none';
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
    } else {
        usageError("Unknown argument \"$arg\".");
    }
}
$step = resolveStep($next);
$root = dirname(__DIR__);
$failures = [];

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
    $pdo = null;
} catch (Throwable $e) {
    // Nothing below is meaningful without the table
    finish(['plugin versions could not be checked: ' . $e->getMessage()]);
}

// --- Minimum versions for the next step ---

$minimums = $step === null ? [] : STEPS[$step];
if (!$minimums) {
    echo 'No minimum versions for next step ', $step ?? 'none', "\n";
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
    [$code, $output] = craft($root, ['project-config/diff', '--color=0']);
    // The command exits 0 even when there is a diff
    if ($code === 0 && isCleanDiff($output, craftMajor($root))) {
        echo "ok: no pending project config YAML changes\n";
    } else {
        $failures[] = $code === 0 ? 'project-config/diff reports pending changes' : "project-config/diff exited with code $code";
        $lines = explode("\n", rtrim($output));
        printLines(array_slice($lines, 0, 40));
        if (count($lines) > 40) {
            echo '  ... ', count($lines) - 40, " more lines\n";
        }
    }

    [$code, $output] = craft($root, ['queue/run', '--isolate=0']);
    $tooOld = str_contains($output, 'You need to be on at least');
    if ($code === 0 && !$tooOld) {
        echo "ok: queue/run\n";
    } else {
        $failures[] = $tooOld ? 'queue/run: a stored plugin version is too old for Craft to boot' : "queue/run exited with code $code";
        printLines(array_slice(explode("\n", rtrim($output)), -40));
    }
}

finish($failures);
