#!/usr/bin/env python3
"""Smoke test SimpleFiles with PHP's built-in server.

Usage: python3 tests/smoke.py [path-to-index.php]
Copies the app to a temp dir, runs setup/login/upload/download/zip flows,
and checks the security guards. Needs php-cli (php-zip for zip tests).
"""
import http.cookiejar
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request
import zipfile

SRC = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PORT = 18099
BASE = f"http://127.0.0.1:{PORT}/index.php"
PASSWORD = "test1234"

passed = []
failed = []


def check(name, condition, extra=""):
    (passed if condition else failed).append(name)
    print(("PASS " if condition else "FAIL ") + name + (f" {extra}" if extra and not condition else ""))


class Client:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar),
            urllib.request.HTTPErrorProcessor(),
        )

    def request(self, method, url, data=None, headers=None):
        req = urllib.request.Request(url, data=data, method=method, headers=headers or {})
        try:
            with self.opener.open(req, timeout=15) as resp:
                return resp.status, dict(resp.headers), resp.read()
        except urllib.error.HTTPError as e:
            return e.code, dict(e.headers), e.read()

    def get(self, params=None, headers=None):
        url = BASE + ("?" + urllib.parse.urlencode(params, doseq=True) if params else "")
        return self.request("GET", url, headers=headers)

    def post(self, fields, files=None):
        if files:
            boundary = "----sfboundary1234"
            body = io.BytesIO()
            for key, value in fields.items():
                body.write(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{key}\"\r\n\r\n{value}\r\n".encode())
            for key, (filename, content) in files.items():
                body.write(
                    f"--{boundary}\r\nContent-Disposition: form-data; name=\"{key}\"; "
                    f"filename=\"{filename}\"\r\nContent-Type: application/octet-stream\r\n\r\n".encode()
                )
                body.write(content)
                body.write(b"\r\n")
            body.write(f"--{boundary}--\r\n".encode())
            return self.request(
                "POST", BASE, data=body.getvalue(),
                headers={"Content-Type": f"multipart/form-data; boundary={boundary}"},
            )
        return self.request(
            "POST", BASE,
            data=urllib.parse.urlencode(fields, doseq=True).encode(),
            headers={"Content-Type": "application/x-www-form-urlencoded"},
        )


def csrf_from(html):
    m = re.search(rb'name="csrf" value="([a-f0-9]+)"', html)
    return m.group(1).decode() if m else ""


