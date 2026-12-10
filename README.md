# HalalTrace PK

**Halal meat you can check, from slaughterhouse to shop.**

HalalTrace PK is a blockchain traceability system for Pakistan's halal meat supply chain. A smart contract on the Ethereum **Sepolia** test network records every step of a meat batch. A simulated truck sensor proves the meat stayed cold, and a customer can scan a QR code to check whether a pack is safe to sell.

> Student project. All company names are fictional and the certificate is a demo file, not a real halal certificate.

---

## The problem

- In July 2025, the Islamabad Food Authority seized about 1,000 kg of donkey meat. Some of it was allegedly sold as normal meat.
- Pakistan wants to grow halal meat exports (for example, a $200M target for Malaysia), and foreign buyers need proof they can trust.
- Paper certificates can be copied, a company's own database can be edited, other meat can be mixed in after inspection, and nobody can prove the truck stayed cold.

## What HalalTrace PK does

| Feature | How it works |
|---|---|
| Registered certifiers only | A halal approval counts only if the regulator registered the certifier and its licence has not expired. |
| Revocation | If the regulator revokes a certifier, every batch it approved shows **NOT SAFE**. |
| Mass balance | A processor can never pack more meat than it received, which blocks mixing in other meat. |
| Cold chain | A simulated truck sensor signs each reading. Above 4.0 °C, the contract marks the batch **NOT SAFE**. |
| Tamper check | Certificate files and readings files stay off-chain. Their hashes are on-chain, so any change is detected. |
| QR check | A public page shows SAFE or NOT SAFE, the journey, the certificate check and the cold-chain table. No login is needed. |

## How a batch moves

```mermaid
flowchart LR
    A[Slaughterhouse<br/>creates batch] --> B[Certifier<br/>approves halal]
    B --> C[Processor<br/>cuts into packs]
    C --> D[Cold truck<br/>sensor checks temp]
    D --> E[Shop<br/>receives packs]
    E --> F[Customer<br/>scans QR]
```

## System design (no database)

```mermaid
flowchart LR
    S[Simulated sensor<br/>Python, signs readings] --> P[PHP API<br/>saves readings to a file]
    P --> G[Python gateway<br/>checks signatures, hashes window]
    G --> C[(Smart contract<br/>Sepolia)]
    W[Website<br/>PHP + ethers.js + MetaMask] <--> C
    Q[QR page<br/>public, no login] --> C
```

- **On the blockchain:** batches, roles, certificate hash, temperature summaries (hash, lowest and highest temperature)
- **In files:** raw sensor readings and the certificate file
- **The link between them:** hashes. If a file is changed, its hash no longer matches.

## Tech stack

| Part | Tools |
|---|---|
| Smart contract | Solidity 0.8.24, OpenZeppelin AccessControl 5.1.0 |
| Build, deploy, test | Remix IDE, MetaMask, Sepolia test network |
| Website | PHP 8, ethers.js 6, QR code generator (no database) |
| Sensor and gateway | Python 3, web3.py |

## Roles

| Role | Can do | Rule the contract checks |
|---|---|---|
| Regulator (admin) | Add or revoke certifiers, give roles, register sensors | A revoked certifier's batches become NOT safe |
| Certifier | Certify or reject a batch | Licence must be valid that day |
| Slaughterhouse | Create a batch | Weight must be more than 0 |
| Processor | Cut a certified batch into packs | Packs can never weigh more than the batch |
| Distributor / Shop | Ship and receive packs | Only the current holder can move a batch |
| Gateway | Save temperature summaries | Sensor must be registered; above 4.0 °C means broken |

## Network

The contract is deployed on the **Sepolia** test network (chain id 11155111). To run the project yourself, deploy your own copy with Remix (see below) and put its address in `config.json`.

## Folder structure

```
HalalTrace-PK/
├── contracts/
│   ├── HalalTrace.sol            # the smart contract
│   ├── HalalTrace.abi.json       # ABI copied from Remix (used by the website and gateway)
│   └── tests/HalalTrace.test.js  # 13 tests that run inside Remix
├── web/                          # PHP website
│   ├── index.php                 # dashboard (MetaMask actions)
│   ├── batch.php                 # public QR check page
│   └── api/                      # config, sensor readings, readings files
├── gateway/
│   ├── sensor_sim.py             # simulated truck sensor (signs readings)
│   └── gateway.py                # checks signatures, saves hashes on-chain
├── tools/
│   ├── new_keys.py               # creates project-only keys in .env
│   └── make_zip.py               # safe zip for submission (no secrets)
├── data/certificates/            # demo certificate file
├── docs/screenshots/             # screenshots used in this README
├── config.example.json           # copy to config.json and fill in (config.json is not uploaded)
└── .env.example                  # template only; real keys go in .env (never uploaded)
```

