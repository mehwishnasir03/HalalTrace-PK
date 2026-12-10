// Shared helpers for both pages. Uses ethers.js v6 (loaded from assets/vendor).

const STATUS = ["Slaughtered", "Certified", "Processed", "In transit", "At shop", "Rejected"];

let CONFIG = null;
let readContract = null;

async function loadConfig() {
  const res = await fetch("api/config.php");
  CONFIG = await res.json();
  if (CONFIG.error) throw new Error(CONFIG.error);
  const provider = new ethers.JsonRpcProvider(CONFIG.rpcUrl);
  readContract = new ethers.Contract(CONFIG.contract, CONFIG.abi, provider);
  return CONFIG;
}

// Show a known party name instead of a long address
function partyName(address) {
  if (!address || address === ethers.ZeroAddress) return "—";
  for (const [a, name] of Object.entries(CONFIG.parties)) {
    if (a.toLowerCase() === address.toLowerCase()) return name;
  }
  return address.slice(0, 6) + "…" + address.slice(-4);
}

function kg(grams) {
  return (Number(grams) / 1000).toLocaleString("en-PK", { maximumFractionDigits: 3 }) + " kg";
}

function celsius(x10) {
  return (Number(x10) / 10).toFixed(1) + " °C";
}

function when(seconds) {
  return new Date(Number(seconds) * 1000).toLocaleString("en-PK", {
    day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit",
  });
}

function toast(message, kind = "") {
  const box = document.getElementById("toast");
  box.textContent = message;
  box.className = kind;
  box.style.display = "block";
  clearTimeout(box._timer);
  box._timer = setTimeout(() => (box.style.display = "none"), kind === "error" ? 9000 : 5000);
}

function escapeHtml(text) {
  return String(text).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
}

// Turn contract errors into easy English
function friendlyError(err) {
  let name = err?.revert?.name;
  if (!name) {
    // MetaMask gives raw revert data; decode it with the contract ABI
    const data = err?.data || err?.info?.error?.data || err?.error?.data;
    try {
      const parsed = readContract.interface.parseError(typeof data === "string" ? data : data?.data);
      name = parsed?.name;
    } catch { /* not a known contract error */ }
  }
  const messages = {
    BatchNotFound: "This batch number does not exist.",
    WrongStatus: "This step is not allowed at the batch's current stage.",
    NotHolder: "Only the party that currently holds this batch can do this.",
    CertifierNotValid: "This certifier's licence has expired or been revoked.",
    NotEnoughMeat: "Not enough meat left in this batch. You cannot pack more than you received.",
    ZeroWeight: "Weight must be more than 0.",
    ReceiverMissingRole: "The receiver is not registered for this step.",
    UnknownSensor: "This sensor is not registered.",
    AccessControlUnauthorizedAccount: "Your account does not have the role for this action.",
  };
  if (name && messages[name]) return messages[name];
  if (err?.code === "ACTION_REJECTED") return "You cancelled the transaction in MetaMask.";
  return err?.shortMessage || err?.message || "Something went wrong.";
}

// Decide why a batch is or is not safe (same rules as isSafeToSell in the contract)
async function safetyReason(b) {
  const status = Number(b.status);
  if (status === 5) return "Rejected by the halal certifier.";
  if (status === 0) return "Not certified as halal yet.";
  if (await readContract.certifierRevoked(b.certifier)) return "The certifier of this batch has been revoked.";
  if (Number(b.tempViolations) > 0) return "Cold chain broken: the meat got warmer than 4.0 °C.";
  if (Number(b.parentId) > 0) {
    const parent = await readContract.getBatch(b.parentId);
    if (Number(parent.tempViolations) > 0) return "The batch it was cut from had a cold-chain break.";
  }
  return "Certified halal, and no cold-chain breaks were recorded.";
}
