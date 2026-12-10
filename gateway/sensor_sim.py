"""Simulated temperature sensor inside a cold truck (Karachi -> Lahore on the M-9/M-5).

Each reading is signed with the sensor's own private key, so the gateway can prove
the reading really came from this registered sensor and was not typed in by someone.
Readings are sent to the PHP website (api/readings.php), which saves them to a file.

Examples:
    python gateway/sensor_sim.py --batch 4                     # 10 normal readings (1.5 to 3.5 C)
    python gateway/sensor_sim.py --batch 4 --break-cold-chain  # truck cooler fails halfway (8 to 10 C)
"""
import argparse
import json
import random
import time
import urllib.request

from eth_account import Account
from eth_account.messages import encode_defunct

from common import load_env, reading_message

ROUTE = ["Karachi", "Thatta turn-off", "Hyderabad", "Nawabshah", "Moro", "Sukkur",
         "Rahim Yar Khan", "Bahawalpur", "Multan", "Lahore"]


def main():
    parser = argparse.ArgumentParser(description="Simulated cold-truck temperature sensor")
    parser.add_argument("--batch", type=int, required=True, help="batch id inside the truck")
    parser.add_argument("--readings", type=int, default=10, help="how many readings to send")
    parser.add_argument("--interval", type=float, default=1.0, help="seconds between readings")
    parser.add_argument("--break-cold-chain", action="store_true", help="simulate the cooler failing halfway")
    args = parser.parse_args()

    env = load_env()
    sensor = Account.from_key(env["SENSOR_PRIVATE_KEY"])
    url = env.get("WEB_URL", "http://localhost:8000") + "/api/readings.php"
    print(f"Sensor {sensor.address} sending {args.readings} readings for batch #{args.batch}")

    for i in range(args.readings):
        failed = args.break_cold_chain and i >= args.readings // 2
        temp_c = random.uniform(8.0, 10.0) if failed else random.uniform(1.5, 3.5)
        temp_x10 = round(temp_c * 10)  # store tenths of a degree as a whole number
        now = int(time.time())

        message = reading_message(args.batch, now, temp_x10)
        signature = sensor.sign_message(encode_defunct(text=message)).signature.hex()
        reading = {
            "batchId": args.batch,
            "sensor": sensor.address,
            "time": now,
            "tempX10": temp_x10,
            "place": ROUTE[i % len(ROUTE)],
            "signature": "0x" + signature.removeprefix("0x"),
        }

        req = urllib.request.Request(url, data=json.dumps(reading).encode(), method="POST",
                                     headers={"Content-Type": "application/json"})
        with urllib.request.urlopen(req) as resp:
            status = json.loads(resp.read())
        flag = "  <-- TOO WARM" if temp_x10 > 40 else ""
        print(f"  {reading['place']:<16} {temp_x10 / 10:>5.1f} C  saved={status.get('saved')}{flag}")
        time.sleep(args.interval)


if __name__ == "__main__":
    main()
