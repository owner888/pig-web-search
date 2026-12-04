<?php

declare(strict_types=1);

// Chrome on macOS needs the normal OS HOME for local HTTP navigation. Its browser profile is
// still disposable (HeadlessBrowser::launch). Keep pig/pi state in the unit bootstrap's temporary
// home, then restore HOME for the browser subprocess. The integration fixture is loopback only.
$systemHome = getenv('HOME');
require __DIR__ . '/bootstrap.php';
$testHome = getenv('HOME');
putenv("PIG_CODING_AGENT_DIR={$testHome}/.pig/agent");
putenv("PI_CODING_AGENT_DIR={$testHome}/.pi/agent");
putenv("PI_HOME={$testHome}/.pi/agent");
if ($systemHome === false) {
    putenv('HOME');
    unset($_ENV['HOME'], $_SERVER['HOME']);
} else {
    putenv("HOME={$systemHome}");
    $_ENV['HOME'] = $_SERVER['HOME'] = $systemHome;
}
