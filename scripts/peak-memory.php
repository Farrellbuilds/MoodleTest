<?php

declare(strict_types=1);

/**
 * Prints a script's peak memory and running time to stderr when it ends. Load it in front of any script with
 * php -d auto_prepend_file=scripts/peak-memory.php ..., so the measured code stays unchanged.
 */
$started = hrtime(true);

register_shutdown_function(static function () use ($started): void {
    fwrite(STDERR, sprintf(
        "peak memory: %.1f MB, time: %.1f s\n",
        memory_get_peak_usage(true) / 1048576,
        (hrtime(true) - $started) / 1e9,
    ));
});
