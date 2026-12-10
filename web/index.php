<?php $pageTitle = 'Dashboard'; require __DIR__ . '/partials/header.php'; ?>

<div class="wallet-bar">
  <button id="connectBtn">Connect MetaMask</button>
  <span class="who" id="who">Not connected</span>
  <span id="roles"></span>
  <span id="lastTx" class="muted" style="margin-left:auto"></span>
</div>

<div class="grid" id="actions">

  <div class="card" data-role="SLAUGHTERHOUSE_ROLE">
    <h3>1. Create a batch</h3>
    <div class="who-can">Slaughterhouse</div>
    <label>Product</label>
    <select id="cProduct"><option>Beef</option><option>Mutton</option></select>
    <label>Origin</label>
    <input id="cOrigin" value="Al-Noor Meat Company, Karachi">
    <label>Weight (kg)</label>
    <input id="cWeight" type="number" min="0.001" step="0.001" value="100">
    <div class="actions"><button onclick="createBatch()">Create batch</button></div>
  </div>

  <div class="card" data-role="CERTIFIER_ROLE">
    <h3>2. Certify or reject</h3>
    <div class="who-can">Halal certifier</div>
    <label>Batch number</label>
    <input id="certId" type="number" min="1">
    <label>Certificate file (only its hash goes on the blockchain)</label>
    <input id="certFile" type="file">
    <label>Reason (only if rejecting)</label>
    <input id="rejectReason" placeholder="e.g. slaughter method not halal">
    <div class="actions">
      <button onclick="certify()">Certify halal</button>
      <button class="danger" onclick="reject()">Reject</button>
    </div>
  </div>

  <div class="card" data-role="ANY">
    <h3>Hand over a batch</h3>
    <div class="who-can">Whoever holds the batch now</div>
    <label>Batch number</label>
    <input id="tId" type="number" min="1">
    <label>Give to</label>
    <select id="tTo" class="party-select" data-roles="SLAUGHTERHOUSE_ROLE,PROCESSOR_ROLE,DISTRIBUTOR_ROLE,RETAILER_ROLE"></select>
    <div class="actions"><button onclick="transfer()">Hand over</button></div>
  </div>

  <div class="card" data-role="PROCESSOR_ROLE">
    <h3>3. Cut into packs</h3>
    <div class="who-can">Meat processor</div>
    <label>Certified batch number</label>
    <input id="pId" type="number" min="1">
    <label>Weight of packs (kg)</label>
    <input id="pWeight" type="number" min="0.001" step="0.001" value="20">
    <label>Note</label>
    <input id="pNote" value="Cut into 1 kg chilled packs">
    <div class="actions"><button onclick="processBatch()">Create pack batch</button></div>
  </div>

  <div class="card" data-role="PROCESSOR_ROLE">
    <h3>4. Ship in cold truck</h3>
    <div class="who-can">Meat processor</div>
    <label>Pack batch number</label>
    <input id="sId" type="number" min="1">
    <label>Distributor</label>
    <select id="sTo" class="party-select" data-roles="DISTRIBUTOR_ROLE"></select>
    <div class="actions"><button onclick="ship()">Ship</button></div>
  </div>

  <div class="card" data-role="DISTRIBUTOR_ROLE">
    <h3>5. Deliver to shop</h3>
    <div class="who-can">Distributor</div>
    <label>Batch number</label>
    <input id="dId" type="number" min="1">
    <label>Shop</label>
    <select id="dTo" class="party-select" data-roles="RETAILER_ROLE"></select>
    <div class="actions"><button onclick="deliver()">Deliver</button></div>
  </div>

  <div class="card" data-role="DEFAULT_ADMIN_ROLE">
    <h3>Regulator tools</h3>
    <div class="who-can">Admin only</div>
    <label>Certifier address</label>
    <input id="aCert" placeholder="0x..." list="partyList">
    <label>Licence valid until</label>
    <input id="aUntil" type="date">
    <div class="actions">
      <button onclick="addCertifier()">Add certifier</button>
      <button class="danger" onclick="revokeCertifier()">Revoke</button>
    </div>
    <label>Sensor address</label>
    <input id="aSensor" placeholder="0x..." list="partyList">
    <div class="actions"><button class="secondary" onclick="addSensor()">Register sensor</button></div>
  </div>

  <div class="card" data-role="DEFAULT_ADMIN_ROLE">
    <h3>Give a role</h3>
    <div class="who-can">Admin only</div>
    <label>Role</label>
    <select id="gRole">
      <option value="SLAUGHTERHOUSE_ROLE">Slaughterhouse</option>
      <option value="PROCESSOR_ROLE">Meat processor</option>
      <option value="DISTRIBUTOR_ROLE">Distributor (cold truck)</option>
      <option value="RETAILER_ROLE">Shop</option>
      <option value="GATEWAY_ROLE">Sensor gateway</option>
    </select>
    <label>Account address</label>
    <input id="gAddr" placeholder="0x..." list="partyList">
    <div class="actions"><button onclick="giveRole()">Give role</button></div>
  </div>
  <datalist id="partyList"></datalist>
