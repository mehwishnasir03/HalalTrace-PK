<?php
// Returns the raw text of one saved temperature window, so the browser can
// re-calculate its hash and compare it with the hash stored on the blockchain.
header('Content-Type: text/plain; charset=utf-8');

$batch = filter_input(INPUT_GET, 'batch', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$index = filter_input(INPUT_GET, 'i', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($batch === false || $batch === null || $index === false || $index === null) {
    http_response_code(400);
    exit('Bad request');
}

$file = dirname(__DIR__, 2) . "/data/windows/batch-$batch-window-$index.jsonl";
if (!is_file($file)) {
    http_response_code(404);
    exit('Missing');
}
readfile($file);
