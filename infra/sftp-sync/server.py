"""server.py — sftp-sync sidecar: user sync + jail-scoped file API (panel only, Bearer token).

exports: Handler | make_owned_dirs(target, root, uid) | claim_tree(path, uid) | ensure_storage_tree(jail, uid, adopt)
used_by: app/Services/Infra/ComposeTemplate.php (embedded in the stack YAML)
rules:   A sync rewrites the user list of EVERY site on the infrastructure: it must never change owner or mode of
         files that already exist. Some sites keep the whole Laravel storage here (logs, views, cache) and stop with
         a 500 when they lose write access.
         One broken folder, one stalled client or a crash while writing must never stop the other sites.
         Never write a dollar sign in this file: Compose would interpolate it.
         Running containers get changes only after «Aggiorna stack».
agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_sftp | Existing files left alone, GET /version for the panel
         claude-fable-5-2 | anthropic | 2026-12-17 | s_20261217_names | Threads, atomic users.conf, errors per user, empty token refused
"""

import hmac
import http.server
import json
import os
import shutil
import stat
import threading
import urllib.parse

TOKEN = os.environ.get("SFTP_SYNC_TOKEN", "")
MAX_UPLOAD_BYTES = 64 * 1024 * 1024
USERS_CONF = "/etc/sftp/users.conf"
SYNC_LOCK = threading.Lock()


def under_data(path: str) -> bool:
    path = os.path.realpath(str(path))
    return path == "/data" or path.startswith("/data/")


def read_user_uids() -> dict[str, int]:
    uids: dict[str, int] = {}
    if not os.path.isfile(USERS_CONF):
        return uids
    with open(USERS_CONF, encoding="utf-8") as handle:
        for line in handle:
            parts = line.strip().split(":")
            if len(parts) >= 4 and parts[0]:
                try:
                    uids[parts[0]] = int(parts[2])
                except ValueError:
                    continue
    return uids


def write_users_conf(lines: list[str]) -> None:
    """Replace the user list in one step.

    Rules: the sftp daemon reads this file when it starts: a half written one locks every site out.
    """
    draft = USERS_CONF + ".new"
    with open(draft, "w", encoding="utf-8") as handle:
        handle.write(("\n".join(lines) + "\n") if lines else "")
        handle.flush()
        os.fsync(handle.fileno())
    if os.path.exists(USERS_CONF):
        os.chmod(draft, stat.S_IMODE(os.stat(USERS_CONF).st_mode))
    os.replace(draft, USERS_CONF)


def jail_root(username: str) -> str:
    name = str(username or "").strip()
    if not name or ":" in name or "/" in name or ".." in name:
        raise ValueError("invalid jail")
    jail = os.path.realpath("/data/" + name)
    if not under_data(jail) or jail == "/data":
        raise ValueError("invalid jail")
    return jail


def normalize_rel_path(raw: str) -> str:
    path = str(raw or "").strip().replace("\\", "/")
    path = path.lstrip("/")
    if path == "" or ".." in path.split("/"):
        raise ValueError("invalid path")
    return path


def resolve_in_jail(username: str, rel_path: str, must_exist: bool = True) -> str:
    root = jail_root(username)
    rel = normalize_rel_path(rel_path)
    target = os.path.realpath(os.path.join(root, rel)) if rel else root
    if not target.startswith(root + os.sep) and target != root:
        raise ValueError("path escape")
    if must_exist and not os.path.exists(target):
        raise ValueError("not found")
    return target


def own_new(path: str, uid: int) -> None:
    os.chown(path, uid, uid)
    os.chmod(path, 0o775)


def make_owned_dirs(target: str, root: str, uid: int) -> None:
    """Create the missing directories between root and target.

    Rules: only the directories created here change owner; the existing ones belong to a running site.
    """
    current = root
    for part in os.path.relpath(target, root).split(os.sep):
        if part in ("", "."):
            continue
        current = os.path.join(current, part)
        if not os.path.isdir(current):
            os.mkdir(current)
            own_new(current, uid)


