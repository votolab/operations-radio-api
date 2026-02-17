<?php

require __DIR__ . '/../vendor/autoload.php';

// Ensure the application helpers and config system are available
$app = require __DIR__ . '/../bootstrap/app.php';

// Prefer the test APP_URL
putenv('APP_URL=http://cowa:8002');
$_ENV['APP_URL'] = 'http://cowa:8002';

use Illuminate\Http\Request;
use App\Http\Controllers\CallController;

// Create a request matching the user's example
$request = Request::create('/or/v1/calls?collection=somerville', 'GET');

$controller = new CallController();
$ref = new ReflectionMethod($controller, 'buildNextLink');
$ref->setAccessible(true);

$next = $ref->invoke($controller, $request, 'eyJcursor_example', 50);

echo $next ?: "(null)";

