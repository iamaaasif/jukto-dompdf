<?php

declare(strict_types=1);

// A server that misbehaves on purpose. The first part of the path says how.

[, $how] = explode('/', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$counter = getenv('JUKTO_FAKE_COUNTER') . "-$how";
$requests = (int) @file_get_contents($counter) + 1;
file_put_contents($counter, (string) $requests);

$answer = static function (int $status, mixed $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo is_string($body) ? $body : json_encode($body);
};
$shaped = ['results' => [['missing' => [], 'runs' => []]]];

match ($how) {
    'recovers' => $requests < 3 ? $answer(503, '') : $answer(200, $shaped),
    'down' => $answer(503, ['error' => ['code' => 'DOWN', 'message' => 'Out of order']]),
    'limited' => (static function () use ($answer): void {
        header('Retry-After: 30');
        $answer(429, ['error' => ['code' => 'TOO_MANY_REQUESTS', 'message' => 'Too many requests']]);
    })(),
    'locked' => $answer(401, ['error' => ['code' => 'UNAUTHORIZED', 'message' => 'The bearer token is missing or wrong']]),
    'garbage' => $answer(200, '<html>'),
    'strange' => $answer(200, ['results' => [['missing' => [], 'runs' => [['font' => 'other', 'glyphs' => []]]]]]),
    'elsewhere' => (static function (): void {
        header('Location: http://127.0.0.1:1/', true, 302);
    })(),
    'slow' => usleep(1_500_000),
    default => $answer(404, ''),
};
