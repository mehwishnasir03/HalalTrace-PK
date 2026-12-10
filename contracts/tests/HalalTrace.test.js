// HalalTrace PK - automatic tests that run inside Remix (no install needed).
//
// How to run:
//   1. Compile HalalTrace.sol in Remix
//   2. In Deploy & Run, choose Environment: Remix VM (free, no Sepolia ETH used)
//   3. In File Explorer, right-click this file -> Run
//   4. Results appear in the Remix terminal
//
// Works with the ethers version that Remix provides (v5 or v6).

const { expect } = require("chai");
const { ethers } = require("hardhat");

// ---- small helpers so the same code works on ethers v5 and v6 ----
const num = (x) => Number(x.toString());
const id = (text) => (ethers.utils ? ethers.utils.id(text) : ethers.id(text));
const addressOf = (c) => c.address || c.target;

async function deployed(c) {
  if (c.waitForDeployment) await c.waitForDeployment();
  else await c.deployed();
  return c;
}

async function send(promise) {
  const tx = await promise;
  return tx.wait();
}

// Passes if the call fails. If the error name can be read, it must match.
function errorNameOf(e, contract) {
  if (e.errorName) return e.errorName; // ethers v5
  if (e.revert && e.revert.name) return e.revert.name; // ethers v6
  const m = String(e.message || "").match(/Error provided by the contract:\s*(\w+)/); // Remix VM message
  if (m) return m[1];
  const places = [e.data, e.error && e.error.data, e.info && e.info.error && e.info.error.data];
  for (let d of places) {
    if (d && typeof d === "object") d = d.result || d.data;
    if (typeof d === "string" && d.startsWith("0x") && d.length >= 10) {
      try { return contract.interface.parseError(d).name; } catch (_) { /* unknown */ }
    }
  }
  return null;
}

async function expectRevert(promise, contract, errorName) {
  try {
    await send(promise);
  } catch (e) {
    const name = errorNameOf(e, contract);
    if (name) expect(name).to.equal(errorName);
    return;
  }
  throw new Error("Expected the call to fail with " + errorName + ", but it worked");
}

// Batch fields from getBatch: 0 id, 1 parentId, 2 product, 3 origin, 4 weightGrams,
// 5 usedGrams, 6 holder, 7 status, 8 certifier, 9 certificateHash, 10 tempViolations
const AT_SHOP = 4;