</div>

<h2 class="section">All batches</h2>
<table>
  <thead>
    <tr><th>#</th><th>Product</th><th>Weight</th><th>Stage</th><th>Held by</th><th>Safe to sell?</th><th></th></tr>
  </thead>
  <tbody id="batchRows"><tr><td colspan="7" class="muted">Loading…</td></tr></tbody>
</table>

<script>
let writeContract = null;
let myRoles = [];
const ROLE_NAMES = {
  DEFAULT_ADMIN_ROLE: "Regulator", CERTIFIER_ROLE: "Certifier", SLAUGHTERHOUSE_ROLE: "Slaughterhouse",
  PROCESSOR_ROLE: "Processor", DISTRIBUTOR_ROLE: "Distributor", RETAILER_ROLE: "Retailer", GATEWAY_ROLE: "Gateway",
};

async function roleId(name) {
  return name === "DEFAULT_ADMIN_ROLE" ? ethers.ZeroHash : await readContract[name]();
}

// Fill drop-down lists with parties that have the needed role
async function fillPartySelects() {
  const valid = Object.entries(CONFIG.parties).filter(([a]) => ethers.isAddress(a)); // skip placeholders
  document.getElementById("partyList").replaceChildren(...valid.map(([a, name]) => new Option(name, a)));
  for (const select of document.querySelectorAll(".party-select")) {
    const roles = select.dataset.roles.split(",");
    const options = [];
    for (const [address, name] of valid) {
      for (const r of roles) {
        if (await readContract.hasRole(await roleId(r), address)) {
          options.push(new Option(name, address));
          break;
        }
      }
    }
    const previous = select.value;
    select.replaceChildren(...options); // swap in one go, so the list is never empty mid-update
    if (options.some((o) => o.value === previous)) select.value = previous;
  }
}

