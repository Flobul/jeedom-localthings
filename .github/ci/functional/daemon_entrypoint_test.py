#!/usr/bin/env python3
"""Exercise the actual daemon entrypoint's scheduler callback wiring."""
from pathlib import Path
import os
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[3]
with tempfile.TemporaryDirectory(prefix="lt-entry-") as temporary:
    sandbox = Path(temporary)
    core = sandbox / "core/php"
    classes = sandbox / "plugins/localthings/core/class"
    resources = sandbox / "plugins/localthings/resources"
    for directory in (core, classes, resources):
        directory.mkdir(parents=True)
    (core / "core.inc.php").write_text("<?php\n", encoding="utf-8")
    (classes / "localthings.class.php").write_text("""<?php
class log { public static function add($plugin, $level, $message) { fwrite(STDERR, $message); } }
class localthings {
    public static $_pluginVersion = 'entrypoint-test';
    public static function daemonRuntimePath() { return __DIR__; }
    public static function enterDaemonMode() {}
    public static function leaveDaemonMode() {}
    public static function daemonTick($shouldYield = null) {
        if (!is_callable($shouldYield) || !$shouldYield()) {
            throw new RuntimeException('Entrypoint dropped the live queue predicate');
        }
        echo "yield callback reached polling\\n";
    }
}
class LocalThingsDaemon {
    private $tick;
    public function __construct($runtime, $handler, $tick, $shutdown, $logger, $version) { $this->tick = $tick; }
    public function run() { call_user_func($this->tick, function () { return true; }); return 0; }
}
""", encoding="utf-8")
    entrypoint = resources / "daemon.php"
    shutil.copyfile(root / "resources/daemon.php", entrypoint)
    result = subprocess.run([os.environ.get("PHP_BINARY", "php"), str(entrypoint)],
                            capture_output=True, text=True, timeout=5, check=False)
    assert result.returncode == 0 and "yield callback reached polling" in result.stdout, result.stderr
print("LocalThings daemon entrypoint queue predicate wiring: OK")
