<?php
$pageTitle = 'Check a batch';
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
require __DIR__ . '/partials/header.php';
?>

<form class="search no-print" method="get" action="batch.php" style="margin-bottom:20px">
  <input name="id" type="number" min="1" placeholder="Enter batch number (from the QR label)" value="<?= $id ?: '' ?>">
  <button>Check</button>
</form>

<?php if (!$id): ?>
  <p class="muted">Scan the QR code on a meat pack, or type its batch number above.</p>
<?php else: ?>
<div id="content"><p class="muted">Reading the blockchain…</p></div>
<script src="assets/vendor/qrcode.js"></script>

<script>
const BATCH_ID = <?= (int) $id ?>;

async function verifyWindow(index, expectedHash) {
  const res = await fetch(`api/window.php?batch=${BATCH_ID}&i=${index}`);
  if (!res.ok) return `<span class="warn">File missing</span>`;
  const bytes = new Uint8Array(await res.arrayBuffer());
  return ethers.keccak256(bytes) === expectedHash
    ? `<span class="ok">Matches ✓</span>`
    : `<span class="bad">File was changed ✗</span>`;
}

async function checkCertificate() {
  const file = document.getElementById("certCheck").files[0];
  const out = document.getElementById("certResult");
  if (!file) return;
  const hash = ethers.keccak256(new Uint8Array(await file.arrayBuffer()));
  out.innerHTML = hash === window.CERT_HASH
    ? `<span class="ok">This is the original certificate ✓</span>`
    : `<span class="bad">This file does NOT match the certificate on the blockchain ✗</span>`;
}

async function render() {
  await loadConfig();
  let b;
  try {
    b = await readContract.getBatch(BATCH_ID);
  } catch {
    document.getElementById("content").innerHTML = `<p class="bad">Batch #${BATCH_ID} does not exist.</p>`;
    return;
  }
  const safe = await readContract.isSafeToSell(BATCH_ID);
  const reason = await safetyReason(b);
  const history = await readContract.getHistory(BATCH_ID);
  const windows = await readContract.getTempWindows(BATCH_ID);
  window.CERT_HASH = b.certificateHash;

  const steps = history.map((s) => `
    <li class="${s.note.startsWith("Cold chain broken") || Number(s.status) === 5 ? "alert" : ""}">
      <strong>${STATUS[Number(s.status)]}</strong> · ${escapeHtml(s.note)}
      <div class="when">${when(s.time)} · by ${escapeHtml(partyName(s.actor))}</div>
    </li>`).join("");

  const windowRows = [];
  for (let i = 0; i < windows.length; i++) {
    const w = windows[i];
    windowRows.push(`<tr>
      <td>${i + 1}</td><td>${when(w.time)}</td><td>${escapeHtml(partyName(w.sensor))}</td>
      <td>${celsius(w.minTempX10)}</td><td>${celsius(w.maxTempX10)}</td>
      <td class="${w.violation ? "bad" : "ok"}">${w.violation ? "Too warm" : "OK"}</td>
      <td>${await verifyWindow(i, w.dataHash)}</td></tr>`);
  }

  const certified = b.certifier !== ethers.ZeroAddress && Number(b.status) !== 5;
  document.getElementById("content").innerHTML = `
    <div class="verdict ${safe ? "safe" : "unsafe"}">
      <div>
        <div class="muted">Batch #${BATCH_ID} · ${escapeHtml(b.product)}</div>
        <div class="big">${safe ? "SAFE TO SELL" : "NOT SAFE TO SELL"}</div>
        <div class="reason">${escapeHtml(reason)}</div>
      </div>
      <div class="qr" id="qr"></div>
    </div>

    <div class="details">
      <div><div class="k">Product</div><div class="v">${escapeHtml(b.product)}</div></div>
      <div><div class="k">Weight</div><div class="v">${kg(b.weightGrams)}</div></div>
      <div><div class="k">Origin</div><div class="v">${escapeHtml(b.origin)}</div></div>
      <div><div class="k">Current stage</div><div class="v">${STATUS[Number(b.status)]}</div></div>
      <div><div class="k">Held by</div><div class="v">${escapeHtml(partyName(b.holder))}</div></div>
      <div><div class="k">Cut from</div><div class="v">${Number(b.parentId)
        ? `<a href="batch.php?id=${b.parentId}">Batch #${b.parentId}</a>` : "Original batch"}</div></div>
      <div><div class="k">Halal certifier</div><div class="v">${escapeHtml(partyName(b.certifier))}</div></div>
      <div><div class="k">Cold-chain breaks</div><div class="v">${b.tempViolations}</div></div>
    </div>

    ${certified ? `
    <h2 class="section">Halal certificate</h2>
    <div class="card">
      <div class="k muted">Certificate fingerprint (hash) stored on the blockchain</div>
      <div class="mono">${b.certificateHash}</div>
      <label class="no-print">Have the certificate file? Check it is the original:</label>
      <input class="no-print" id="certCheck" type="file" onchange="checkCertificate()">
      <div id="certResult" style="margin-top:8px"></div>
    </div>` : ""}

    <h2 class="section">Journey</h2>
    <ul class="timeline">${steps}</ul>

    <h2 class="section">Cold chain (truck sensor)</h2>
    ${windows.length ? `
    <table>
      <thead><tr><th>#</th><th>Saved at</th><th>Sensor</th><th>Lowest</th><th>Highest</th><th>Limit 4.0 °C</th><th>Raw readings file</th></tr></thead>
      <tbody>${windowRows.join("")}</tbody>
    </table>` : `<p class="muted">No sensor readings recorded for this batch.</p>`}

    <p class="no-print" style="margin-top:24px">
      <button class="secondary" onclick="window.print()">Print label / page</button>
      <a style="margin-left:14px" target="_blank" href="${CONFIG.explorer}/address/${CONFIG.contract}">View the smart contract on Etherscan</a>
    </p>`;

  const qr = qrcode(0, "M");
  qr.addData(location.href);
  qr.make();
  document.getElementById("qr").innerHTML = qr.createImgTag(3, 4) + "Scan to check";
}

render().catch((e) => {
  document.getElementById("content").innerHTML = `<p class="bad">${escapeHtml(e.message)}</p>`;
});
</script>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
