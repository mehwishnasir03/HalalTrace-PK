<?php
// Receives one signed reading from the (simulated) truck sensor and appends it to a file.
// This page does NOT trust the reading. The gateway checks the signature later.
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['saved' => false, 'error' => 'Use POST']);
    exit;
}

$r = json_decode(file_get_contents('php://input'), true);

// Strict input checks so nothing strange is written to disk
$valid = is_array($r)
    && isset($r['batchId'], $r['sensor'], $r['time'], $r['tempX10'], $r['signature'])
    && filter_var($r['batchId'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
    && filter_var($r['time'], FILTER_VALIDATE_INT) !== false
    && filter_var($r['tempX10'], FILTER_VALIDATE_INT, ['options' => ['min_range' => -400, 'max_range' => 800]]) !== false
    && preg_match('/^0x[0-9a-fA-F]{40}$/', $r['sensor'])
    && preg_match('/^0x[0-9a-fA-F]{130}$/', $r['signature']);

if (!$valid) {
    http_response_code(400);
    echo json_encode(['saved' => false, 'error' => 'Invalid reading']);
    exit;
}

$clean = [
    'batchId' => (int) $r['batchId'],
    'sensor' => $r['sensor'],
    'time' => (int) $r['time'],
    'tempX10' => (int) $r['tempX10'],
    'place' => substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $r['place'] ?? ''), 0, 40),
    'signature' => $r['signature'],
];

$dir = dirname(__DIR__, 2) . '/data/readings';
if (!is_dir($dir)) {
    mkdir($dir, 0777, true); // create the folder on first use
}
$file = $dir . '/batch-' . $clean['batchId'] . '.jsonl';
file_put_contents($file, json_encode($clean) . "\n", FILE_APPEND | LOCK_EX);
echo json_encode(['saved' => true]);