describe("HalalTrace PK", function () {
  let trace, admin, certifier, slaughter, processor, distributor, shop, gateway, sensor, stranger;
  let A; // addresses

  async function freshContract() {
    const Factory = await ethers.getContractFactory("HalalTrace");
    trace = await deployed(await Factory.deploy(A.admin));
    const nextYear = Math.floor(Date.now() / 1000) + 365 * 24 * 3600;
    await send(trace.addCertifier(A.certifier, nextYear));
    await send(trace.grantRole(await trace.SLAUGHTERHOUSE_ROLE(), A.slaughter));
    await send(trace.grantRole(await trace.PROCESSOR_ROLE(), A.processor));
    await send(trace.grantRole(await trace.DISTRIBUTOR_ROLE(), A.distributor));
    await send(trace.grantRole(await trace.RETAILER_ROLE(), A.shop));
    await send(trace.grantRole(await trace.GATEWAY_ROLE(), A.gateway));
    await send(trace.addSensor(A.sensor));
  }

  // Creates a batch, certifies it and hands it to the processor. Returns its id.
  async function certifiedAtProcessor(grams) {
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", grams));
    const batchId = num(await trace.batchCount());
    await send(trace.connect(certifier).certifyBatch(batchId, id("certificate.pdf")));
    await send(trace.connect(slaughter).transferBatch(batchId, A.processor));
    return batchId;
  }

  async function cutPacks(parentId, grams) {
    await send(trace.connect(processor).processBatch(parentId, grams, "packs"));
    return num(await trace.batchCount());
  }

  before(async function () {
    [admin, certifier, slaughter, processor, distributor, shop, gateway, sensor, stranger] = await ethers.getSigners();
    A = {};
    for (const [k, s] of Object.entries({ admin, certifier, slaughter, processor, distributor, shop, gateway, sensor, stranger })) {
      A[k] = await s.getAddress();
    }
  });

  beforeEach(freshContract);

  it("1. Full journey: a pack goes from slaughterhouse to shop", async function () {
    const batch = await certifiedAtProcessor(120000);
    const pack = await cutPacks(batch, 50000);
    await send(trace.connect(processor).shipBatch(pack, A.distributor));
    await send(trace.connect(distributor).deliverBatch(pack, A.shop));
    const b = await trace.getBatch(pack);
    expect(num(b[7])).to.equal(AT_SHOP);
    expect(b[6]).to.equal(A.shop);
    expect(b[8]).to.equal(A.certifier);
    expect(await trace.isSafeToSell(pack)).to.equal(true);
    expect((await trace.getHistory(pack)).length).to.equal(3);
  });

  it("2. A stranger cannot certify a batch", async function () {
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", 1000));
    await expectRevert(trace.connect(stranger).certifyBatch(1, id("x")), trace, "AccessControlUnauthorizedAccount");
  });

  it("3. A certifier with an expired licence is blocked", async function () {
    const yesterday = Math.floor(Date.now() / 1000) - 24 * 3600;
    await send(trace.addCertifier(A.stranger, yesterday));
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", 1000));
    await expectRevert(trace.connect(stranger).certifyBatch(1, id("x")), trace, "CertifierNotValid");
  });

  it("4. A rejected batch is not safe and cannot move", async function () {
    await send(trace.connect(slaughter).createBatch("Mutton", "Karachi", 1000));
    await send(trace.connect(certifier).rejectBatch(1, "Not halal"));
    expect(await trace.isSafeToSell(1)).to.equal(false);
    await expectRevert(trace.connect(slaughter).transferBatch(1, A.processor), trace, "WrongStatus");
  });

  it("5. An uncertified batch cannot be cut into packs", async function () {
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", 1000));
    await send(trace.connect(slaughter).transferBatch(1, A.processor));
    await expectRevert(trace.connect(processor).processBatch(1, 500, "packs"), trace, "WrongStatus");
  });

  it("6. Mass balance: cannot pack more meat than received", async function () {
    const batch = await certifiedAtProcessor(100000);
    await cutPacks(batch, 60000);
    await expectRevert(trace.connect(processor).processBatch(batch, 50000, "extra"), trace, "NotEnoughMeat");
    await cutPacks(batch, 40000); // exactly what is left: allowed
    await expectRevert(trace.connect(processor).processBatch(batch, 1, "1 gram"), trace, "NotEnoughMeat");
  });

  it("7. Only the holder can ship a pack", async function () {
    const pack = await cutPacks(await certifiedAtProcessor(10000), 5000);
    await expectRevert(trace.connect(stranger).shipBatch(pack, A.distributor), trace, "NotHolder");
  });

  it("8. Cannot ship to an unregistered distributor", async function () {
    const pack = await cutPacks(await certifiedAtProcessor(10000), 5000);
    await expectRevert(trace.connect(processor).shipBatch(pack, A.stranger), trace, "ReceiverMissingRole");
  });

  it("9. Temperature above 4.0 C marks the pack NOT safe", async function () {
    const pack = await cutPacks(await certifiedAtProcessor(10000), 5000);
    await send(trace.connect(gateway).recordTemperature(pack, A.sensor, id("window-1"), 18, 35));
    expect(await trace.isSafeToSell(pack)).to.equal(true);
    await send(trace.connect(gateway).recordTemperature(pack, A.sensor, id("window-2"), 30, 92));
    expect(await trace.isSafeToSell(pack)).to.equal(false);
    expect((await trace.getTempWindows(pack)).length).to.equal(2);
  });

  it("10. A cold-chain break in the parent batch makes its packs unsafe", async function () {
    const batch = await certifiedAtProcessor(10000);
    await send(trace.connect(gateway).recordTemperature(batch, A.sensor, id("w"), 50, 80));
    const pack = await cutPacks(batch, 5000);
    expect(await trace.isSafeToSell(pack)).to.equal(false);
  });

  it("11. An unknown sensor is rejected", async function () {
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", 1000));
    await expectRevert(trace.connect(gateway).recordTemperature(1, A.stranger, id("w"), 10, 20), trace, "UnknownSensor");
  });

  it("12. Only the gateway can save temperatures", async function () {
    await send(trace.connect(slaughter).createBatch("Beef", "Karachi", 1000));
    await expectRevert(trace.connect(stranger).recordTemperature(1, A.sensor, id("w"), 10, 20), trace, "AccessControlUnauthorizedAccount");
  });

  it("13. Revoking a certifier makes its batches NOT safe", async function () {
    const batch = await certifiedAtProcessor(10000);
    expect(await trace.isSafeToSell(batch)).to.equal(true);
    await send(trace.revokeCertifier(A.certifier));
    expect(await trace.isSafeToSell(batch)).to.equal(false);
  });
});
