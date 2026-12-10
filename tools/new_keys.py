"""Create the two project keys and save them in .env.

  - Gateway key: sends temperature summaries to Sepolia (needs ~0.01 Sepolia ETH)
  - Sensor key:  signs the simulated truck readings (needs no ETH)

These are NEW keys made only for this project. Your MetaMask keys are never used here.
Run once, from the project folder:
    python tools/new_keys.py
"""
from pathlib import Path

from eth_account import Account

ROOT = Path(__file__).resolve().parent.parent
ENV = ROOT / ".env"


def main():
    if ENV.exists() and "GATEWAY_PRIVATE_KEY=0x" in ENV.read_text(encoding="utf-8"):
        raise SystemExit(".env already has keys. Delete .env first if you really want new ones.")

    gateway, sensor = Account.create(), Account.create()
    text = (ROOT / ".env.example").read_text(encoding="utf-8")
    text = text.replace("GATEWAY_PRIVATE_KEY=", "GATEWAY_PRIVATE_KEY=0x" + gateway.key.hex().removeprefix("0x"))
    text = text.replace("SENSOR_PRIVATE_KEY=", "SENSOR_PRIVATE_KEY=0x" + sensor.key.hex().removeprefix("0x"))
    ENV.write_text(text, encoding="utf-8")

    print("Saved two new keys in .env (keep this file private).\n")
    print(f"Gateway address: {gateway.address}")
    print("   -> send it 0.01 Sepolia ETH from MetaMask")
    print("   -> give it the GATEWAY role on the website\n")
    print(f"Sensor address:  {sensor.address}")
    print("   -> register it on the website (Regulator tools > Register sensor)")
    print("\nAlso paste both addresses into config.json under \"parties\".")


if __name__ == "__main__":
    main()