## Run it yourself

### 1. Install
- PHP 8 (added to PATH)
- Python 3, then run `pip install web3`
- MetaMask in Chrome, with test networks shown and **Sepolia** selected

### 2. Prepare accounts
Create 4 MetaMask accounts and rename them:

| Account | Name | Needs Sepolia ETH |
|---|---|---|
| 1 | Regulator and Halal Certifier | yes, from a faucet (about 0.1) |
| 2 | Al-Noor Meat Company (slaughterhouse + processor) | 0.01 sent from account 1 |
| 3 | ColdLine Logistics (distributor) | 0.01 sent from account 1 |
| 4 | Fresh Mart, Lahore (shop) | no |

### 3. Deploy in Remix
1. Open [remix.ethereum.org](https://remix.ethereum.org) and paste `contracts/HalalTrace.sol` into a new file.
2. Compile with Solidity **0.8.24**.
3. In **Deploy & Run**, set Environment to **Injected Provider - MetaMask** and choose Account 1.
4. Type Account 1's address as `admin`, click **Deploy**, and confirm in MetaMask.
5. Copy the deployed contract address.

### 4. Settings
```bash
copy config.example.json config.json     # then paste your contract and account addresses
python tools/new_keys.py                 # creates .env with a gateway key and a sensor key
```
Send 0.01 Sepolia ETH to the gateway address it prints, and put both printed addresses into `config.json`.

### 5. Start the website
```bash
php -S localhost:8000 -t web
```
Open http://localhost:8000. Connect **Account 1**, then:
- **Add certifier:** Account 1, with a date one year from now
- **Give a role:** Slaughterhouse and Processor go to Account 2, Distributor to Account 3, Shop to Account 4, and Sensor gateway to the gateway address
- **Register sensor:** the sensor address

### 6. Demo journey
1. **Account 2:** create a batch (Beef, 120 kg).
2. **Account 1:** certify batch 1 using `data/certificates/DEMO-CERT-0001.txt`.
3. **Account 2:** cut packs (50 kg, then 40 kg) and ship both to ColdLine Logistics.
4. **Account 3:** deliver pack 2 to Fresh Mart.
5. Sensor demo on pack 3:
   ```bash
   python gateway/sensor_sim.py --batch 3 --break-cold-chain
   python gateway/gateway.py
   ```
6. Click **View** on pack 2 (SAFE TO SELL) and pack 3 (NOT SAFE TO SELL).

## Tests

The tests in `contracts/tests/HalalTrace.test.js` run inside Remix:

1. Compile `HalalTrace.sol` in Remix.
2. In **Deploy & Run**, choose **Remix VM**. This is free and uses no Sepolia ETH.
3. Right-click `HalalTrace.test.js` and choose **Run**.

You should see **13 passing**. The tests cover the full journey, certifier rules (unknown, expired, revoked), rejected batches, mass balance, holder checks, temperature limits, unknown sensors and gateway-only access.

## Security notes

- `.env` holds the gateway and sensor keys. It is listed in `.gitignore` and must never be uploaded.
- `tools/new_keys.py` creates keys used only by this project. MetaMask keys are never copied into the project.
- `tools/make_zip.py` leaves out `.env` and stops if any file looks like it contains a private key.
- The gateway rejects any reading that was not signed by a registered sensor.

## Limits

- The sensor is simulated, not real hardware.
- A blockchain cannot stop a false entry at the very first step. It makes the person who entered it traceable.
- It runs on the Sepolia test network, not mainnet.
- It uses a public Sepolia RPC, which has rate limits.

## Next steps

- A real ESP32 board with a temperature sensor
- Link certifiers to the official list of registered halal certification bodies
- An Urdu version of the QR page

## Screenshots

**Dashboard: one page for every role (MetaMask connected as the regulator)**

![Dashboard](docs/screenshots/dashboard.png)

**All batches after the demo: pack #2 reached the shop, pack #3 broke the cold chain**

![All batches](docs/screenshots/all-batches.png)

**A customer checks pack #2: safe to sell, and the certificate file matches the blockchain**

![Safe pack](docs/screenshots/safe-pack.png)

**Pack #3: the truck got warmer than 4.0 °C, so it is not safe to sell**

![Not safe pack](docs/screenshots/not-safe-pack.png)

## Author

Mehwish Naz · BS Cyber Security, Mehran University of Engineering and Technology (MUET), Jamshoro
