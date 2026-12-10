<?php /** @var string $pageTitle */ ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= htmlspecialchars($pageTitle) ?> | HalalTrace PK</title>
  <link rel="stylesheet" href="assets/style.css">
  <script src="assets/vendor/ethers.umd.min.js"></script>
  <script src="assets/common.js"></script>
</head>
<body>
<header class="top">
  <div class="brand">
    <div class="logo">HT</div>
    <div>
      <h1>HalalTrace PK</h1>
      <div class="tag">Halal meat you can check, from slaughterhouse to shop</div>
    </div>
  </div>
  <nav>
    <a href="index.php">Dashboard</a>
    <a href="batch.php">Check a batch</a>
  </nav>
</header>
<main>
