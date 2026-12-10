<?php
// Gives the website the contract address, ABI and party names.
// No database: everything comes from two JSON files.
header('Content-Type: application/json');

$root = dirname(__DIR__, 2);
$configFile = $root . '/config.json';
$abiFile = $root . '/contracts/HalalTrace.abi.json';

if (!is_file($configFile) || !is_file($abiFile)) {
    http_response_code(503);
    echo json_encode(['error' => 'config.json not found. Copy config.example.json to config.json and add your contract address.']);
    exit;
}

$deployment = json_decode(file_get_contents($configFile), true);
$deployment['abi'] = json_decode(file_get_contents($abiFile), true);
echo json_encode($deployment);