def main():
    work = tempfile.mkdtemp(prefix="simplefiles-test-")
    app = os.path.join(work, "app")
    shutil.copytree(SRC, app, ignore=shutil.ignore_patterns("tests", "ANALYSIS.md", "*.zip"))
    # Fresh state: no config, empty files root.
    for stale in ("data/config.php", "data/login.json"):
        p = os.path.join(app, stale)
        if os.path.exists(p):
            os.remove(p)
    server = subprocess.Popen(
        ["php", "-S", f"127.0.0.1:{PORT}", "-t", app],
        stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
    )
    try:
        for _ in range(50):
            try:
                c = Client()
                status, _, body = c.get()
                break
            except Exception:
                time.sleep(0.2)
        check("setup page on first run", b"First-run setup" in body)
        csrf = csrf_from(body)
        check("csrf token present", bool(csrf))

        status, _, body = c.post({
            "action": "setup", "csrf": csrf, "title": "Test Files",
            "password": PASSWORD, "confirm": PASSWORD, "public_browse": "1",
        })
        status, _, body = c.get()
        check("setup creates admin and logs in", b'id="uploadPanel"' in body)
        check("config.php written", os.path.isfile(os.path.join(app, "data/config.php")))
        csrf = csrf_from(body)

        # Folder + file + edit
        c.post({"action": "mkdir", "csrf": csrf, "dir": "", "name": "Docs"})
        check("mkdir", os.path.isdir(os.path.join(app, "files/Docs")))
        _, _, body = c.get({"dir": "Docs"})
        csrf = csrf_from(body)
        c.post({"action": "create_file", "csrf": csrf, "dir": "Docs", "name": "note.txt"})
        _, _, body = c.get({"dir": "Docs", "edit": "Docs/note.txt"})
        csrf = csrf_from(body)
        c.post({"action": "save_file", "csrf": csrf, "path": "Docs/note.txt", "content": "hello world"})
        check("create + edit file",
              open(os.path.join(app, "files/Docs/note.txt")).read() == "hello world")

        # Rename
        _, _, body = c.get({"dir": "Docs"})
        csrf = csrf_from(body)
        c.post({"action": "rename", "csrf": csrf, "dir": "Docs",
                "path": "Docs/note.txt", "new_name": "renamed.txt"})
        check("rename", os.path.isfile(os.path.join(app, "files/Docs/renamed.txt")))

        # Normal upload + executable block
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "upload", "csrf": csrf, "dir": ""},
               files={"files[]": ("plain.txt", b"plain upload")})
        check("plain upload", os.path.isfile(os.path.join(app, "files/plain.txt")))
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "upload", "csrf": csrf, "dir": ""},
               files={"files[]": ("shell.php", b"<?php echo 1;")})
        check("executable upload blocked", not os.path.exists(os.path.join(app, "files/shell.php")))

        # Chunked upload, 3 chunks
        payload = os.urandom(5000)
        upload_id = "a" * 32
        chunks = [payload[:2000], payload[2000:4000], payload[4000:]]
        ok = True
        for i, chunk in enumerate(chunks):
            _, _, body = c.post(
                {"action": "upload_chunk", "csrf": csrf, "dir": "Docs",
                 "upload_id": upload_id, "filename": "big.bin",
                 "chunk_index": str(i), "total_chunks": "3",
                 "total_size": str(len(payload))},
                files={"chunk": ("blob", chunk)},
            )
            data = json.loads(body)
            ok = ok and data.get("ok") is True
        check("chunked upload", ok and open(os.path.join(app, "files/Docs/big.bin"), "rb").read() == payload)

        # Chunked traversal filename is neutralized to basename
        _, _, body = c.post(
            {"action": "upload_chunk", "csrf": csrf, "dir": "",
             "upload_id": "b" * 32, "filename": "../../evil.txt",
             "chunk_index": "0", "total_chunks": "1", "total_size": "4"},
            files={"chunk": ("blob", b"evil")},
        )
        check("chunk filename traversal blocked",
              not os.path.exists(os.path.join(work, "evil.txt"))
              and os.path.isfile(os.path.join(app, "files/evil.txt")))

        # Download + Range
        status, headers, body = c.get({"action": "download", "path": "Docs/renamed.txt"})
        check("download", status == 200 and body == b"hello world")
        status, headers, body = c.get(
            {"action": "download", "path": "Docs/renamed.txt"},
            headers={"Range": "bytes=0-4"})
        check("range download", status == 206 and body == b"hello"
              and headers.get("Content-Range", "").startswith("bytes 0-4/"))

        # Traversal + config protection
        status, _, _ = c.get({"action": "download", "path": "../data/config.php"})
        check("traversal download refused", status == 404)
        status, _, body = c.request("GET", f"http://127.0.0.1:{PORT}/data/config.php")
        check("config.php prints nothing", PASSWORD.encode() not in body and b"password_hash" not in body)

        # HTML preview is not served as active HTML
        with open(os.path.join(app, "files/page.html"), "w") as f:
            f.write("<script>alert(1)</script>")
        status, headers, body = c.get({"action": "preview", "path": "page.html"})
        check("html preview is escaped text", b"<script>alert" not in body and b"&lt;script&gt;" in body)

        # Folder ZIP download (needs ZipArchive)
        status, _, body = c.get({"action": "zip", "path": "Docs"})
        names = []
        if status == 200:
            names = zipfile.ZipFile(io.BytesIO(body)).namelist()
        check("folder zip download", "Docs/renamed.txt" in names and "Docs/big.bin" in names,
              f"status={status} names={names}")

        # ZIP extraction refuses zip-slip and executable entries
        buf = io.BytesIO()
        with zipfile.ZipFile(buf, "w") as z:
            z.writestr("good.txt", "good")
            z.writestr("../escape.txt", "escape")
            z.writestr("shell.php", "<?php echo 1;")
        with open(os.path.join(app, "files/bundle.zip"), "wb") as f:
            f.write(buf.getvalue())
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "extract", "csrf": csrf, "dir": "", "path": "bundle.zip"})
        check("zip extract good file", os.path.isfile(os.path.join(app, "files/good.txt")))
        check("zip-slip refused", not os.path.exists(os.path.join(app, "escape.txt")))
        check("zip executable entry refused", not os.path.exists(os.path.join(app, "files/shell.php")))

        # Move + delete
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "move", "csrf": csrf, "dir": "", "dest": "Docs",
                "items[]": ["plain.txt"]})
        check("bulk move", os.path.isfile(os.path.join(app, "files/Docs/plain.txt")))
        _, _, body = c.get({"dir": "Docs"})
        csrf = csrf_from(body)
        c.post({"action": "delete", "csrf": csrf, "dir": "Docs", "path": "Docs/plain.txt"})
        check("delete", not os.path.exists(os.path.join(app, "files/Docs/plain.txt")))

        # CSRF required
        status, _, _ = c.post({"action": "mkdir", "csrf": "wrong", "dir": "", "name": "Nope"})
        check("bad csrf refused", not os.path.isdir(os.path.join(app, "files/Nope")))



        # README renders on listing like original NeonIndex, script stripped
        with open(os.path.join(app, "files/README.md"), "w") as f:
            f.write("# Hello **World**\n\n![badge](https://example.com/badge.svg) "
                    "[site](https://example.com)\n\n<script>alert(1)</script>\n\n- one\n- two\n\n"
                    '<table><tr><td width="60%" align="left">Left</td>'
                    '<td width="40%" align="center">Right</td></tr></table>\n')
        status, _, body = c.get()
        check("README card renders markdown", b"readme-card" in body and b"<strong>World</strong>" in body
              and b"badge.svg" in body and b"<li>one</li>" in body and b'class="layout"' in body and b"width:60%" in body)
        check("README script stripped", b"<script>alert" not in body)
        status, headers, body = c.get({"action": "preview", "path": "README.md"})
        check("md preview renders html", b"<strong>World</strong>" in body
              and "text/html" in headers.get("Content-Type", ""))
        check("preview allows same-origin framing", headers.get("X-Frame-Options") == "SAMEORIGIN"
              and "frame-ancestors 'self'" in headers.get("Content-Security-Policy", ""))


        # Image preview fits window; non-previewable names download directly
        with open(os.path.join(app, "files/pic.png"), "wb") as f:
            f.write(b"\x89PNG\r\n\x1a\n" + b"0" * 64)
        status, headers, body = c.get({"action": "preview", "path": "pic.png"})
        check("image preview fits window", b"object-fit:contain" in body and b"raw=1" in body)
        status, headers, body = c.get({"action": "preview", "path": "pic.png", "raw": "1"})
        check("image raw serves png", headers.get("Content-Type", "").startswith("image/png"))
        with open(os.path.join(app, "files/blob.zip"), "wb") as f:
            f.write(b"PK" + b"0" * 32)
        status, _, body = c.get()
        check("zip name has no preview modal", b'data-preview="/index.php?action=preview&amp;path=blob.zip"' not in body
              and b'title="Download blob.zip"' in body)


        with open(os.path.join(app, "files/doc.pdf"), "wb") as f:
            f.write(b"%PDF-1.4 test")
        status, headers, body = c.get({"action": "preview", "path": "doc.pdf"})
        check("pdf preview serves inline viewer", headers.get("Content-Type", "").startswith("application/pdf")
              and "inline" in headers.get("Content-Disposition", "")
              and headers.get("Content-Security-Policy") == "frame-ancestors 'self'")
        status, headers, body = c.get({"action": "preview", "path": "doc.pdf", "raw": "1"})
        check("pdf raw is inline", headers.get("Content-Type", "").startswith("application/pdf")
              and "inline" in headers.get("Content-Disposition", ""))

        # Extended checks
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "create_file", "csrf": csrf, "dir": "", "name": "evil.php"})
        check("create executable blocked", not os.path.exists(os.path.join(app, "files/evil.php")))
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "rename", "csrf": csrf, "dir": "", "path": "good.txt", "new_name": "good.php"})
        check("rename to executable blocked", os.path.isfile(os.path.join(app, "files/good.txt")))

        status, _, body = c.get({"q": "renamed"})
        check("recursive search", b"renamed.txt" in body)
        status, headers, body = c.request("HEAD", BASE + "?action=download&path=Docs/renamed.txt")
        check("HEAD download", status == 200 and body == b"" and headers.get("Content-Length") == "11")

        status, _, body = c.get({"action": "zip", "items[]": ["good.txt", "Docs/renamed.txt"]})
        names = zipfile.ZipFile(io.BytesIO(body)).namelist() if status == 200 else []
        check("selected items zip", "good.txt" in names and "renamed.txt" in names, f"{status} {names}")

        # Chunk overwrite conflict
        _, _, body = c.get()
        csrf = csrf_from(body)
        status, _, body = c.post(
            {"action": "upload_chunk", "csrf": csrf, "dir": "",
             "upload_id": "c" * 32, "filename": "good.txt",
             "chunk_index": "0", "total_chunks": "1", "total_size": "3"},
            files={"chunk": ("blob", b"new")},
        )
        check("chunk overwrite conflict is 409", status == 409)

        # Move folder into itself refused
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "move", "csrf": csrf, "dir": "", "dest": "Docs", "items[]": ["Docs"]})
        check("move folder into itself refused", os.path.isdir(os.path.join(app, "files/Docs")))

        # Settings: turn public browse off, then back on
        _, _, body = c.get({"settings": "1"})
        csrf = csrf_from(body)
        c.post({"action": "settings", "csrf": csrf, "title": "Test Files",
                "max_upload_mb": "512"})
        anon2 = Client()
        _, _, body = anon2.get()
        check("public browse off shows login", b"Admin password" in body and b"Docs" not in body)
        _, _, body = c.get({"settings": "1"})
        csrf = csrf_from(body)
        c.post({"action": "settings", "csrf": csrf, "title": "Test Files",
                "max_upload_mb": "512", "public_browse": "1"})
        _, _, body = anon2.get()
        check("public browse back on", b"Docs" in body)

        # Recursive folder delete
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "mkdir", "csrf": csrf, "dir": "", "name": "Trash"})
        with open(os.path.join(app, "files/Trash/x.txt"), "w") as f:
            f.write("x")
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "delete", "csrf": csrf, "dir": "", "path": "Trash"})
        check("recursive folder delete", not os.path.exists(os.path.join(app, "files/Trash")))

        # Logout, public browse, wrong + right login
        _, _, body = c.get()
        csrf = csrf_from(body)
        c.post({"action": "logout", "csrf": csrf})
        status, _, body = c.get()
        check("public browse after logout", b"Docs" in body and b'id="uploadPanel"' not in body)
        anon = Client()
        status, _, _ = anon.get({"action": "download", "path": "Docs/renamed.txt"})
        check("public download allowed in public mode", status == 200)
        _, _, body = anon.get()
        csrf = csrf_from(body)
        anon.post({"action": "login", "csrf": csrf, "password": "wrong-password", "dir": ""})
        _, _, body = anon.get()
        check("wrong password rejected", b'id="uploadPanel"' not in body)
        csrf = csrf_from(body)
        anon.post({"action": "login", "csrf": csrf, "password": PASSWORD, "dir": ""})
        _, _, body = anon.get()
        check("correct password logs in", b'id="uploadPanel"' in body)

        # Login lockout after repeated failures
        _, _, body = anon.get()
        csrf = csrf_from(body)
        anon.post({"action": "logout", "csrf": csrf})
        for _ in range(5):
            _, _, body = anon.get()
            csrf = csrf_from(body)
            anon.post({"action": "login", "csrf": csrf, "password": "wrong-password", "dir": ""})
        _, _, body = anon.get()
        csrf = csrf_from(body)
        anon.post({"action": "login", "csrf": csrf, "password": PASSWORD, "dir": ""})
        _, _, body = anon.get()
        check("login locked after 5 failures", b'id="uploadPanel"' not in body)
    finally:
        server.terminate()
        shutil.rmtree(work, ignore_errors=True)

    print(f"\n{len(passed)} passed, {len(failed)} failed")
    if failed:
        print("Failed:", ", ".join(failed))
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