def claim_tree(path: str, uid: int) -> None:
    """Give existing files to a new SFTP user without taking them away from the site.

    Rules: keep the group and give it the rights the owner had, so the process that wrote the files still can.
           Never follow symlinks: they may point outside the jail.
    """
    info = os.lstat(path)
    if stat.S_ISLNK(info.st_mode):
        return
    mode = stat.S_IMODE(info.st_mode)
    shared = mode | ((mode & 0o700) >> 3)
    if info.st_uid != uid:
        os.chown(path, uid, -1, follow_symlinks=False)
    if shared != mode:
        os.chmod(path, shared)
    if stat.S_ISDIR(info.st_mode):
        for entry in os.listdir(path):
            try:
                claim_tree(os.path.join(path, entry), uid)
            except FileNotFoundError:
                continue


def ensure_storage_tree(jail: str, uid: int, adopt: bool) -> None:
    storage = os.path.join(jail, "storage")
    existed = os.path.isdir(storage)
    make_owned_dirs(os.path.join(storage, "app", "public"), jail, uid)
    if adopt and existed:
        claim_tree(storage, uid)


def ensure_jail(name: str, desired: str | None, others: set[str]) -> str:
    jail = os.path.realpath("/data/" + name)
    if not under_data(jail) or jail == "/data":
        raise ValueError("invalid jail")
    desired_path = os.path.realpath(str(desired or jail))
    # Rules: never move a folder that belongs to another user, contains it or sits inside it.
    if any(
        (desired_path + os.sep).startswith(other + os.sep) or (other + os.sep).startswith(desired_path + os.sep)
        for other in others
    ):
        desired_path = jail
    if under_data(desired_path) and desired_path != "/data" and desired_path != jail:
        if os.path.isdir(desired_path) and not os.path.exists(jail):
            os.makedirs(os.path.dirname(jail), mode=0o750, exist_ok=True)
            shutil.move(desired_path, jail)
        elif os.path.isdir(desired_path) and os.path.isdir(jail) and not os.listdir(jail):
            for entry in os.listdir(desired_path):
                shutil.move(os.path.join(desired_path, entry), os.path.join(jail, entry))
    os.makedirs(jail, mode=0o755, exist_ok=True)
    os.chown(jail, 0, 0)
    os.chmod(jail, 0o755)
    return jail