async function loadBatches() {
  const count = Number(await readContract.batchCount());
  const rows = [];
  for (let id = count; id >= 1; id--) {
    const b = await readContract.getBatch(id);
    const safe = await readContract.isSafeToSell(id);
    rows.push(`<tr>
      <td>${id}${Number(b.parentId) ? ` <span class="muted">(from #${b.parentId})</span>` : ""}</td>
      <td>${escapeHtml(b.product)}</td>
      <td>${kg(b.weightGrams)}</td>
      <td>${STATUS[Number(b.status)]}</td>
      <td>${escapeHtml(partyName(b.holder))}</td>
      <td class="${safe ? "ok" : "bad"}">${safe ? "Yes" : "No"}</td>
      <td><a href="batch.php?id=${id}">View</a></td></tr>`);
  }
  document.getElementById("batchRows").innerHTML =
    rows.join("") || `<tr><td colspan="7" class="muted">No batches yet.</td></tr>`;
}

async function connectWallet() {
  if (!window.ethereum) return toast("MetaMask is not installed in this browser.", "error");
  const chainHex = "0x" + CONFIG.chainId.toString(16);
  try {
    await window.ethereum.request({ method: "wallet_switchEthereumChain", params: [{ chainId: chainHex }] });
  } catch (e) {
    if (e.code === 4902) {
      await window.ethereum.request({
        method: "wallet_addEthereumChain",
        params: [{ chainId: chainHex, chainName: "Sepolia", rpcUrls: [CONFIG.rpcUrl],
                   blockExplorerUrls: [CONFIG.explorer],
                   nativeCurrency: { name: "Sepolia ETH", symbol: "SepoliaETH", decimals: 18 } }],
      });
    } else throw e;
  }
  const provider = new ethers.BrowserProvider(window.ethereum);
  const signer = await provider.getSigner();
  const me = await signer.getAddress();
  writeContract = new ethers.Contract(CONFIG.contract, CONFIG.abi, signer);

  myRoles = [];
  for (const r of Object.keys(ROLE_NAMES)) {
    if (await readContract.hasRole(await roleId(r), me)) myRoles.push(r);
  }
  document.getElementById("who").textContent = partyName(me);
  document.getElementById("roles").innerHTML = myRoles.length
    ? myRoles.map((r) => `<span class="chip">${ROLE_NAMES[r]}</span>`).join(" ")
    : `<span class="chip grey">No role</span>`;
  document.querySelectorAll(".card[data-role]").forEach((card) => {
    const need = card.dataset.role;
    card.classList.toggle("locked", need !== "ANY" && !myRoles.includes(need));
  });
}

// Send a transaction, show progress, refresh the table
async function run(label, makeTx) {
  if (!writeContract) return toast("Connect MetaMask first.", "error");
  const buttons = document.querySelectorAll("button");
  buttons.forEach((b) => (b.disabled = true));
  try {
    toast(label + ": confirm in MetaMask…");
    const tx = await makeTx();
    toast(label + ": waiting for Sepolia (about 15 seconds)…");
    await tx.wait();
    toast(label + ": done ✓", "success");
    await fillPartySelects();
    document.getElementById("lastTx").innerHTML =
      `Last transaction: <a href="${CONFIG.explorer}/tx/${tx.hash}" target="_blank">view on Etherscan</a>`;
    await loadBatches();
  } catch (e) {
    console.error(e);
    toast(friendlyError(e), "error");
  } finally {
    buttons.forEach((b) => (b.disabled = false));
  }
}

const val = (id) => document.getElementById(id).value.trim();
const addr = (id, what) => {
  const a = val(id);
  if (!ethers.isAddress(a)) throw new Error(`Choose a valid ${what} address first.`);
  return a;
};
const grams = (id) => BigInt(Math.round(parseFloat(val(id)) * 1000));

function createBatch() {
  run("Create batch", () => writeContract.createBatch(val("cProduct"), val("cOrigin"), grams("cWeight")));
}

async function certify() {
  const file = document.getElementById("certFile").files[0];
  if (!file) return toast("Choose the certificate file first.", "error");
  const hash = ethers.keccak256(new Uint8Array(await file.arrayBuffer()));
  run("Certify", () => writeContract.certifyBatch(val("certId"), hash));
}

function reject() {
  if (!val("rejectReason")) return toast("Write a reason for rejecting.", "error");
  run("Reject", () => writeContract.rejectBatch(val("certId"), val("rejectReason")));
}

function transfer() { run("Hand over", () => writeContract.transferBatch(val("tId"), addr("tTo", "receiver"))); }
function processBatch() { run("Cut into packs", () => writeContract.processBatch(val("pId"), grams("pWeight"), val("pNote"))); }
function ship() { run("Ship", () => writeContract.shipBatch(val("sId"), addr("sTo", "distributor"))); }
function deliver() { run("Deliver", () => writeContract.deliverBatch(val("dId"), addr("dTo", "shop"))); }

function addCertifier() {
  const until = Math.floor(new Date(val("aUntil")).getTime() / 1000);
  if (!until) return toast("Pick the licence end date.", "error");
  run("Add certifier", () => writeContract.addCertifier(addr("aCert", "certifier"), until));
}
function revokeCertifier() { run("Revoke certifier", () => writeContract.revokeCertifier(addr("aCert", "certifier"))); }
function addSensor() { run("Register sensor", () => writeContract.addSensor(addr("aSensor", "sensor"))); }
async function giveRole() {
  const role = await readContract[val("gRole")]();
  run("Give role", () => writeContract.grantRole(role, addr("gAddr", "account")));
}

document.getElementById("connectBtn").addEventListener("click", () =>
  connectWallet().catch((e) => toast(friendlyError(e), "error")));

// When you switch account in MetaMask, update the page automatically
if (window.ethereum) {
  window.ethereum.on("accountsChanged", () => {
    if (writeContract) connectWallet().catch((e) => toast(friendlyError(e), "error"));
  });
}

loadConfig()
  .then(() => Promise.all([loadBatches(), fillPartySelects()]))
  .catch((e) => {
    document.getElementById("batchRows").innerHTML =
      `<tr><td colspan="7" class="bad">${escapeHtml(e.message)}</td></tr>`;
  });
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
