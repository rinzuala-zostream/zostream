#!/usr/bin/env python3
"""Concurrent authenticated HTTP sends against a disposable local API."""

import argparse
import concurrent.futures
import json
import uuid
from urllib.error import HTTPError
from urllib.request import Request, urlopen


def post(base, room, token, device, request_id, body):
    payload = json.dumps({"room_id": room, "request_id": request_id, "body": body}).encode()
    request = Request(
        f"{base.rstrip('/')}/api/v2/chat/rooms/{room}/messages",
        data=payload,
        headers={
            "Authorization": f"Bearer {token}",
            "Device-Token": device,
            "X-Chat-Protocol": "rtdb-2",
            "Content-Type": "application/json",
        },
        method="POST",
    )
    try:
        with urlopen(request, timeout=30) as response:
            return response.status, json.loads(response.read())
    except HTTPError as error:
        return error.code, json.loads(error.read())


def message_id(result):
    status, response = result
    if status != 201 or not response.get("success"):
        raise AssertionError(f"send failed: HTTP {status}: {response}")
    return str(response["data"]["id"])


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", default="http://127.0.0.1:18080")
    parser.add_argument("--room", default="global")
    parser.add_argument("--token", required=True)
    parser.add_argument("--device", required=True)
    parser.add_argument("--count", type=int, default=12)
    args = parser.parse_args()

    with concurrent.futures.ThreadPoolExecutor(max_workers=args.count) as pool:
        futures = [pool.submit(post, args.base, args.room, args.token, args.device,
                               str(uuid.uuid4()), f"concurrent-{i}") for i in range(args.count)]
        ids = [message_id(f.result()) for f in futures]
    if len(set(ids)) != args.count:
        raise AssertionError(f"distinct concurrent sends collided: {ids}")

    duplicate_id = str(uuid.uuid4())
    calls = [post(args.base, args.room, args.token, args.device, duplicate_id, "duplicate-test") for _ in range(2)]
    duplicate_ids = [message_id(result) for result in calls]
    if duplicate_ids[0] != duplicate_ids[1]:
        raise AssertionError(f"idempotent requests created different messages: {duplicate_ids}")

    print(json.dumps({"concurrent_distinct_sends": len(ids), "unique_message_ids": len(set(ids)),
                      "duplicate_request_message_ids": duplicate_ids}, indent=2))


if __name__ == "__main__":
    main()
