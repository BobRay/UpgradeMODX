<?php
// Standalone regression test; no MODX installation or database required.
// Run: php _build/test/tests/regression/prepare-setup-config.php
class modProcessor {
    public $modx;
}

class TestModx {
    public $queries = array();
    public function getVersionData() {
        return array('version' => 3);
    }
    public function getTableName($class) {
        return 'test_session';
    }
    public function query($sql) {
        $this->queries[] = $sql;
        return true;
    }
    public function lexicon($key) {
        return $key;
    }
}

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTree($path) {
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            removeTree($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($path);
}

$cases = array('absolute', 'relative-dir', 'relative-file', 'external-core',
    'custom-key', 'relative-include', 'existing-setup-key', 'predefined-core',
    'dev-mode', 'missing-root');

if (!isset($argv[1])) {
    $failures = 0;
    foreach ($cases as $case) {
        passthru(escapeshellarg(PHP_BINARY) . ' -n ' . escapeshellarg(__FILE__)
            . ' ' . escapeshellarg($case), $status);
        $failures += $status !== 0 ? 1 : 0;
    }
    exit($failures ? 1 : 0);
}

$case = $argv[1];
check(in_array($case, $cases, true), 'Unknown case');
$fixture = sys_get_temp_dir() . "/ugm setup '" . bin2hex(random_bytes(6));
$base = $fixture . '/www/';
$targetBase = $case === 'dev-mode' ? $fixture . '/temp/test/' : $base;
$core = $case === 'external-core' ? $fixture . '/private/core/' : $base . 'core/';
$key = $case === 'custom-key' ? 'custom_config' : 'config';
$setupKey = $case === 'existing-setup-key' ? '@custom@' : '@traditional@';
mkdir($targetBase . 'setup/includes', 0700, true);
mkdir($core . 'vendor', 0700, true);
file_put_contents($core . 'vendor/autoload.php', '<?php');
$status = 0;
try {
    define('MODX_BASE_PATH', $base);
    define('MODX_INSTALL_PATH', $targetBase);
    $expr = var_export($core, true);
    if ($case === 'relative-dir' || $case === 'dev-mode') {
        $expr = "__DIR__ . '/core/'";
    } elseif ($case === 'relative-file') {
        $expr = "dirname(__FILE__) . '/core/'";
    } elseif ($case === 'external-core') {
        $expr = "dirname(__DIR__) . '/private/core/'";
    }
    $source = "<?php\ndefine('MODX_CORE_PATH', " . $expr . ");\n"
        . "define('MODX_CONFIG_KEY', " . var_export($key, true) . ");\n";
    if ($case === 'relative-include') {
        file_put_contents($base . 'paths.php', $source);
        $source = "<?php\nrequire __DIR__ . '/paths.php';\n";
    }
    if ($case === 'existing-setup-key') {
        $source .= "define('MODX_SETUP_KEY', '@custom@');\n";
    }
    if ($case !== 'missing-root') {
        file_put_contents($base . 'config.core.php', $source);
    }
    $target = $targetBase . 'setup/includes/config.core.php';
    file_put_contents($target, '<?php /* stale installer config */');
    $processorPath = getenv('UGM_PROCESSOR_PATH') ?: dirname(__DIR__, 4)
        . '/core/components/upgrademodx/processors/preparesetup.class.php';
    require $processorPath;
    $processor = new UpgradeMODXPreparesetupProcessor();
    $processor->modx = new TestModx();
    $processor->basePath = $base;
    $processor->tempDir = $fixture . '/temp/';
    $processor->devMode = $case === 'dev-mode';

    if ($case === 'missing-root') {
        try {
            $processor->prepareSetup();
            throw new RuntimeException('Missing root config was not rejected');
        } catch (Exception $e) {
            check($e->getMessage() === 'ugm_no_root_config_core', $e->getMessage());
        }
        check(file_get_contents($target) === '<?php /* stale installer config */',
            'Missing root config must not replace the target');
        check(!$processor->modx->queries, 'Missing config must not clear sessions');
    } else {
        $processor->prepareSetup();
        check(file_get_contents($base . 'config.core.php') === $source,
            'Root config changed');
        if ($case === 'predefined-core') {
            define('MODX_CORE_PATH', $core);
            define('MODX_CONFIG_KEY', $key);
        }
        set_error_handler(function ($severity, $message) {
            throw new RuntimeException($message);
        });
        try {
            require $target;
        } finally {
            restore_error_handler();
        }
        check(defined('MODX_CORE_PATH') && MODX_CORE_PATH === $core,
            'Incorrect core path');
        check(is_file(MODX_CORE_PATH . 'vendor/autoload.php'), 'Missing autoloader');
        check(defined('MODX_CONFIG_KEY') && MODX_CONFIG_KEY === $key,
            'Incorrect config key');
        check(defined('MODX_SETUP_KEY') && MODX_SETUP_KEY === $setupKey,
            'Incorrect setup key');
        $expected = $processor->devMode ? array() : array('TRUNCATE TABLE test_session');
        check($processor->modx->queries === $expected, 'Session handling changed');
    }
    echo 'PASS: ' . $case . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $case . ': ' . $e->getMessage() . PHP_EOL);
    $status = 1;
} finally {
    removeTree($fixture);
}
exit($status);
