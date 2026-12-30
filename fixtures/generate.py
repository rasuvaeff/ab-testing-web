"""Reference signed values: section 9 of docs/contract-v1.md of rasuvaeff/ab-testing.

Standard library only, written from the text of the contract and not from the
PHP code. When the two disagree, read the contract, do not regenerate.

    python3 fixtures/generate.py > fixtures/signed-values.json
"""

import base64
import hashlib
import hmac
import json

KEY = "key-one-key-one-key-one-key-one-"
OLD_KEY = "key-old-key-old-key-old-key-old-key-old"


def b64(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).decode().rstrip("=")


def sign(key: str, purpose: str, document: str) -> str:
    payload = b64(document.encode("utf-8"))
    mac = hmac.new(key.encode(), (purpose + "." + payload).encode(), hashlib.sha256).digest()
    return payload + "." + b64(mac)


def compact(value, ascii_only: bool) -> str:
    return json.dumps(value, ensure_ascii=ascii_only, separators=(",", ":"))


def fingerprint(text: str) -> str:
    return hashlib.sha256(text.encode("utf-8")).hexdigest()[:16]


RECEIPT = {
    "a": "0f236977b38e5489",
    "at": 1767225599999,
    "e": "checkout",
    "id": "0198f2c1-4d3a-7c9e-8b21-6f4a2d9e0c17",
    "r": "assigned",
    "s": "Пётр/7",
    "src": "store",
    "v": "b",
}

SUBJECT = "Пётр/7"

COOKIE = {
    "s": fingerprint(SUBJECT),
    "x": [
        ["checkout", "b", fingerprint("checkout"), "0f236977b38e5489"],
        ["pricing", "old", fingerprint("pricing.2"), "2ea855782045a341"],
    ],
}

VISITOR = {"id": "5f2b8c0e9a4d4713b6e1c07a3d59f824"}

print(json.dumps({
    "keys": {"current": KEY, "old": OLD_KEY},
    "receipt": {
        "data": RECEIPT,
        "signed": sign(KEY, "ab-testing.receipt.v1", compact(RECEIPT, False)),
        "signedWithOldKey": sign(OLD_KEY, "ab-testing.receipt.v1", compact(RECEIPT, False)),
    },
    "cookie": {
        "name": "ab_variants",
        "subject": SUBJECT,
        "document": COOKIE,
        "signed": sign(KEY, "ab-testing.assignments.v1:ab_variants", compact(COOKIE, True)),
    },
    "subjectCookie": {
        "name": "ab_id",
        "document": VISITOR,
        "signed": sign(KEY, "ab-testing.subject.v1:ab_id", compact(VISITOR, True)),
        "signedWithOldKey": sign(OLD_KEY, "ab-testing.subject.v1:ab_id", compact(VISITOR, True)),
    },
}, ensure_ascii=False, indent=2))
