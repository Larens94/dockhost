"""sftp_sync_server_check.py — runs the SFTP sidecar on a temporary folder, for SftpSyncServerTest.

exports: none (script: argv[1] = path of server.py, prints one JSON object)
used_by: tests/Unit/SftpSyncServerTest.php
rules:   Standard library only. chown needs root, so owners are recorded instead of being applied.
agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_sftp | Reproduces the outage of 2026-12-16
"""

import http.client
import http.server
import json
import os
import stat
import sys
import tempfile
import threading

base = os.path.realpath(tempfile.mkdtemp())
data = os.path.join(base, "data")
etc = os.path.join(base, "etc")
os.makedirs(data)
os.makedirs(etc)
os.environ["SFTP_SYNC_TOKEN"] = "prova"

source = open(sys.argv[1], encoding="utf-8").read()
source = source.replace('"/data', '"' + data).replace('"/etc/sftp', '"' + etc)
module = {"__name__": "sidecar"}
exec(compile(source, "server.py", "exec"), module)

SITE_UID = 33
owners: dict[str, int] = {}
real_lstat = os.lstat


def record_chown(path, uid, gid, **_):
    if uid != -1:
        owners[os.path.realpath(path)] = uid


os.chown = record_chown


def put(rel: str, mode: int = 0o644) -> str:
    path = os.path.join(data, rel)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("x")
    os.chmod(path, mode)
    return path


server = http.server.HTTPServer(("127.0.0.1", 0), module["Handler"])
threading.Thread(target=server.serve_forever, daemon=True).start()


def call(method: str, path: str, body=None, headers=None, raw=None):
    connection = http.client.HTTPConnection("127.0.0.1", server.server_port, timeout=10)
    payload = raw if raw is not None else (json.dumps(body) if body is not None else None)
    connection.request(method, path, payload, {"Authorization": "Bearer prova", **(headers or {})})
    response = connection.getresponse()
    text = response.read()
    try:
        return response.status, json.loads(text or b"{}")
    except ValueError:
        return response.status, {}


def user(name: str, uid: int) -> dict:
    return {"username": name, "password": "pw", "uid": uid, "directory": data + "/" + name}


def directories(*names: str) -> list:
    tails = ("", "/storage", "/storage/app", "/storage/app/public")
    return [data + "/" + name + tail for name in names for tail in tails]


out = {"version": call("GET", "/version")[1]}

# A shop that keeps its whole storage on the volume, already in users.conf.
log = put("shop/storage/logs/laravel.log")
image = put("shop/storage/app/public/uploads/a.png")
call("POST", "/sync", {"users": [user("shop", 10001)], "directories": directories("shop")})
new_log = put("shop/storage/logs/laravel-today.log")
owners.clear()

# Another domain is created.
out["sync"] = call("POST", "/sync", {"users": [user("shop", 10001), user("new", 10002)], "directories": directories("shop", "new")})[0]
shop = os.path.join(data, "shop") + os.sep
out["shop_changed_on_create"] = sorted(p[len(shop):] for p in owners if p.startswith(shop))
out["new_public_owner"] = owners.get(os.path.join(data, "new/storage/app/public"))
out["conf"] = open(os.path.join(etc, "users.conf"), encoding="utf-8").read().splitlines()

# And then deleted.
owners.clear()
call("POST", "/sync", {"users": [user("shop", 10001)], "directories": directories("shop")})
out["shop_changed_on_delete"] = sorted(p[len(shop):] for p in owners if p.startswith(shop))

# File manager: a new folder and an upload next to existing files.
owners.clear()
out["mkdir"] = call("POST", "/files/mkdir", {"jail": "shop", "path": "storage/app/public/uploads/b"})[0]
out["upload"] = call("POST", "/files/upload", raw=b"ciao", headers={"X-Jail": "shop", "X-Relative-Dir": "storage/app/public/uploads", "X-Filename": "c.txt"})[0]
out["shop_changed_by_files"] = sorted(p[len(shop):] for p in owners if p.startswith(shop))

# First SFTP user on a folder that a site already writes: the group keeps the site's rights.
old = put("late/storage/logs/laravel.log", 0o644)
outside = put("outside/secret.txt", 0o600)
os.symlink(outside, os.path.join(data, "late/storage/link"))
call("POST", "/sync", {"users": [user("shop", 10001), user("late", 10003)], "directories": directories("shop", "late")})
out["late_owner"] = owners.get(os.path.realpath(old))
out["late_mode"] = oct(stat.S_IMODE(real_lstat(old).st_mode))
out["outside_untouched"] = os.path.realpath(outside) not in owners and stat.S_IMODE(real_lstat(outside).st_mode) == 0o600

server.shutdown()
print(json.dumps(out))
