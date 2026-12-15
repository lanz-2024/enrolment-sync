<?php

declare(strict_types=1);

// Loaded with auto_prepend_file to see how much memory a command needed.
register_shutdown_function(static function (): void {
    file_put_contents((string) getenv('PEAK_MEMORY_FILE'), (string) memory_get_peak_usage(true));
});
