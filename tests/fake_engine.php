<?php

// Router for `php -S`: an engine that answers each request with the next entry of
// $FAKE_DIR/script.json, a list of {"status": int, "body": any}, and writes what it got to
// $FAKE_DIR/requests.jsonl.

$dir = getenv('FAKE_DIR');
$n = (int) @file_get_contents("$dir/count");
file_put_contents("$dir/count", (string) ($n + 1));
file_put_contents("$dir/requests.jsonl", json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

$script = json_decode(file_get_contents("$dir/script.json"), true);
$answer = $script[$n] ?? ['status' => 500, 'body' => ['error' => ['code' => 'script_over', 'message' => 'no more answers']]];
http_response_code($answer['status']);
header('Content-Type: application/json');
echo json_encode($answer['body']);
