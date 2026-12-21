#!/usr/bin/env python3
"""Decode AxM client-assertion JWT expiry (no network, no private key).

Prefer piping .env lines or a file so the JWT is not visible in `ps`:

  grep APPLECARE_CLIENT_ASSERTION= .env | ./decode_client_assertion_exp.py --env
  ./decode_client_assertion_exp.py path/to/client_assertion.txt

Prints key, iat, exp, and days remaining. Does not print the JWT.
Apple client id (`sub`) is omitted unless --show-sub.
"""
from __future__ import annotations

import argparse
import base64
import datetime
import json
import re
import sys
from pathlib import Path


def b64url_json(segment: str) -> dict:
    pad = "=" * ((4 - len(segment) % 4) % 4)
    return json.loads(base64.urlsafe_b64decode(segment + pad))


def decode_jwt(token: str) -> dict:
    parts = token.strip().strip("\"'").split(".")
    if len(parts) < 2:
        raise ValueError("not a JWT (expected header.payload.sig)")
    return b64url_json(parts[1])


def looks_like_jwt(value: str) -> bool:
    value = value.strip().strip("\"'")
    return value.count(".") == 2 and value.startswith("eyJ")


def report(label: str, payload: dict, now: datetime.datetime, show_sub: bool) -> None:
    exp = payload.get("exp")
    iat = payload.get("iat")
    sub = payload.get("sub", "?")
    if not exp:
        extra = f" (sub={sub})" if show_sub else ""
        print(f"{label}: no exp claim{extra}")
        return
    exp_dt = datetime.datetime.fromtimestamp(int(exp), datetime.timezone.utc)
    iat_dt = (
        datetime.datetime.fromtimestamp(int(iat), datetime.timezone.utc) if iat else None
    )
    days = (exp_dt - now).total_seconds() / 86400
    print(f"{label}:")
    if show_sub:
        print(f"  sub={sub}")
    print(f"  iat={iat_dt.date() if iat_dt else '?'} UTC")
    print(f"  exp={exp_dt.date()} UTC ({days:.0f} days remaining)")


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument(
        "inputs",
        nargs="*",
        help="Path(s) to assertion files, or (discouraged) a raw JWT string",
    )
    ap.add_argument(
        "--env",
        action="store_true",
        help="Read KEY=JWT lines from stdin (e.g. grep …CLIENT_ASSERTION= .env)",
    )
    ap.add_argument(
        "--show-sub",
        action="store_true",
        help="Also print Apple API client id (sub). Off by default.",
    )
    args = ap.parse_args()
    now = datetime.datetime.now(datetime.timezone.utc)
    found = 0

    if args.env or (not args.inputs and not sys.stdin.isatty()):
        pat = re.compile(r"^([A-Z0-9_]*)APPLECARE_CLIENT_ASSERTION=(.*)$")
        for line in sys.stdin:
            m = pat.match(line.strip())
            if not m:
                tok = line.strip().strip("\"'")
                if looks_like_jwt(tok):
                    found += 1
                    report("stdin", decode_jwt(tok), now, args.show_sub)
                continue
            found += 1
            report(m.group(1).rstrip("_") or "default", decode_jwt(m.group(2)), now, args.show_sub)

    for item in args.inputs:
        p = Path(item)
        if p.is_file():
            text = p.read_text(errors="replace").strip()
            if not text:
                continue
            if "=" in text.splitlines()[0] and "APPLECARE_CLIENT_ASSERTION" in text:
                for line in text.splitlines():
                    if "APPLECARE_CLIENT_ASSERTION" not in line or "=" not in line:
                        continue
                    key, _, val = line.partition("=")
                    found += 1
                    report(key.strip(), decode_jwt(val), now, args.show_sub)
            else:
                found += 1
                report(p.name, decode_jwt(text.splitlines()[0]), now, args.show_sub)
        elif looks_like_jwt(item):
            print(
                "warning: JWT on the command line can appear in process listings; "
                "prefer --env or a file.",
                file=sys.stderr,
            )
            found += 1
            report("jwt", decode_jwt(item), now, args.show_sub)
        else:
            print(f"error: not a file and not a JWT: {item!r}", file=sys.stderr)
            return 2

    if found == 0:
        print(
            "No assertion JWT found. Pipe KEY= lines with --env, or pass a file path.",
            file=sys.stderr,
        )
        return 2
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
