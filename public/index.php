<?php

declare(strict_types=1);

use EnrolmentSync\Config;
use EnrolmentSync\Exception\ConfigError;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;

// PHP's own messages must not end up in a JSON response. Start the server with -d display_errors=0
// as well: PHP reports a body above post_max_size before this line runs.
ini_set('display_errors', '0');
// Large files take longer than the default 30 seconds on a slow machine.
set_time_limit(600);
// An import that started finishes, even if the browser goes away.
ignore_user_abort(true);

require __DIR__ . '/../vendor/autoload.php';

try {
    $response = (new Api(Config::fromEnv(getenv())))->handle(Request::fromGlobals());
} catch (ConfigError $e) {
    error_log($e->getMessage());
    $response = Response::error(500, 'configuration_error', 'the server is not configured correctly; see its log');
}
$response->send();