class Handler(http.server.BaseHTTPRequestHandler):
    # Rules: seconds of silence before a stalled client is dropped.
    timeout = 60

    def log_message(self, *args):  # noqa: D401
        return

    def _authorized(self) -> bool:
        # Rules: without a configured token nobody gets in, not even with an empty one.
        if not TOKEN:
            return False
        given = str(self.headers.get("Authorization") or "")
        return hmac.compare_digest(given.encode("utf-8", "replace"), ("Bearer " + TOKEN).encode("utf-8"))

    def _json(self, status: int, payload: dict) -> None:
        body = json.dumps(payload).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _read_json(self) -> dict:
        length = int(self.headers.get("Content-Length", 0))
        raw = self.rfile.read(length) if length > 0 else b"{}"
        data = json.loads(raw or b"{}")
        return data if isinstance(data, dict) else {}

    def do_GET(self) -> None:
        parsed = urllib.parse.urlparse(self.path)
        if parsed.path == "/health":
            self.send_response(200)
            self.end_headers()
            self.wfile.write(b"ok")
            return
        if parsed.path == "/version":
            # Rules: the panel refuses to sync when this route is missing (older sidecars re-own every file).
            self._json(200, {"ok": True, "keeps_site_files": True})
            return
        if parsed.path == "/files/download":
            if not self._authorized():
                self.send_response(401)
                self.end_headers()
                return
            qs = urllib.parse.parse_qs(parsed.query)
            jail = (qs.get("jail") or [""])[0]
            rel = (qs.get("path") or [""])[0]
            try:
                target = resolve_in_jail(jail, rel, must_exist=True)
                if not os.path.isfile(target):
                    raise ValueError("not a file")
            except ValueError:
                self.send_response(404)
                self.end_headers()
                return
            size = os.path.getsize(target)
            self.send_response(200)
            self.send_header("Content-Type", "application/octet-stream")
            self.send_header("Content-Length", str(size))
            name = os.path.basename(target)
            self.send_header("Content-Disposition", f'attachment; filename="{name}"')
            self.end_headers()
            with open(target, "rb") as handle:
                shutil.copyfileobj(handle, self.wfile)
            return
        self.send_response(404)
        self.end_headers()

    def do_POST(self) -> None:
        parsed = urllib.parse.urlparse(self.path)
        if not self._authorized():
            self.send_response(401 if parsed.path.startswith("/") else 404)
            self.end_headers()
            return

        routes = {
            "/sync": self._handle_sync,
            "/files/list": self._handle_list,
            "/files/mkdir": self._handle_mkdir,
            "/files/delete": self._handle_delete,
            "/files/upload": self._handle_upload,
        }
        handler = routes.get(parsed.path)
        if handler is None:
            self.send_response(404)
            self.end_headers()
            return
        try:
            handler()
        except (TimeoutError, ConnectionError):
            self.close_connection = True
        except (OSError, ValueError) as exc:
            self._json(500, {"error": type(exc).__name__})

    def _handle_sync(self) -> None:
        # Rules: read the request before taking the lock, or a stalled client holds it.
        body = self._read_json()
        with SYNC_LOCK:
            failed = self._sync(body)
        self._json(200, {"ok": not failed, "failed": failed})

    def _sync(self, body: dict) -> list[str]:
        os.makedirs(os.path.dirname(USERS_CONF), exist_ok=True)
        users = [user for user in body.get("users") or [] if isinstance(user, dict)]
        jails = {os.path.realpath("/data/" + str(user.get("username") or "")) for user in users} - {"/data"}
        lines: list[str] = []
        failed: list[str] = []
        known_uids = read_user_uids()
        user_uids: dict[str, int] = {}
        for user in users:
            name = str(user.get("username", ""))
            password = str(user.get("password", ""))
            try:
                uid = int(user.get("uid") or 1001)
            except (TypeError, ValueError):
                uid = 1001
            if uid < 1001:
                uid = 1001
            if not name or not password or ":" in name or ":" in password:
                continue
            try:
                jail = ensure_jail(name, user.get("directory"), jails - {os.path.realpath("/data/" + name)})
                ensure_storage_tree(jail, uid, adopt=known_uids.get(name) != uid)
            except (OSError, ValueError, shutil.Error):
                failed.append(name)
                # Rules: who already had access keeps it; a new user with a broken folder is left out.
                if name not in known_uids:
                    continue
            lines.append("%s:%s:%d:%d" % (name, password, uid, uid))
            user_uids[name] = uid
        write_users_conf(lines)
        for directory in body.get("directories") or []:
            path = os.path.realpath(str(directory))
            if not under_data(path) or os.path.isdir(path):
                continue
            try:
                self._make_directory(path, user_uids, jails)
            except (OSError, ValueError):
                continue
        return failed

    def _make_directory(self, path: str, user_uids: dict[str, int], jails: set[str]) -> None:
        for username, uid in user_uids.items():
            jail = jail_root(username)
            if path.startswith(jail + os.sep):
                make_owned_dirs(path, jail, uid)
                return
        if not any(path == jail or path.startswith(jail + os.sep) for jail in jails):
            os.makedirs(path, mode=0o755, exist_ok=True)

    def _handle_list(self) -> None:
        body = self._read_json()
        jail = str(body.get("jail") or "")
        rel = str(body.get("path") or "")
        try:
            target = resolve_in_jail(jail, rel, must_exist=True)
            if not os.path.isdir(target):
                raise ValueError("not a directory")
        except ValueError as exc:
            self._json(400, {"error": str(exc)})
            return
        entries = []
        for name in sorted(os.listdir(target)):
            full = os.path.join(target, name)
            # Rules: lstat for a link whose target is gone: one broken link must not hide the folder.
            st = os.stat(full) if os.path.exists(full) else os.lstat(full)
            entries.append(
                {
                    "name": name,
                    "type": "dir" if os.path.isdir(full) else "file",
                    "size": st.st_size,
                    "mtime": int(st.st_mtime),
                }
            )
        self._json(200, {"path": rel, "entries": entries})

    def _handle_mkdir(self) -> None:
        body = self._read_json()
        jail = str(body.get("jail") or "")
        rel = str(body.get("path") or "")
        try:
            root = jail_root(jail)
            rel_norm = normalize_rel_path(rel)
            target = os.path.realpath(os.path.join(root, rel_norm))
            if not target.startswith(root + os.sep):
                raise ValueError("path escape")
            uids = read_user_uids()
            uid = uids.get(jail, 1001)
            make_owned_dirs(target, root, uid)
        except ValueError as exc:
            self._json(400, {"error": str(exc)})
            return
        except OSError as exc:
            self._json(500, {"error": str(exc)})
            return
        self._json(200, {"ok": True})

    def _handle_delete(self) -> None:
        body = self._read_json()
        jail = str(body.get("jail") or "")
        rel = str(body.get("path") or "")
        try:
            target = resolve_in_jail(jail, rel, must_exist=True)
            root = jail_root(jail)
            if target == root:
                raise ValueError("cannot delete jail root")
        except ValueError as exc:
            self._json(400, {"error": str(exc)})
            return
        try:
            if os.path.isdir(target):
                shutil.rmtree(target)
            else:
                os.remove(target)
        except OSError as exc:
            self._json(500, {"error": str(exc)})
            return
        self._json(200, {"ok": True})

    def _handle_upload(self) -> None:
        jail = str(self.headers.get("X-Jail") or "")
        rel_dir = str(self.headers.get("X-Relative-Dir") or "")
        filename = os.path.basename(str(self.headers.get("X-Filename") or ""))
        if filename in ("", ".", "..") or "/" in filename or "\\" in filename:
            self._json(400, {"error": "invalid filename"})
            return
        try:
            length = int(self.headers.get("Content-Length", 0))
        except ValueError:
            length = 0
        if length <= 0 or length > MAX_UPLOAD_BYTES:
            self._json(400, {"error": "invalid size"})
            return
        try:
            root = jail_root(jail)
            rel_norm = normalize_rel_path(rel_dir)
            directory = os.path.realpath(os.path.join(root, rel_norm)) if rel_norm else root
            if not directory.startswith(root + os.sep) and directory != root:
                raise ValueError("path escape")
            uids = read_user_uids()
            uid = uids.get(jail, 1001)
            make_owned_dirs(directory, root, uid)
            target = os.path.join(directory, filename)
            if os.path.lexists(target):
                # Rules: read the body before refusing, or the client sees a dropped connection and not the reason.
                while length > 0 and (chunk := self.rfile.read(min(65536, length))):
                    length -= len(chunk)
                raise ValueError("file exists")
            remaining = length
            created = False
            try:
                with open(target, "xb") as handle:
                    created = True
                    while remaining > 0:
                        chunk = self.rfile.read(min(65536, remaining))
                        if not chunk:
                            break
                        handle.write(chunk)
                        remaining -= len(chunk)
            finally:
                if created and remaining > 0:
                    os.remove(target)
            if remaining > 0:
                raise ValueError("incomplete upload")
            os.chown(target, uid, uid)
            os.chmod(target, 0o664)
        except ValueError as exc:
            self._json(400, {"error": str(exc)})
            return
        except OSError as exc:
            self._json(500, {"error": str(exc)})
            return
        self._json(200, {"ok": True, "path": normalize_rel_path(os.path.join(rel_dir, filename))})


if __name__ == "__main__":
    http.server.ThreadingHTTPServer(("0.0.0.0", 8787), Handler).serve_forever()
