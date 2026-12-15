<?php

declare(strict_types=1);

/**
 * Prints a script's peak memory to stderr when it ends. Load it in front of any script with
 * php -d auto_prepend_file=scripts/peak-memory.php ..., so the measured code stays unchanged.
 */
register_shutdown_function(static function (): void {
    fwrite(STDERR, sprintf("peak memory: %.1f MB\n", memory_get_peak_usage(true) / 1048576));
});
