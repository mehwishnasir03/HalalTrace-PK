"""Sensor gateway: moves cold-chain readings from files onto the blockchain.

For every batch file in data/readings/ it:
  1. Takes the readings that are new since the last run
  2. Checks each signature: was this reading really made by the registered sensor?
     Readings with a bad signature are thrown away (someone tried to fake them).
  3. Saves the good readings as one "window" file in data/windows/
  4. Stores only the window's hash + lowest/highest temperature on the blockchain.
     The contract itself decides if the cold chain was broken (above 4.0 C).

Why not put every reading on-chain? Each transaction costs a fee. One hash per window
keeps costs low but still proves the file was not changed later.

Run:
    python gateway/gateway.py            # process once
    python gateway/gateway.py --watch    # keep checking every 10 seconds
"""
import argparse
import json
import time

from eth_account import Account
from eth_account.messages import encode_defunct
from web3 import Web3

from common import DATA, connect, load_contract, load_env, reading_message, send

STATE_FILE = DATA / "gateway_state.json"


def load_state() -> dict:
    return json.loads(STATE_FILE.read_text()) if STATE_FILE.exists() else {}


def is_genuine(reading: dict) -> bool:
    """True if the signature matches the sensor address written in the reading."""
    try:
        message = reading_message(int(reading["batchId"]), int(reading["time"]), int(reading["tempX10"]))
        signer = Account.recover_message(encode_defunct(text=message), signature=reading["signature"])
        return signer.lower() == str(reading["sensor"]).lower()
    except Exception:
        return False


def process_once(w3, contract, gateway_key) -> None:
    for folder in ("readings", "windows"):
        (DATA / folder).mkdir(parents=True, exist_ok=True)  # create folders on first use
    state = load_state()
    for readings_file in sorted((DATA / "readings").glob("batch-*.jsonl")):
        batch_id = int(readings_file.stem.split("-")[1])
        lines = readings_file.read_text(encoding="utf-8").splitlines()
        done = state.get(str(batch_id), 0)
        new_lines = lines[done:]
        if not new_lines:
            continue

        good = []
        for line in new_lines:
            try:
                r = json.loads(line)
            except json.JSONDecodeError:
                print(f"  batch #{batch_id}: skipped a broken line")
                continue
            if not is_genuine(r):
                print(f"  batch #{batch_id}: REJECTED reading with bad signature")
            elif not contract.functions.isSensor(Web3.to_checksum_address(r["sensor"])).call():
                print(f"  batch #{batch_id}: REJECTED reading from unregistered sensor {r['sensor']}")
            else:
                good.append(r)

        # group good readings by sensor (one window per sensor)
        by_sensor = {}
        for r in good:
            by_sensor.setdefault(Web3.to_checksum_address(r["sensor"]), []).append(r)

        for sensor, readings in by_sensor.items():
            window_index = len(contract.functions.getTempWindows(batch_id).call())
            # exact bytes that get hashed; the website re-hashes this file to check it
            text = "\n".join(json.dumps(r, separators=(",", ":"), sort_keys=True) for r in readings) + "\n"
            window_file = DATA / "windows" / f"batch-{batch_id}-window-{window_index}.jsonl"
            window_file.write_text(text, encoding="utf-8", newline="\n")

            data_hash = Web3.keccak(text.encode("utf-8"))
            temps = [int(r["tempX10"]) for r in readings]
            send(w3, contract.functions.recordTemperature(batch_id, sensor, data_hash, min(temps), max(temps)),
                 gateway_key)
            warn = "  COLD CHAIN BROKEN" if max(temps) > 40 else ""
            print(f"  batch #{batch_id}: window {window_index} saved on-chain "
                  f"({len(readings)} readings, {min(temps) / 10:.1f} to {max(temps) / 10:.1f} C){warn}")

        state[str(batch_id)] = len(lines)
        STATE_FILE.write_text(json.dumps(state, indent=2))


def main():
    parser = argparse.ArgumentParser(description="HalalTrace PK sensor gateway")
    parser.add_argument("--watch", action="store_true", help="keep running and check every 10 seconds")
    args = parser.parse_args()

    env = load_env()
    w3 = connect(env)
    contract = load_contract(w3)
    print(f"Gateway connected to contract {contract.address}")

    while True:
        process_once(w3, contract, env["GATEWAY_PRIVATE_KEY"])
        if not args.watch:
            break
        time.sleep(10)


if __name__ == "__main__":
    main()
