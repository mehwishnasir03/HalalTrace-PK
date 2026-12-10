"""Shared helpers for the HalalTrace PK Python scripts.

Reads secrets from .env, the contract address from config.json,
the ABI (copied from Remix), and sends signed transactions on Sepolia.
"""
import json
import os
from pathlib import Path

from eth_account import Account
from web3 import Web3

ROOT = Path(__file__).resolve().parent.parent
DATA = ROOT / "data"
ABI_FILE = ROOT / "contracts" / "HalalTrace.abi.json"
CONFIG = ROOT / "config.json"


def load_env() -> dict:
    """Read KEY=VALUE lines from .env (no extra library needed)."""
    env_file = ROOT / ".env"
    if not env_file.exists():
        raise SystemExit("Missing .env file. Run: python tools/new_keys.py")
    values = {}
    for line in env_file.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if line and not line.startswith("#") and "=" in line:
            key, value = line.split("=", 1)
            values[key.strip()] = value.strip()
    # real environment variables win over the file
    values.update({k: v for k, v in os.environ.items() if k in values})
    return values


def load_config() -> dict:
    if not CONFIG.exists():
        raise SystemExit("Missing config.json. Copy config.example.json to config.json and fill it in.")
    config = json.loads(CONFIG.read_text(encoding="utf-8"))
    if not Web3.is_address(config.get("contract", "")):
        raise SystemExit("Put your contract address (from Remix) in config.json first.")
    return config


def connect(env: dict) -> Web3:
    config = load_config()
    url = env.get("RPC_URL") or config["rpcUrl"]
    w3 = Web3(Web3.HTTPProvider(url, request_kwargs={"timeout": 30}))
    if not w3.is_connected():
        raise SystemExit(f"Cannot reach Sepolia at {url}. Check your internet or try another RPC URL.")
    if w3.eth.chain_id != config["chainId"]:
        raise SystemExit(f"Wrong network: expected chain {config['chainId']}, got {w3.eth.chain_id}.")
    return w3


def load_abi() -> list:
    """ABI copied from Remix (Solidity Compiler tab > ABI copy button)."""
    if not ABI_FILE.exists():
        raise SystemExit(f"Missing {ABI_FILE.name}. Copy the ABI from Remix into it.")
    return json.loads(ABI_FILE.read_text(encoding="utf-8"))


def load_contract(w3: Web3):
    address = Web3.to_checksum_address(load_config()["contract"])
    return w3.eth.contract(address=address, abi=load_abi())


def send(w3: Web3, fn, private_key: str):
    """Sign and send one contract call, wait for it (about 12 seconds on Sepolia), return the receipt."""
    account = Account.from_key(private_key)
    tx = fn.build_transaction(
        {
            "from": account.address,
            "nonce": w3.eth.get_transaction_count(account.address),
            "chainId": w3.eth.chain_id,
        }
    )
    signed = account.sign_transaction(tx)
    tx_hash = w3.eth.send_raw_transaction(signed.raw_transaction)
    receipt = w3.eth.wait_for_transaction_receipt(tx_hash, timeout=300)
    if receipt.status != 1:
        raise SystemExit(f"Transaction failed: {tx_hash.hex()}")
    return receipt


def reading_message(batch_id: int, time: int, temp_x10: int) -> str:
    """The exact text a sensor signs for one reading."""
    return f"HalalTracePK|{batch_id}|{time}|{temp_x10}"
